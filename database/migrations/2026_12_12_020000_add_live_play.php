<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_rounds', function (Blueprint $table): void {
            $table->boolean('is_tiebreaker')->default(false);
            $table->json('eligible_ids')->nullable();
            $table->unsignedBigInteger('remaining_us')->nullable();
        });

        Schema::create('play_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('live_round_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->uuid('contestant_id');
            $table->unsignedInteger('sequence');
            $table->string('status', 16);
            $table->text('answer')->nullable();
            $table->boolean('correct')->nullable();
            $table->integer('awarded')->nullable();
            $table->unsignedInteger('buzz_ms')->nullable();
            $table->unsignedInteger('answer_ms')->nullable();
            $table->dateTime('buzzed_at', 6)->nullable();
            $table->dateTime('submitted_at', 6)->nullable();
            $table->dateTime('granted_at', 6)->nullable();
            $table->dateTime('speech_deadline', 6)->nullable();
            $table->unsignedBigInteger('speech_remaining_us')->nullable();
            $table->dateTime('spoken_at', 6)->nullable();
            $table->dateTime('judged_at', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['live_round_id', 'contestant_id']);
            $table->unique(['live_round_id', 'sequence']);
        });
        Schema::create('play_suggestions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('live_round_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->uuid('contestant_id');
            $table->text('answer');
            $table->dateTime('submitted_at', 6);
            $table->unique(['live_round_id', 'user_id']);
        });
        // Receipts survive reconnection and record who changed a decision and why.
        Schema::create('play_commands', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->uuid('live_round_id');
            $table->uuid('attempt_id')->nullable();
            $table->string('action', 16);
            $table->char('fingerprint', 64);
            $table->boolean('previous_correct')->nullable();
            $table->boolean('correct')->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('created_at', 6);
            $table->unique(['trivia_event_id', 'user_id', 'request_id'], 'play_receipt');
        });
    }

    public function down(): void
    {
        foreach (['play_commands', 'play_suggestions', 'play_attempts'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('live_rounds', fn (Blueprint $table) => $table->dropColumn(['is_tiebreaker', 'eligible_ids', 'remaining_us']));
    }
};
