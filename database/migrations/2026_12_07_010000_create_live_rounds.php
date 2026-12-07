<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->uuid('active_live_round_id')->nullable();
        });
        Schema::create('live_rounds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('trivia_question_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('state', 24)->default('pending');
            $table->json('question_snapshot');
            $table->json('answer_snapshot');
            $table->unsignedInteger('duration_seconds');
            $table->dateTime('opened_at', 6)->nullable();
            $table->dateTime('deadline_at', 6)->nullable();
            $table->unsignedInteger('remaining_seconds')->nullable();
            $table->dateTime('closed_at', 6)->nullable();
            $table->dateTime('revealed_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['trivia_event_id', 'position']);
            $table->unique(['trivia_event_id', 'trivia_question_id']);
            $table->index(['trivia_event_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_rounds');
        Schema::table('trivia_events', fn (Blueprint $table) => $table->dropColumn('active_live_round_id'));
    }
};
