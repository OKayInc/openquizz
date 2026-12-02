<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('host_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trivia_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->string('email');
            $table->string('status', 24)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['trivia_event_id', 'email']);
            $table->index(['email', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('host_invitations');
    }
};
