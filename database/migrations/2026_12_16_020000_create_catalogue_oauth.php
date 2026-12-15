<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_oauth_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 80);
            $table->string('secret_hash', 64);
            $table->uuid('submission_id')->unique();
            $table->json('redirect_uris');
            $table->json('scopes');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('catalogue_oauth_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained('catalogue_oauth_clients')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('resource', 2048);
            $table->json('scopes');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });
        Schema::create('catalogue_oauth_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('grant_id')->constrained('catalogue_oauth_grants')->cascadeOnDelete();
            $table->string('secret_hash', 64);
            $table->string('redirect_uri', 2048);
            $table->string('code_challenge', 43);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
        Schema::create('catalogue_oauth_refresh_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('grant_id')->constrained('catalogue_oauth_grants')->cascadeOnDelete();
            $table->string('secret_hash', 64);
            $table->json('scopes');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
        Schema::table('catalogue_api_tokens', function (Blueprint $table): void {
            $table->foreignUuid('oauth_grant_id')->nullable()->constrained('catalogue_oauth_grants')->cascadeOnDelete();
            $table->string('resource', 2048)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_api_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('oauth_grant_id');
            $table->dropColumn('resource');
        });
        Schema::dropIfExists('catalogue_oauth_refresh_tokens');
        Schema::dropIfExists('catalogue_oauth_codes');
        Schema::dropIfExists('catalogue_oauth_grants');
        Schema::dropIfExists('catalogue_oauth_clients');
    }
};
