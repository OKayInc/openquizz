<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ParticipantInvitationSignupTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_account_returns_to_the_private_invitation_after_email_verification(): void
    {
        $this->withoutVite();
        Notification::fake();
        $event = TriviaEvent::factory()->create([
            'state' => EventState::Scheduled,
            'visibility' => EventVisibility::InvitationOnly,
            'scheduled_at' => '2027-07-15 18:30:00',
            'timezone' => 'Europe/Paris',
        ])->fresh();
        $email = 'first-time@example.test';
        $invitation = app(ManageParticipantInvitations::class)->issue($event->creator, $event, $email);
        $url = $invitation->reviewUrl();

        $this->get($url)->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSee(route('register'));
        $this->post(route('register.store'), [
            'name' => 'First-time contestant',
            'email' => $email,
            'password' => 'a-long-password',
            'password_confirmation' => 'a-long-password',
            'timezone' => 'America/Toronto',
        ])->assertRedirect(route('verification.notice'));
        $user = User::where('email', $email)->sole();
        $verification = Notification::sent($user, VerifyEmail::class)->sole();
        $this->get($verification->toMail($user)->actionUrl)->assertRedirect($url);
        $this->get($url)->assertOk()->assertSeeText($event->name)->assertSeeText('2027-07-15 14:30 America/Toronto');
        $this->assertDatabaseCount('event_registrations', 0);
        $this->post($url)->assertRedirect(route('participants.lobby', $event));
        $this->assertDatabaseHas('event_registrations', ['trivia_event_id' => $event->id, 'user_id' => $user->id]);
    }

    public function test_an_existing_invitee_returns_to_the_signed_link_after_choosing_a_time_zone(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled, 'visibility' => EventVisibility::InvitationOnly])->fresh();
        $user = User::factory()->create(['timezone' => null]);
        $invitation = app(ManageParticipantInvitations::class)->issue($event->creator, $event, $user->email);
        $url = $invitation->reviewUrl();

        $this->actingAs($user)->get($url)->assertRedirect(route('timezone.edit'));
        $this->put(route('timezone.update'), ['timezone' => 'America/Toronto'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSeeText($event->name);
        $this->assertDatabaseCount('event_registrations', 0);
    }
}
