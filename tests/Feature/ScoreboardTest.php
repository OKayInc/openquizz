<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\QuestionState;
use App\Domain\Scoring\Scoreboard;
use App\Models\EventTeam;
use App\Models\LiveRound;
use App\Models\PlayAttempt;
use App\Models\ScoreEntry;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScoreboardTest extends TestCase
{
    use RefreshDatabase;

    private TriviaEvent $event;

    private Scoreboard $board;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = TriviaEvent::factory()->create(['state' => EventState::Live])->refresh();
        $this->board = app(Scoreboard::class);
    }

    private function player(string $name, ?EventTeam $team = null, bool $present = true): User
    {
        $user = User::factory()->create(['name' => $name]);
        $this->event->registrations()->make()->forceFill([
            'user_id' => $user->id,
            'event_team_id' => $team?->id,
            'checked_in_at' => $present ? now() : null,
        ])->save();

        return $user;
    }

    private function round(string $mode = 'direct', ?array $leaders = null): LiveRound
    {
        $number = $this->event->liveRounds()->count() + 1;
        $question = $this->event->questions()->make(['prompt' => 'Test', 'answer_type' => 'text']);
        $question->position = $number;
        $question->save();
        $round = $this->event->liveRounds()->make();
        $round->forceFill([
            'trivia_question_id' => $question->id, 'position' => $number,
            'state' => QuestionState::Revealed, 'opened_at' => now(),
            'duration_seconds' => 30, 'is_tiebreaker' => $leaders !== null,
            'eligible_ids' => $leaders, 'question_snapshot' => ['answer_mode' => $mode],
            'answer_snapshot' => ['exact_answer' => 'hidden'],
        ])->save();

        return $round;
    }

    private function attempt(LiveRound $round, User $player, bool $right, int $sequence, array $extra = []): PlayAttempt
    {
        $attempt = $round->attempts()->make();
        $attempt->forceFill($extra + [
            'user_id' => $player->id, 'contestant_id' => $player->id,
            'correct' => $right, 'sequence' => $sequence, 'status' => $round->buzzer() ? 'judged' : 'answered',
        ])->save();

        return $attempt;
    }

    public function test_everyone_scores_only_after_disclosure_and_the_checked_in_roster_includes_zero_scores(): void
    {
        $a = $this->player('A');
        $b = $this->player('B');
        $c = $this->player('C');
        $this->player('D');
        $this->player('Spectator', present: false);
        $round = $this->round();
        $round->forceFill(['state' => QuestionState::Closed])->save();
        $this->attempt($round, $a, true, 2);
        $this->attempt($round, $b, true, 1);
        $this->attempt($round, $c, false, 3);
        $this->board->sync($this->event, $round);
        $this->assertDatabaseCount('score_entries', 0);
        $this->assertSame([], $this->board->statistics($this->event)['questions']);

        $round->forceFill(['state' => QuestionState::Revealed])->save();
        $this->board->sync($this->event, $round, $this->event->creator);
        $this->board->sync($this->event, $round, $this->event->creator);
        $this->assertDatabaseCount('score_entries', 3);
        $this->assertTrue(Str::isUuid(ScoreEntry::first()->id, 7));
        $rows = $this->board->standings($this->event);
        $this->assertSame(['A', 'B', 'D', 'C'], array_column($rows, 'name'));
        $this->assertSame([10, 10, 0, -20], array_column($rows, 'points'));
        $this->assertSame([1, 1, 3, 4], array_column($rows, 'rank'));
        $this->assertSame([], $this->board->tied($this->event));
        $this->assertSame(0, $this->board->score(TriviaEvent::factory()->create(), $a->id));
    }

    public function test_first_correct_uses_final_sequence_and_compensates_all_displaced_awards_on_correction(): void
    {
        $this->event->forceFill(['scoring_mode' => 'first', 'correct_points' => 5, 'incorrect_penalty' => 12])->save();
        $a = $this->player('A');
        $b = $this->player('B');
        $c = $this->player('C');
        $round = $this->round();
        $later = $this->attempt($round, $c, false, 8);
        $right = $this->attempt($round, $b, true, 7);
        $wrong = $this->attempt($round, $a, false, 2);
        $this->board->sync($this->event, $round);
        $this->assertSame(-12, $this->board->score($this->event, $a->id));
        $this->assertSame(5, $this->board->score($this->event, $b->id));
        $this->assertNull($later->fresh()->awarded);
        $wrong->forceFill(['correct' => true])->save();
        $this->board->sync($this->event, $round, $this->event->creator);
        $this->assertDatabaseHas('score_entries', [
            'play_attempt_id' => $wrong->id, 'delta' => 17, 'correct_delta' => 1, 'wrong_delta' => -1,
            'revision' => 2, 'actor_id' => $this->event->created_by,
        ]);
        $this->assertSame(5, $this->board->score($this->event, $a->id));
        $this->assertSame(0, $this->board->score($this->event, $b->id));
        $this->assertNull($right->fresh()->awarded);
        $wrong->forceFill(['correct' => false])->save();
        $right->forceFill(['correct' => false])->save();
        $this->board->sync($this->event, $round);
        $this->assertSame([-12, -12, -12], array_column($this->board->standings($this->event), 'points'));
        $this->assertSame([1, 1, 1], array_column($this->board->standings($this->event), 'wrong'));
        $this->assertDatabaseCount('score_entries', 7);
    }

    public function test_judged_buzzer_only_stops_at_first_success_and_void_reverses_once(): void
    {
        $round = $this->round('buzzer');
        $round->forceFill(['state' => QuestionState::Closed])->save();
        $a = $this->attempt($round, $this->player('A'), false, 1, ['status' => 'timeout']);
        $b = $this->attempt($round, $this->player('B'), true, 2);
        $c = $this->attempt($round, $this->player('C'), false, 3);
        $this->board->sync($this->event, $round);
        $this->assertDatabaseCount('score_entries', 0);
        $a->forceFill(['status' => 'judged'])->save();
        $this->board->sync($this->event, $round);
        $this->assertSame(-20, $a->fresh()->awarded);
        $this->assertSame(10, $b->fresh()->awarded);
        $this->assertNull($c->fresh()->awarded);
        $round->forceFill(['state' => QuestionState::Voided])->save();
        $this->board->sync($this->event, $round);
        $this->board->sync($this->event, $round);
        $this->assertDatabaseCount('score_entries', 4);
        $this->assertSame([0, 0, 0], array_column($this->board->standings($this->event), 'points'));
        $this->assertSame([], $this->board->statistics($this->event)['questions']);
    }

    public function test_equal_points_at_the_top_require_a_playoff_even_if_correct_counts_differ(): void
    {
        $this->event->forceFill(['allow_ties' => false])->save();
        $a = $this->player('A');
        $b = $this->player('B');
        foreach ([true, true, false] as $right) {
            $round = $this->round();
            $this->attempt($round, $a, $right, 1);
            $this->board->sync($this->event, $round);
        }
        $last = $this->round();
        $last->forceFill(['state' => QuestionState::Closed])->save();
        $this->assertSame([], $this->board->tied($this->event));
        $last->forceFill(['state' => QuestionState::Revealed])->save();
        $rows = $this->board->standings($this->event);
        $this->assertSame([0, 0], array_column($rows, 'points'));
        $this->assertSame([2, 0], array_column($rows, 'correct'));
        $this->assertSame([1, 1], array_column($rows, 'rank'));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->board->tied($this->event));
    }

    public function test_first_place_only_tie_requires_matching_contenders_and_keeps_ordinary_scores_unchanged(): void
    {
        $this->event->forceFill(['allow_ties' => false])->save();
        $a = $this->player('A');
        $b = $this->player('B');
        $c = $this->player('C');
        $d = $this->player('D');
        $normal = $this->round();
        $this->attempt($normal, $a, true, 1);
        $this->attempt($normal, $b, true, 2);
        $this->attempt($normal, $c, true, 3);
        $this->board->sync($this->event, $normal);
        $second = $this->round();
        $this->attempt($second, $c, true, 1);
        $this->board->sync($this->event, $second);
        $third = $this->round();
        $this->attempt($third, $c, false, 1);
        $this->board->sync($this->event, $third);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->board->tied($this->event));

        $retry = $this->round('direct', [$a->id, $b->id]);
        $this->attempt($retry, $b, false, 1);
        $this->board->sync($this->event, $retry);
        $this->assertCount(2, $this->board->tied($this->event));
        $extra = $this->round('direct', [$b->id, $a->id]);
        $this->attempt($extra, $d, true, 1);
        $this->attempt($extra, $b, true, 2);
        $skipped = $this->attempt($extra, $a, true, 3);
        $this->board->sync($this->event, $extra);
        $this->assertNull($skipped->fresh()->awarded);
        $this->assertSame([], $this->board->tied($this->event));
        $rows = $this->board->standings($this->event);
        $this->assertSame(['B', 'A', 'C', 'D'], array_column($rows, 'name'));
        $this->assertSame([1, 2, 3, 4], array_column($rows, 'rank'));
        $this->assertSame([10, 10, 0, 0], array_column($rows, 'points'));
        $this->assertSame([1, 1, 2, 0], array_column($rows, 'correct'));

        // After a score correction, B's former victory against A cannot settle A/B/D.
        $this->attempt($normal, $d, true, 4);
        $this->board->sync($this->event, $normal);
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $d->id], $this->board->tied($this->event));
    }

    public function test_team_ledger_and_individual_statistics_distinguish_buzzes_answers_and_suggestions(): void
    {
        $this->event->forceFill(['participation_mode' => 'team'])->save();
        $team = $this->event->teams()->make();
        $team->forceFill(['name' => 'Alpha', 'name_key' => 'alpha', 'join_token' => Str::random(64)])->save();
        $a = $this->player('A', $team);
        $b = $this->player('B', $team);
        foreach ([0, 100, 200, 100] as $i => $ms) {
            $round = $this->round('buzzer');
            $this->attempt($round, $a, $i !== 1, 1, [
                'contestant_id' => $team->id, 'buzz_ms' => $ms, 'answer_ms' => $i === 1 ? null : $ms + 300,
            ]);
            $this->board->sync($this->event, $round);
        }
        DB::table('play_suggestions')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $b->id, 'contestant_id' => $team->id,
            'answer' => 'hidden', 'submitted_at' => now(), 'live_round_id' => $round->id,
        ]);
        $rows = $this->board->standings($this->event);
        $this->assertCount(1, $rows);
        $this->assertSame('Alpha', $rows[0]['name']);
        $this->assertSame(10, $rows[0]['points']);
        $stats = $this->board->statistics($this->event);
        $this->assertSame(1, $stats['questions'][0]['eligible']);
        $this->assertCount(4, $stats['questions']);
        [$one, $two] = $stats['individuals'];
        $this->assertSame(4, $one['attempts']);
        $this->assertEquals(75, $one['correct_percent']);
        $this->assertEquals(100, $one['avg_buzz_ms']);
        $this->assertEquals(400, $one['avg_answer_ms']);
        $this->assertSame([100], $one['buzz_ms']['modes']);
        $this->assertSame(0, $one['buzz_ms']['min']);
        $this->assertEquals(100, $one['buzz_ms']['median']);
        $this->assertSame(3, $one['answer_ms']['count']);
        $this->assertSame(0, $two['attempts']);
        $this->assertSame(1, $two['suggestions']);
        $this->assertNull($two['avg_answer_ms']);
        $this->assertStringNotContainsString('hidden', json_encode($stats));
    }
}
