<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('score_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('play_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            // One scoring identity: either the team UUID or the individual user UUID.
            $table->uuid('contestant_id');
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->integer('before_points')->nullable();
            $table->integer('after_points')->nullable();
            $table->integer('delta');
            $table->tinyInteger('correct_delta');
            $table->tinyInteger('wrong_delta');
            $table->dateTime('created_at', 6);
            $table->unique(['play_attempt_id', 'revision']);
            $table->index(['trivia_event_id', 'contestant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('score_entries');
    }
};
