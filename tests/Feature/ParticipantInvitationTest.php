<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Events\ManageHosts;
use App\Domain\Participants\ParticipationMode;
use App\Models\ParticipantInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use App\Notifications\ParticipantInvited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class ParticipantInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
    }

    private function event(array $settings = []): TriviaEvent
    {
        return TriviaEvent::factory()->create(array_replace([
            'state' => EventState::Scheduled,
            'published_at' => now(),
            'visibility' => EventVisibility::InvitationOnly,
        ], $settings))->refresh();
    }

    private function invite(TriviaEvent $event, string $email, ?User $host = null): ParticipantInvitation
    {
        $this->actingAs($host ?? $event->creator)
            ->post(route('events.participant-invitations.store', $event), ['email' => $email])
            ->assertSessionHasNoErrors()->assertRedirect();

        return $event->participantInvitations()->where('email', strtolower($email))->where('status', 'pending')->sole();
    }

    public function test_invitation_by_email_to_a_future_account_requires_verification_password_and_explicit_acceptance(): void
    {
        $event = $this->event([
            'name' => 'Private trivia night',
            'id' => '2c10ab76-b913-467b-bebd-9b0c6ea8acfa',
            'scheduled_at' => '2027-07-15 18:30:00', 'timezone' => 'Europe/Paris',
            'password_hash' => Hash::make('event-secret'),
        ]);
        $email = 'future@example.test';
        $invitation = $this->invite($event, strtoupper($email));
        $url = $invitation->reviewUrl();
        $this->assertTrue(Str::isUuid($invitation->id, 7));
        Notification::assertSentOnDemand(ParticipantInvited::class, fn ($message, $channels, $recipient) => $recipient->routes['mail'] === $email
            && $message->toMail($recipient)->actionUrl === $url);
        $this->post(route('logout'));
        $this->get(route('participants.index'))->assertDontSeeText($event->name);
        $this->get($url)->assertRedirect(route('login'))->assertSessionHas('url.intended', $url);

        $target = User::factory()->unverified()->create(['email' => $email, 'timezone' => 'America/Vancouver']);
        $this->actingAs($target)->get($url)->assertRedirect(route('verification.notice'));
        $this->post($url, ['password' => 'event-secret'])->assertRedirect(route('verification.notice'));
        $target->markEmailAsVerified();
        $this->actingAs($target->fresh())->get($url)->assertOk()->assertSeeText($event->name)
            ->assertSeeText('2027-07-15 11:30 America/Vancouver')->assertDontSee($event->password_hash);
        $this->post(route('participants.store', $event), ['password' => 'event-secret'])->assertNotFound();
        $this->get(route('events.show', $event))->assertForbidden();
        $this->post($url, ['password' => 'incorrect'])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('event_registrations', 0);
        $this->assertTrue($invitation->fresh()->isPending());

        $this->post($url, ['password' => 'event-secret'])->assertRedirect(route('participants.form', $event));
        $registration = $event->registrations()->sole();
        $this->assertTrue(Str::isUuid($registration->id, 7));
        $this->assertSame($target->id, $registration->user_id);
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->get(route('participants.form', $event))->assertOk()->assertSeeText('Withdraw registration');
        $this->delete(route('participants.destroy', $event), ['confirm_withdrawal' => 1, 'registration_id' => $registration->id])->assertRedirect();
        $this->post($url, ['password' => 'event-secret'])->assertStatus(410);
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_event_scoped_managers_can_revoke_and_reissue_without_reviving_an_old_link(): void
    {
        $event = $this->event();
        $other = $this->event();
        $cohost = User::factory()->create();
        $target = User::factory()->create();
        $event->hosts()->attach($cohost);
        $this->actingAs($other->creator)->post(route('events.participant-invitations.store', $event), ['email' => $target->email])
            ->assertForbidden();
        $invitation = $this->invite($event, $target->email, $cohost);
        $oldUrl = $invitation->reviewUrl();
        $same = $this->invite($event, $target->email);
        $this->assertTrue($invitation->is($same));
        Notification::assertCount(1);
        $this->get(route('events.show', $event))->assertOk()->assertSeeText($target->email);
        $this->actingAs($other->creator)->delete(route('events.participant-invitations.destroy', [$other, $invitation]))->assertNotFound();
        $this->delete(route('events.participant-invitations.destroy', [$event, $invitation]))->assertForbidden();
        $this->actingAs($cohost)->delete(route('events.participant-invitations.destroy', [$event, $invitation]))->assertRedirect();
        $this->assertSame('revoked', $invitation->fresh()->status);
        $new = $this->invite($event, $target->email);
        $this->assertFalse($invitation->is($new));
        Notification::assertCount(2);
        $this->actingAs($target)->get($oldUrl)->assertStatus(410);
        $this->post($oldUrl)->assertStatus(410);
        $this->post($new->reviewUrl())->assertRedirect(route('participants.form', $event));
        $this->assertDatabaseCount('event_registrations', 1);
    }

    public function test_an_owner_who_has_never_hosted_the_public_event_can_accept_as_a_contestant(): void
    {
        $event = $this->event(['visibility' => EventVisibility::Public]);
        $owner = User::factory()->owner()->create();
        $invitation = $this->invite($event, $owner->email);
        $this->actingAs($owner)->get($invitation->reviewUrl())->assertOk();
        $this->post($invitation->reviewUrl())->assertRedirect(route('participants.form', $event));
        $this->assertSame($owner->id, $event->registrations()->sole()->user_id);
        $this->assertFalse($event->hosts()->whereKey($owner->id)->exists());
    }

    public function test_public_signup_fulfills_a_pending_invitation_and_withdrawal_keeps_it_consumed(): void
    {
        $event = $this->event(['visibility' => EventVisibility::Public]);
        $user = User::factory()->create();
        $invitation = $this->invite($event, $user->email);
        $this->actingAs($user)->post(route('participants.store', $event))->assertRedirect(route('participants.form', $event));
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->delete(route('participants.destroy', $event), [
            'confirm_withdrawal' => 1, 'registration_id' => $event->registrations()->sole()->id,
        ])->assertRedirect();
        $this->post($invitation->reviewUrl())->assertStatus(410);
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_signed_link_is_bound_to_recipient_and_expires_at_the_saved_deadline(): void
    {
        $this->freezeSecond();
        $event = $this->event();
        $target = User::factory()->create();
        $invitation = $this->invite($event, $target->email);
        $this->assertTrue($invitation->expires_at->equalTo(now()->addDays(7)));
        $url = $invitation->reviewUrl();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden()->assertDontSeeText($event->name);
        $this->post($url, ['email' => $target->email])->assertForbidden();
        $this->actingAs($target)->get(route('participant-invitations.show', $invitation))->assertForbidden();
        $this->post(route('participant-invitations.accept', $invitation))->assertForbidden();
        $this->travelTo($invitation->expires_at->subSecond());
        $this->get($url)->assertOk();
        $this->travelTo($invitation->expires_at);
        $this->post($url)->assertStatus(410);
        $this->travel(1)->seconds();
        $this->get($url)->assertForbidden();
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_pending_invitation_cannot_outlive_inviter_authority_or_the_publication(): void
    {
        $event = $this->event();
        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $fromCohost = $this->invite($event, $first->email, $cohost);
        $fromCreator = $this->invite($event, $second->email);
        $this->delete(route('events.hosts.remove', [$event, $cohost]))->assertRedirect();
        $this->assertSame('revoked', $fromCohost->fresh()->status);
        $this->assertTrue($fromCreator->fresh()->isPending());
        $event->hosts()->attach($cohost);
        $this->actingAs($first)->post($fromCohost->reviewUrl())->assertStatus(410);
        $this->actingAs($event->creator)->patch(route('events.publication.change', $event), ['action' => 'return_to_draft'])->assertRedirect();
        $this->assertSame('revoked', $fromCreator->fresh()->status);
        $this->actingAs($second)->post($fromCreator->reviewUrl())->assertStatus(410);
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_an_invitation_does_not_override_paid_team_closed_or_host_ineligibility_rules(): void
    {
        $target = User::factory()->create();
        foreach ([['payment_required' => true], ['participation_mode' => ParticipationMode::Team], ['state' => EventState::Cancelled]] as $change) {
            $event = $this->event();
            $invitation = $this->invite($event, $target->email);
            $event->forceFill($change)->save();
            $this->actingAs($target)->post($invitation->reviewUrl())->assertStatus(410);
        }

        $event = $this->event();
        $invitation = $this->invite($event, $target->email);
        $hosts = app(ManageHosts::class);
        $hostInvitation = $hosts->invite($event->creator, $event, $target->email);
        $hosts->respond($target, $hostInvitation, true);
        $this->actingAs($target)->post($invitation->reviewUrl())->assertForbidden();
        $hosts->remove($event->creator, $event, $target);
        $this->post($invitation->reviewUrl())->assertForbidden();
        $this->assertDatabaseCount('event_registrations', 0);
    }
}
