<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->text('description')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->string('visibility', 24)->default('public');
            $table->boolean('payment_required')->default(false);
            $table->string('password_hash')->nullable();
            $table->string('participation_mode', 16)->default('individual');
            $table->string('answer_mode', 16)->default('buzzer');
            $table->unsignedInteger('correct_points')->default(10);
            $table->unsignedInteger('incorrect_penalty')->default(20);
            $table->unsignedInteger('question_time_limit_seconds')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->dropColumn([
                'description', 'scheduled_at', 'visibility', 'payment_required', 'password_hash',
                'participation_mode', 'answer_mode', 'correct_points', 'incorrect_penalty',
                'question_time_limit_seconds',
            ]);
        });
    }
};
