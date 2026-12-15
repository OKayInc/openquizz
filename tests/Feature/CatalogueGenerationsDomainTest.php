<?php

namespace Tests\Feature;

use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueGenerations;
use App\Domain\Questions\CatalogueGenerationSchedules;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueProviderSettings;
use App\Domain\Questions\Providers\CatalogueProviderRegistry;
use App\Domain\Questions\Providers\OpenAiProvider;
use App\Jobs\ProcessCatalogueGeneration;
use App\Models\CatalogueAiSetting;
use App\Models\CatalogueApiToken;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationCall;
use App\Models\CatalogueGenerationSchedule;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueProviderSetting;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CatalogueGenerationsDomainTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $owner;

    private CatalogueGenerations $generations;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->author = User::factory()->create(['can_create_events' => true]);
        $this->owner = User::factory()->owner()->create();
        $this->generations = app(CatalogueGenerations::class);
    }

    private function configure(array $overrides = []): CatalogueAiSetting
    {
        return app(CatalogueAiSettings::class)->update($this->owner, 'openai', array_replace([
            'enabled' => true, 'model' => 'fixture-model', 'api_key' => 'sk-test-do-not-send-real-requests',
            'max_batch_size' => 5, 'max_output_tokens' => 4096,
            'daily_request_limit' => 20, 'author_daily_request_limit' => 5, 'max_active_requests' => 2,
        ], $overrides));
    }

    private function brief(array $overrides = []): array
    {
        return array_replace(['provider_id' => 'openai', 'topic' => 'Simple geometry', 'amount' => 1,
            'answer_types' => ['multiple_choice'], 'graphics' => 'suggest', 'max_output_tokens' => 4096,
            'submission_key' => (string) Str::uuid7()], $overrides);
    }

    private function row(): array
    {
        return ['question' => [
            'prompt' => 'Which shape has three sides?', 'answer_type' => 'multiple_choice',
            'options' => ['Circle', 'Triangle', 'Square'], 'correct_option' => 1,
            'exact_answer' => null, 'alternative_answers' => [], 'category' => 'Geometry', 'subcategory' => null,
            'tags' => null, 'difficulty' => 'easy', 'language' => 'en', 'audience_tags' => ['Families'],
            'education_level' => 'Grade 1', 'country' => null, 'geographic_relevance' => null,
            'time_limit_seconds' => 20, 'recommended_correct_points' => 100, 'recommended_incorrect_penalty' => 200,
        ], 'explanation' => 'A triangle has three sides.', 'graphic_brief' => 'An original triangle diagram.',
            'uncertainties' => [], 'unverified_references' => [['title' => 'Unverified reference', 'url' => 'https://example.test/facts']]];
    }

    private function response(?array $rows = null): array
    {
        return ['id' => 'resp_fixture_1', 'model' => 'fixture-model', 'status' => 'completed',
            'output' => [['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [[
                'type' => 'output_text', 'text' => json_encode(['questions' => $rows ?? [$this->row()]]),
            ]]]], 'usage' => ['input_tokens' => 120, 'output_tokens' => 240, 'total_tokens' => 360]];
    }

    private function invalid(callable $operation, string $field): void
    {
        try {
            $operation();
            $this->fail('Expected validation rejection.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    private function conflict(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected conflict rejection.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
    }

    private function token(): CatalogueApiToken
    {
        $issued = app(CatalogueApiTokens::class)->issue($this->author, ['name' => 'Generation fixture', 'scopes' => ['generation:write']]);

        return app(CatalogueApiTokens::class)->authenticate($issued->plainTextToken);
    }

    private function schedule(array $overrides = [], ?CatalogueApiToken $token = null): CatalogueGenerationSchedule
    {
        $brief = $this->brief();
        unset($brief['provider_id'], $brief['submission_key']);

        return app(CatalogueGenerationSchedules::class)->save($this->author, null, array_replace([
            'name' => 'Geometry every day', 'provider_id' => 'openai', 'interval_hours' => 24,
            'active' => true, 'brief' => $brief, 'submission_key' => (string) Str::uuid7(),
        ], $overrides), $token);
    }

    public function test_native_generation_starts_disabled_and_owner_configuration_is_encrypted_and_validated(): void
    {
        $providers = app(CatalogueProviderSettings::class);
        $descriptors = $providers->descriptors($this->author);
        $this->assertFalse($descriptors['openai']['enabled']);
        $this->assertTrue($descriptors['external_ai']['enabled']);
        $this->invalid(fn () => $providers->enabled(app(CatalogueProviderRegistry::class)->get('openai')), 'provider_id');
        $this->assertFalse(CatalogueProviderSetting::where('provider_id', 'openai')->sole()->enabled);
        $this->invalid(fn () => $this->generations->start($this->author, $this->brief()), 'provider_id');
        $this->invalid(fn () => $this->configure(['model' => '']), 'model');
        $this->invalid(fn () => $this->configure(['model' => 'invalid/model']), 'model');
        $this->invalid(fn () => $this->configure(['api_key' => 'sk-invalid-credential-ééééé']), 'api_key');
        $setting = $this->configure();
        $this->assertNotSame('sk-test-do-not-send-real-requests', DB::table('catalogue_ai_settings')->value('api_key'));
        $this->assertSame('sk-test-do-not-send-real-requests', $setting->fresh()->api_key);
        $this->assertArrayNotHasKey('api_key', $setting->toArray());
        $this->assertStringNotContainsString('sk-test-', json_encode(app(CatalogueAiSettings::class)->descriptors($this->author)));
        $this->assertDatabaseCount('catalogue_generations', 0);
        Http::assertNothingSent();
    }

    public function test_one_provider_call_saves_encrypted_output_and_stages_private_pending_ai_questions(): void
    {
        $this->configure();
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($this->response())]);
        $input = $this->brief();
        $generation = $this->generations->start($this->author, $input);
        $this->assertSame($generation->id, $this->generations->start($this->author, array_reverse($input, true))->id);
        Queue::assertPushed(ProcessCatalogueGeneration::class, 1);
        $this->assertStringNotContainsString('sk-test-', serialize(new ProcessCatalogueGeneration($generation->id)));
        $this->generations->process($generation->id);
        $generation->refresh();
        $this->assertSame('complete', $generation->status);
        $this->assertSame(1, $generation->attempts);
        $this->assertSame(360, $generation->usage['total_tokens']);
        $this->assertStringNotContainsString($this->row()['question']['prompt'], DB::table('catalogue_generations')->value('saved_response'));
        $this->assertSame([$this->row()], $generation->saved_response['rows']);
        $batch = CatalogueImportBatch::findOrFail($generation->import_batch_id);
        $item = $batch->items()->sole();
        $this->assertSame('pending_ai', $item->status);
        $this->assertTrue($item->requires_enrichment);
        $this->assertSame($generation->id, $item->provenance['generation_id']);
        $this->assertSame('fixture-model', $item->provenance['model']);
        $this->assertSame('pending', $item->provenance['factual_review']);
        $this->assertSame($this->row()['graphic_brief'], $item->provenance['ai_suggestions']['graphic_brief']);
        $this->assertNull($item->candidate['licence']);
        $this->assertNull($item->candidate['supporting_references']);
        $this->invalid(fn () => app(CatalogueImports::class)->promote($this->author, $item), 'item');
        $this->generations->process($generation->id);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('catalogue_generation_calls', 1);
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('trivia_questions', 0);
        foreach ([$generation->id, $batch->id, $item->id, CatalogueGenerationCall::sole()->id] as $id) {
            $this->assertTrue(Str::isUuid($id, 7));
        }
    }

    public function test_saved_response_can_resume_staging_after_provider_disable_without_another_call(): void
    {
        $this->configure();
        Http::fake(function () {
            CatalogueProviderSetting::where('provider_id', 'openai')->update(['enabled' => false]);

            return Http::response($this->response());
        });
        $generation = $this->generations->start($this->author, $this->brief());
        $this->generations->process($generation->id);
        $this->assertSame('paused', $generation->fresh()->status);
        $this->assertNotNull($generation->fresh()->saved_response);
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        $this->configure();
        $this->generations->resume($this->author, $generation);
        $this->generations->process($generation->id);
        $this->assertSame('complete', $generation->fresh()->status);
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        Http::assertSentCount(1);
    }

    public function test_unknown_network_or_worker_outcomes_never_repeat_billable_work_automatically(): void
    {
        $this->configure();
        Http::fake(fn () => throw new ConnectionException('private provider failure sk-test-secret'));
        $input = $this->brief();
        $generation = $this->generations->start($this->author, $input);
        $this->generations->process($generation->id);
        $this->assertSame('outcome_unknown', $generation->fresh()->status);
        $this->assertStringNotContainsString('sk-test-secret', $generation->fresh()->error_message);
        $this->assertSame($generation->id, $this->generations->start($this->author, $input)->id);
        $this->generations->process($generation->id);
        $this->conflict(fn () => $this->generations->resume($this->author, $generation));
        $this->assertDatabaseCount('catalogue_generation_calls', 1);
        $crashed = $this->generations->start($this->author, $this->brief());
        $crashed->forceFill(['status' => 'running', 'attempts' => 1, 'call_started_at' => now()])->save();
        $call = new CatalogueGenerationCall;
        $call->forceFill(['generation_id' => $crashed->id, 'user_id' => $this->author->id,
            'provider_id' => 'openai', 'attempt' => 1, 'status' => 'started', 'started_at' => now()])->save();
        $this->generations->process($crashed->id);
        $this->assertSame('outcome_unknown', $crashed->fresh()->status);
        $this->assertSame('outcome_unknown', $call->fresh()->status);
        $this->assertDatabaseCount('catalogue_import_batches', 0);
    }

    public function test_explicit_rate_limit_retry_is_delayed_bounded_and_counts_every_provider_call(): void
    {
        $this->configure(['author_daily_request_limit' => 5]);
        Http::fake([OpenAiProvider::ENDPOINT => Http::sequence()
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '30'])
            ->push($this->response())
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '1'])
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '1'])
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429, ['Retry-After' => '1'])]);
        $generation = $this->generations->start($this->author, $this->brief());
        $this->assertSame(30, $this->generations->process($generation->id));
        $this->assertSame('waiting', $generation->fresh()->status);
        $this->assertGreaterThan(0, $this->generations->process($generation->id));
        Http::assertSentCount(1);
        $this->travel(31)->seconds();
        $this->generations->process($generation->id);
        $this->assertSame('complete', $generation->fresh()->status);
        $this->assertSame(2, $generation->fresh()->attempts);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('catalogue_generation_calls', 2);
        $limited = $this->generations->start($this->author, $this->brief());
        foreach ([1, 2, 3] as $attempt) {
            $this->generations->process($limited->id);
            $this->assertSame($attempt, $limited->fresh()->attempts);
            $this->travel(2)->seconds();
        }
        $this->assertSame('failed', $limited->fresh()->status);
        $this->generations->process($limited->id);
        $this->assertDatabaseCount('catalogue_generation_calls', 5);
    }

    public function test_reservations_and_rolling_limits_apply_to_start_resume_and_worker_execution(): void
    {
        $this->configure(['daily_request_limit' => 1, 'author_daily_request_limit' => 1, 'max_active_requests' => 1]);
        $first = $this->generations->start($this->author, $this->brief());
        $other = User::factory()->create(['can_create_events' => true]);
        $this->invalid(fn () => $this->generations->start($other, $this->brief()), 'generation');
        $first->forceFill(['status' => 'paused'])->save();
        $second = $this->generations->start($this->author, $this->brief());
        $this->invalid(fn () => $this->generations->resume($this->author, $first), 'generation');
        $this->generations->cancel($this->author, $second);
        $this->generations->resume($this->author, $first);
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($this->response())]);
        $this->generations->process($first->id);
        $this->invalid(fn () => $this->generations->start($other, $this->brief()), 'generation');
        $this->travel(24)->hours();
        $this->travel(1)->seconds();
        $next = $this->generations->start($other, $this->brief());
        $this->assertSame('queued', $next->status);
        Http::assertSentCount(1);
    }

    public function test_permissions_and_credentials_are_rechecked_before_http_and_before_staging(): void
    {
        $this->configure();
        $token = $this->token();
        $generation = $this->generations->start($this->author, $this->brief(), $token);
        app(CatalogueApiTokens::class)->revoke($this->author, $token);
        $this->generations->process($generation->id);
        $this->assertSame('paused', $generation->fresh()->status);
        $this->assertDatabaseCount('catalogue_generation_calls', 0);
        Http::assertNothingSent();
        $token = $this->token();
        $generation = $this->generations->resume($this->author, $generation, $token);
        Http::fake(function () use ($token) {
            app(CatalogueApiTokens::class)->revoke($this->author, $token);

            return Http::response($this->response());
        });
        $this->generations->process($generation->id);
        $this->assertSame('paused', $generation->fresh()->status);
        $this->assertNotNull($generation->fresh()->saved_response);
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        $this->generations->resume($this->author, $generation);
        $this->generations->process($generation->id);
        $this->assertSame('complete', $generation->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_changed_model_or_output_limits_pause_queued_work_before_spending(): void
    {
        $this->configure();
        $generation = $this->generations->start($this->author, $this->brief());
        $this->configure(['model' => 'another-model']);
        $this->generations->process($generation->id);
        $this->assertSame('paused', $generation->fresh()->status);
        $this->conflict(fn () => $this->generations->resume($this->author, $generation));
        $this->configure(['max_output_tokens' => 1024]);
        $this->invalid(fn () => $this->generations->resume($this->author, $generation), 'max_output_tokens');
        Http::assertNothingSent();
        $this->assertDatabaseCount('catalogue_generation_calls', 0);
    }

    public function test_worker_lease_contention_delays_delivery_and_failed_completed_responses_keep_safe_usage(): void
    {
        $this->configure();
        $generation = $this->generations->start($this->author, $this->brief());
        $lease = Cache::lock('catalogue-generation:'.$generation->id, 90);
        $this->assertTrue($lease->get());
        $this->assertSame(5, $this->generations->process($generation->id));
        $lease->release();
        Http::assertNothingSent();
        $response = $this->response();
        $response['status'] = 'incomplete';
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($response)]);
        $this->generations->process($generation->id);
        $this->assertSame('failed', $generation->fresh()->status);
        $this->assertSame('incomplete', $generation->fresh()->error_code);
        $this->assertSame($response['usage'], $generation->fresh()->usage);
        $this->assertSame($response['usage'], CatalogueGenerationCall::sole()->usage);
        $this->assertNull($generation->fresh()->saved_response);
        Http::assertSentCount(1);
    }

    public function test_external_ai_rows_reject_scalar_payloads_and_never_require_a_paid_provider(): void
    {
        $this->invalid(fn () => $this->generations->submitExternal($this->author, ['invalid'], (string) Str::uuid7()), 'questions.0');
        $key = (string) Str::uuid7();
        $batch = $this->generations->submitExternal($this->author, [$this->row()['question']], $key);
        $this->assertSame($batch->id, $this->generations->submitExternal($this->author, [array_reverse($this->row()['question'], true)], $key)->id);
        $this->assertSame('external_ai', $batch->provider_id);
        $this->assertSame('pending_ai', $batch->items()->sole()->status);
        $this->assertDatabaseCount('catalogue_ai_settings', 0);
        $this->assertDatabaseCount('catalogue_generation_calls', 0);
        Http::assertNothingSent();
    }

    public function test_a_committed_request_with_lost_queue_delivery_can_resume_without_duplicate_billing(): void
    {
        $this->configure();
        $input = $this->brief();
        $generation = $this->generations->start($this->author, $input);
        // Simulate delivery being lost after commit: retain the row and discard captured queue work.
        Queue::fake();
        Queue::assertNothingPushed();
        $this->travel(3)->minutes();
        $this->assertTrue(CatalogueGenerations::deliveryCanResume($generation->fresh()));
        $this->assertSame($generation->id, $this->generations->start($this->author, $input)->id);
        Queue::assertPushed(ProcessCatalogueGeneration::class, 1);
        $this->assertFalse(CatalogueGenerations::deliveryCanResume($generation->fresh()));
        $this->travel(3)->minutes();
        $this->generations->resume($this->author, $generation);
        Queue::assertPushed(ProcessCatalogueGeneration::class, 2);
        Http::fake([OpenAiProvider::ENDPOINT => Http::response($this->response())]);
        $this->generations->process($generation->id);
        $this->generations->process($generation->id);
        $this->assertSame('complete', $generation->fresh()->status);
        $this->assertDatabaseCount('catalogue_generation_calls', 1);
        $this->assertDatabaseCount('catalogue_import_batches', 1);
        Http::assertSentCount(1);
    }

    public function test_schedule_defaults_paused_and_due_ticks_coalesce_without_overlap_or_backlog(): void
    {
        $this->configure();
        $service = app(CatalogueGenerationSchedules::class);
        $schedule = $this->schedule(['active' => false]);
        $this->assertNull($schedule->next_run_at);
        $schedule = $service->save($this->author, $schedule, ['active' => true]);
        $this->assertTrue($schedule->next_run_at->isFuture());
        $this->assertSame(0, $service->dispatchDue());
        $this->travel(4)->days();
        $this->assertSame(1, $service->dispatchDue());
        $this->assertSame(0, $service->dispatchDue());
        $generation = CatalogueGeneration::sole();
        $this->assertSame('schedule', $generation->origin);
        $this->assertSame($schedule->id, $generation->schedule_id);
        $this->assertSame(now()->addDay()->getTimestamp(), $schedule->fresh()->next_run_at->getTimestamp());
        $this->travel(25)->hours();
        $this->assertSame(0, $service->dispatchDue());
        $this->assertStringContainsString('still active', $schedule->fresh()->error_message);
        Queue::assertPushed(ProcessCatalogueGeneration::class, 2);
        $this->assertDatabaseCount('catalogue_generations', 1);
        Http::assertNothingSent();
        $service->save($this->author, $schedule, ['active' => false]);
        $this->travel(3)->days();
        $this->assertSame(0, $service->dispatchDue());
    }

    public function test_schedules_pause_for_revocation_or_uncertain_prior_outcomes_and_defer_for_allowances(): void
    {
        $this->configure(['daily_request_limit' => 1]);
        $service = app(CatalogueGenerationSchedules::class);
        $token = $this->token();
        $revoked = $this->schedule([], $token);
        app(CatalogueApiTokens::class)->revoke($this->author, $token);
        $this->travel(25)->hours();
        $this->assertSame(0, $service->dispatchDue());
        $this->assertFalse($revoked->fresh()->active);
        $this->assertStringContainsString('access changed', $revoked->fresh()->error_message);
        $schedule = $this->schedule();
        $reservation = $this->generations->start($this->author, $this->brief());
        $this->travel(25)->hours();
        $this->assertSame(0, $service->dispatchDue());
        $this->assertTrue($schedule->fresh()->active);
        $this->assertStringContainsString('allowance', $schedule->fresh()->error_message);
        $this->generations->cancel($this->author, $reservation);
        $this->travel(25)->hours();
        $this->assertSame(1, $service->dispatchDue());
        CatalogueGeneration::findOrFail($schedule->fresh()->last_generation_id)->forceFill(['status' => 'outcome_unknown'])->save();
        $this->travel(25)->hours();
        $this->assertSame(0, $service->dispatchDue());
        $this->assertFalse($schedule->fresh()->active);
        $this->assertStringContainsString('needs attention', $schedule->fresh()->error_message);
        $old = CatalogueGeneration::findOrFail($schedule->fresh()->last_generation_id);
        $service->save($this->author, $schedule, ['active' => true]);
        $this->assertNull($schedule->fresh()->last_generation_id);
        $this->assertSame($schedule->id, $old->fresh()->schedule_id);
        $this->assertSame('outcome_unknown', $old->fresh()->status);
        $this->travel(25)->hours();
        $this->assertSame(1, $service->dispatchDue());
        $new = CatalogueGeneration::findOrFail($schedule->fresh()->last_generation_id);
        $this->assertNotSame($old->id, $new->id);
        $new->forceFill(['status' => 'failed'])->save();
        $this->travel(25)->hours();
        $this->assertSame(0, $service->dispatchDue());
        $this->assertFalse($schedule->fresh()->active);
        Http::assertNothingSent();
    }

    public function test_schedule_preflight_retries_a_database_conflict_without_pausing(): void
    {
        $this->assertScheduleRetriesConcurrency('preflight');
    }

    public function test_schedule_admission_retries_a_database_conflict_without_duplicate_work(): void
    {
        $this->assertScheduleRetriesConcurrency('admission');
    }

    private function assertScheduleRetriesConcurrency(string $phase): void
    {
        $this->configure();
        $schedule = $this->schedule([], $this->token());
        $this->travel(25)->hours();
        $connection = DB::connection();
        $this->assertSame(1, $connection->transactionLevel());
        // Exercise the production outer retry boundary rather than RefreshDatabase's wrapper.
        // Committed fixture rows require fresh migrations for the next test, even if this one fails.
        RefreshDatabaseState::$migrated = false;
        $connection->commit();
        $events = $connection->getEventDispatcher();
        $this->assertNotNull($events);
        $connection->setEventDispatcher(clone $events);
        $injected = false;
        $attempts = 0;
        $observing = true;
        try {
            $connection->listen(function (QueryExecuted $query) use ($phase, $schedule, &$injected, &$attempts, &$observing): void {
                if (! $observing) {
                    return;
                }
                $sql = strtolower($query->sql);
                $level = $query->connection->transactionLevel();
                if ($level === 1 && str_starts_with($sql, 'select') && str_contains($sql, 'catalogue_generation_schedules')
                    && in_array($schedule->id, $query->bindings, true)) {
                    $attempts++;
                }
                $preflight = $level === 1 && str_starts_with($sql, 'select') && str_contains($sql, 'catalogue_api_tokens');
                $admission = $level === 2 && str_starts_with($sql, 'insert') && str_contains($sql, 'catalogue_generations');
                if (! $injected && ($phase === 'preflight' ? $preflight : $admission)) {
                    $injected = true;
                    // Admission fails after the INSERT, proving the retried transaction removes it.
                    throw new PDOException('Record has changed since last read in table', 1020);
                }
            });
            $service = app(CatalogueGenerationSchedules::class);
            $queued = $service->dispatchDue();
            $observing = false;
            $this->assertTrue($injected, 'The selected schedule phase must encounter the injected conflict.');
            $this->assertSame(2, $attempts, 'The entire schedule transaction must retry once.');
            $this->assertSame(1, $queued);
            $this->assertDatabaseCount('catalogue_generations', 1);
            $generation = CatalogueGeneration::sole();
            $schedule->refresh();
            $this->assertTrue($schedule->active);
            $this->assertNull($schedule->error_message);
            $this->assertTrue($schedule->next_run_at->isFuture());
            $this->assertSame($generation->id, $schedule->last_generation_id);
            $this->assertSame($schedule->id, $generation->schedule_id);
            $this->assertSame('queued', $generation->status);
            $this->assertSame('schedule_api', $generation->origin);
            $this->assertSame(0, $service->dispatchDue());
            Queue::assertPushed(ProcessCatalogueGeneration::class, 1);
            $this->assertDatabaseCount('catalogue_generation_calls', 0);
            Http::assertNothingSent();
        } finally {
            $observing = false;
            $connection->setEventDispatcher($events);
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            RefreshDatabaseState::$migrated = false;
        }
    }

    public function test_scheduler_command_only_queues_work_and_purge_cleans_generation_dependencies(): void
    {
        $this->configure();
        $this->schedule();
        $this->travel(25)->hours();
        $this->artisan('trivia:generate-due')->expectsOutput('Queued 1 due catalogue generation request(s).')->assertSuccessful();
        $this->artisan('trivia:generate-due')->expectsOutput('Queued 0 due catalogue generation request(s).')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('trivia:purge-users')->expectsConfirmation('Permanently delete every listed record?', 'yes')->assertSuccessful();
        foreach (['users', 'catalogue_generations', 'catalogue_generation_schedules', 'catalogue_generation_calls', 'catalogue_oauth_clients'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}
