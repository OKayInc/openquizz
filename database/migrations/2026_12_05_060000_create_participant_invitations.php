<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('participant_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('invited_by')->constrained('users')->cascadeOnDelete();
            $table->string('email');
            $table->string('status', 16)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['trivia_event_id', 'email', 'status'], 'participant_invitations_event_email_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('participant_invitations');
    }
};
