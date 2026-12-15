<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_ai_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_id', 50)->unique();
            $table->text('api_key')->nullable();
            $table->string('model', 120)->nullable();
            $table->unsignedInteger('max_output_tokens')->default(8000);
            $table->unsignedSmallInteger('daily_request_limit')->default(20);
            $table->unsignedSmallInteger('author_daily_request_limit')->default(5);
            $table->unsignedSmallInteger('max_active_requests')->default(2);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('catalogue_generation_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('api_token_id')->nullable()->constrained('catalogue_api_tokens')->nullOnDelete();
            $table->string('origin', 16);
            $table->string('provider_id', 50);
            $table->string('name', 100);
            $table->json('brief');
            $table->unsignedSmallInteger('interval_hours');
            $table->boolean('active')->default(false);
            $table->timestamp('next_run_at')->nullable();
            $table->uuid('last_generation_id')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->uuid('submission_key');
            $table->char('request_hash', 64);
            $table->timestamps();
            $table->unique(['user_id', 'submission_key'], 'catalogue_schedule_submission');
            $table->index(['active', 'next_run_at'], 'catalogue_schedule_due');
        });
        Schema::create('catalogue_generations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('api_token_id')->nullable()->constrained('catalogue_api_tokens')->nullOnDelete();
            $table->foreignUuid('schedule_id')->nullable()->constrained('catalogue_generation_schedules')->nullOnDelete();
            $table->string('origin', 16);
            $table->string('provider_id', 50);
            $table->string('model', 128);
            $table->json('input');
            $table->json('provider_snapshot');
            $table->string('status', 32)->default('queued');
            $table->unsignedSmallInteger('amount');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('call_started_at')->nullable();
            $table->longText('saved_response')->nullable();
            $table->json('usage')->nullable();
            $table->foreignUuid('import_batch_id')->nullable()->constrained('catalogue_import_batches')->nullOnDelete();
            $table->string('error_code', 100)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->uuid('submission_key');
            $table->char('request_hash', 64);
            $table->timestamps();
            $table->unique(['user_id', 'submission_key'], 'catalogue_generation_submission');
            $table->unique(['schedule_id', 'scheduled_for'], 'catalogue_generation_occurrence');
            $table->index(['user_id', 'status'], 'catalogue_generation_owner_status');
            $table->index(['provider_id', 'attempts', 'status'], 'catalogue_generation_reservations');
            $table->index(['status', 'next_attempt_at'], 'catalogue_generation_next');
        });
        Schema::create('catalogue_generation_calls', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('generation_id')->constrained('catalogue_generations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider_id', 50);
            $table->unsignedSmallInteger('attempt');
            $table->string('status', 32);
            $table->json('usage')->nullable();
            $table->string('error_code', 100)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unique(['generation_id', 'attempt'], 'catalogue_generation_attempt');
            $table->index(['provider_id', 'started_at'], 'catalogue_generation_provider_usage');
            $table->index(['user_id', 'started_at'], 'catalogue_generation_author_usage');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_generation_calls');
        Schema::dropIfExists('catalogue_generations');
        Schema::dropIfExists('catalogue_generation_schedules');
        Schema::dropIfExists('catalogue_ai_settings');
    }
};
