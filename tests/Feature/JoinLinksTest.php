<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Events\ParticipantLobbyChanged;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class JoinLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([ParticipantLobbyChanged::class]);
        Notification::fake();
    }

    private function scheduled(array $attributes = []): TriviaEvent
    {
        return TriviaEvent::factory()->create(array_replace([
            'state' => EventState::Scheduled,
            'published_at' => now(),
        ], $attributes))->fresh();
    }

    public function test_shared_event_entry_requires_sign_in_and_get_does_not_register_or_check_in(): void
    {
        $event = $this->scheduled(['check_in_open' => true]);
        $entry = route('participants.entry', $event);
        $this->get($entry)->assertRedirect(route('login'))->assertSessionHas('url.intended', $entry);
        $participant = User::factory()->create();
        $this->actingAs($participant)->get($entry)->assertRedirect(route('participants.form', $event));
        $this->get(route('participants.form', $event))->assertOk();
        $this->assertDatabaseCount('event_registrations', 0);
        $this->post(route('participants.store', $event))->assertSessionHasNoErrors()->assertRedirect();
        $registration = $event->registrations()->sole();
        $this->get($entry)->assertRedirect(route('participants.lobby', $event));
        $this->get(route('participants.lobby', $event))->assertOk();
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertDatabaseCount('event_registrations', 1);
    }

    public function test_private_shared_entry_reveals_no_event_metadata_and_only_uses_the_signed_invitation_for_the_current_email(): void
    {
        $event = $this->scheduled(['visibility' => EventVisibility::InvitationOnly, 'name' => 'Private dinner trivia']);
        $recipient = User::factory()->create();
        $outsider = User::factory()->create();
        $invitation = app(ManageParticipantInvitations::class)->issue($event->creator, $event, $recipient->email);
        $entry = route('participants.entry', $event);

        $this->actingAs($outsider)->get($entry)->assertOk()->assertSeeText('An invitation is required')
            ->assertDontSeeText($event->name)->assertDontSeeText($recipient->email);
        $this->post(route('participants.store', $event), ['invited' => true])->assertNotFound();
        $this->actingAs($recipient)->get($entry)->assertRedirect($invitation->reviewUrl());
        $this->get($invitation->reviewUrl())->assertOk();
        $this->assertDatabaseCount('event_registrations', 0);
        app(ManageParticipantInvitations::class)->revoke($event->creator, $event, $invitation);
        $this->get($entry)->assertOk()->assertSeeText('An invitation is required')->assertDontSeeText($event->name);
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_team_link_survives_signup_verification_and_password_admission_but_joining_remains_explicit(): void
    {
        $event = $this->scheduled([
            'participation_mode' => ParticipationMode::Team,
            'password_hash' => Hash::make('team-event-password'),
            'check_in_open' => true,
        ]);
        $team = app(ManageTeams::class)->create($event->creator, $event, 'Fresh account team');
        $url = $team->joinUrl();
        $this->get($url)->assertRedirect(route('login'))->assertSessionHas('url.intended', $url);
        $this->post(route('register.store'), [
            'name' => 'New team member', 'email' => 'new-member@example.test',
            'password' => 'a-new-member-password', 'password_confirmation' => 'a-new-member-password',
            'timezone' => 'America/Toronto',
        ])->assertRedirect(route('verification.notice'));
        $participant = User::where('email', 'new-member@example.test')->sole();
        $verification = Notification::sent($participant, VerifyEmail::class)->sole();
        $this->get($verification->toMail($participant)->actionUrl)->assertRedirect($url);
        $this->get($url)->assertRedirect(route('participants.form', $event));
        $this->get(route('participants.form', $event))->assertOk()->assertSeeText('Event password');
        $this->post(route('participants.store', $event), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('event_registrations', 0);
        $this->post(route('participants.store', $event), ['password' => 'team-event-password'])->assertSessionHasNoErrors()->assertRedirect($url);
        $registration = $event->registrations()->sole();
        $this->assertNull($registration->event_team_id);
        $this->get($url)->assertOk()->assertSeeText($team->name);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->post(route('participants.teams.join', $event), ['token' => $team->join_token, 'registration_id' => $registration->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertDatabaseCount('event_registrations', 1);
    }

    public function test_existing_account_returns_to_the_team_link_after_choosing_its_timezone(): void
    {
        $event = $this->scheduled(['participation_mode' => ParticipationMode::Team]);
        $team = app(ManageTeams::class)->create($event->creator, $event, 'Timezone team');
        $participant = User::factory()->create(['timezone' => null]);
        $url = $team->joinUrl();
        $this->actingAs($participant)->get($url)->assertRedirect(route('timezone.edit'));
        $this->put(route('timezone.update'), ['timezone' => 'America/Toronto'])->assertRedirect($url);
        $this->get($url)->assertRedirect(route('participants.form', $event));
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_private_team_link_does_not_replace_an_email_invitation_and_invitation_acceptance_preserves_team_review(): void
    {
        $event = $this->scheduled([
            'participation_mode' => ParticipationMode::Team,
            'visibility' => EventVisibility::InvitationOnly,
            'name' => 'Secret team event',
            'password_hash' => Hash::make('private-team-password'),
        ]);
        $team = app(ManageTeams::class)->create($event->creator, $event, 'Secret team name');
        $participant = User::factory()->create();
        $url = $team->joinUrl();
        $this->actingAs($participant)->get($url)->assertOk()->assertSeeText('An invitation is required');
        $this->get(route('participants.entry', $event))->assertOk()->assertSeeText('An invitation is required')
            ->assertDontSeeText($event->name)->assertDontSeeText($team->name)->assertDontSee($team->join_token);
        $this->postJson(route('participants.teams.join', $event), ['token' => $team->join_token, 'registration_id' => '23defca2-f49b-40ab-a03b-12fc334029b0'])->assertNotFound();
        $this->post(route('participants.store', $event), ['password' => 'private-team-password'])->assertNotFound();
        $this->assertDatabaseCount('event_registrations', 0);

        $invitation = app(ManageParticipantInvitations::class)->issue($event->creator, $event, $participant->email);
        $this->get(route('participants.entry', $event))->assertRedirect($invitation->reviewUrl());
        $this->post($invitation->reviewUrl(), ['password' => 'private-team-password'])->assertSessionHasNoErrors()->assertRedirect($url);
        $registration = $event->registrations()->sole();
        $this->assertNull($registration->event_team_id);
        $this->get($url)->assertOk()->assertSeeText($team->name);
        $this->post(route('participants.teams.join', $event), ['token' => $team->join_token, 'registration_id' => $registration->id])->assertSessionHasNoErrors();
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertSame('accepted', $invitation->fresh()->status);
    }

    public function test_team_links_are_event_scoped_revocable_and_cannot_change_membership_on_get(): void
    {
        $event = $this->scheduled(['participation_mode' => ParticipationMode::Team]);
        $other = $this->scheduled(['participation_mode' => ParticipationMode::Team]);
        $teams = app(ManageTeams::class);
        $team = $teams->create($event->creator, $event, 'One team');
        $otherTeam = $teams->create($event->creator, $event, 'Second team');
        $participant = User::factory()->create();
        $this->actingAs($participant)->post(route('participants.store', $event))->assertSessionHasNoErrors();
        $registration = $event->registrations()->sole();
        $teams->join($participant, $event, $team->join_token);
        $this->get($otherTeam->joinUrl())->assertOk();
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->postJson(route('participants.teams.join', $event), ['token' => $otherTeam->join_token, 'registration_id' => $registration->id])->assertUnprocessable();
        $this->get(route('participants.teams.link', ['event' => $other, 'token' => $team->join_token]))->assertNotFound();
        $this->get(route('participants.teams.link', ['event' => $event, 'token' => str_repeat('0', 64)]))->assertNotFound();
        $oldUrl = $team->joinUrl();
        $oldToken = $team->join_token;
        $teams->rotateLink($participant, $event, $team);
        $this->get($oldUrl)->assertNotFound();
        $this->postJson(route('participants.teams.join', $event), ['token' => $oldToken, 'registration_id' => $registration->id])->assertNotFound();
        $this->get($team->fresh()->joinUrl())->assertOk();
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertNull($registration->fresh()->checked_in_at);
    }
}
