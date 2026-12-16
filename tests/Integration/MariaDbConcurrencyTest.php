<?php

namespace Tests\Integration;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\LiveGame;
use App\Domain\Identity\CatalogueApiTokens;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Participants\RegisterParticipant;
use App\Domain\Questions\CatalogueAiSettings;
use App\Domain\Questions\CatalogueImports;
use App\Domain\Questions\CatalogueReviews;
use App\Domain\Questions\CatalogueReviewSettings;
use App\Domain\Questions\ManageCatalogue;
use App\Events\GameStateChanged;
use App\Events\ParticipantLobbyChanged;
use App\Models\CatalogueGeneration;
use App\Models\CatalogueGenerationCall;
use App\Models\CatalogueImportBatch;
use App\Models\CatalogueImportItem;
use App\Models\CatalogueReviewCall;
use App\Models\CatalogueReviewRequest;
use App\Models\CatalogueVersion;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MariaDbConcurrencyTest extends TestCase
{
    use CatalogueOAuthConcurrency;

    protected function setUp(): void
    {
        parent::setUp();

        // Neither migrations nor this test may ever target the production database.
        if (! app()->environment('testing')
            || config('database.default') !== 'mariadb'
            || config('database.connections.mariadb.database') !== 'trivia_test_m3_concurrency'
            || getenv('TRIVIA_MARIADB_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the disposable MariaDB CI database and explicit opt-in.');
        }

        $this->withoutVite();
        Event::fake([ParticipantLobbyChanged::class, GameStateChanged::class]);
    }

    public function test_lobby_page_and_json_snapshot_do_not_wait_for_an_event_writer_lock(): void
    {
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $registration = $this->registration($event, $participant);
        $holder = $this->lockEvent($event);

        try {
            $this->actingAs($participant)->getJson(route('participants.lobby.snapshot', $event))
                ->assertOk()->assertJsonPath('registration.id', $registration->id);
            $this->get(route('participants.lobby', $event))->assertOk();
        } finally {
            $this->releaseEventLock($holder);
        }
    }

    public function test_parallel_registration_of_the_same_account_creates_one_registration_and_one_audit_entry(): void
    {
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $holder = $this->lockEvent($event);
        $worker = $this->worker('register', $event, $participant);

        try {
            $worker->start();
            $this->assertWorkerBlocked($worker);
            $holder->commit();

            app(RegisterParticipant::class)->enroll($participant, $event, null);
            $worker->wait();

            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertSame(1, $event->registrations()->where('user_id', $participant->id)->count());
            $this->assertSame(1, DB::table('audit_entries')->where('trivia_event_id', $event->id)
                ->where('subject_user_id', $participant->id)
                ->where('action', 'participant.registered')->count());
        } finally {
            $this->releaseEventLock($holder);
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }

    public function test_host_team_move_and_concurrent_participant_check_in_cannot_preserve_stale_attendance(): void
    {
        $event = $this->scheduled([
            'participation_mode' => ParticipationMode::Team,
            'check_in_open' => true,
        ]);
        $participant = User::factory()->create();
        $registration = $this->registration($event, $participant);
        $teams = app(ManageTeams::class);
        $oldTeam = $teams->create($event->creator, $event, 'Original team');
        $newTeam = $teams->create($event->creator, $event, 'New team');
        $teams->assign($event->creator, $event, $registration->id, $oldTeam->id);

        $holder = $this->lockEvent($event);
        $worker = $this->worker('check-in', $event, $participant, $registration->id, $oldTeam->id);

        try {
            $worker->start();
            $this->assertWorkerBlocked($worker);
            $holder->commit();

            $teams->assign($event->creator, $event, $registration->id, $newTeam->id);
            $worker->wait();

            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertSame($newTeam->id, $registration->fresh()->event_team_id);
            $this->assertNull($registration->fresh()->checked_in_at);
            $this->assertSame(1, $event->registrations()->where('user_id', $participant->id)->count());
        } finally {
            $this->releaseEventLock($holder);
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }

    public function test_two_hosts_cannot_start_twice_or_open_competing_live_questions(): void
    {
        $event = $this->scheduled();
        $question = new TriviaQuestion;
        $question->id = (string) Str::uuid7();
        $question->trivia_event_id = $event->id;
        $question->position = 1;
        $question->prompt = 'Concurrency question';
        $question->answer_type = 'text';
        $question->exact_answer = 'private';
        $question->save();

        $coHost = User::factory()->create();
        $event->hosts()->syncWithoutDetaching([$coHost->id]);

        foreach (['game-start' => 'start', 'game-open' => 'open'] as $workerAction => $hostAction) {
            $holder = $this->lockEvent($event);
            $worker = $this->worker($workerAction, $event, $event->creator);

            try {
                $worker->start();
                $this->assertWorkerBlocked($worker);
                $holder->commit();
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            } finally {
                $this->releaseEventLock($holder);
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            try {
                app(LiveGame::class)->command($coHost, $event, $hostAction);
                $this->fail('The second host repeated an already committed game transition.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }

        $this->assertSame(1, $event->liveRounds()->count());
        $this->assertSame(1, $event->liveRounds()->where('state', 'open')->count());
    }

    public function test_parallel_team_answers_and_identical_time_buzzes_are_serialized_and_replay_safe(): void
    {
        Queue::fake();
        $event = $this->scheduled(['participation_mode' => ParticipationMode::Team, 'team_answer_mode' => 'any']);
        $host = $event->creator;
        $coHost = User::factory()->create();
        $event->hosts()->attach($coHost);
        $players = User::factory()->count(4)->create()->all();
        $teams = app(ManageTeams::class);
        $alpha = $teams->create($host, $event, 'Alpha');
        $beta = $teams->create($host, $event, 'Beta');
        $gamma = $teams->create($host, $event, 'Gamma');
        foreach ([$alpha, $alpha, $beta, $gamma] as $i => $team) {
            $this->registration($event, $players[$i])->forceFill([
                'event_team_id' => $team->id, 'checked_in_at' => now(),
            ])->save();
        }

        foreach (['direct', 'buzzer'] as $i => $mode) {
            $question = $event->questions()->make(['prompt' => 'Team race', 'answer_type' => 'text', 'answer_mode' => $mode]);
            $question->position = $i + 1;
            $question->exact_answer = 'Correct';
            $question->save();
        }
        $game = app(LiveGame::class);
        $game->command($host, $event, 'start');
        $game->command($host, $event, 'open');
        $direct = $event->liveRounds()->where('state', 'open')->sole();
        $this->race($event, 'submit', [$players[0], $players[1]], 1);
        $answer = $direct->attempts()->sole();
        $this->assertSame($alpha->id, $answer->contestant_id);
        $this->assertContains($answer->user_id, [$players[0]->id, $players[1]->id]);
        $this->assertSame('Answer from '.$answer->user_id, $answer->answer);
        $game->command($host, $event, 'close', $direct->id);
        $game->command($host, $event, 'reveal', $direct->id);
        $entries = DB::table('score_entries')->where('play_attempt_id', $answer->id);
        $this->assertSame(1, $entries->count());
        $this->assertSame(-20, $answer->fresh()->awarded);

        // Conflicting consoles must not compensate one incorrect score twice.
        $this->race($event, 'correct', [$host, $coHost], 1, $answer->id);
        $this->assertSame([-20, 30], $entries->orderBy('revision')->pluck('delta')->all());
        $this->assertSame(10, $answer->fresh()->awarded);

        $game->command($host, $event, 'open');
        $buzzer = $event->liveRounds()->where('state', 'open')->sole();
        $this->race($event, 'buzz', $players, 3);
        $queue = $buzzer->attempts()->orderBy('sequence')->get();
        $this->assertSame([1, 2, 3], $queue->pluck('sequence')->all());
        $this->assertEqualsCanonicalizing([$alpha->id, $beta->id, $gamma->id], $queue->pluck('contestant_id')->all());
        $this->assertSame(1, $queue->pluck('buzz_ms')->unique()->count());
    }

    /** All workers observe the same server time, even though the DB serializes the writes. */
    private function race(TriviaEvent $event, string $action, array $actors, int $expected, string $attemptId = ''): void
    {
        $instant = now()->toISOString();
        $workers = array_map(fn (User $user): Process => $this->worker($action, $event, $user, $instant, $attemptId), $actors);
        $holder = $this->lockEvent($event);
        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertWorkerBlocked($worker);
            }
            $holder->commit();

            $accepted = 0;
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
                $accepted += (int) str_contains($worker->getOutput(), 'ACCEPTED');
            }
            $this->assertSame($expected, $accepted);
            $this->assertSame($expected, DB::table('play_commands')->where('trivia_event_id', $event->id)
                ->where('action', $action)->count());
        } finally {
            $this->releaseEventLock($holder);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    public function test_parallel_file_submissions_deduplicate_requests_and_source_rows(): void
    {
        foreach ([true, false] as $sameSubmission) {
            $actor = User::factory()->create(['can_create_events' => true]);
            $event = TriviaEvent::factory()->create(['created_by' => $actor->id]);
            $key = (string) Str::uuid7();
            $rows = json_encode([[
                'prompt' => 'A concurrency fixture with a private answer',
                'answer_type' => 'text', 'exact_answer' => 'Private answer',
            ]]);
            $holder = $this->lockAuthor($actor);
            $worker = $this->worker('import-file', $event, $actor, $key, $rows);

            try {
                $worker->start();
                $this->assertWorkerBlocked($worker, 'author-row');
                $holder->commit();
                app(CatalogueImports::class)->startFile($actor, 'json',
                    UploadedFile::fake()->createWithContent('concurrent.json', $rows),
                    ['submission_key' => $sameSubmission ? $key : (string) Str::uuid7()],
                );
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
                $expected = $sameSubmission ? 1 : 2;
                $this->assertSame($expected, CatalogueImportBatch::where('user_id', $actor->id)->count());
                $this->assertSame($expected, CatalogueImportItem::where('user_id', $actor->id)->count());
                $this->assertSame(1, CatalogueImportItem::where('user_id', $actor->id)->where('status', 'pending_review')->count());
                $this->assertSame($expected - 1, CatalogueImportItem::where('user_id', $actor->id)->where('status', 'duplicate')->count());
            } finally {
                $this->releaseEventLock($holder);
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    public function test_parallel_promotions_create_one_private_catalogue_version(): void
    {
        $actor = User::factory()->create(['can_create_events' => true]);
        $event = TriviaEvent::factory()->create(['created_by' => $actor->id]);
        $batch = app(CatalogueImports::class)->startFile($actor, 'json',
            UploadedFile::fake()->createWithContent('concurrent.json', json_encode([[
                'prompt' => 'Promote one source row only once', 'answer_type' => 'text', 'exact_answer' => 'Once',
            ]])),
            ['submission_key' => (string) Str::uuid7()],
        );
        $item = $batch->items()->sole();
        $holder = $this->lockAuthor($actor);
        $worker = $this->worker('import-promote', $event, $actor, $item->id);

        try {
            $worker->start();
            $this->assertWorkerBlocked($worker, 'author-row');
            $holder->commit();
            $version = app(CatalogueImports::class)->promote($actor, $item);
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertStringContainsString('VERSION '.$version->id, $worker->getOutput());
            $this->assertSame($version->id, $item->fresh()->catalogue_version_id);
            $this->assertSame(1, $batch->fresh()->imported_count);
            $this->assertSame(1, CatalogueVersion::whereHas('item', fn ($query) => $query->where('owner_id', $actor->id))->count());
            $this->assertSame('private', $version->fresh()->status);
        } finally {
            $this->releaseEventLock($holder);
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }

    public function test_parallel_catalogue_creates_with_one_author_request_key_return_one_immutable_revision(): void
    {
        $actor = User::factory()->create(['can_create_events' => true]);
        $event = TriviaEvent::factory()->create(['created_by' => $actor->id]);
        $fields = [
            'prompt' => 'Two integrations retry the same question', 'answer_type' => 'text',
            'exact_answer' => 'One immutable revision', 'country' => null,
            'source' => 'Concurrency fixture', 'licence' => 'CC0 1.0',
            'submission_key' => (string) Str::uuid7(),
        ];
        $workers = [
            $this->worker('catalogue-create', $event, $actor, json_encode($fields, JSON_THROW_ON_ERROR)),
            $this->worker('catalogue-create', $event, $actor, json_encode(array_reverse($fields, true), JSON_THROW_ON_ERROR)),
        ];
        $holder = $this->lockAuthor($actor);

        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertWorkerBlocked($worker, 'author-row');
            }
            $holder->commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }

            $version = CatalogueVersion::whereHas('item', fn ($query) => $query->where('owner_id', $actor->id))->sole();
            foreach ($workers as $worker) {
                $this->assertStringContainsString('VERSION '.$version->id, $worker->getOutput());
            }
            $this->assertSame(1, DB::table('catalogue_items')->where('owner_id', $actor->id)->count());
            $this->assertSame(1, $version->revision);
            $this->assertSame('private', $version->status);
            $this->assertSame($fields['prompt'], $version->prompt);
            $this->assertSame($fields['exact_answer'], $version->snapshot['exact_answer']);
            $this->assertNull($version->country);
            $this->assertSame(1, DB::table('audit_entries')->where('actor_id', $actor->id)
                ->where('action', 'catalogue.authored')->count());
            $this->assertSame(0, $event->questions()->count());
        } finally {
            $this->releaseEventLock($holder);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    public function test_parallel_ai_review_retries_from_two_tokens_preserve_one_pending_intent(): void
    {
        $actor = User::factory()->create(['can_create_events' => true]);
        $event = TriviaEvent::factory()->create(['created_by' => $actor->id]);
        $version = app(ManageCatalogue::class)->save($actor, null, [
            'prompt' => 'Review this version only once', 'answer_type' => 'text', 'exact_answer' => 'Once',
            'submission_key' => (string) Str::uuid7(),
        ]);
        $before = $version->fresh()->getAttributes();
        $tokens = array_map(fn (): string => app(CatalogueApiTokens::class)->issue($actor, [
            'name' => 'Concurrent integration', 'scopes' => ['reviews:request'],
        ])->token->id, range(1, 2));
        $request = [
            'target_type' => 'catalogue_version', 'target_id' => $version->id,
            'checks' => CatalogueReviews::CHECKS, 'submission_key' => (string) Str::uuid7(),
        ];
        $workers = [
            $this->worker('catalogue-review', $event, $actor, json_encode($request, JSON_THROW_ON_ERROR), $tokens[0]),
            $this->worker('catalogue-review', $event, $actor, json_encode([
                ...$request, 'checks' => array_reverse($request['checks']),
            ], JSON_THROW_ON_ERROR), $tokens[1]),
        ];
        $holder = $this->lockAuthor($actor);

        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertWorkerBlocked($worker, 'author-row');
            }
            $holder->commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }

            $review = CatalogueReviewRequest::where('user_id', $actor->id)->sole();
            foreach ($workers as $worker) {
                $this->assertStringContainsString('REVIEW '.$review->id, $worker->getOutput());
            }
            $this->assertSame('awaiting_provider', $review->status);
            $this->assertSame($version->id, $review->catalogue_version_id);
            $this->assertContains($review->api_token_id, $tokens);
            $this->assertEqualsCanonicalizing(CatalogueReviews::CHECKS, $review->requested_checks);
            $this->assertSame(ManageCatalogue::fingerprint($version->fresh()), $review->source_fingerprint);
            $this->assertSame($before, $version->fresh()->getAttributes());
            $this->assertSame(1, DB::table('audit_entries')->where('actor_id', $actor->id)
                ->where('action', 'catalogue.ai_review.requested')->count());
        } finally {
            $this->releaseEventLock($holder);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    public function test_different_authors_cannot_reserve_the_same_final_generation_allowance_from_stale_snapshots(): void
    {
        Queue::fake();
        $owner = User::factory()->create(['is_system_owner' => true]);
        $actors = User::factory()->count(2)->create(['can_create_events' => true])->all();
        $event = TriviaEvent::factory()->create(['created_by' => $owner->id]);
        app(CatalogueAiSettings::class)->update($owner, 'openai', [
            'enabled' => true, 'model' => 'configured-model', 'api_key' => 'sk-concurrency-test-no-live-requests',
            'max_batch_size' => 1, 'max_output_tokens' => 512,
            'daily_request_limit' => 1, 'author_daily_request_limit' => 1, 'max_active_requests' => 2,
        ]);
        $workers = array_map(fn (User $actor): Process => $this->worker('generation-start', $event, $actor, json_encode([
            'provider_id' => 'openai', 'topic' => 'Private concurrency fixture', 'amount' => 1,
            'max_output_tokens' => 512, 'submission_key' => (string) Str::uuid7(),
        ], JSON_THROW_ON_ERROR)), $actors);
        config()->set('database.connections.mariadb_hold', config('database.connections.mariadb'));
        $holder = DB::connection('mariadb_hold');
        $holder->beginTransaction();
        $holder->table('catalogue_provider_settings')->where('provider_id', 'openai')->lockForUpdate()->first();

        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertWorkerBlocked($worker, 'provider-setting', 'SNAPSHOT_READY');
            }
            // Both production start() transactions took a REPEATABLE READ snapshot.
            // A current-read conflict must retry that whole boundary, then see the winner.
            $holder->commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }
            $output = implode("\n", array_map(fn (Process $worker): string => $worker->getOutput(), $workers));
            $this->assertSame(1, substr_count($output, 'GENERATION '));
            $this->assertSame(1, substr_count($output, 'ALLOWANCE_EXHAUSTED'));
            $generation = CatalogueGeneration::query()->whereIn('user_id', array_map(fn (User $actor): string => $actor->id, $actors))->sole();
            $this->assertSame('queued', $generation->status);
            $this->assertSame(0, $generation->attempts);
            $this->assertSame(0, CatalogueGenerationCall::where('generation_id', $generation->id)->count());
        } finally {
            $this->releaseEventLock($holder);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    public function test_different_authors_cannot_reserve_the_same_final_review_allowance_from_stale_snapshots(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $owner = User::factory()->owner()->create();
        $actors = User::factory()->count(2)->create(['can_create_events' => true])->all();
        $event = TriviaEvent::factory()->create(['created_by' => $owner->id]);
        app(CatalogueReviewSettings::class)->update($owner, 'openai', [
            'enabled' => true, 'model' => 'review-concurrency-fixture',
            'api_key' => 'sk-review-concurrency-no-network-calls', 'max_output_tokens' => 512,
            'daily_request_limit' => 1, 'author_daily_request_limit' => 1, 'max_active_requests' => 2,
        ]);
        $reviews = [];
        foreach ($actors as $actor) {
            $version = app(ManageCatalogue::class)->save($actor, null, [
                'prompt' => 'A private review allowance fixture', 'answer_type' => 'text', 'exact_answer' => 'Private fixture answer',
                'submission_key' => (string) Str::uuid7(),
            ]);
            $reviews[] = app(CatalogueReviews::class)->request($actor, null, [
                'target_type' => 'catalogue_version', 'target_id' => $version->id,
                'submission_key' => (string) Str::uuid7(),
            ]);
        }
        $workers = array_map(fn (User $actor, CatalogueReviewRequest $review): Process => $this->worker('review-start', $event, $actor, $review->id), $actors, $reviews);
        config()->set('database.connections.mariadb_hold', config('database.connections.mariadb'));
        $holder = DB::connection('mariadb_hold');
        $holder->beginTransaction();
        $holder->table('catalogue_review_settings')->where('provider_id', 'openai')->lockForUpdate()->first();

        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertWorkerBlocked($worker, 'review-provider-setting', 'SNAPSHOT_READY');
            }
            // Both start() calls have read eligibility under REPEATABLE READ before
            // waiting on the shared setting. The second must observe the first reservation.
            $holder->commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }
            $output = implode("\n", array_map(fn (Process $worker): string => $worker->getOutput(), $workers));
            $this->assertSame(1, substr_count($output, 'REVIEW_STARTED '));
            $this->assertSame(1, substr_count($output, 'ALLOWANCE_EXHAUSTED'));
            $reviewIds = array_map(fn (CatalogueReviewRequest $review): string => $review->id, $reviews);
            $this->assertSame(1, CatalogueReviewRequest::whereIn('id', $reviewIds)->where('status', 'queued')->count());
            $this->assertSame(1, CatalogueReviewRequest::whereIn('id', $reviewIds)->where('status', 'awaiting_provider')->count());
            $this->assertSame(0, (int) CatalogueReviewRequest::whereIn('id', $reviewIds)->sum('attempts'));
            $this->assertSame(0, CatalogueReviewCall::whereIn('review_request_id', $reviewIds)->count());
            $this->assertSame(1, DB::table('audit_entries')->whereIn('actor_id', array_map(fn (User $actor): string => $actor->id, $actors))
                ->where('action', 'catalogue.ai_review.started')->count());
            Http::assertNothingSent();
        } finally {
            $this->releaseEventLock($holder);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    public function test_parallel_acceptance_of_one_ai_review_creates_one_new_private_revision(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        $actor = User::factory()->create(['can_create_events' => true]);
        $event = TriviaEvent::factory()->create(['created_by' => $actor->id]);
        $source = app(ManageCatalogue::class)->save($actor, null, [
            'prompt' => 'Original concurrency review question', 'answer_type' => 'text', 'exact_answer' => 'Original answer',
            'source' => 'Isolated concurrency fixture', 'licence' => 'CC0 1.0',
            'submission_key' => (string) Str::uuid7(),
        ]);
        $sourceAttributes = $source->fresh()->getAttributes();
        $review = app(CatalogueReviews::class)->request($actor, null, [
            'target_type' => 'catalogue_version', 'target_id' => $source->id,
            'submission_key' => (string) Str::uuid7(),
        ]);
        $proposal = [...$review->source_snapshot, 'prompt' => 'Reviewed concurrency question', 'exact_answer' => 'Accepted answer'];
        // The race concerns human acceptance, so seed a completed provider fixture.
        // No provider is configured and no review or image request is sent.
        $review->forceFill([
            'status' => 'complete', 'completed_at' => now(), 'model' => 'completed-review-fixture',
            'result' => ['question' => $proposal,
                'findings' => ['accuracy' => ['status' => 'supported', 'summary' => 'Completed isolated fixture.']],
                'evidence' => [], 'uncertainties' => [], 'graphic_brief' => null],
            'validation_errors' => [],
        ])->save();
        $input = [...$proposal, 'source_fingerprint' => $review->source_fingerprint,
            'submission_key' => (string) Str::uuid7(), 'acknowledge_accuracy' => true,
            'resolution_notes' => 'Manually checked the isolated fixture for this acceptance race.'];
        $workers = [
            $this->worker('review-accept', $event, $actor, json_encode($input, JSON_THROW_ON_ERROR), $review->id),
            $this->worker('review-accept', $event, $actor, json_encode($input, JSON_THROW_ON_ERROR), $review->id),
        ];
        $holder = $this->lockAuthor($actor);

        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            foreach ($workers as $worker) {
                $this->assertWorkerBlocked($worker, 'author-row');
            }
            $holder->commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }
            $review->refresh();
            $version = CatalogueVersion::where('catalogue_item_id', $source->catalogue_item_id)->where('revision', 2)->sole();
            foreach ($workers as $worker) {
                $this->assertStringContainsString('VERSION '.$version->id, $worker->getOutput());
            }
            $this->assertSame('accepted', $review->status);
            $this->assertSame($version->id, $review->accepted_version_id);
            $this->assertSame($actor->id, $review->accepted_by);
            $this->assertSame('private', $version->status);
            $this->assertSame($proposal['prompt'], $version->prompt);
            $this->assertSame($proposal['exact_answer'], $version->snapshot['exact_answer']);
            $this->assertSame(2, CatalogueVersion::where('catalogue_item_id', $source->catalogue_item_id)->count());
            $this->assertSame($sourceAttributes, $source->fresh()->getAttributes());
            $this->assertSame($version->id, app(CatalogueReviews::class)->accept($actor, $review, $input)->id);
            $this->assertSame(2, CatalogueVersion::where('catalogue_item_id', $source->catalogue_item_id)->count());
            $this->assertSame(0, $event->questions()->count());
            Http::assertNothingSent();
        } finally {
            $this->releaseEventLock($holder);
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(1);
                }
            }
        }
    }

    private function lockAuthor(User $actor): Connection
    {
        config()->set('database.connections.mariadb_hold', config('database.connections.mariadb'));
        $holder = DB::connection('mariadb_hold');
        $holder->beginTransaction();
        $holder->table('users')->where('id', $actor->id)->lockForUpdate()->first();

        return $holder;
    }

    private function scheduled(array $attributes = []): TriviaEvent
    {
        return TriviaEvent::factory()->create([
            'state' => EventState::Scheduled,
            'published_at' => now(),
            ...$attributes,
        ])->fresh();
    }

    private function registration(TriviaEvent $event, User $user): EventRegistration
    {
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($user);
        $registration->save();

        return $registration;
    }

    private function lockEvent(TriviaEvent $event): Connection
    {
        config()->set('database.connections.mariadb_hold', config('database.connections.mariadb'));
        $holder = DB::connection('mariadb_hold');
        $holder->beginTransaction();
        $holder->table('trivia_events')->where('id', $event->id)->lockForUpdate()->first();

        return $holder;
    }

    private function releaseEventLock(Connection $holder): void
    {
        if ($holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('mariadb_hold');
    }

    private function worker(string $action, TriviaEvent $event, User $actor, string $argument = '', string $targetId = ''): Process
    {
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\Tests\TestEnvironment::verify($app, true);
\Illuminate\Support\Facades\Event::fake([\App\Events\ParticipantLobbyChanged::class, \App\Events\GameStateChanged::class]);
$event = \App\Models\TriviaEvent::findOrFail($argv[2]);
$user = \App\Models\User::findOrFail($argv[3]);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ($argv[1] === 'import-file') {
    $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('concurrent.json', $argv[5]);
    app(\App\Domain\Questions\CatalogueImports::class)->startFile($user, 'json', $file, ['submission_key' => $argv[4]]);
} elseif ($argv[1] === 'import-promote') {
    $item = \App\Models\CatalogueImportItem::findOrFail($argv[4]);
    $version = app(\App\Domain\Questions\CatalogueImports::class)->promote($user, $item);
    fwrite(STDOUT, 'VERSION '.$version->id."\n");
} elseif ($argv[1] === 'catalogue-create') {
    $input = json_decode($argv[4], true, 32, JSON_THROW_ON_ERROR);
    $version = app(\App\Domain\Questions\ManageCatalogue::class)->save($user, null, $input);
    fwrite(STDOUT, 'VERSION '.$version->id."\n");
} elseif ($argv[1] === 'catalogue-review') {
    $input = json_decode($argv[4], true, 32, JSON_THROW_ON_ERROR);
    $token = \App\Models\CatalogueApiToken::findOrFail($argv[5]);
    $review = app(\App\Domain\Questions\CatalogueReviews::class)->request($user, $token, $input);
    fwrite(STDOUT, 'REVIEW '.$review->id."\n");
} elseif ($argv[1] === 'generation-start') {
    \Illuminate\Support\Facades\Queue::fake();
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $snapshotAnnounced = false;
    \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$snapshotAnnounced): void {
        $sql = strtolower($query->sql);
        if (! $snapshotAnnounced && $query->connection->transactionLevel() === 1
            && str_starts_with($sql, 'select ') && str_contains($sql, '`catalogue_generations`')
            && ! str_contains($sql, 'for update')) {
            // Observe the real admission read without adding a test-owned transaction.
            // MariaDB 11.8 snapshot conflicts must reach start()'s outer retry loop.
            $snapshotAnnounced = true;
            fwrite(STDOUT, "SNAPSHOT_READY\n");
            fflush(STDOUT);
        }
    });
    try {
        $input = json_decode($argv[4], true, 32, JSON_THROW_ON_ERROR);
        $generation = app(\App\Domain\Questions\CatalogueGenerations::class)->start($user, $input);
        fwrite(STDOUT, 'GENERATION '.$generation->id."\n");
    } catch (\Illuminate\Validation\ValidationException $exception) {
        if (! $exception->validator->errors()->has('generation')) {
            throw $exception;
        }
        fwrite(STDOUT, "ALLOWANCE_EXHAUSTED\n");
    }
} elseif ($argv[1] === 'review-start') {
    \Illuminate\Support\Facades\Queue::fake();
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $review = \App\Models\CatalogueReviewRequest::findOrFail($argv[4]);
    $snapshotAnnounced = false;
    \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$snapshotAnnounced): void {
        $sql = strtolower($query->sql);
        if (! $snapshotAnnounced && $query->connection->transactionLevel() === 1
            && str_starts_with($sql, 'select ') && str_contains($sql, '`event_registrations`')
            && ! str_contains($sql, 'for update')) {
            // Observe the real eligibility read inside start(), without wrapping
            // its retried transaction in another test-owned snapshot.
            $snapshotAnnounced = true;
            fwrite(STDOUT, "SNAPSHOT_READY\n");
            fflush(STDOUT);
        }
    });
    try {
        $review = app(\App\Domain\Questions\CatalogueReviews::class)->start($user, $review);
        fwrite(STDOUT, 'REVIEW_STARTED '.$review->id."\n");
    } catch (\Illuminate\Validation\ValidationException $exception) {
        if (! $exception->validator->errors()->has('review')) {
            throw $exception;
        }
        fwrite(STDOUT, "ALLOWANCE_EXHAUSTED\n");
    }
    \Illuminate\Support\Facades\Http::assertNothingSent();
} elseif ($argv[1] === 'review-accept') {
    \Illuminate\Support\Facades\Queue::fake();
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    $input = json_decode($argv[4], true, 32, JSON_THROW_ON_ERROR);
    $review = \App\Models\CatalogueReviewRequest::findOrFail($argv[5]);
    $version = app(\App\Domain\Questions\CatalogueReviews::class)->accept($user, $review, $input);
    fwrite(STDOUT, 'VERSION '.$version->id."\n");
    \Illuminate\Support\Facades\Http::assertNothingSent();
} elseif ($argv[1] === 'register') {
    app(\App\Domain\Participants\RegisterParticipant::class)->enroll($user, $event, null);
} elseif ($argv[1] === 'check-in') {
    try {
        app(\App\Domain\Participants\ParticipantCheckIn::class)->checkIn($user, $event, $argv[4], $argv[5]);
    } catch (\Illuminate\Validation\ValidationException $exception) {
        if (! $exception->validator->errors()->has('team')) {
            throw $exception;
        }
        fwrite(STDOUT, "STALE\n");
    }
} elseif ($argv[1] === 'game-start') {
    app(\App\Domain\Gameplay\LiveGame::class)->command($user, $event, 'start');
} elseif ($argv[1] === 'game-open') {
    app(\App\Domain\Gameplay\LiveGame::class)->command($user, $event, 'open');
} elseif (in_array($argv[1], ['buzz', 'submit', 'correct'], true)) {
    \Carbon\CarbonImmutable::setTestNow($argv[4]);
    $service = app(\App\Domain\Gameplay\PlayService::class);
    $input = [
        'action' => $argv[1],
        'round_id' => $event->active_live_round_id,
        'request_id' => (string) \Illuminate\Support\Str::uuid7(),
    ];
    if ($argv[1] === 'submit') {
        $input['answer'] = 'Answer from '.$user->id;
    } elseif ($argv[1] === 'correct') {
        $input += ['attempt_id' => $argv[5], 'correct' => true, 'reason' => 'Host accepted the alternative'];
    }
    try {
        $service->act($user, $event, $input);
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        if ($exception->getStatusCode() !== 422) {
            throw $exception;
        }
        fwrite(STDOUT, "LOST\n");
        exit(0);
    }
    $service->act($user, $event, $input);
    fwrite(STDOUT, "ACCEPTED\n");
} else {
    throw new \RuntimeException('Unknown concurrency test operation.');
}
fwrite(STDOUT, "DONE\n");
PHP;

        $db = config('database.connections.mariadb');
        $process = new Process([
            PHP_BINARY, '-r', $code, '--', $action, $event->id, $actor->id, $argument, $targetId,
        ], base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mariadb',
            'DB_URL' => '',
            'DB_SOCKET' => '',
            'TRIVIA_MARIADB_CONCURRENCY' => '1',
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'],
            'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) $db['password'],
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'log',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array',
        ]);
        $process->setTimeout(20);

        return $process;
    }

    private function assertWorkerBlocked(Process $worker, string $lock = 'event-row', string $ready = 'READY'): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (str_contains($worker->getOutput(), $ready) || ! $worker->isRunning()) {
                break;
            }
            usleep(50000);
        }

        $this->assertStringContainsString($ready, $worker->getOutput(), $worker->getErrorOutput());
        usleep(150000);
        $this->assertTrue($worker->isRunning(), 'The concurrent mutation bypassed the '.$lock.' lock: '.$worker->getOutput().' '.$worker->getErrorOutput());
    }
}
