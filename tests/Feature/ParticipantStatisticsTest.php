<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\LiveGame;
use App\Domain\Gameplay\PlayService;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipantCheckIn;
use App\Domain\Questions\CatalogueSnapshot;
use App\Domain\Questions\QuestionCatalogue;
use App\Domain\Scoring\ParticipantStatistics;
use App\Models\EventTeam;
use App\Models\LiveRound;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ParticipantStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private TriviaEvent $event;

    private LiveRound $round;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00'));
        $this->event = $this->newEvent();
    }

    private function newEvent(): TriviaEvent
    {
        return TriviaEvent::factory()->create(['state' => EventState::Scheduled, 'answer_mode' => 'direct'])->refresh();
    }

    private function register(?EventTeam $team = null, bool $present = true, ?User $player = null): User
    {
        $player ??= User::factory()->create(['timezone' => 'America/Toronto']);
        $this->event->registrations()->make()->forceFill([
            'user_id' => $player->id, 'event_team_id' => $team?->id, 'checked_in_at' => $present ? now() : null,
        ])->save();

        return $player;
    }

    private function question(?string $category = null, array $settings = []): void
    {
        $categoryId = $category === null ? null : $this->event->questionCategories()
            ->firstOrCreate(['name_key' => hash('sha256', $category)], ['name' => $category])->id;
        $question = $this->event->questions()->make($settings + [
            'prompt' => 'Hidden prompt', 'answer_type' => 'text', 'exact_answer' => 'SecretKey', 'question_category_id' => $categoryId,
        ]);
        $question->position = $this->event->questions()->count() + 1;
        $question->save();
    }

    private function command(string $action): void
    {
        app(LiveGame::class)->command($this->event->creator, $this->event, $action,
            in_array($action, ['close', 'void', 'reveal'], true) ? $this->round->id : null);
        if ($action === 'open') {
            $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
        }
    }

    private function play(User $player, string $action = 'submit', array $input = []): void
    {
        app(PlayService::class)->act($player, $this->event, $input + [
            'round_id' => $this->round->id, 'request_id' => (string) Str::uuid7(),
            'action' => $action, 'answer' => 'SecretKey',
        ]);
    }

    private function reveal(): void
    {
        $this->command('close');
        $this->command('reveal');
    }

    private function report(User $player, bool $teams = false): array
    {
        return app(ParticipantStatistics::class)->forUser($player, $teams);
    }

    public function test_history_is_private_and_uses_final_corrected_verdict_and_active_answer_time(): void
    {
        $player = $this->register();
        $other = $this->register();
        $spectator = $this->register(present: false);
        $this->question('History');
        $this->question('Geography');
        $this->question('History');
        $this->question('Voided');
        $this->command('start');
        $this->command('open');
        $this->travel(2)->seconds();
        $this->command('pause');
        $this->travel(45)->seconds();
        $this->command('resume');
        $this->travel(1)->seconds();
        $this->play($player, input: ['answer' => 'AppealedGuess']);
        $this->play($other);
        $this->reveal();
        $this->play($this->event->creator, 'correct', [
            'attempt_id' => $this->round->attempts()->where('user_id', $player->id)->sole()->id,
            'correct' => true, 'reason' => 'Accepted alternative',
        ]);
        $this->command('open');
        $this->travel(4)->seconds();
        $this->play($player, input: ['answer' => 'WrongGuess']);
        $this->reveal();
        $this->command('open');
        $this->reveal();
        $this->command('open');
        $this->play($player);
        $this->command('void');
        $this->assertSame(0, $this->report($player)['events']);
        $this->command('complete');

        $report = $this->report($player);
        $totals = $report['overall'];
        $this->assertSame(3, $totals->seen);
        $this->assertSame(2, $totals->submitted);
        $this->assertSame(1, $totals->correct);
        $this->assertSame(1, $totals->wrong);
        $this->assertSame(66.7, $totals->participation());
        $this->assertSame(50.0, $totals->accuracy());
        $this->assertSame(-10, $totals->points);
        $this->assertSame(3000, $report['times']['correct']['min']);
        $this->assertSame(4000, $report['times']['wrong']['max']);
        $this->assertSame(['History', 'Geography'], array_column($report['categories'], 'label'));
        $this->assertSame(1, $report['best_correct_streak']);
        $this->assertSame(0, $report['correct_streak']);
        $this->assertSame(0, $report['wins']);
        $this->assertSame(2, $report['history'][0]['place']);

        $this->get(route('statistics.index'))->assertRedirect(route('login'));
        $url = route('statistics.index', ['event' => $this->event->id]);
        $this->actingAs($player)->get($url)->assertOk()->assertSee('Geography')->assertSee('Toronto')
            ->assertSee('66.7%')->assertSee('3.000')->assertSee('-10 final points')
            ->assertDontSee('Voided')->assertDontSee('Hidden prompt')->assertDontSee('SecretKey')
            ->assertDontSee('WrongGuess')->assertDontSee('AppealedGuess')->assertDontSee($other->name)
            ->assertDontSee($other->id)->assertHeader('Referrer-Policy', 'no-referrer');
        foreach ([$this->event->creator, $spectator, User::factory()->owner()->create()] as $outsider) {
            $this->actingAs($outsider)->get($url)->assertNotFound();
            $this->get(route('statistics.index', ['user_id' => $player->id]))->assertOk()
                ->assertSee('No results yet')->assertDontSee($this->event->name);
        }
    }

    public function test_single_game_uses_frozen_catalogue_difficulty_and_refuses_cross_scope_queries(): void
    {
        $this->event->forceFill(['state' => EventState::Draft])->save();
        $this->question('Science');
        $question = $this->event->questions()->sole();
        $version = app(QuestionCatalogue::class)->save($this->event->creator, $this->event, $question->id, [
            'access' => 'free', 'difficulty' => 'hard', 'category' => 'Science',
            'fingerprint' => CatalogueSnapshot::fingerprint($question),
        ]);
        $this->event->forceFill(['state' => EventState::Scheduled])->save();
        $player = $this->register();
        $this->command('start');
        $this->command('open');
        $this->play($player);
        $this->reveal();
        $this->command('complete');

        $version->forceFill(['difficulty' => 'easy'])->save();
        $this->assertSame(1, $this->report($player)['difficulty']['hard']->correct);
        $url = route('statistics.index', ['event' => $this->event->id]);
        $this->actingAs($player)->get($url.'&page=2')->assertOk()->assertSee('Hard')
            ->assertDontSee('Easy')->assertDontSee('My teams')->assertDontSee('Event history');
        $this->get($url.'&scope=team')->assertNotFound();
        $this->get($url.'&scope=all')->assertSessionHasErrors('scope');
        $this->get(route('statistics.index', ['event' => '1']))->assertSessionHasErrors('event');
        $this->get(route('statistics.index', ['event' => (string) Str::uuid7()]))->assertNotFound();
    }

    public function test_team_and_personal_results_separate_suggestions_and_late_check_in(): void
    {
        $this->event->forceFill(['participation_mode' => 'team', 'team_answer_mode' => 'captain'])->save();
        $team = app(ManageTeams::class)->create($this->event->creator, $this->event, 'Team Green');
        $captain = $this->register($team);
        $member = $this->register($team, false);
        $team->forceFill(['captain_user_id' => $captain->id])->save();
        $this->question('Before check-in');
        $this->question('After check-in');
        $this->command('start');
        $this->command('open');
        $this->play($captain);
        $this->reveal();
        $registration = $this->event->registrations()->where('user_id', $member->id)->sole();
        app(ParticipantCheckIn::class)->mark($this->event->creator, $this->event, $registration->id);
        $this->command('open');
        $this->play($member, 'suggest', ['answer' => 'PrivateIdea']);
        $this->play($captain);
        $this->reveal();
        $this->command('complete');

        $mine = $this->report($member);
        $this->assertSame(1, $mine['overall']->seen);
        $this->assertSame(0, $mine['overall']->attempts);
        $this->assertNull($mine['overall']->accuracy());
        $this->assertSame(1, $mine['suggestions']);
        $this->assertSame(0, $mine['overall']->points);
        $this->assertSame(1, $mine['wins']);
        $this->assertSame(20, $mine['history'][0]['score']);
        $this->assertSame(10, $this->report($member, true)['overall']->points);
        $this->assertSame(20, $this->report($captain, true)['overall']->points);
        $this->assertDatabaseCount('event_standings', 1);
        $url = route('statistics.index', ['event' => $this->event->id, 'scope' => 'team']);
        $this->actingAs($member)->get($url)->assertOk()->assertSee('Team Green')
            ->assertSee('After check-in')->assertDontSee('Before check-in')
            ->assertDontSee('PrivateIdea')->assertDontSee($captain->name);
        $registration->forceFill(['event_team_id' => null])->save();
        $this->get($url)->assertNotFound();
    }

    public function test_tie_break_winner_gets_a_win_and_skipped_attempts_do_not_change_accuracy(): void
    {
        $this->event->forceFill(['allow_ties' => false])->save();
        $a = $this->register();
        $b = $this->register();
        $c = $this->register();
        $this->question();
        $this->question('Reserve', ['is_tiebreaker' => true]);
        $this->command('start');
        $this->command('open');
        $this->play($a);
        $this->play($b);
        $this->reveal();
        $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
        $this->play($b);
        $this->play($a, input: ['answer' => 'Skipped']);
        $this->reveal();
        $this->command('complete');

        $this->assertSame(1, $this->report($c)['overall']->seen);
        $this->assertSame(0, $this->report($a)['wins']);
        $this->assertSame(2, $this->report($a)['overall']->submitted);
        $this->assertSame(100.0, $this->report($a)['overall']->accuracy());
        $this->assertSame(2, $this->report($b)['overall']->correct);
        $this->assertSame(10, $this->report($b)['overall']->points);
        $this->assertSame(1, $this->report($b)['wins']);
        $this->assertTrue(Str::isUuid(DB::table('event_standings')->value('id'), 7));
    }

    public function test_buzzer_timeout_is_a_wrong_verdict_without_a_spoken_response_and_unheard_buzzes_are_skipped(): void
    {
        $a = $this->register();
        $b = $this->register();
        $c = $this->register();
        $this->question(settings: ['answer_mode' => 'buzzer']);
        $this->command('start');
        $this->command('open');
        $this->play($a, 'buzz');
        $this->travel(2)->seconds();
        $this->play($b, 'buzz');
        $this->play($c, 'buzz');
        [$first, $second] = $this->round->attempts()->orderBy('sequence')->pluck('id')->all();
        $this->play($this->event->creator, 'grant', ['attempt_id' => $first]);
        $this->travel(10)->seconds();
        $this->play($this->event->creator, 'judge', ['attempt_id' => $first]);
        $this->play($this->event->creator, 'grant', ['attempt_id' => $second]);
        $this->travel(1)->seconds();
        $this->play($this->event->creator, 'spoken', ['attempt_id' => $second]);
        $this->play($this->event->creator, 'judge', ['attempt_id' => $second, 'correct' => true]);
        $this->command('reveal');
        $this->command('complete');

        $this->assertSame(1, $this->report($a)['first_buzzes']);
        $this->assertSame(0, $this->report($a)['times']['buzz']['min']);
        $this->assertSame(1, $this->report($a)['overall']->wrong);
        $this->assertNull($this->report($a)['times']['wrong']);
        $this->assertSame(2000, $this->report($b)['times']['buzz']['min']);
        $this->assertSame(1000, $this->report($b)['times']['correct']['min']);
        $this->assertSame(1, $this->report($c)['overall']->attempts);
        $this->assertSame(0, $this->report($c)['overall']->judged());
    }

    public function test_history_tracks_shared_victories_and_streaks_without_cancelled_events(): void
    {
        $player = User::factory()->create();
        foreach (['win', 'cancel', 'win', 'loss'] as $result) {
            $this->travel(1)->day();
            $this->event = $this->newEvent();
            $this->register(player: $player);
            $opponent = $this->register();
            $this->question();
            $this->command('start');
            $this->command('open');
            $this->play($opponent);
            if ($result !== 'loss') {
                $this->play($player);
            }
            $this->reveal();
            $this->command($result === 'cancel' ? 'cancel' : 'complete');
        }

        $report = $this->report($player);
        $this->assertSame(3, $report['events']);
        $this->assertSame(2, $report['wins']);
        $this->assertSame(66.7, $report['win_rate']);
        $this->assertSame(2, $report['best_win_streak']);
        $this->assertSame(0, $report['win_streak']);
        $this->assertSame(2, $report['correct_streak']);
        $this->assertSame($this->event->id, $report['history'][0]['id']);
        $response = $this->actingAs($player)->get(route('statistics.index'))->assertOk()
            ->assertSee('Event history')->assertSee('2 of 3 events won')->assertSee('Unrated');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
}
