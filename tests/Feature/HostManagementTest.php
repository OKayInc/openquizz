<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Models\HostInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use App\Notifications\HostInvited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class HostManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_controls_creation_eligibility_and_creator_is_attached(): void
    {
        $user = User::factory()->create();
        $owner = User::factory()->owner()->create();
        $this->actingAs($user)->post('/events', ['name' => 'Event A'])->assertForbidden();
        $this->patch('/system/users/'.$user->id, ['can_create_events' => true])->assertForbidden();
        $this->actingAs($owner)->patch('/system/users/'.$user->id, ['can_create_events' => true, 'is_system_owner' => true])->assertRedirect();
        $this->assertFalse($user->fresh()->is_system_owner);
        $this->actingAs($user->fresh())->post('/events', ['name' => 'Event A', 'state' => 'live'])->assertRedirect();
        $event = TriviaEvent::sole();
        $this->assertSame($user->id, $event->created_by);
        $this->assertSame('draft', $event->state->value);
        $this->assertTrue($event->hosts()->whereKey($user->id)->exists());
        $this->actingAs($owner)->patch('/system/users/'.$user->id, ['can_create_events' => false])->assertRedirect();
        $this->assertTrue($user->fresh()->can('manage', $event));
    }

    public function test_invitation_acceptance_and_event_isolation(): void
    {
        $this->withoutVite();
        Notification::fake();
        $a = User::factory()->create();
        $b = User::factory()->create();
        $outsider = User::factory()->create();
        $shared = TriviaEvent::factory()->create(['created_by' => $a->id, 'name' => 'Shared event']);
        $private = TriviaEvent::factory()->create(['created_by' => $b->id, 'name' => 'Private B event']);
        $this->actingAs($a)->post(route('events.invite', $shared), ['email' => $b->email])->assertRedirect();
        Notification::assertSentOnDemand(HostInvited::class);
        $invitation = HostInvitation::sole();
        $this->assertFalse($b->can('manage', $shared));
        $this->actingAs($outsider)->post(route('invitations.accept', $invitation))->assertForbidden();
        $this->actingAs($b)->post(route('invitations.accept', $invitation))->assertRedirect(route('events.show', $shared));
        $this->assertTrue($b->can('manage', $shared));
        $this->assertFalse($b->fresh()->can_create_events);
        $this->get(route('events.show', $shared))->assertOk();
        $this->actingAs($a)->get('/dashboard')->assertOk()->assertSee('Shared event')->assertDontSee('Private B event');
        $this->get(route('events.show', $private))->assertForbidden();
        $this->patch(route('events.update', $private), ['name' => 'Hijacked'])->assertForbidden();
        $this->post(route('events.invite', $private), ['email' => $outsider->email])->assertForbidden();
        $this->delete(route('events.hosts.remove', [$shared, $b]))->assertRedirect();
        $this->actingAs($b)->get(route('events.show', $shared))->assertForbidden();
        $this->get(route('events.show', $private))->assertOk();
    }

    public function test_participant_must_withdraw_before_accepting_a_cohost_invitation_for_the_same_event(): void
    {
        Notification::fake();
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled, 'published_at' => now()]);
        $otherEvent = TriviaEvent::factory()->create();
        $player = User::factory()->create();

        $this->actingAs($event->creator)->post(route('events.invite', $event), ['email' => $player->email])->assertRedirect();
        $invitation = $event->invitations()->sole();
        $this->actingAs($player)->post(route('participants.store', $event))->assertRedirect();
        $this->post(route('invitations.accept', $invitation))->assertSessionHasErrors('invitation');
        $this->assertTrue($invitation->fresh()->isPending());
        $this->assertFalse($player->can('manage', $event));
        $this->assertDatabaseHas('event_registrations', ['trivia_event_id' => $event->id, 'user_id' => $player->id]);

        $this->actingAs($otherEvent->creator)->post(route('events.invite', $otherEvent), ['email' => $player->email])->assertRedirect();
        $this->actingAs($player)->post(route('invitations.accept', $otherEvent->invitations()->sole()))->assertRedirect(route('events.show', $otherEvent));
        $this->assertTrue($player->can('manage', $otherEvent));

        $this->post(route('invitations.decline', $invitation))->assertRedirect(route('dashboard'));
        $this->assertSame('declined', $invitation->fresh()->status);
        $this->actingAs($event->creator)->post(route('events.invite', $event), ['email' => $player->email])->assertRedirect();
        $this->actingAs($player)->delete(route('participants.destroy', $event), ['confirm_withdrawal' => 1])->assertRedirect();
        $this->post(route('invitations.accept', $invitation))->assertRedirect(route('events.show', $event));
        $this->assertTrue($player->can('manage', $event));
    }

    public function test_invitation_cannot_be_accepted_if_expired_cancelled_or_unverified(): void
    {
        Notification::fake();
        $event = TriviaEvent::factory()->create();
        $target = User::factory()->unverified()->create();
        $this->actingAs($event->creator)->post(route('events.invite', $event), ['email' => $target->email]);
        $invitation = HostInvitation::sole();
        $this->actingAs($target)->post(route('invitations.accept', $invitation))->assertRedirect(route('verification.notice'));
        $target->markEmailAsVerified();
        $invitation->update(['expires_at' => now()->subSecond()]);
        $this->actingAs($target->fresh())->post(route('invitations.accept', $invitation))->assertSessionHasErrors('invitation');
        $this->actingAs($event->creator)->post(route('events.invite', $event), ['email' => $target->email])->assertRedirect();
        $this->assertDatabaseCount('host_invitations', 1);
        $this->delete(route('events.invitations.cancel', [$event, $invitation]))->assertRedirect();
        $this->actingAs($target)->post(route('invitations.accept', $invitation))->assertSessionHasErrors('invitation');
        $this->assertFalse($target->can('manage', $event));
    }

    public function test_cross_event_cancellation_and_last_host_removal_are_rejected(): void
    {
        Notification::fake();
        $a = User::factory()->create();
        $event = TriviaEvent::factory()->create(['created_by' => $a->id]);
        $other = TriviaEvent::factory()->create(['created_by' => $a->id]);
        $this->actingAs($a)->post(route('events.invite', $other), ['email' => 'new@example.test']);
        $invitation = HostInvitation::sole();
        $this->delete(route('events.invitations.cancel', [$event, $invitation]))->assertNotFound();
        $this->delete(route('events.hosts.remove', [$event, $a]))->assertSessionHasErrors('host');
        $this->assertTrue($a->can('manage', $event));
    }

    public function test_revoked_host_cannot_leave_active_invitations(): void
    {
        Notification::fake();
        $event = TriviaEvent::factory()->create();
        $cohost = User::factory()->create();
        $target = User::factory()->create();
        $event->hosts()->attach($cohost);
        $this->actingAs($cohost)->post(route('events.invite', $event), ['email' => $target->email])->assertRedirect();
        $invitation = HostInvitation::sole();
        $this->actingAs($event->creator)->delete(route('events.hosts.remove', [$event, $cohost]))->assertRedirect();
        $this->assertSame('cancelled', $invitation->fresh()->status);
        $this->actingAs($target)->post(route('invitations.accept', $invitation))->assertSessionHasErrors('invitation');
    }
}
