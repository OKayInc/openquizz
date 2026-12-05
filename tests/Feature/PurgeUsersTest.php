<?php

namespace Tests\Feature;

use App\Domain\Events\ManageHosts;
use App\Models\EventDeregistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurgeUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_and_declining_confirmation_preserve_records(): void
    {
        User::factory()->owner()->create();

        $this->artisan('trivia:purge-users', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('users', 1);
        $this->artisan('trivia:purge-users')
            ->expectsConfirmation('Permanently delete every listed record?', 'no')
            ->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_confirmed_purge_removes_all_identity_and_event_records(): void
    {
        $owner = User::factory()->owner()->create();
        $target = User::factory()->create();
        $manager = app(ManageHosts::class);
        $event = $manager->create($owner, 'Purge test');
        $manager->invite($owner, $event, $target->email);

        $removal = new EventDeregistration;
        $removal->registration_id = (string) Str::uuid7();
        $removal->event()->associate($event);
        $removal->user()->associate($target);
        $removal->removedBy()->associate($owner);
        $removal->removal_kind = 'host';
        $removal->refund_policy = 'full_refund';
        $removal->refund_status = 'awaiting_payment_check';
        $removal->save();

        DB::table('sessions')->insert([
            'id' => 'purge-test-session',
            'user_id' => $owner->id,
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $owner->email,
            'token' => 'test-token',
            'created_at' => now(),
        ]);

        $this->artisan('trivia:purge-users', ['--dry-run' => true])
            ->expectsOutputToContain('event_deregistrations')
            ->assertSuccessful();
        $this->assertDatabaseHas('event_deregistrations', ['id' => $removal->id]);
        $this->artisan('trivia:purge-users')
            ->expectsConfirmation('Permanently delete every listed record?', 'yes')
            ->assertSuccessful();

        foreach (['users', 'trivia_events', 'event_hosts', 'host_invitations', 'audit_entries', 'sessions', 'password_reset_tokens', 'event_deregistrations'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('jobs', 0);
        $newOwner = User::factory()->create();
        $this->assertNotSame($owner->id, $newOwner->id);
        $this->assertFalse($newOwner->fresh()->is_system_owner);
    }

    public function test_production_purge_requires_maintenance_mode(): void
    {
        User::factory()->create();
        $this->app->instance('env', 'production');

        $this->artisan('trivia:purge-users')->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }
}
