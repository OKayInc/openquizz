<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceEmptySchema(true);
    }

    public function down(): void
    {
        $this->replaceEmptySchema(false);
    }

    private function replaceEmptySchema(bool $uuid): void
    {
        // Never silently destroy data. Existing M1 installations must explicitly
        // purge their test records (or use a separately designed data migration).
        $tables = ['audit_entries', 'host_invitations', 'event_hosts', 'trivia_events', 'sessions', 'users'];

        foreach ([...$tables, 'password_reset_tokens'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('UUID schema conversion requires empty M1 identity/event tables. Back up the database and run trivia:purge-users explicitly.');
            }
        }

        foreach ($tables as $table) {
            Schema::drop($table);
        }

        Schema::create('users', function (Blueprint $table) use ($uuid) {
            if ($uuid) {
                $table->uuid('id')->primary();
            } else {
                $table->id();
            }

            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->boolean('is_system_owner')->default(false);
            $table->boolean('can_create_events')->default(false);
        });

        Schema::create('sessions', function (Blueprint $table) use ($uuid) {
            // Laravel generates an opaque session token, not a resource UUID.
            $table->string('id')->primary();
            ($uuid ? $table->foreignUuid('user_id') : $table->foreignId('user_id'))->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('trivia_events', function (Blueprint $table) use ($uuid) {
            if ($uuid) {
                $table->uuid('id')->primary();
            } else {
                $table->id();
            }

            $table->string('name');
            ($uuid ? $table->foreignUuid('created_by') : $table->foreignId('created_by'))->constrained('users')->restrictOnDelete();
            $table->string('state', 24)->default('draft');
            $table->timestamps();
        });

        Schema::create('event_hosts', function (Blueprint $table) use ($uuid) {
            ($uuid ? $table->foreignUuid('trivia_event_id') : $table->foreignId('trivia_event_id'))->constrained()->cascadeOnDelete();
            ($uuid ? $table->foreignUuid('user_id') : $table->foreignId('user_id'))->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['trivia_event_id', 'user_id']);
        });

        Schema::create('host_invitations', function (Blueprint $table) use ($uuid) {
            if ($uuid) {
                $table->uuid('id')->primary();
            } else {
                $table->id();
            }

            ($uuid ? $table->foreignUuid('trivia_event_id') : $table->foreignId('trivia_event_id'))->constrained()->cascadeOnDelete();
            ($uuid ? $table->foreignUuid('invited_by') : $table->foreignId('invited_by'))->constrained('users')->restrictOnDelete();
            $table->string('email');
            $table->string('status', 24)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['trivia_event_id', 'email']);
            $table->index(['email', 'status']);
        });

        Schema::create('audit_entries', function (Blueprint $table) use ($uuid) {
            if ($uuid) {
                $table->uuid('id')->primary();
            } else {
                $table->id();
            }

            $table->string('action', 64);
            ($uuid ? $table->foreignUuid('actor_id') : $table->foreignId('actor_id'))->nullable()->constrained('users')->nullOnDelete();
            ($uuid ? $table->foreignUuid('subject_user_id') : $table->foreignId('subject_user_id'))->nullable()->constrained('users')->nullOnDelete();
            ($uuid ? $table->foreignUuid('trivia_event_id') : $table->foreignId('trivia_event_id'))->nullable()->constrained()->nullOnDelete();
            // Keep invitation provenance even if an invitation is later deleted.
            ($uuid ? $table->uuid('invitation_id') : $table->unsignedBigInteger('invitation_id'))->nullable();
            $table->timestamp('created_at');
            $table->index(['trivia_event_id', 'created_at']);
        });
    }
};
