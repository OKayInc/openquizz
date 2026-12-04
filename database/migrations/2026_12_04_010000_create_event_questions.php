<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->char('name_key', 64);
            $table->timestamps();
            $table->unique(['trivia_event_id', 'name_key']);
        });

        Schema::create('trivia_questions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('question_category_id')->nullable()->constrained()->nullOnDelete();
            $table->text('prompt');
            $table->string('answer_type', 24);
            $table->text('exact_answer')->nullable();
            $table->unsignedInteger('position');
            $table->unsignedInteger('correct_points')->nullable();
            $table->unsignedInteger('incorrect_penalty')->nullable();
            $table->unsignedInteger('time_limit_seconds')->nullable();
            $table->timestamps();
            $table->unique(['trivia_event_id', 'position']);
        });

        Schema::create('question_options', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_question_id')->constrained()->cascadeOnDelete();
            $table->text('label')->nullable();
            $table->boolean('is_correct')->default(false);
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->unique(['trivia_question_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('trivia_questions');
        Schema::dropIfExists('question_categories');
    }
};
