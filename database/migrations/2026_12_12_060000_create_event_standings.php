<?php

use App\Domain\Events\EventState;
use App\Domain\Scoring\EventStandings;
use App\Domain\Scoring\Scoreboard;
use App\Models\TriviaEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_standings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->uuid('contestant_id');
            $table->bigInteger('points');
            $table->unsignedInteger('place');
            $table->dateTime('completed_at', 6);
            $table->unique(['trivia_event_id', 'contestant_id']);
        });

        // M5 events are immutable after completion. Reuse the live ranking rules.
        $board = app(Scoreboard::class);
        $completed = DB::table('audit_entries')->select('created_at')
            ->whereColumn('trivia_event_id', 'trivia_events.id')
            ->where('action', 'game.complete')->latest()->limit(1);
        foreach (TriviaEvent::query()->addSelect(['completed_at' => $completed])
            ->where('state', EventState::Completed->value)->lazyById(100) as $event) {
            $completedAt = CarbonImmutable::parse($event->completed_at ?? $event->updated_at ?? $event->created_at);
            EventStandings::record($event, $board, $completedAt);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('event_standings');
    }
};
