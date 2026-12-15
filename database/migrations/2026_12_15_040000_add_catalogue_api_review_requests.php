<?php

use App\Domain\Questions\CatalogueTextIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_versions', function (Blueprint $table): void {
            $table->char('text_fingerprint', 64)->nullable()->index();
        });
        DB::table('catalogue_versions')->select(['id', 'prompt', 'answer_type', 'snapshot'])
            ->orderBy('id')->chunkById(100, function ($versions): void {
                foreach ($versions as $version) {
                    $snapshot = json_decode($version->snapshot, true, 512, JSON_THROW_ON_ERROR);
                    DB::table('catalogue_versions')->where('id', $version->id)->update([
                        'text_fingerprint' => CatalogueTextIdentity::snapshot($version->prompt, $version->answer_type, $snapshot),
                    ]);
                }
            });

        Schema::table('catalogue_import_items', function (Blueprint $table): void {
            $table->char('text_fingerprint', 64)->nullable()->index();
        });
        DB::table('catalogue_import_items')->whereNotNull('canonical_key')->select(['id', 'candidate'])
            ->orderBy('id')->chunkById(100, function ($items): void {
                foreach ($items as $item) {
                    $candidate = json_decode($item->candidate, true, 512, JSON_THROW_ON_ERROR);
                    DB::table('catalogue_import_items')->where('id', $item->id)->update([
                        'text_fingerprint' => CatalogueTextIdentity::question($candidate),
                    ]);
                }
            });

        Schema::create('catalogue_review_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('api_token_id')->nullable()->constrained('catalogue_api_tokens')->nullOnDelete();
            $table->foreignUuid('catalogue_version_id')->nullable()->constrained('catalogue_versions')->cascadeOnDelete();
            $table->foreignUuid('import_item_id')->nullable()->constrained('catalogue_import_items')->cascadeOnDelete();
            $table->string('status', 32)->default('awaiting_provider');
            $table->json('requested_checks');
            $table->char('source_fingerprint', 64);
            $table->char('pending_key', 64)->nullable()->unique();
            $table->uuid('submission_key');
            $table->char('request_hash', 64);
            $table->timestamps();
            $table->unique(['user_id', 'submission_key'], 'catalogue_review_submission');
            $table->index(['user_id', 'created_at'], 'catalogue_review_owner_date');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_review_requests');
        Schema::table('catalogue_import_items', function (Blueprint $table): void {
            $table->dropIndex(['text_fingerprint']);
            $table->dropColumn('text_fingerprint');
        });
        Schema::table('catalogue_versions', function (Blueprint $table): void {
            $table->dropIndex(['text_fingerprint']);
            $table->dropColumn('text_fingerprint');
        });
    }
};
