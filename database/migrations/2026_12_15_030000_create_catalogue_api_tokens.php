<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_api_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->char('token_hash', 64)->unique();
            $table->uuid('submission_id');
            $table->json('scopes');
            $table->unsignedSmallInteger('requests_per_minute')->default(60);
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'submission_id'], 'catalogue_api_token_submission');
            $table->index(['user_id', 'revoked_at', 'expires_at'], 'catalogue_api_token_active');
        });

        Schema::create('catalogue_api_activities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->unique();
            $table->foreignUuid('token_id')->nullable()->constrained('catalogue_api_tokens')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('route_pattern', 180);
            $table->string('method', 10);
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');
            $table->index(['user_id', 'created_at'], 'catalogue_api_activity_owner_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_api_activities');
        Schema::dropIfExists('catalogue_api_tokens');
    }
};
