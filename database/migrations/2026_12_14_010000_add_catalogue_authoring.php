<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_versions', function (Blueprint $table): void {
            $table->string('subcategory', 120)->nullable();
            $table->string('language', 35)->nullable();
            $table->string('audience', 255)->nullable();
            $table->string('education_level', 120)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('geographic_relevance', 255)->nullable();
            $table->text('supporting_references')->nullable();
            $table->string('copyright', 500)->nullable();
            $table->unsignedInteger('recommended_correct_points')->nullable();
            $table->unsignedInteger('recommended_incorrect_penalty')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->date('review_on')->nullable();
            $table->char('submission_key', 64)->nullable()->unique();
            $table->char('request_hash', 64)->nullable();
            $table->index(['status', 'language', 'subcategory'], 'catalogue_language_lookup');
        });

        // A SQLite table rebuild could cascade into historical event and media
        // references. Add this nullable reference without rebuilding the table.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE catalogue_versions ADD COLUMN translation_of_id varchar REFERENCES catalogue_items(id) ON DELETE SET NULL');
        } else {
            Schema::table('catalogue_versions', fn (Blueprint $table) => $table
                ->foreignUuid('translation_of_id')->nullable()->constrained('catalogue_items')->nullOnDelete());
        }
        Schema::table('catalogue_versions', fn (Blueprint $table) => $table->index('translation_of_id'));
    }

    public function down(): void
    {
        Schema::table('catalogue_versions', function (Blueprint $table): void {
            $table->dropIndex('catalogue_language_lookup');
            $table->dropIndex(['translation_of_id']);
            $table->dropUnique(['submission_key']);
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE catalogue_versions DROP COLUMN translation_of_id');
        } else {
            Schema::table('catalogue_versions', fn (Blueprint $table) => $table->dropConstrainedForeignId('translation_of_id'));
        }

        Schema::table('catalogue_versions', fn (Blueprint $table) => $table->dropColumn([
            'subcategory', 'language', 'audience', 'education_level', 'country',
            'geographic_relevance', 'supporting_references', 'copyright',
            'recommended_correct_points', 'recommended_incorrect_penalty',
            'valid_from', 'valid_until', 'review_on', 'submission_key', 'request_hash',
        ]));
    }
};
