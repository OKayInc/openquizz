<?php

namespace Tests\Feature;

use App\Models\TriviaEvent;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class EventAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_cohosting_one_event_does_not_grant_access_to_another_hosts_events(): void
    {
        $this->seed(FoundationSeeder::class);
        $a = User::where('email', 'host-a@trivia.test')->firstOrFail();
        $b = User::where('email', 'host-b@trivia.test')->firstOrFail();
        $shared = TriviaEvent::where('name', 'M0 shared event')->firstOrFail();
        $private = TriviaEvent::where('name', 'M0 host B event')->firstOrFail();
        $this->assertTrue($a->can('manage', $shared));
        $this->assertTrue($b->can('manage', $shared));
        $this->assertTrue($b->can('manage', $private));
        $this->assertFalse($a->can('manage', $private));
        $this->assertTrue($a->can('inviteHost', $shared));
        $this->assertFalse($a->can('inviteHost', $private));
    }

    public function test_owner_has_system_access_and_participants_cannot_manage_events(): void
    {
        $event = TriviaEvent::factory()->create();
        $owner = User::factory()->owner()->create();
        $player = User::factory()->create();
        $this->assertTrue($owner->can('manage', $event));
        $this->assertTrue($owner->can('access-system'));
        $this->assertFalse($player->can('manage', $event));
        $this->assertFalse($event->creator->can('access-system'));
        $this->assertFalse(Gate::forUser(null)->allows('manage', $event));
    }

    public function test_owner_privilege_and_event_state_cannot_be_mass_assigned(): void
    {
        $user = User::factory()->create();
        $user->update(['is_system_owner' => true]);
        $this->assertFalse($user->refresh()->is_system_owner);
        $event = TriviaEvent::factory()->create();
        $event->update(['state' => 'live']);
        $this->assertSame('draft', $event->refresh()->state->value);
    }

    public function test_revoked_membership_takes_effect_even_if_relation_was_loaded(): void
    {
        $event = TriviaEvent::factory()->create();
        $user = $event->creator;
        $event->load('hosts');
        $event->hosts()->detach($user);
        $this->assertFalse($user->can('manage', $event));
    }

    public function test_database_prevents_duplicate_host_memberships(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->expectException(QueryException::class);
        $event->hosts()->attach($event->created_by);
    }

    public function test_private_broadcast_channels_are_authorized_per_event_and_user(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-app']);
        $event = TriviaEvent::factory()->create();
        $outsider = User::factory()->create();
        $input = ['socket_id' => '123.456', 'channel_name' => 'private-events.'.$event->id.'.hosts'];
        $this->postJson('/broadcasting/auth', $input)->assertForbidden();
        $this->actingAs($event->creator)->postJson('/broadcasting/auth', $input)->assertOk()->assertJsonStructure(['auth']);
        $this->actingAs($outsider)->postJson('/broadcasting/auth', $input)->assertForbidden();
        $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-users.'.$event->created_by])->assertForbidden();
        $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-users.'.$outsider->id])->assertOk();
    }
}
