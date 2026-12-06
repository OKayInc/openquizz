<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Events\ParticipantLobbyChanged;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class LobbyNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Simulate one browser session across HTML requests and same-origin JSON polls.
        $session = app('session.store');
        $this->withCookie($session->getName(), $session->getId())->withCredentials();
        Event::fake([ParticipantLobbyChanged::class]);
    }

    public function test_polling_preserves_form_navigation_and_a_second_participant_can_correct_their_team_code(): void
    {
        $event = $this->teamEvent();
        $first = User::factory()->create(['name' => 'First team member']);
        $second = User::factory()->create(['name' => 'Second team member']);
        $this->register($event, $first);
        $registration = $this->register($event, $second);
        $team = app(ManageTeams::class)->create($first, $event, 'Red team');
        $lobby = route('participants.lobby', $event);
        $state = route('participants.lobby.snapshot', $event);
        $join = route('participants.teams.join', $event);

        $this->actingAs($second)->get($lobby)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->getJson($state, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJsonPath('team', null)
            ->assertSessionHas('_previous.url', $lobby);

        // No Referer header: the real lobby deliberately disables it. Using
        // from() here would hide the session-navigation regression.
        $this->post($join, ['token' => 'not-a-team-code', 'registration_id' => $registration->id])
            ->assertRedirect($lobby)->assertSessionHasErrors('token')
            ->assertSessionHasInput('token', 'not-a-team-code');
        $this->get($lobby)->assertOk()
            ->assertSeeText('Enter the 64-character team join code. If you received an invitation link, open it in your browser instead.')
            ->assertSee('value="not-a-team-code"', escape: false);
        $this->assertNull($registration->fresh()->event_team_id);

        $this->post($join, ['token' => $team->join_token, 'registration_id' => $registration->id])
            ->assertRedirect($lobby)->assertSessionHasNoErrors();
        $this->getJson($state, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJsonPath('team.id', $team->id)->assertSessionHas('status', 'You have joined the team.');
        $this->get($lobby)->assertOk()->assertSeeText('Red team')
            ->assertSeeText('You have joined the team.')
            ->assertSeeText('First team member')->assertSeeText('Second team member');
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertSame(2, $team->registrations()->count());
        $this->assertDatabaseCount('event_registrations', 2);
    }

    public function test_a_previous_snapshot_url_recovers_to_html_without_losing_validation_errors_or_old_input(): void
    {
        $event = $this->teamEvent();
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $lobby = route('participants.lobby', $event);
        $state = route('participants.lobby.snapshot', $event);

        $this->actingAs($participant)->get($lobby)->assertOk();
        // A browser still running the previous asset sends Accept: JSON but
        // no AJAX header. Its old session may already point to the snapshot.
        $this->getJson($state)->assertOk()->assertSessionHas('_previous.url', $state);
        $this->post(route('participants.teams.join', $event), [
            'token' => 'old-tab-code', 'registration_id' => $registration->id,
        ])->assertRedirect($lobby)->assertSessionHasErrors('token');
        $message = session('errors')->first('token');

        // Also recover a stale browser navigation to the snapshot itself.
        $this->get($state)->assertRedirect($lobby)
            ->assertSessionHasErrors('token')->assertSessionHasInput('token', 'old-tab-code');
        $this->get($lobby)->assertOk()->assertSeeText($message)
            ->assertSee('value="old-tab-code"', escape: false);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_registrations', 1);
    }

    public function test_browser_snapshot_navigation_redirects_but_still_requires_authorized_registration(): void
    {
        $event = $this->teamEvent();
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $lobby = route('participants.lobby', $event);
        $state = route('participants.lobby.snapshot', $event);

        $this->get($state)->assertRedirect(route('login'));
        $this->actingAs($participant)->post(route('participants.teams.store', $event), [
            'name' => 'Status team', 'registration_id' => $registration->id,
        ])->assertRedirect($lobby)->assertSessionHas('status', 'Team created.');
        $this->get($state)->assertRedirect($lobby);
        $this->get($lobby)->assertOk()->assertSeeText('Team created.');
        $this->getJson($state, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJsonPath('registration.id', $registration->id)
            ->assertJsonPath('event.id', $event->id);

        $this->actingAs(User::factory()->create())->get($state)->assertNotFound();
        $this->getJson($state)->assertNotFound();
        $this->register($event, $event->creator);
        $this->actingAs($event->creator)->get($state)->assertForbidden();
        $this->getJson($state)->assertForbidden();
    }

    public function test_domain_validation_after_a_poll_returns_to_the_lobby_with_the_entered_team_name(): void
    {
        $event = $this->teamEvent();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->register($event, $first);
        $registration = $this->register($event, $second);
        app(ManageTeams::class)->create($first, $event, 'Existing team');
        $lobby = route('participants.lobby', $event);

        $this->actingAs($second)->get($lobby)->assertOk();
        $this->getJson(route('participants.lobby.snapshot', $event), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSessionHas('_previous.url', $lobby);
        $this->post(route('participants.teams.store', $event), [
            'name' => 'EXISTING TEAM', 'registration_id' => $registration->id,
        ])->assertRedirect($lobby)->assertSessionHasErrors('name')
            ->assertSessionHasInput('name', 'EXISTING TEAM');
        $this->get($lobby)->assertOk()->assertSeeText('A team with this name already exists in this event.')
            ->assertSee('value="EXISTING TEAM"', escape: false);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_teams', 1);
        $this->assertDatabaseCount('event_registrations', 2);
    }

    public function test_background_polls_keep_validation_feedback_until_an_html_page_displays_it(): void
    {
        $event = $this->teamEvent();
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $lobby = route('participants.lobby', $event);
        $state = route('participants.lobby.snapshot', $event);

        $this->actingAs($participant)->get($lobby)->assertOk();
        $this->post(route('participants.teams.join', $event), [
            'token' => 'preserve-my-code', 'registration_id' => $registration->id,
        ])->assertRedirect($lobby)->assertSessionHasErrors('token');
        $message = session('errors')->first('token');

        foreach ([[], ['X-Requested-With' => 'XMLHttpRequest']] as $headers) {
            $this->getJson($state, $headers)->assertOk()
                ->assertSessionHasErrors('token')->assertSessionHasInput('token', 'preserve-my-code');
        }

        $this->get($lobby)->assertOk()->assertSeeText($message)
            ->assertSee('value="preserve-my-code"', escape: false);
        $this->get($lobby)->assertOk()->assertDontSeeText($message)
            ->assertDontSee('value="preserve-my-code"', escape: false);
        $this->assertNull($registration->fresh()->event_team_id);
    }

    public function test_other_tab_navigation_cannot_redirect_participant_form_errors_to_another_event_and_json_stays_json(): void
    {
        $event = $this->teamEvent();
        $otherEvent = $this->teamEvent();
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $this->register($otherEvent, $participant);
        $team = app(ManageTeams::class)->create($event->creator, $event, 'Host-created team');
        $lobby = route('participants.lobby', $event);
        $otherLobby = route('participants.lobby', $otherEvent);
        $registrationInput = ['registration_id' => $registration->id];

        $this->actingAs($participant);
        foreach ([
            ['POST', route('participants.teams.store', $event), $registrationInput, 'name'],
            ['POST', route('participants.teams.join', $event), $registrationInput + ['token' => 'bad-code'], 'token'],
            ['DELETE', route('participants.teams.leave', $event), $registrationInput + ['expected_team_id' => $team->id, 'confirm_leave' => 0], 'confirm_leave'],
            ['PATCH', route('participants.teams.rotate', [$event, $team]), ['confirm_rotate' => 0], 'confirm_rotate'],
            ['POST', route('participants.check-in', $event), $registrationInput + ['expected_team_id' => null, 'confirm_check_in' => 0], 'confirm_check_in'],
        ] as [$method, $url, $input, $field]) {
            $this->get($otherLobby)->assertOk()->assertSessionHas('_previous.url', $otherLobby);
            $this->{strtolower($method)}($url, $input)->assertRedirect($lobby)->assertSessionHasErrors($field);
            $this->get($lobby)->assertOk()->assertSeeText('Please correct the following:');

            $this->get($otherLobby)->assertOk();
            $this->json($method, $url, $input)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertDatabaseCount('event_registrations', 2);
    }

    private function teamEvent(): TriviaEvent
    {
        return TriviaEvent::factory()->create([
            'state' => EventState::Scheduled,
            'published_at' => now(),
            'participation_mode' => ParticipationMode::Team,
        ])->fresh();
    }

    private function register(TriviaEvent $event, User $user): EventRegistration
    {
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($user);
        $registration->save();

        return $registration;
    }
}
