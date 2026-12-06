<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('name_key', 64);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('join_token', 64)->unique();
            $table->timestamps();
            $table->unique(['trivia_event_id', 'name_key']);
        });

        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->foreignUuid('event_team_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('event_team_id');
        });

        Schema::dropIfExists('event_teams');
    }
};
