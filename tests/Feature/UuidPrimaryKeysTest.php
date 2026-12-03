<?php

namespace Tests\Feature;

use App\Domain\Events\ManageHosts;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class UuidPrimaryKeysTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_domain_keys_and_relationships_are_uuids(): void
    {
        $owner = User::factory()->owner()->create();
        $target = User::factory()->create();
        $manager = app(ManageHosts::class);
        $event = $manager->create($owner, 'UUID event');
        $invitation = $manager->invite($owner, $event, $target->email);
        $manager->respond($target, $invitation, true);

        foreach ([$owner->id, $target->id, $event->id, $invitation->id] as $id) {
            $this->assertIsString($id);
            $this->assertTrue(Str::isUuid($id));
            $this->assertSame('4', $id[14]);
        }

        $this->assertSame($owner->id, $event->fresh()->created_by);
        $this->assertSame($event->id, $invitation->fresh()->trivia_event_id);
        $this->assertSame($owner->id, $invitation->fresh()->invited_by);
        $this->assertDatabaseHas('event_hosts', ['trivia_event_id' => $event->id, 'user_id' => $target->id]);

        $entry = DB::table('audit_entries')->where('action', 'host.accepted')->first();
        $this->assertTrue(Str::isUuid($entry->id));
        $this->assertSame($target->id, $entry->actor_id);
        $this->assertSame($target->id, $entry->subject_user_id);
        $this->assertSame($event->id, $entry->trivia_event_id);
        $this->assertSame($invitation->id, $entry->invitation_id);
        $this->assertSame('string', $owner->getKeyType());
        $this->assertFalse($owner->getIncrementing());
    }

    public function test_routes_reject_numeric_identifiers_and_enforce_event_membership(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create();
        $owner = User::factory()->owner()->create();
        $outsider = User::factory()->create();

        $this->actingAs($owner)->get('/events/1')->assertNotFound();
        $this->patch('/system/users/1', ['can_create_events' => true])->assertNotFound();
        $this->post('/invitations/1/accept')->assertNotFound();
        $this->get(route('events.show', $event))->assertOk();
        $this->actingAs($outsider)->get(route('events.show', $event))->assertForbidden();
        $this->actingAs($event->creator)->get(route('events.show', $event))->assertOk();
    }

    public function test_numeric_channel_identifiers_are_rejected(): void
    {
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-events.1.hosts',
        ])->assertForbidden();
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-users.1',
        ])->assertForbidden();
    }
}
