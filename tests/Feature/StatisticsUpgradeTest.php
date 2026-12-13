<?php

namespace Tests\Feature;

use App\Domain\Scoring\ParticipantStatistics;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class StatisticsUpgradeTest extends TestCase
{
    public function test_upgrade_keeps_existing_history_and_reconstructs_only_eligible_exposures(): void
    {
        // Exercise populated tables with FK enforcement in an isolated database.
        config(['database.connections.history' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('history');
        Schema::clearResolvedInstance('db.schema');
        $upgrade = [];
        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < '2026_12_12_040000') {
                (require $file)->up();
            } elseif (basename($file) < '2026_12_12_070000') {
                $upgrade[] = require $file;
            }
        }

        $event = TriviaEvent::factory()->create(['state' => 'completed', 'answer_mode' => 'direct']);
        $category = $event->questionCategories()->create(['name' => 'Geography', 'name_key' => hash('sha256', 'geography')]);
        $player = User::factory()->create();
        $late = User::factory()->create();
        $spectator = User::factory()->create();
        $start = now()->subHour()->startOfSecond();
        foreach ([$player->id => $start, $late->id => $start->copy()->addMinute(), $spectator->id => null] as $id => $checkedIn) {
            $event->registrations()->make()->forceFill(['user_id' => $id, 'checked_in_at' => $checkedIn])->save();
        }
        $question = $event->questions()->make(['prompt' => 'Capital?', 'answer_type' => 'multiple_choice', 'question_category_id' => $category->id]);
        $question->position = 1;
        $question->save();
        $choice = $question->options()->create(['position' => 1, 'is_correct' => true, 'label' => 'Ottawa']);
        $question->options()->create(['position' => 2, 'is_correct' => false, 'label' => 'Toronto']);
        $round = $event->liveRounds()->make();
        $round->forceFill([
            'trivia_question_id' => $question->id, 'state' => 'revealed', 'position' => 1,
            'duration_seconds' => 30, 'opened_at' => $start, 'closed_at' => $start->copy()->addSeconds(30),
            'question_snapshot' => ['answer_mode' => 'direct'], 'answer_snapshot' => ['correct_option_ids' => [$choice->id]],
        ])->save();
        $attempt = $round->attempts()->make();
        $attempt->forceFill([
            'user_id' => $player->id, 'contestant_id' => $player->id, 'sequence' => 1, 'status' => 'answered',
            'correct' => true, 'awarded' => 10, 'answer' => $choice->id, 'answer_ms' => 2000,
            'submitted_at' => $start->copy()->addSeconds(2),
        ])->save();
        DB::table('score_entries')->insert([
            'id' => (string) Str::uuid7(), 'trivia_event_id' => $event->id, 'play_attempt_id' => $attempt->id,
            'contestant_id' => $player->id, 'revision' => 1, 'after_points' => 10, 'delta' => 10,
            'correct_delta' => 1, 'wrong_delta' => 0, 'created_at' => now(),
        ]);

        DB::transaction(function () use ($upgrade): void {
            foreach ($upgrade as $migration) {
                $migration->up();
            }
        });
        $this->assertDatabaseCount('question_options', 2);
        $this->assertDatabaseCount('play_attempts', 1);
        $this->assertDatabaseCount('score_entries', 1);
        $this->assertDatabaseCount('round_exposures', 1);
        $this->assertDatabaseHas('live_rounds', [
            'id' => $round->id, 'category_name' => 'Geography', 'contestant_count' => 1,
            'catalogue_version_id' => null, 'answer_deadline_at' => null,
        ]);
        $this->assertDatabaseHas('event_standings', ['contestant_id' => $player->id, 'place' => 1, 'points' => 10]);
        $stats = app(ParticipantStatistics::class);
        $this->assertSame(0, $stats->forUser($late)['events']);
        $this->assertSame(1, $stats->forUser($player)['wins']);
        $this->assertSame(2000, $stats->forUser($player)['times']['correct']['min']);

        foreach (array_reverse($upgrade) as $migration) {
            $migration->down();
        }
        $this->assertDatabaseCount('question_options', 2);
        $this->assertDatabaseCount('play_attempts', 1);
        $this->assertDatabaseCount('score_entries', 1);
    }
}
