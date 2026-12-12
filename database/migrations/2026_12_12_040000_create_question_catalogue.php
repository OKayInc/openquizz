<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->char('creation_key', 64)->unique();
            $table->index('owner_id');
        });

        Schema::create('catalogue_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('catalogue_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->string('status', 16)->default('private');
            $table->string('access', 8)->default('free');
            $table->string('category', 120)->nullable();
            $table->string('difficulty', 10)->nullable();
            $table->string('tags', 255)->nullable();
            $table->string('source', 500)->nullable();
            $table->string('licence', 255)->nullable();
            $table->text('prompt');
            $table->string('answer_type', 24);
            $table->json('snapshot');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['catalogue_item_id', 'revision']);
            $table->index(['status', 'access', 'category']);
        });

        Schema::create('catalogue_media', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('catalogue_version_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);
            $table->unsignedInteger('position');
            $table->string('path')->unique();
            $table->string('mime', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->unique(['catalogue_version_id', 'kind', 'position'], 'catalogue_media_slot');
        });

        // A SQLite table rebuild can cascade to options and images or fail
        // on the live-round FK. Add the nullable reference in place.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE trivia_questions ADD COLUMN catalogue_version_id varchar REFERENCES catalogue_versions(id) ON DELETE SET NULL');
        } else {
            Schema::table('trivia_questions', fn (Blueprint $table) => $table->foreignUuid('catalogue_version_id')->nullable()->constrained()->nullOnDelete());
        }
        Schema::table('trivia_questions', function (Blueprint $table): void {
            $table->index(['trivia_event_id', 'catalogue_version_id'], 'event_version_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('trivia_questions', fn (Blueprint $table) => $table->dropIndex('event_version_lookup'));
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE trivia_questions DROP COLUMN catalogue_version_id');
        } else {
            Schema::table('trivia_questions', fn (Blueprint $table) => $table->dropConstrainedForeignId('catalogue_version_id'));
        }
        Schema::dropIfExists('catalogue_media');
        Schema::dropIfExists('catalogue_versions');
        Schema::dropIfExists('catalogue_items');
    }
};
