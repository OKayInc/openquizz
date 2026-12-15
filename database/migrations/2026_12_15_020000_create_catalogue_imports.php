<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_provider_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_id', 50)->unique();
            $table->boolean('enabled')->default(true);
            $table->json('config');
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('catalogue_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider_id', 50);
            $table->string('provider_version', 50);
            $table->string('status', 30)->default('queued');
            $table->boolean('requires_enrichment')->default(false);
            $table->uuid('submission_key');
            $table->char('request_hash', 64);
            $table->string('source_filename', 255)->nullable();
            $table->char('source_checksum', 64)->nullable();
            $table->json('query')->nullable();
            // An OpenTDB session token must never appear in exports or queue payloads.
            $table->text('provider_state')->nullable();
            $table->longText('pending_page')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->unsignedInteger('requested_count');
            $table->unsignedInteger('processed_count')->default(0);
            $table->unsignedInteger('valid_count')->default(0);
            $table->unsignedInteger('invalid_count')->default(0);
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->string('error_code', 100)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'submission_key'], 'catalogue_import_submission');
            $table->index(['user_id', 'created_at'], 'catalogue_import_owner_date');
            $table->index(['status', 'next_attempt_at'], 'catalogue_import_schedule');
        });

        Schema::create('catalogue_import_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('batch_id')->constrained('catalogue_import_batches')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('status', 30);
            $table->boolean('requires_enrichment')->default(false);
            $table->char('source_hash', 64);
            // Only the first source row owns this key. Repeats retain their raw
            // row and reference that canonical item, even across separate batches.
            $table->char('canonical_key', 64)->nullable()->unique();
            $table->foreignUuid('duplicate_of_id')->nullable()->constrained('catalogue_import_items')->nullOnDelete();
            $table->json('raw_payload');
            $table->json('candidate')->nullable();
            $table->json('validation_errors')->nullable();
            $table->json('provenance');
            $table->json('enrichment')->nullable();
            $table->uuid('promotion_key')->unique();
            $table->foreignUuid('catalogue_version_id')->nullable()->constrained('catalogue_versions')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
            $table->unique(['batch_id', 'position'], 'catalogue_import_row');
            $table->index(['user_id', 'source_hash'], 'catalogue_import_source_lookup');
            $table->index(['batch_id', 'status'], 'catalogue_import_status');
        });

        Schema::table('catalogue_versions', fn (Blueprint $table) => $table->json('import_provenance')->nullable());
    }

    public function down(): void
    {
        Schema::table('catalogue_versions', fn (Blueprint $table) => $table->dropColumn('import_provenance'));
        Schema::dropIfExists('catalogue_import_items');
        Schema::dropIfExists('catalogue_import_batches');
        Schema::dropIfExists('catalogue_provider_settings');
    }
};
