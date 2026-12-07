<?php

namespace Tests\Integration;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\LiveGame;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Participants\RegisterParticipant;
use App\Events\GameStateChanged;
use App\Events\ParticipantLobbyChanged;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MariaDbConcurrencyTest extends TestCase
{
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

    private function worker(string $action, TriviaEvent $event, User $participant, string $registrationId = '', string $teamId = ''): Process
    {
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
\Illuminate\Support\Facades\Event::fake([\App\Events\ParticipantLobbyChanged::class, \App\Events\GameStateChanged::class]);
$event = \App\Models\TriviaEvent::findOrFail($argv[2]);
$user = \App\Models\User::findOrFail($argv[3]);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ($argv[1] === 'register') {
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
} else {
    throw new \RuntimeException('Unknown concurrency test operation.');
}
fwrite(STDOUT, "DONE\n");
PHP;

        $db = config('database.connections.mariadb');
        $process = new Process([
            PHP_BINARY, '-r', $code, '--', $action, $event->id, $participant->id, $registrationId, $teamId,
        ], base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mariadb',
            'DB_URL' => false,
            'DB_HOST' => (string) $db['host'],
            'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => (string) $db['database'],
            'DB_USERNAME' => (string) $db['username'],
            'DB_PASSWORD' => (string) $db['password'],
            'QUEUE_CONNECTION' => 'sync',
            'BROADCAST_CONNECTION' => 'log',
            'CACHE_STORE' => 'array',
        ]);
        $process->setTimeout(20);

        return $process;
    }

    private function assertWorkerBlocked(Process $worker): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (str_contains($worker->getOutput(), 'READY') || ! $worker->isRunning()) {
                break;
            }
            usleep(50000);
        }

        $this->assertStringContainsString('READY', $worker->getOutput(), $worker->getErrorOutput());
        usleep(150000);
        $this->assertTrue($worker->isRunning(), 'The concurrent mutation bypassed the event-row lock: '.$worker->getOutput().' '.$worker->getErrorOutput());
    }
}
