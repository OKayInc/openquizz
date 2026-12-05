<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->string('refund_policy', 16)->nullable();
            $table->json('refund_terms')->nullable();
        });

        Schema::create('event_deregistrations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Keep the original registration key after its active roster row is removed.
            $table->uuid('registration_id')->unique();
            $table->foreignUuid('trivia_event_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('removed_by')->constrained('users')->restrictOnDelete();
            $table->enum('removal_kind', ['self', 'host']);
            $table->string('refund_policy', 16)->nullable();
            $table->json('refund_terms')->nullable();
            $table->unsignedSmallInteger('refund_basis_points')->nullable();
            $table->dateTime('event_scheduled_at')->nullable();
            $table->enum('refund_status', ['not_applicable', 'awaiting_payment_check', 'not_refundable', 'policy_unset']);
            $table->timestamps(6);

            $table->index(['trivia_event_id', 'refund_status', 'created_at'], 'deregistrations_event_refund_idx');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_deregistrations');
        Schema::table('trivia_events', function (Blueprint $table): void {
            $table->dropColumn(['refund_policy', 'refund_terms']);
        });
    }
};
