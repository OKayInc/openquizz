<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->string('scoring_mode', 12)->default('all');
            $table->string('team_answer_mode', 12)->default('any');
            $table->boolean('allow_ties')->default(true);
            $table->unsignedSmallInteger('speaking_seconds')->default(10);
        });

        // Keep legacy overrides for rollback. M5 exclusively reads event scoring.
        Schema::table('trivia_questions', function (Blueprint $table): void {
            $table->string('answer_mode', 12)->nullable();
            $table->string('buzzer_delivery', 12)->default('verbal');
            $table->json('alternative_answers')->nullable();
            $table->boolean('is_tiebreaker')->default(false);
        });

        if (DB::getDriverName() === 'sqlite') {
            // A table rebuild inside a transaction would apply ON DELETE SET NULL
            // to existing registrations. SQLite can add this nullable FK inline.
            DB::statement('ALTER TABLE event_teams ADD COLUMN captain_user_id varchar REFERENCES users(id) ON DELETE SET NULL');
        } else {
            Schema::table('event_teams', function (Blueprint $table): void {
                $table->foreignUuid('captain_user_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        // Only appoint a creator who still plays for the team. Hosts may also
        // have created teams on behalf of other people.
        DB::table('event_teams')
            ->whereExists(fn ($q) => $q->from('event_registrations as r')
                ->join('trivia_events as e', 'e.id', '=', 'r.trivia_event_id')
                ->whereColumn('r.event_team_id', 'event_teams.id')
                ->whereColumn('r.trivia_event_id', 'event_teams.trivia_event_id')
                ->whereColumn('r.user_id', 'event_teams.created_by')
                ->whereColumn('e.created_by', '!=', 'r.user_id'))
            ->whereNotExists(fn ($q) => $q->from('event_hosts as h')
                ->whereColumn('h.trivia_event_id', 'event_teams.trivia_event_id')
                ->whereColumn('h.user_id', 'event_teams.created_by'))
            ->whereNotExists(fn ($q) => $q->from('audit_entries as a')
                ->whereColumn('a.trivia_event_id', 'event_teams.trivia_event_id')
                ->whereColumn('a.subject_user_id', 'event_teams.created_by')
                ->whereIn('a.action', ['host.accepted', 'host.removed']))
            ->update(['captain_user_id' => DB::raw('created_by')]);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE event_teams DROP COLUMN captain_user_id');
        } else {
            Schema::table('event_teams', fn (Blueprint $table) => $table->dropConstrainedForeignId('captain_user_id'));
        }
        Schema::table('trivia_questions', fn (Blueprint $table) => $table->dropColumn([
            'answer_mode', 'buzzer_delivery', 'alternative_answers', 'is_tiebreaker',
        ]));
        Schema::table('trivia_events', fn (Blueprint $table) => $table->dropColumn([
            'scoring_mode', 'team_answer_mode', 'allow_ties', 'speaking_seconds',
        ]));
    }
};
