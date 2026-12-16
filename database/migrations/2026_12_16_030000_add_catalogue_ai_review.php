<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_review_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_id', 50)->unique();
            $table->boolean('enabled')->default(false);
            $table->text('api_key')->nullable();
            $table->string('model', 120)->nullable();
            $table->string('image_model', 120)->nullable();
            $table->boolean('web_search_enabled')->default(true);
            $table->unsignedInteger('max_output_tokens')->default(8000);
            $table->unsignedSmallInteger('daily_request_limit')->default(20);
            $table->unsignedSmallInteger('author_daily_request_limit')->default(5);
            $table->unsignedTinyInteger('max_active_requests')->default(2);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('catalogue_review_requests', function (Blueprint $table): void {
            $table->string('provider_id', 50)->default('openai');
            $table->string('origin', 8)->default('web');
            $table->foreignUuid('execution_token_id')->nullable()->constrained('catalogue_api_tokens')->nullOnDelete();
            $table->text('reference_text')->nullable();
            $table->longText('source_snapshot')->nullable();
            $table->json('provider_snapshot')->nullable();
            $table->longText('saved_response')->nullable();
            $table->longText('result')->nullable();
            $table->json('validation_errors')->nullable();
            $table->string('model', 120)->nullable();
            $table->json('usage')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('started_at', 6)->nullable();
            $table->timestamp('call_started_at', 6)->nullable();
            $table->timestamp('completed_at', 6)->nullable();
            $table->timestamp('next_attempt_at', 6)->nullable();
            $table->string('error_code', 80)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->foreignUuid('accepted_version_id')->nullable()->constrained('catalogue_versions')->nullOnDelete();
            $table->foreignUuid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at', 6)->nullable();
            $table->uuid('acceptance_key')->nullable();
            $table->char('acceptance_hash', 64)->nullable();
            $table->text('resolution_notes')->nullable();
            $table->string('graphic_status', 32)->default('none');
            $table->string('graphic_origin', 8)->default('web');
            $table->foreignUuid('graphic_token_id')->nullable()->constrained('catalogue_api_tokens')->nullOnDelete();
            $table->uuid('graphic_submission_key')->nullable();
            $table->char('graphic_request_hash', 64)->nullable();
            $table->text('graphic_prompt')->nullable();
            $table->json('graphic_provider_snapshot')->nullable();
            $table->longText('graphic_saved_response')->nullable();
            $table->unsignedTinyInteger('graphic_attempts')->default(0);
            $table->string('graphic_model', 120)->nullable();
            $table->json('graphic_usage')->nullable();
            $table->timestamp('graphic_started_at', 6)->nullable();
            $table->timestamp('graphic_completed_at', 6)->nullable();
            $table->timestamp('graphic_next_attempt_at', 6)->nullable();
            $table->string('graphic_error_code', 80)->nullable();
            $table->string('graphic_error_message', 500)->nullable();
            $table->string('graphic_path')->nullable();
            $table->string('graphic_mime', 100)->nullable();
            $table->unsignedInteger('graphic_size_bytes')->nullable();
            $table->char('graphic_sha256', 64)->nullable();
            $table->index(['provider_id', 'status'], 'catalogue_review_provider_status');
        });
        Schema::create('catalogue_review_calls', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('review_request_id')->constrained('catalogue_review_requests')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider_id', 50);
            $table->string('kind', 16);
            $table->unsignedTinyInteger('attempt');
            $table->string('model', 120);
            $table->string('status', 32);
            $table->timestamp('started_at', 6);
            $table->timestamp('finished_at', 6)->nullable();
            $table->json('usage')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['review_request_id', 'kind', 'attempt'], 'catalogue_review_call_attempt');
            $table->index(['provider_id', 'started_at'], 'catalogue_review_call_window');
            $table->index(['user_id', 'provider_id', 'started_at'], 'catalogue_review_author_window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_review_calls');
        Schema::table('catalogue_review_requests', function (Blueprint $table): void {
            $table->dropIndex('catalogue_review_provider_status');
            foreach (['execution_token_id', 'accepted_version_id', 'accepted_by', 'graphic_token_id'] as $column) {
                $table->dropConstrainedForeignId($column);
            }
            $table->dropColumn([
                'provider_id', 'origin', 'reference_text', 'source_snapshot', 'provider_snapshot',
                'saved_response', 'result', 'validation_errors', 'model', 'usage', 'attempts',
                'started_at', 'call_started_at', 'completed_at', 'next_attempt_at', 'error_code', 'error_message',
                'accepted_at', 'acceptance_key', 'acceptance_hash', 'resolution_notes',
                'graphic_status', 'graphic_origin', 'graphic_submission_key', 'graphic_request_hash',
                'graphic_prompt', 'graphic_provider_snapshot', 'graphic_saved_response', 'graphic_attempts',
                'graphic_model', 'graphic_usage', 'graphic_started_at', 'graphic_completed_at', 'graphic_next_attempt_at',
                'graphic_error_code', 'graphic_error_message', 'graphic_path', 'graphic_mime', 'graphic_size_bytes', 'graphic_sha256',
            ]);
        });
        Schema::dropIfExists('catalogue_review_settings');
    }
};
