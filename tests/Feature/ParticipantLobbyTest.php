<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Identity\AuditLog;
use App\Domain\Participants\ManageParticipantInvitations;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Events\ParticipantLobbyChanged;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ParticipantLobbyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([ParticipantLobbyChanged::class]);
    }

    private function scheduled(array $attributes = []): TriviaEvent
    {
        return TriviaEvent::factory()->create(array_replace([
            'state' => EventState::Scheduled,
            'published_at' => now(),
        ], $attributes))->fresh();
    }

    private function register(TriviaEvent $event, User $user): EventRegistration
    {
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($user);
        $registration->save();

        return $registration;
    }

    public function test_lobby_and_snapshot_show_only_own_team_and_viewer_local_time_without_game_or_account_secrets(): void
    {
        $event = $this->scheduled([
            'visibility' => EventVisibility::InvitationOnly,
            'participation_mode' => ParticipationMode::Team,
            'scheduled_at' => '2027-07-15 18:00:00',
            'timezone' => 'Europe/Paris',
            'check_in_open' => true,
        ]);
        $participant = User::factory()->create(['name' => 'Local contestant', 'timezone' => 'America/Vancouver']);
        $teammate = User::factory()->create(['name' => 'Own teammate']);
        $opponent = User::factory()->create(['name' => 'Private opponent name']);
        $registration = $this->register($event, $participant);
        $this->register($event, $teammate);
        $this->register($event, $opponent);
        $teams = app(ManageTeams::class);
        $ownTeam = $teams->create($participant, $event, 'Our team');
        $teams->join($teammate, $event, $ownTeam->join_token);
        $otherTeam = $teams->create($opponent, $event, 'Private opponent team');
        $question = new TriviaQuestion;
        $question->forceFill([
            'trivia_event_id' => $event->id, 'prompt' => 'Hidden host question',
            'answer_type' => 'text', 'exact_answer' => 'Hidden correct answer', 'position' => 1,
        ])->save();

        $this->actingAs($participant);
        $page = $this->get(route('participants.lobby', $event))->assertOk()
            ->assertSeeText('Our team')->assertSeeText('Own teammate')
            ->assertSeeText('2027-07-15 11:00 America/Vancouver');
        $state = $this->getJson(route('participants.lobby.snapshot', $event))->assertOk()
            ->assertJsonPath('event.id', $event->id)
            ->assertJsonPath('event.participation_mode', 'team')
            ->assertJsonPath('event.start_label', '2027-07-15 11:00 America/Vancouver (UTC-07:00)')
            ->assertJsonPath('registration.id', $registration->id)
            ->assertJsonPath('team.id', $ownTeam->id)
            ->assertJsonPath('can.check_in', true);
        $this->assertEqualsCanonicalizing(['Local contestant', 'Own teammate'], array_column($state->json('team.members'), 'name'));
        $this->assertEqualsCanonicalizing(['id', 'name', 'state', 'start_label', 'participation_mode', 'check_in_open'], array_keys($state->json('event')));
        $this->assertEqualsCanonicalizing(['id', 'checked_in_at', 'checked_in_label'], array_keys($state->json('registration')));
        foreach ([$page, $state] as $response) {
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
            foreach ([$opponent->name, $opponent->email, $otherTeam->name, $otherTeam->join_token,
                $event->creator->email, $participant->email, $teammate->email,
                $question->prompt, $question->exact_answer, $participant->password] as $secret) {
                $response->assertDontSee($secret, escape: false);
            }
        }
    }

    public function test_snapshot_refetches_registration_check_in_and_team_state_after_changes(): void
    {
        $event = $this->scheduled(['check_in_open' => true]);
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $url = route('participants.lobby.snapshot', $event);
        $this->actingAs($participant)->getJson($url)->assertOk()
            ->assertJsonPath('registration.checked_in_at', null)->assertJsonPath('can.check_in', true);
        $this->post(route('participants.check-in', $event), [
            'registration_id' => $registration->id, 'confirm_check_in' => 1, 'expected_team_id' => null,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('registration.checked_in_at', $registration->fresh()->checked_in_at->toIso8601String())
            ->assertJsonPath('can.check_in', false);
        $this->actingAs($event->creator)->patch(route('events.registrations.check-in', [$event, $registration]), ['present' => false])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($participant)->getJson($url)->assertOk()
            ->assertJsonPath('registration.checked_in_at', null)->assertJsonPath('can.check_in', true);
    }

    public function test_lobby_requires_current_eligible_verified_registration_and_does_not_admit_pending_invitees(): void
    {
        $event = $this->scheduled(['visibility' => EventVisibility::InvitationOnly]);
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $invited = User::factory()->create();
        app(ManageParticipantInvitations::class)->issue($event->creator, $event, $invited->email);
        $url = route('participants.lobby.snapshot', $event);

        $this->getJson($url)->assertUnauthorized();
        $this->get(route('participants.lobby', $event))->assertRedirect(route('login'));
        $this->actingAs($invited)->getJson($url)->assertNotFound();
        $this->actingAs(User::factory()->owner()->create())->getJson($url)->assertNotFound();
        $this->actingAs($participant)->getJson($url)->assertOk();
        $participant->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($participant->fresh())->getJson($url)->assertForbidden();
        $participant->markEmailAsVerified();
        $this->actingAs($participant->fresh())->getJson($url)->assertOk();
        AuditLog::record('host.removed', $event->creator, $event, $participant);
        $this->getJson($url)->assertForbidden();
        $this->assertDatabaseHas('event_registrations', ['id' => $registration->id]);
    }

    public function test_closed_event_status_is_visible_to_existing_participants_but_draft_is_not(): void
    {
        $event = $this->scheduled(['check_in_open' => true]);
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $registration->forceFill(['checked_in_at' => now(), 'checked_in_by' => $participant->id])->save();
        $url = route('participants.lobby.snapshot', $event);
        $this->actingAs($participant);
        foreach ([EventState::Live, EventState::Paused, EventState::Cancelled, EventState::Completed] as $state) {
            $event->forceFill(['state' => $state])->save();
            $this->getJson($url)->assertOk()->assertJsonPath('event.state', $state->value)
                ->assertJsonPath('can.check_in', false)->assertJsonPath('can.change_team', false);
            $this->assertNotNull($registration->fresh()->checked_in_at);
        }
        $event->forceFill(['state' => EventState::Draft])->save();
        $this->getJson($url)->assertNotFound();
    }

    public function test_withdrawal_revokes_snapshot_and_channel_access_immediately_and_old_session_restores_no_membership(): void
    {
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $channel = ['socket_id' => '123.456', 'channel_name' => 'private-events.'.$event->id.'.participants'];
        $url = route('participants.lobby.snapshot', $event);
        $this->actingAs($participant)->getJson($url)->assertOk();
        $this->postJson('/broadcasting/auth', $channel)->assertOk()->assertJsonStructure(['auth']);
        $this->delete(route('participants.destroy', $event), [
            'registration_id' => $registration->id, 'confirm_withdrawal' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->getJson($url)->assertNotFound();
        $this->postJson('/broadcasting/auth', $channel)->assertForbidden();
        $this->get(route('participants.lobby', $event))->assertNotFound();
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_participant_channel_is_event_scoped_and_rechecks_verified_identity_and_host_history(): void
    {
        $event = $this->scheduled(['id' => '2c10ab76-b913-467b-bebd-9b0c6ea8acfa']);
        $other = $this->scheduled();
        $participant = User::factory()->create(['id' => '23defca2-f49b-40ab-a03b-12fc334029b0']);
        $this->register($event, $participant);
        $channel = ['socket_id' => '123.456', 'channel_name' => 'private-events.'.$event->id.'.participants'];
        $this->postJson('/broadcasting/auth', $channel)->assertForbidden();
        $this->actingAs($event->creator)->postJson('/broadcasting/auth', $channel)->assertForbidden();
        $this->actingAs($participant)->postJson('/broadcasting/auth', $channel)->assertOk();
        $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-events.'.$other->id.'.participants'])->assertForbidden();
        $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-events.not-a-uuid.participants'])->assertForbidden();
        $participant->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($participant->fresh())->postJson('/broadcasting/auth', $channel)->assertForbidden();
        $participant->markEmailAsVerified();
        $this->actingAs($participant->fresh())->postJson('/broadcasting/auth', $channel)->assertOk();
        AuditLog::record('host.removed', $event->creator, $event, $participant);
        $this->postJson('/broadcasting/auth', $channel)->assertForbidden();
    }

    public function test_lobby_broadcast_contains_only_an_invalidation_identifier(): void
    {
        $event = $this->scheduled();
        $message = new ParticipantLobbyChanged($event->id);

        $this->assertInstanceOf(ShouldBroadcast::class, $message);
        $this->assertSame(['event_id' => $event->id], $message->broadcastWith());
        $this->assertSame('participant.lobby.changed', $message->broadcastAs());
        $this->assertSame('private-events.'.$event->id.'.participants', $message->broadcastOn()[0]->name);
    }
}
