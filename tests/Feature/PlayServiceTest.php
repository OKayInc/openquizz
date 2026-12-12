<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\LiveGame;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Scoring\Scoreboard;
use App\Models\EventTeam;
use App\Models\LiveRound;
use App\Models\PlayAttempt;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PlayServiceTest extends TestCase
{
    use RefreshDatabase;

    private TriviaEvent $event;

    private User $host;

    private LiveRound $round;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00.800000'));
        $this->event = TriviaEvent::factory()->create(['state' => EventState::Scheduled, 'answer_mode' => 'direct'])->refresh();
        $this->host = $this->event->creator;
    }

    private function player(bool $present = true, ?EventTeam $team = null): User
    {
        $user = User::factory()->create();
        $this->event->registrations()->make()->forceFill(['user_id' => $user->id, 'event_team_id' => $team?->id, 'checked_in_at' => $present ? now() : null])->save();

        return $user;
    }

    private function prepare(array $overrides = [], bool $reserve = false): void
    {
        $question = $this->event->questions()->make($overrides + [
            'prompt' => 'Name the city', 'answer_type' => 'text', 'exact_answer' => 'Montréal', 'alternative_answers' => ['YUL'], 'is_tiebreaker' => $reserve,
        ]);
        $question->position = $this->event->questions()->count() + 1;
        $question->save();
    }

    private function start(): void
    {
        $this->command('start')->assertOk();
        $this->command('open')->assertOk();
        $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
    }

    private function command(string $action): TestResponse
    {
        return $this->actingAs($this->host)->postJson(route('game.command', $this->event), ['action' => $action, 'round_id' => isset($this->round) ? $this->round->id : null]);
    }

    private function play(User $user, string $action, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->postJson(route('game.play', $this->event), $extra + ['request_id' => (string) Str::uuid7(), 'round_id' => $this->round->id, 'action' => $action]);
    }

    private function viewState(User $user, bool $screen = false): TestResponse
    {
        return $this->actingAs($user)->getJson(route('game.state', [$this->event, 'display' => (int) $screen]))->assertOk();
    }

    private function points(User $player): int
    {
        return app(Scoreboard::class)->score($this->event, $player->id);
    }

    public function test_direct_first_correct_moves_editors_to_back_preserves_retries_and_can_regrade_the_whole_order(): void
    {
        $this->event->forceFill(['scoring_mode' => 'first'])->save();
        [$a,$b,$c,$d] = [$this->player(), $this->player(), $this->player(), $this->player()];
        $this->prepare();
        $this->start();
        $key = (string) Str::uuid7();
        $this->play($a, 'submit', ['answer' => 'Ottawa', 'request_id' => $key])->assertOk();
        $this->play($b, 'submit', ['answer' => 'Toronto'])->assertOk();
        $this->play($c, 'submit', ['answer' => 'yul'])->assertOk();
        $this->travel(2)->seconds();
        $this->play($a, 'submit', ['answer' => 'Montreal'])->assertOk();
        $this->play($d, 'submit', ['answer' => 'Oslo'])->assertOk();
        $this->play($a, 'submit', ['answer' => 'Ottawa', 'request_id' => $key])->assertOk();
        $this->play($a, 'submit', ['answer' => 'Miami', 'request_id' => $key])->assertConflict();
        $this->play($a, 'submit', ['answer' => 'Montreal'])->assertOk();
        $this->assertSame([$b->id, $c->id, $a->id, $d->id], $this->round->attempts()->orderBy('sequence')->pluck('user_id')->all());
        $this->assertSame(2000, $this->round->attempts()->where('user_id', $a->id)->sole()->answer_ms);
        $this->command('close')->assertOk();
        $this->viewState($c)->assertJsonPath('play.attempt.correct', null)->assertJsonPath('play.score', 0)->assertJsonMissingPath('play.standings');
        $this->command('reveal')->assertOk();
        $this->assertSame([-20, 10, 0, 0], array_map($this->points(...), [$b, $c, $a, $d]));
        $change = ['attempt_id' => $this->round->attempts()->where('user_id', $c->id)->sole()->id, 'correct' => false, 'reason' => 'Appeal'];
        $this->play($a, 'correct', $change)->assertForbidden();
        $this->play($this->host, 'correct', $change)->assertOk();
        $this->assertSame([-20, -20, 10, 0], array_map($this->points(...), [$b, $c, $a, $d]));
        $this->assertDatabaseHas('play_commands', ['action' => 'correct', 'previous_correct' => true, 'correct' => false, 'reason' => 'Appeal']);
        $this->command('complete')->assertOk();
        $this->viewState($c)->assertJsonPath('play.winner', $a->name)->assertJsonMissingPath('play.statistics');
        $this->play($this->host, 'correct', array_replace($change, ['correct' => true]))->assertUnprocessable();
    }

    public function test_direct_everyone_exact_deadline_and_spectators(): void
    {
        [$a,$b,$c,$watch] = [$this->player(), $this->player(), $this->player(), $this->player(false)];
        $this->prepare(['answer_type' => 'number', 'exact_answer' => '3.14', 'alternative_answers' => []]);
        $this->start();
        $this->viewState($watch)->assertJsonPath('play.role', 'spectator')->assertJsonMissingPath('play.score');
        $this->play($watch, 'submit', ['answer' => '3.14'])->assertForbidden();
        $this->play($a, 'submit', ['answer' => '3,14000'])->assertOk();
        $this->play($b, 'submit', ['answer' => '3.14'])->assertOk();
        $this->play($c, 'submit', ['answer' => 'bad'])->assertUnprocessable();
        $this->travelTo($this->round->deadline_at->subMicrosecond());
        $this->play($c, 'submit', ['answer' => '3.141'])->assertOk();
        $this->travelTo($this->round->deadline_at);
        $this->play($c, 'submit', ['answer' => '3.14'])->assertUnprocessable();
        $this->viewState($this->host, true)->assertJsonPath('play.role', 'display')->assertDontSee('3.14')->assertJsonMissingPath('play.attempts');
        $this->command('reveal')->assertOk();
        $this->assertSame([10, 10, -20, 0], array_map($this->points(...), [$a, $b, $c, $watch]));
        $this->viewState($this->host)->assertJsonCount(3, 'play.standings')->assertJsonPath('play.statistics.questions.0.correct', 2);
        $this->command('complete')->assertOk();
    }

    public function test_phone_queue_outlives_question_timer_and_disclosure_is_host_controlled(): void
    {
        [$a,$b,$c] = [$this->player(), $this->player(), $this->player()];
        $this->prepare(['answer_mode' => 'buzzer', 'buzzer_delivery' => 'phone']);
        $this->start();
        $this->travel(5)->seconds();
        $this->play($a, 'buzz')->assertOk();
        $this->play($b, 'buzz')->assertOk();
        $this->play($a, 'buzz')->assertUnprocessable();
        $this->travel(2)->seconds();
        $this->play($b, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->play($a, 'submit', ['answer' => 'SecretGuess'])->assertOk();
        [$first,$second] = $this->round->attempts()->orderBy('sequence')->get()->map(fn ($attempt) => ['attempt_id' => $attempt->id])->all();
        $this->play($this->host, 'grant', $second)->assertUnprocessable();
        $this->viewState($b)->assertJsonPath('play.attempt.correct', null)->assertDontSee('SecretGuess');
        $this->travel(40)->seconds();
        $this->play($c, 'buzz')->assertUnprocessable();
        $this->command('reveal')->assertUnprocessable();
        $this->play($this->host, 'grant', $first)->assertOk();
        $this->assertSame(10, (int) CarbonImmutable::now()->diffInSeconds(PlayAttempt::find($first['attempt_id'])->speech_deadline));
        $this->play($this->host, 'judge', $first)->assertUnprocessable();
        $this->play($this->host, 'spoken', $first)->assertOk();
        $this->viewState($a)->assertJsonPath('play.attempt.correct', null)->assertJsonPath('play.score', 0);
        $this->viewState($this->host, true)->assertJsonMissingPath('play.host_key')->assertDontSee('SecretGuess')->assertDontSee('YUL');
        $this->play($this->host, 'judge', $first)->assertOk();
        $this->viewState($a)->assertJsonPath('play.attempt.correct', false)->assertJsonPath('play.score', -20)->assertJsonPath('round.answer', null);
        $this->command('reveal')->assertUnprocessable();
        foreach (['grant', 'spoken', 'judge'] as $action) {
            $this->play($this->host, $action, $second)->assertOk();
        }
        $this->viewState($b)->assertJsonPath('play.score', 10)->assertJsonPath('round.answer', null);
        $this->command('reveal')->assertOk();
        $this->viewState($this->host)->assertJsonPath('play.statistics.questions.0.avg_buzz_ms', 5000)->assertJsonPath('play.statistics.questions.0.avg_answer_ms', 2000);
    }

    public function test_speech_pauses_independently_timeout_needs_release_and_void_reverses_scores(): void
    {
        [$a,$b] = [$this->player(), $this->player()];
        $this->prepare(['answer_mode' => 'buzzer']);
        $this->start();
        $this->play($a, 'buzz')->assertOk();
        $this->play($b, 'buzz')->assertOk();
        [$first,$second] = $this->round->attempts()->orderBy('sequence')->get()->map(fn ($attempt) => ['attempt_id' => $attempt->id])->all();
        $this->play($this->host, 'grant', $first)->assertOk();
        $this->travel(3)->seconds();
        $this->command('pause')->assertOk();
        $this->travel(60)->seconds();
        app(LiveGame::class)->expire($this->event, $this->round->id);
        $this->viewState($a)->assertJsonPath('play.speech_remaining', 7)->assertJsonPath('round.remaining_seconds', 27);
        $this->command('resume')->assertOk();
        $this->travel(7)->seconds();
        $this->play($this->host, 'spoken', $first)->assertUnprocessable();
        $this->viewState($a)->assertJsonPath('play.attempt.status', 'timeout')->assertJsonPath('play.attempt.correct', null);
        $this->play($this->host, 'judge', $first + ['correct' => true])->assertUnprocessable();
        $this->play($this->host, 'judge', $first)->assertOk();
        $this->play($this->host, 'grant', $second)->assertOk();
        $this->play($this->host, 'spoken', $second)->assertOk();
        $this->play($this->host, 'judge', $second + ['correct' => true])->assertOk();
        $this->assertSame([-20, 10], [$this->points($a), $this->points($b)]);
        $this->command('void')->assertOk();
        $this->assertSame([0, 0], [$this->points($a), $this->points($b)]);
        $this->assertDatabaseCount('score_entries', 4);
    }

    public function test_tied_leaders_only_play_automatic_reserve_then_extra_first_correct_wins(): void
    {
        $this->event->forceFill(['allow_ties' => false])->save();
        [$a,$b,$c] = [$this->player(), $this->player(), $this->player()];
        $this->prepare();
        $this->prepare(['prompt' => 'Reserve question'], true);
        $this->start();
        $this->play($a, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->play($b, 'submit', ['answer' => 'Montreal'])->assertOk();
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
        $this->viewState($c)->assertJsonPath('play.role', 'eliminated')->assertJsonPath('play.scoring', 'first')->assertJsonPath('play.tiebreaker', true);
        $this->play($c, 'submit', ['answer' => 'Montreal'])->assertForbidden();
        $this->play($a, 'submit', ['answer' => 'wrong'])->assertOk();
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->command('complete')->assertUnprocessable();
        $this->viewState($this->host)->assertJsonPath('play.needs_reserve', true);
        $this->play($this->host, 'reserve', ['prompt' => 'Which province?', 'answer' => 'Quebec'])->assertOk();
        $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
        $this->play($b, 'submit', ['answer' => 'Québec'])->assertOk();
        $this->play($a, 'submit', ['answer' => 'quebec'])->assertOk();
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->command('complete')->assertOk();
        $this->assertSame([10, 10, 0], array_map($this->points(...), [$a, $b, $c]));
        $this->viewState($c)->assertJsonPath('play.winner', $b->name);
    }

    public function test_captain_only_suggestions_do_not_move_official_answer_and_reserves_obey_captain_rule(): void
    {
        $this->event->forceFill(['participation_mode' => ParticipationMode::Team, 'team_answer_mode' => 'captain', 'allow_ties' => false])->save();
        $red = app(ManageTeams::class)->create($this->host, $this->event, 'Red');
        $blue = app(ManageTeams::class)->create($this->host, $this->event, 'Blue');
        [$a,$b,$c] = [$this->player(true, $red), $this->player(true, $red), $this->player(true, $blue)];
        $this->prepare();
        $this->prepare([], true);
        $this->command('start')->assertUnprocessable();
        $red->forceFill(['captain_user_id' => $a->id])->save();
        $blue->forceFill(['captain_user_id' => $c->id])->save();
        $this->start();
        $this->play($b, 'submit', ['answer' => 'YUL'])->assertUnprocessable();
        $this->play($b, 'suggest', ['answer' => 'secret1'])->assertOk();
        $this->play($a, 'submit', ['answer' => 'London'])->assertOk();
        $this->play($b, 'suggest', ['answer' => 'secret2'])->assertOk();
        $this->viewState($a)->assertJsonPath('play.suggestions.0.answer', 'secret2')->assertJsonCount(1, 'play.suggestions');
        $this->viewState($c)->assertDontSee('secret2');
        $this->play($c, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->play($a, 'submit', ['answer' => 'Montreal'])->assertOk();
        $this->assertSame(3, $this->round->attempts()->where('user_id', $a->id)->sole()->sequence);
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->round = $this->event->liveRounds()->where('state', 'open')->sole();
        $this->play($b, 'submit', ['answer' => 'YUL'])->assertUnprocessable();
        $this->play($c, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->command('complete')->assertOk();
        $this->viewState($b)->assertJsonPath('play.score', 10)->assertJsonPath('play.winner', 'Blue');
    }

    public function test_team_first_answer_locks_even_for_original_player(): void
    {
        $this->event->forceFill(['participation_mode' => ParticipationMode::Team])->save();
        $team = app(ManageTeams::class)->create($this->host, $this->event, 'Friends');
        [$a,$b] = [$this->player(true, $team), $this->player(true, $team)];
        $this->prepare();
        $this->start();
        $this->play($a, 'submit', ['answer' => 'YUL'])->assertOk();
        foreach ([$b, $a] as $user) {
            $this->play($user, 'submit', ['answer' => 'NYC'])->assertUnprocessable();
        }
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->viewState($b)->assertJsonPath('play.score', 10)->assertJsonPath('play.attempt.is_mine', false);
        $this->assertDatabaseCount('score_entries', 1);
    }

    public function test_registered_system_owner_plays_another_hosts_event_without_the_console_or_answer_key(): void
    {
        $owner = $this->player();
        $owner->forceFill(['is_system_owner' => true])->save();
        $this->prepare();
        $this->start();
        $this->viewState($owner)->assertJsonPath('play.role', 'player')->assertJsonMissingPath('play.standings');
        $this->play($owner, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->actingAs($owner)->postJson(route('game.command', $this->event), ['action' => 'close', 'round_id' => $this->round->id])->assertForbidden();
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $this->assertSame(10, $this->points($owner));
    }

    public function test_buzzer_handoff_after_corrected_call_rejects_wrong_round_or_outsider_and_never_reopens_entry(): void
    {
        [$a,$b,$c] = [$this->player(), $this->player(), $this->player()];
        $this->prepare(['answer_mode' => 'buzzer']);
        $this->start();
        $this->play($a, 'buzz')->assertOk();
        $this->play($b, 'buzz')->assertOk();
        [$first,$second] = $this->round->attempts()->orderBy('sequence')->get()->map(fn ($attempt) => ['attempt_id' => $attempt->id])->all();
        $otherHost = TriviaEvent::factory()->create()->creator;
        $this->play($otherHost, 'grant', $first)->assertForbidden();
        $this->play($this->host, 'grant', ['attempt_id' => (string) Str::uuid7()])->assertNotFound();
        $this->play($this->host, 'grant', $first)->assertOk();
        $this->play($this->host, 'spoken', $first)->assertOk();
        $this->play($this->host, 'judge', $first + ['correct' => true])->assertOk();
        $this->play($this->host, 'grant', $second)->assertUnprocessable();
        $this->play($this->host, 'correct', $first + ['correct' => false, 'reason' => 'Reversed a misheard answer'])->assertOk();
        $this->play($c, 'buzz')->assertUnprocessable();
        $this->play($this->host, 'grant', $second)->assertOk();
        $this->play($this->host, 'spoken', $second)->assertOk();
        $this->play($this->host, 'judge', $second + ['correct' => true])->assertOk();
        $this->command('reveal')->assertOk();
        $this->assertSame([-20, 10, 0], array_map($this->points(...), [$a, $b, $c]));
    }

    public function test_correction_invalidating_an_active_tiebreak_discards_it_and_recalculates_the_winner(): void
    {
        $this->event->forceFill(['allow_ties' => false])->save();
        $a = $this->player();
        $b = $this->player();
        $this->prepare();
        $this->prepare([], true);
        $this->start();
        $this->play($a, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->play($b, 'submit', ['answer' => 'YUL'])->assertOk();
        $this->command('close')->assertOk();
        $this->command('reveal')->assertOk();
        $tie = $this->event->liveRounds()->where('state', 'open')->sole();
        $this->assertTrue($tie->is_tiebreaker);
        $this->play($this->host, 'correct', [
            'attempt_id' => $this->round->attempts()->where('user_id', $a->id)->sole()->id,
            'correct' => false, 'reason' => 'Host appeal',
        ])->assertOk();
        $this->assertSame('voided', $tie->fresh()->state->value);
        $this->command('complete')->assertOk();
        $this->viewState($a)->assertJsonPath('play.winner', $b->name);
    }

    public function test_reconnect_after_both_alarms_expire_and_speech_deadline_equality_is_a_timeout(): void
    {
        $a = $this->player();
        $this->prepare(['answer_mode' => 'buzzer', 'buzzer_delivery' => 'phone']);
        $this->start();
        $this->travelTo($this->round->deadline_at->subMicrosecond());
        $this->play($a, 'buzz')->assertOk();
        $head = ['attempt_id' => $this->round->attempts()->sole()->id];
        $this->play($this->host, 'grant', $head)->assertUnprocessable();
        $this->travelTo($this->round->deadline_at);
        $this->play($a, 'submit', ['answer' => 'YUL'])->assertUnprocessable();
        $this->play($this->host, 'grant', $head)->assertOk();
        $this->travelTo($this->round->attempts()->sole()->speech_deadline);
        $game = app(LiveGame::class);
        $game->expire($this->event, $this->round->id);
        $game->expire($this->event, $this->round->id);
        $this->viewState($a)->assertJsonPath('play.attempt.correct', null)->assertJsonPath('play.score', 0);
        $this->play($this->host, 'judge', $head)->assertOk();
        $this->play($this->host, 'judge', $head)->assertUnprocessable();
        $this->assertSame(-20, $this->points($a));
    }
}
