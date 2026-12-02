<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_create_events')->default(false);
        });

        // Preserve the ability of existing M0 hosts to create their own events.
        DB::table('users')->whereIn('id', DB::table('event_hosts')->select('user_id'))->update(['can_create_events' => true]);

        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->string('action', 64);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('trivia_event_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('invitation_id')->nullable();
            $table->timestamp('created_at');
            $table->index(['trivia_event_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_create_events');
        });
    }
};
