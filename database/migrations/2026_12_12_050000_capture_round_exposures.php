<?php

use App\Domain\Scoring\RoundExposures;
use App\Domain\Scoring\Scoreboard;
use App\Models\TriviaEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep historical attempts and their score entries intact on SQLite.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE live_rounds ADD COLUMN catalogue_version_id varchar REFERENCES catalogue_versions(id) ON DELETE RESTRICT');
        } else {
            Schema::table('live_rounds', fn (Blueprint $table) => $table->foreignUuid('catalogue_version_id')->nullable()->constrained()->restrictOnDelete());
        }
        Schema::table('live_rounds', function (Blueprint $table): void {
            $table->index(['catalogue_version_id', 'state']);
            $table->string('category_name', 120)->nullable();
            $table->string('difficulty', 12)->nullable();
            $table->unsignedInteger('contestant_count')->nullable();
            $table->dateTime('answer_deadline_at', 6)->nullable();
        });
        Schema::create('round_exposures', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('live_round_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->uuid('contestant_id');
            $table->unique(['live_round_id', 'user_id']);
            $table->index(['user_id', 'live_round_id']);
            $table->index(['live_round_id', 'contestant_id']);
        });

        // M5 retained the closed time and cleared the deadline on close. Don't
        // invent a deadline, catalogue version or rating for historical games.
        $board = app(Scoreboard::class);
        foreach (TriviaEvent::query()->has('liveRounds')->lazyById(50) as $event) {
            DB::transaction(function () use ($event, $board): void {
                $roster = $board->roster($event);
                $categories = $event->questions()->leftJoin('question_categories as c', 'c.id', '=', 'trivia_questions.question_category_id')
                    ->where('trivia_questions.trivia_event_id', $event->id)
                    ->pluck('c.name', 'trivia_questions.id');
                foreach ($event->liveRounds()->lazyById(100) as $round) {
                    DB::table('live_rounds')->where('id', $round->id)->update([
                        'category_name' => $categories[$round->trivia_question_id] ?? null,
                        'answer_deadline_at' => $round->getRawOriginal('deadline_at'),
                        'contestant_count' => $round->opened_at ? RoundExposures::record($round, $roster) : null,
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('round_exposures');
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('live_rounds', fn (Blueprint $table) => $table->dropForeign(['catalogue_version_id']));
        }
        Schema::table('live_rounds', function (Blueprint $table): void {
            $table->dropIndex(['catalogue_version_id', 'state']);
            $table->dropColumn(['category_name', 'difficulty', 'contestant_count', 'answer_deadline_at', 'catalogue_version_id']);
        });
    }
};
