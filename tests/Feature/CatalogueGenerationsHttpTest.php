<?php

namespace Tests\Feature;

use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueGenerations;
use App\Jobs\ProcessCatalogueGeneration;
use App\Models\CatalogueAiSetting;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationSchedule;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogueGenerationsHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->author = User::factory()->create(['can_create_events' => true]);
    }

    private function configure(): void
    {
        app(CatalogueAiSettings::class)->update(User::factory()->owner()->create(), 'openai', [
            'enabled' => true, 'model' => 'fixture-model', 'api_key' => 'sk-test-generation-credential-never-real',
            'max_batch_size' => 5, 'max_output_tokens' => 4096,
            'daily_request_limit' => 20, 'author_daily_request_limit' => 20, 'max_active_requests' => 5,
        ]);
    }

    private function brief(array $overrides = []): array
    {
        return array_replace([
            'provider_id' => 'openai', 'submission_key' => (string) Str::uuid7(),
            'topic' => 'Canadian geography for families', 'amount' => 2,
            'answer_types' => ['multiple_choice', 'text'], 'country' => 'CA',
            'education_level' => 'Grade 6', 'audience_tags' => ['', 'Families'],
            'max_output_tokens' => 4096, 'graphics' => 'suggest',
        ], $overrides);
    }

    private function generation(array $overrides = []): CatalogueGeneration
    {
        return app(CatalogueGenerations::class)->start($this->author, $this->brief($overrides));
    }

    public function test_generation_screens_require_a_verified_author_and_show_structured_classification(): void
    {
        $url = route('catalogue.generations.create');
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->unverified()->create(['can_create_events' => true]))
            ->get($url)->assertRedirect(route('verification.notice'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->get(route('catalogue.generations.index'))->assertForbidden();
        $this->get(route('catalogue.generation-schedules.index'))->assertForbidden();
        $this->post(route('catalogue.generations.store'), $this->brief())->assertForbidden();

        $page = $this->actingAs($this->author)->get($url)->assertOk()
            ->assertSee('No AI provider is ready for generation')
            ->assertSee('Maximum education level')->assertSee('data-audience-tags', false)
            ->assertSee('name="education_level" class="form-select"', false)
            ->assertSee('name="country" class="form-select"', false)
            ->assertSee('Maximum output tokens')->assertSee('paid AI provider account');
        $this->assertMatchesRegularExpression('/<option value="CA"\s+selected>Canada<\/option>/', $page->getContent());
        $this->get(route('catalogue.generation-schedules.create'))->assertOk()->assertSee('Repeat every (hours)');
        $this->get(route('catalogue.index'))->assertOk()->assertSee(route('catalogue.generations.index'));
        $this->get(route('account'))->assertOk()->assertSee(route('account.integrations.index'));
        $this->get(route('account.api-tokens.index'))->assertOk()->assertSee(route('account.integrations.index'));
        $this->get(route('catalogue.ai-providers.index'))->assertForbidden();
        $this->assertDatabaseCount('trivia_events', 0);
        $this->assertDatabaseCount('catalogue_ai_settings', 0);
        $this->assertDatabaseCount('catalogue_provider_settings', 0);
        Http::assertNothingSent();
    }

    public function test_only_owners_configure_generation_and_credentials_are_never_flashed_or_rendered(): void
    {
        $url = route('catalogue.ai-providers.update', 'openai');
        $input = [
            'provider_id' => 'openai', 'enabled' => '1', 'model' => 'fixture-model',
            'api_key' => 'sk-test-private-owner-credential-never-real',
            'max_batch_size' => 5, 'max_output_tokens' => 4096,
            'daily_request_limit' => 20, 'author_daily_request_limit' => 5, 'max_active_requests' => 2,
        ];
        $this->actingAs($this->author)->put($url, $input)->assertForbidden();
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('catalogue.ai-providers.index'))->assertOk()
            ->assertSee('value="" placeholder="For example: gpt-6.1-terra"', false);
        $this->from(route('catalogue.ai-providers.index'))->put($url, array_replace($input, ['max_output_tokens' => 1]))
            ->assertRedirect(route('catalogue.ai-providers.index'))->assertSessionHasErrors('max_output_tokens')
            ->assertSessionMissing('_old_input.api_key');
        $this->get(route('catalogue.ai-providers.index'))->assertOk()->assertDontSee($input['api_key']);
        $this->put($url, $input)->assertRedirect(route('catalogue.ai-providers.index'))->assertSessionHasNoErrors();
        $setting = CatalogueAiSetting::query()->sole();
        $this->assertSame($input['api_key'], $setting->api_key);
        $this->assertStringNotContainsString($input['api_key'], $setting->getRawOriginal('api_key'));
        $this->get(route('catalogue.ai-providers.index'))->assertOk()->assertDontSee($input['api_key'])
            ->assertSee('Configured')->assertSee(route('system.mcp-clients.index'))->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get(route('catalogue.providers.index'))->assertOk()->assertSee(route('catalogue.ai-providers.index'))
            ->assertDontSee($input['api_key']);
        $this->actingAs($this->author)->get(route('catalogue.generations.create'))->assertOk()
            ->assertDontSee('No AI provider is ready for generation')->assertDontSee($input['api_key']);
        Http::assertNothingSent();
    }

    public function test_manual_generation_queues_once_and_preserves_classification_without_publishing(): void
    {
        $this->configure();
        $input = $this->brief([
            'audience_tags' => ['', ' Families ', 'Secondary students'], 'language' => 'fr-CA',
            'user_id' => (string) Str::uuid7(), 'status' => 'complete', 'saved_response' => ['rows' => []],
        ]);
        $response = $this->actingAs($this->author)->post(route('catalogue.generations.store'), $input)
            ->assertRedirect()->assertSessionHasNoErrors();
        $generation = CatalogueGeneration::query()->sole();
        $response->assertRedirect(route('catalogue.generations.show', $generation->id));
        $this->assertSame($this->author->id, $generation->user_id);
        $this->assertSame('queued', $generation->status);
        $this->assertNull($generation->saved_response);
        $this->assertSame('CA', $generation->input['country']);
        $this->assertSame('Grade 6', $generation->input['education_level']);
        $this->assertSame(['Families', 'Secondary students'], $generation->input['audience_tags']);
        $this->assertSame('fr-CA', $generation->input['language']);
        $this->post(route('catalogue.generations.store'), $input)
            ->assertRedirect(route('catalogue.generations.show', $generation->id))->assertSessionHasNoErrors();
        Queue::assertPushed(ProcessCatalogueGeneration::class, fn ($job) => $job->generationId === $generation->id);
        Queue::assertPushed(ProcessCatalogueGeneration::class, 1);
        $this->assertDatabaseCount('catalogue_generations', 1);
        $this->assertDatabaseCount('catalogue_import_batches', 0);
        $this->assertDatabaseCount('catalogue_versions', 0);
        $this->assertDatabaseCount('trivia_questions', 0);
        $this->assertDatabaseCount('round_exposures', 0);
        Http::assertNothingSent();
    }

    public function test_unchecked_question_types_and_invalid_classification_return_form_errors(): void
    {
        $this->configure();
        $input = $this->brief();
        unset($input['answer_types']);
        $this->actingAs($this->author)->from(route('catalogue.generations.create'))
            ->post(route('catalogue.generations.store'), $input)->assertRedirect(route('catalogue.generations.create'))
            ->assertSessionHasErrors('answer_types');
        $this->post(route('catalogue.generations.store'), $this->brief(['country' => 'Canada']))
            ->assertSessionHasErrors('country');
        $this->assertDatabaseCount('catalogue_generations', 0);
        Queue::assertNotPushed(ProcessCatalogueGeneration::class);
        Http::assertNothingSent();
    }

    public function test_private_briefs_are_escaped_and_hidden_from_other_authors_and_owners(): void
    {
        $this->configure();
        $topic = '<img src=x onerror=alert(1)> Private geography brief';
        $reference = '<script>alert(2)</script> Private reference material';
        $generation = $this->generation(['topic' => $topic, 'reference_text' => $reference]);
        $generation->forceFill([
            'saved_response' => ['rows' => [['exact_answer' => 'Private provider answer']]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 40, 'total_tokens' => 140, 'raw' => 'Secret usage metadata'],
        ])->save();
        $page = $this->actingAs($this->author)->get(route('catalogue.generations.show', $generation->id))
            ->assertOk()->assertSee($topic)->assertSee($reference)
            ->assertDontSee($topic, false)->assertDontSee($reference, false)
            ->assertDontSee('Private provider answer')->assertDontSee('Secret usage metadata')
            ->assertSee('Input tokens used')->assertSee('100');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $page->headers->get('Cache-Control'));
        $this->get(route('catalogue.generations.index'))->assertOk()
            ->assertViewHas('generations', fn ($generations) => ! array_key_exists('saved_response', $generations->first()->getAttributes()));
        foreach ([User::factory()->create(['can_create_events' => true]), User::factory()->owner()->create()] as $outsider) {
            $this->actingAs($outsider)->get(route('catalogue.generations.show', $generation->id))->assertNotFound();
            $this->get(route('catalogue.generations.index'))->assertOk()->assertDontSee($topic);
            $this->post(route('catalogue.generations.cancel', $generation->id))->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_live_and_paused_competitors_cannot_use_generation_even_if_they_are_owners(): void
    {
        $this->configure();
        $generation = $this->generation();
        $event = TriviaEvent::factory()->create(['state' => 'live']);
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($this->author);
        $registration->save();
        foreach (['live', 'paused'] as $state) {
            $event->forceFill(['state' => $state])->save();
            foreach ([false, true] as $owner) {
                $this->author->forceFill(['is_system_owner' => $owner])->save();
                $this->actingAs($this->author->fresh())->get(route('catalogue.generations.create'))->assertForbidden();
                $this->get(route('catalogue.generations.index'))->assertForbidden();
                $this->get(route('catalogue.generations.show', $generation->id))->assertForbidden();
                $this->get(route('catalogue.generation-schedules.index'))->assertForbidden();
                $this->post(route('catalogue.generations.store'), $this->brief())->assertForbidden();
                $this->get(route('catalogue.index'))->assertOk()->assertDontSee(route('catalogue.generations.index'));
            }
        }
        $this->assertDatabaseCount('catalogue_generations', 1);
        Http::assertNothingSent();
    }

    public function test_schedule_forms_save_a_private_brief_and_allow_pausing_without_rewriting_it(): void
    {
        $this->configure();
        $this->actingAs($this->author)->post(route('catalogue.generation-schedules.store'), [
            ...$this->brief(['topic' => 'Private scheduled geography']),
            'name' => 'Weekly geography', 'interval_hours' => 168, 'active' => '0',
        ])->assertRedirect(route('catalogue.generation-schedules.index'))->assertSessionHasNoErrors();
        $schedule = CatalogueGenerationSchedule::query()->sole();
        $this->assertFalse($schedule->active);
        $this->assertSame('CA', $schedule->brief['country']);
        $this->assertSame(['Families'], $schedule->brief['audience_tags']);
        $this->get(route('catalogue.generation-schedules.index'))->assertOk()
            ->assertSee('Weekly geography')->assertSee('Private scheduled geography')->assertSee('Paused');
        $this->patch(route('catalogue.generation-schedules.update', $schedule->id), [
            'name' => 'Daily geography', 'interval_hours' => 24, 'active' => '1',
            'topic' => 'Injected replacement', 'brief' => ['topic' => 'Injected replacement'],
        ])->assertRedirect(route('catalogue.generation-schedules.index'))->assertSessionHasNoErrors();
        $schedule->refresh();
        $this->assertTrue($schedule->active);
        $this->assertSame(24, $schedule->interval_hours);
        $this->assertSame('Private scheduled geography', $schedule->brief['topic']);
        $this->patch(route('catalogue.generation-schedules.update', $schedule->id), ['active' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($schedule->fresh()->active);
        $this->actingAs(User::factory()->owner()->create())
            ->patch(route('catalogue.generation-schedules.update', $schedule->id), ['active' => '1'])->assertNotFound();
        $this->get(route('catalogue.generation-schedules.index'))->assertOk()->assertDontSee('Private scheduled geography');
        $this->assertDatabaseCount('catalogue_generations', 0);
        Http::assertNothingSent();
    }

    public function test_resume_cancel_and_unknown_outcome_controls_match_the_domain_lifecycle(): void
    {
        $this->configure();
        $generation = $this->generation();
        $this->actingAs($this->author)->get(route('catalogue.generations.show', $generation->id))->assertOk()
            ->assertDontSee('Resume processing');
        $generation->forceFill(['updated_at' => now()->subMinutes(3)])->save();
        $this->get(route('catalogue.generations.show', $generation->id))->assertOk()
            ->assertSee('Resume processing')->assertSee('reuses any saved provider result');
        $generation->forceFill(['status' => 'paused'])->save();
        $this->actingAs($this->author)->get(route('catalogue.generations.show', $generation->id))->assertOk()
            ->assertSee('Resume processing')->assertSee('Cancel remaining work');
        $this->post(route('catalogue.generations.resume', $generation->id))->assertRedirect();
        $this->assertSame('queued', $generation->fresh()->status);
        $this->post(route('catalogue.generations.cancel', $generation->id))->assertRedirect();
        $this->assertSame('cancelled', $generation->fresh()->status);
        $generation->forceFill(['status' => 'staging'])->save();
        $this->get(route('catalogue.generations.show', $generation->id))->assertOk()->assertDontSee('Cancel remaining work');
        $generation->forceFill(['status' => 'outcome_unknown'])->save();
        $this->get(route('catalogue.generations.show', $generation->id))->assertOk()
            ->assertSee('incurred usage')->assertSee('not retried automatically')->assertDontSee('Resume processing')
            ->assertSee('Re-enabling authorizes a new batch');
        $this->post(route('catalogue.generations.resume', $generation->id))->assertConflict();
        Http::assertNothingSent();
    }
}
