<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->boolean('check_in_open')->default(false);
        });
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->timestamp('checked_in_at')->nullable();
            $table->foreignUuid('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('checked_in_by');
            $table->dropColumn('checked_in_at');
        });
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->dropColumn('check_in_open');
        });
    }
};
