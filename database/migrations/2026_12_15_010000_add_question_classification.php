<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_versions', function (Blueprint $table): void {
            // Preserve the former audience text on historical revisions. The
            // editor reads it as tags until a new revision supplies a tag list.
            $table->json('audience_tags')->nullable();
        });
        Schema::table('trivia_questions', function (Blueprint $table): void {
            $table->json('audience_tags')->nullable();
            $table->string('education_level', 120)->nullable();
            $table->string('country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trivia_questions', fn (Blueprint $table) => $table->dropColumn(['audience_tags', 'education_level', 'country']));
        Schema::table('catalogue_versions', fn (Blueprint $table) => $table->dropColumn('audience_tags'));
    }
};
