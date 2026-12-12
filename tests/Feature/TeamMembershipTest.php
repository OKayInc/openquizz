<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Domain\Participants\DeregisterParticipants;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Events\ParticipantLobbyChanged;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;
use Throwable;

class TeamMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_a_host_creates_an_empty_team_and_an_admitted_participant_creates_and_joins_their_own(): void
    {
        $event = $this->event();
        $teams = new ManageTeams;
        $hostTeam = $teams->create($event->creator, $event, 'Host-created team');
        $this->assertSame(0, $hostTeam->registrations()->count());
        $this->assertNull($hostTeam->captain_user_id);
        $this->assertSame(0, $event->registrations()->count());

        $participant = User::factory()->create();
        $this->rejected(fn () => $teams->create($participant, $event, 'Not admitted'), 404);
        $registration = $this->registration($participant, $event);
        $team = $teams->create($participant, $event, "  Blue\t  Jays  ", $registration->id);
        $this->assertSame('Blue Jays', $team->name);
        $this->assertSame($participant->id, $team->captain_user_id);
        $this->assertSame($registration->id, $team->registrations()->sole()->id);
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertTrue(Str::isUuid($team->id, 7));
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $team->join_token);
        $this->assertArrayNotHasKey('join_token', $team->toArray());
        $this->assertTrue(Str::isUuid(DB::table('audit_entries')->where('action', 'team.joined')->sole()->id, 7));
    }

    public function test_only_a_local_host_can_appoint_an_eligible_teammate_and_departure_clears_the_role(): void
    {
        $this->withoutVite();
        $event = $this->event(['team_answer_mode' => 'captain']);
        $host = $event->creator;
        $teams = new ManageTeams;
        $team = $teams->create($host, $event, 'Team A');
        $other = $teams->create($host, $event, 'Team B');
        $player = User::factory()->create();
        $entry = $this->registration($player, $event);
        $teams->join($player, $event, $team->join_token);
        $payload = ['registration_id' => $entry->id];
        $url = route('events.teams.captain', [$event, $team]);
        $this->actingAs($player)->patchJson($url, $payload)->assertForbidden();
        $this->actingAs($host)->patchJson(route('events.teams.captain', [$event, $other]), $payload)->assertNotFound();
        $this->get(route('events.show', $event))->assertOk()->assertSee('Make captain');
        $this->patch($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($player->id, $team->fresh()->captain_user_id);
        $this->get(route('events.show', $event))->assertSee('Captain');
        $this->actingAs($player)->getJson(route('participants.lobby.snapshot', $event))->assertJsonPath('team.members.0.captain', true);
        $teams->assign($host, $event, $entry->id, $other->id);
        $this->assertNull($team->fresh()->captain_user_id);
        $this->assertNull($other->fresh()->captain_user_id);
        $teams->appointCaptain($host, $event, $other, $entry->id);
        app(DeregisterParticipants::class)->remove($host, $event, $entry->id);
        $this->assertNull($other->fresh()->captain_user_id);
    }

    public function test_migration_backfills_only_a_creator_still_on_the_team(): void
    {
        $event = $this->event();
        $player = User::factory()->create();
        $this->registration($player, $event);
        $teams = new ManageTeams;
        $owned = $teams->create($player, $event, 'Playing team');
        $empty = $teams->create($event->creator, $event, 'Team without players');
        $migration = require database_path('migrations/2026_12_12_010000_add_gameplay_configuration.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('event_teams', 'captain_user_id'));
        $migration->up();
        $this->assertSame($player->id, $owned->fresh()->captain_user_id);
        $this->assertNull($empty->fresh()->captain_user_id);
    }

    public function test_team_names_are_normalized_unique_within_each_event_and_validated_before_writes(): void
    {
        $event = $this->event();
        $otherEvent = $this->event();
        $teams = new ManageTeams;
        $team = $teams->create($event->creator, $event, 'The Owls');
        $teams->create($otherEvent->creator, $otherEvent, 'The Owls');
        foreach ([' the   OWLS ', '', str_repeat('a', 101)] as $name) {
            $this->rejected(fn () => $teams->create($event->creator, $event, $name), 422);
        }
        $this->assertDatabaseCount('event_teams', 2);
        $renamed = $teams->create($event->creator, $event, 'Second team');
        $this->rejected(fn () => $teams->rename($event->creator, $event, $renamed, 'THE OWLS'), 422);
        $teams->rename($event->creator, $event, $team, 'The Night Owls');
        $teams->rename($event->creator, $event, $team, 'The Night Owls');
        $this->assertSame('The Night Owls', $team->fresh()->name);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'team.renamed')->count());
    }

    public function test_joining_is_idempotent_and_one_person_cannot_join_two_teams_in_the_same_event(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $first = $teams->create($event->creator, $event, 'First');
        $second = $teams->create($event->creator, $event, 'Second');
        $teams->join($actor, $event, $first->join_token, $registration->id);
        $registration->refresh();
        $registration->checked_in_at = now();
        $registration->checked_in_by = $event->created_by;
        $registration->save();

        $teams->join($actor, $event, $first->join_token, $registration->id);
        $this->assertNotNull($registration->fresh()->checked_in_at);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'team.joined')->count());
        $this->rejected(fn () => $teams->join($actor, $event, $second->join_token), 422);
        $this->rejected(fn () => $teams->create($actor, $event, 'Third'), 422);
        $this->assertSame($first->id, $registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_teams', 2);

        $otherEvent = $this->event();
        $this->registration($actor, $otherEvent);
        $otherTeam = $teams->create($actor, $otherEvent, 'Another event');
        $this->assertSame($actor->id, $otherTeam->registrations()->sole()->user_id);
    }

    public function test_leaving_clears_check_in_but_retains_the_same_event_registration_without_a_refund(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $team = $teams->create($actor, $event, 'First');
        $registration->refresh();
        $registration->checked_in_at = now();
        $registration->checked_in_by = $actor->id;
        $registration->save();
        $teams->leave($actor, $event, $registration->id);
        $teams->leave($actor, $event, $registration->id);

        $registration->refresh();
        $this->assertNull($registration->event_team_id);
        $this->assertNull($registration->checked_in_at);
        $this->assertNull($registration->checked_in_by);
        $this->assertDatabaseCount('event_registrations', 1);
        $this->assertDatabaseCount('event_deregistrations', 0);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'team.left')->count());
        $this->assertSame(0, $team->registrations()->count());
        $this->assertNull($team->fresh()->captain_user_id);
        $teams->join($actor, $event, $team->join_token);
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
    }

    public function test_host_and_former_host_conflicts_block_new_membership_but_allow_existing_members_to_leave(): void
    {
        $event = $this->event();
        $teams = new ManageTeams;
        $team = $teams->create($event->creator, $event, 'Open team');
        $hostRegistration = $this->registration($event->creator, $event);
        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost);
        $this->registration($cohost, $event);
        $formerHost = User::factory()->create();
        $formerRegistration = $this->registration($formerHost, $event);
        AuditLog::record('host.removed', $event->creator, $event, $formerHost);
        foreach ([$event->creator, $cohost, $formerHost] as $user) {
            $this->rejected(fn () => $teams->join($user, $event, $team->join_token), 403);
            $registration = $event->registrations()->where('user_id', $user->id)->sole();
            $this->rejected(fn () => $teams->assign($event->creator, $event, $registration->id, $team->id), 403);
        }
        $teams->create($event->creator, $event, 'Managed without competing');
        $this->assertNull($hostRegistration->fresh()->event_team_id);

        $formerRegistration->team()->associate($team);
        $formerRegistration->save();
        $teams->leave($formerHost, $event, $formerRegistration->id);
        $this->assertNull($formerRegistration->fresh()->event_team_id);
    }

    public function test_replaying_an_old_leave_form_cannot_remove_a_later_team_membership(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $first = $teams->create($actor, $event, 'Original team');
        $second = $teams->create($event->creator, $event, 'Later team');

        $teams->leave($actor, $event, $registration->id, $first->id);
        $teams->leave($actor, $event, $registration->id, $first->id);
        $this->assertNull($registration->fresh()->event_team_id);
        $teams->join($actor, $event, $second->join_token, $registration->id);
        $registration->refresh();
        $registration->checked_in_at = now();
        $registration->checked_in_by = $actor->id;
        $registration->save();

        $this->rejected(fn () => $teams->leave($actor, $event, $registration->id, $first->id), 422);
        $this->assertSame($second->id, $registration->fresh()->event_team_id);
        $this->assertNotNull($registration->fresh()->checked_in_at);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'team.left')->count());
    }

    public function test_a_system_owner_who_never_hosted_the_event_can_create_and_join_a_team_as_a_contestant(): void
    {
        $event = $this->event();
        $owner = User::factory()->owner()->create();
        $registration = $this->registration($owner, $event);
        $team = (new ManageTeams)->create($owner, $event, 'Owner playing elsewhere');
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertFalse($event->hosts()->whereKey($owner->id)->exists());
    }

    public function test_a_system_owner_cannot_use_a_participant_creation_form_to_bypass_a_hosting_conflict(): void
    {
        $event = $this->event();
        $owner = User::factory()->owner()->create();
        $registration = $this->registration($owner, $event);
        AuditLog::record('host.removed', $event->creator, $event, $owner);
        $teams = new ManageTeams;

        $this->rejected(fn () => $teams->create($owner, $event, 'Competing team', $registration->id), 403);
        $this->assertDatabaseCount('event_teams', 0);
        $this->assertNull($registration->fresh()->event_team_id);

        $team = $teams->create($owner, $event, 'Managed empty team');
        $this->assertSame(0, $team->registrations()->count());
        $this->assertNull($registration->fresh()->event_team_id);
    }

    public function test_only_hosts_of_the_selected_event_can_manage_teams_and_registrations(): void
    {
        $event = $this->event();
        $otherEvent = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $team = $teams->create($event->creator, $event, 'One');
        foreach ([$otherEvent->creator, $actor] as $unauthorized) {
            $this->rejected(fn () => $teams->assign($unauthorized, $event, $registration->id, $team->id), 403);
            $this->rejected(fn () => $teams->rename($unauthorized, $event, $team, 'Changed'), 403);
            $this->rejected(fn () => $teams->disband($unauthorized, $event, $team), 403);
            $this->rejected(fn () => $teams->rotateLink($unauthorized, $event, $team), $unauthorized->id === $actor->id ? 403 : 404);
        }

        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost);
        $teams->assign($cohost, $event, $registration->id, $team->id);
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $teams->rename($cohost, $event, $team, 'Managed by cohost');
        $this->assertSame('Managed by cohost', $team->fresh()->name);
    }

    public function test_cross_event_registration_team_and_join_token_values_are_rejected(): void
    {
        $event = $this->event();
        $otherEvent = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $otherRegistration = $this->registration($actor, $otherEvent);
        $teams = new ManageTeams;
        $team = $teams->create($event->creator, $event, 'Local');
        $otherTeam = $teams->create($otherEvent->creator, $otherEvent, 'Elsewhere');

        $this->rejected(fn () => $teams->join($actor, $event, $otherTeam->join_token), 404);
        $this->rejected(fn () => $teams->assign($event->creator, $event, $otherRegistration->id, $team->id), 404);
        $this->rejected(fn () => $teams->assign($event->creator, $event, $registration->id, $otherTeam->id), 404);
        $this->rejected(fn () => $teams->leave($actor, $event, $otherRegistration->id), 404);
        $this->rejected(fn () => $teams->rename($event->creator, $event, $otherTeam, 'Changed'), 404);
        $this->rejected(fn () => $teams->disband($event->creator, $event, $otherTeam), 404);
        $this->rejected(fn () => $teams->rotateLink($event->creator, $event, $otherTeam), 404);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertNull($otherRegistration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_teams', 2);
    }

    public function test_a_host_can_move_or_unassign_a_participant_and_disbanding_preserves_registration(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $first = $teams->create($actor, $event, 'First');
        $second = $teams->create($event->creator, $event, 'Second');
        $registration->refresh();
        $registration->checked_in_at = now();
        $registration->checked_in_by = $actor->id;
        $registration->save();

        $teams->assign($event->creator, $event, $registration->id, $second->id);
        $this->assertSame($second->id, $registration->fresh()->event_team_id);
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertNull($registration->fresh()->checked_in_by);
        $teams->assign($event->creator, $event, $registration->id, null);
        $this->assertNull($registration->fresh()->event_team_id);
        $teams->join($actor, $event, $first->join_token);
        $teams->disband($event->creator, $event, $first);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertDatabaseMissing('event_teams', ['id' => $first->id]);
        $this->assertDatabaseHas('event_registrations', ['id' => $registration->id, 'user_id' => $actor->id]);
        $this->assertDatabaseCount('event_deregistrations', 0);
    }

    public function test_hosts_can_create_the_first_team_from_a_roster_row_and_move_only_the_selected_member_to_a_new_team(): void
    {
        $this->withoutVite();
        $event = $this->event(['id' => (string) Str::uuid()]);
        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost);
        $first = $this->registration(User::factory()->create(), $event);
        $second = $this->registration(User::factory()->create(), $event);
        $this->actingAs($event->creator)->get(route('events.show', $event))
            ->assertOk()->assertSeeText('Create team and assign');
        $this->post(route('events.registrations.team.create', [$event, $first]), ['name' => 'Original team'])
            ->assertRedirect(route('events.show', $event).'#participants')->assertSessionHasNoErrors();
        $original = $event->teams()->sole();
        $this->assertSame($first->id, $original->registrations()->sole()->id);
        (new ManageTeams)->join($second->user, $event, $original->join_token);
        $event->registrations()->update(['checked_in_at' => now(), 'checked_in_by' => $event->created_by]);
        Event::fake([ParticipantLobbyChanged::class]);

        $this->actingAs($cohost)->post(route('events.registrations.team.create', [$event, $second]), ['name' => 'New   Jays'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $created = $event->teams()->where('name', 'New Jays')->sole();
        $this->assertTrue(Str::isUuid($created->id, 7));
        $this->assertSame($cohost->id, $created->created_by);
        $this->assertSame($second->id, $created->registrations()->sole()->id);
        $this->assertNull($second->refresh()->checked_in_at);
        $this->assertNull($second->checked_in_by);
        $this->assertSame($first->id, $original->registrations()->sole()->id);
        $this->assertNotNull($first->refresh()->checked_in_at);
        $this->assertDatabaseCount('event_registrations', 2);
        $this->assertDatabaseHas('audit_entries', ['action' => 'team.created', 'actor_id' => $cohost->id, 'trivia_event_id' => $event->id]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'team.assigned', 'actor_id' => $cohost->id, 'subject_user_id' => $second->user_id]);
        Event::assertDispatchedTimes(ParticipantLobbyChanged::class, 1);
        $this->actingAs($second->user)->getJson(route('participants.lobby.snapshot', $event))
            ->assertOk()->assertJsonPath('team.id', $created->id)->assertJsonPath('registration.checked_in_at', null);
    }

    public function test_a_duplicate_name_preserves_team_and_attendance_and_returns_errors_to_the_correct_roster_row(): void
    {
        $this->withoutVite();
        $session = app('session.store');
        $this->withCookie($session->getName(), $session->getId());
        $event = $this->event();
        foreach (User::factory()->count(20)->create(['name' => 'Earlier participant']) as $user) {
            $this->registration($user, $event);
        }
        $participant = User::factory()->create(['name' => 'Last participant']);
        $registration = $this->registration($participant, $event);
        $this->registration(User::factory()->create(['name' => 'Last teammate']), $event);
        $original = (new ManageTeams)->create($participant, $event, 'Blue Jays');
        $registration->refresh()->forceFill(['checked_in_at' => now(), 'checked_in_by' => $event->created_by])->save();
        $time = $registration->fresh()->checked_in_at;
        $roster = route('events.show', ['event' => $event, 'participants_page' => 2]);
        Event::fake([ParticipantLobbyChanged::class]);

        $this->actingAs($event->creator)->post(route('events.registrations.team.create', [$event, $registration]), [
            'name' => 'BLUE   JAYS', 'participants_page' => 2,
        ])->assertRedirect($roster.'#participants')->assertSessionHasErrorsIn('createTeamFor-'.$registration->id, 'name');
        $page = $this->get($roster)->assertOk()->assertSeeText('A team with this name already exists in this event.');
        $this->assertSame(1, substr_count($page->getContent(), 'value="BLUE   JAYS"'));
        $this->assertDatabaseCount('event_teams', 1);
        $this->assertSame($original->id, $registration->refresh()->event_team_id);
        $this->assertEquals($time, $registration->checked_in_at);
        $this->assertSame($event->created_by, $registration->checked_in_by);
        $this->assertDatabaseMissing('audit_entries', ['action' => 'team.assigned']);
        Event::assertNotDispatched(ParticipantLobbyChanged::class);
    }

    public function test_roster_team_creation_requires_event_authority_an_eligible_local_registration_and_an_open_team_event(): void
    {
        $this->withoutVite();
        $event = $this->event();
        $other = $this->event();
        $participant = User::factory()->create();
        $registration = $this->registration($participant, $event);
        $foreign = $this->registration($participant, $other);
        $conflict = $this->registration($event->creator, $event);
        $url = route('events.registrations.team.create', [$event, $registration]);
        $payload = ['name' => 'New team'];
        $this->actingAs($participant)->post($url, $payload)->assertForbidden();
        $this->actingAs($other->creator)->post($url, $payload)->assertForbidden();
        $this->actingAs($event->creator)->post(route('events.registrations.team.create', [$event, $foreign]), $payload)->assertNotFound();
        $this->post(route('events.registrations.team.create', [$event, $conflict]), $payload)->assertForbidden();
        $this->post(route('events.registrations.team.create', [$event, (string) Str::uuid7()]), $payload)->assertNotFound();
        foreach ([
            ['payment_required' => true],
            ['payment_required' => false, 'participation_mode' => ParticipationMode::Individual],
            ['participation_mode' => ParticipationMode::Team, 'state' => EventState::Completed],
        ] as $changes) {
            $event->forceFill($changes)->save();
            $this->post($url, $payload)->assertUnprocessable();
            $this->get(route('events.show', $event))->assertOk()->assertDontSeeText('Create team and assign');
        }
        $this->assertDatabaseCount('event_teams', 0);
        $this->assertNull($registration->fresh()->event_team_id);
    }

    public function test_a_registered_system_owner_using_the_roster_assigns_the_selected_participant_only(): void
    {
        $event = $this->event();
        $owner = User::factory()->owner()->create();
        $ownerRegistration = $this->registration($owner, $event);
        $participant = $this->registration(User::factory()->create(), $event);
        $ownTeam = (new ManageTeams)->create($owner, $event, 'My contestant team', $ownerRegistration->id);
        $ownerRegistration->refresh()->forceFill(['checked_in_at' => now(), 'checked_in_by' => $owner->id])->save();

        $this->actingAs($owner)->post(route('events.registrations.team.create', [$event, $participant]), ['name' => 'Their team'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $created = $event->teams()->where('name', 'Their team')->sole();
        $this->assertSame($participant->id, $created->registrations()->sole()->id);
        $this->assertSame($ownTeam->id, $ownerRegistration->refresh()->event_team_id);
        $this->assertNotNull($ownerRegistration->checked_in_at);
    }

    public function test_rotating_a_team_link_expires_the_old_link_and_membership_is_required_to_rotate_it(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $other = User::factory()->create();
        $this->registration($other, $event);
        $teams = new ManageTeams;
        $team = $teams->create($actor, $event, 'Shared team');
        $oldToken = $team->join_token;
        $this->rejected(fn () => $teams->rotateLink($other, $event, $team), 403);
        $teams->rotateLink($actor, $event, $team);
        $this->assertNotSame($oldToken, $team->fresh()->join_token);
        $this->rejected(fn () => $teams->join($other, $event, $oldToken), 404);
        $teams->join($other, $event, $team->fresh()->join_token);
        $teams->leave($actor, $event, $registration->id);
        $this->rejected(fn () => $teams->rotateLink($actor, $event, $team), 403);
        $this->assertSame(1, $team->registrations()->count());
    }

    public function test_closed_paid_and_individual_events_cannot_change_teams(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $team = $teams->create($actor, $event, 'Registered team');
        foreach ([
            ['state' => EventState::Draft],
            ['state' => EventState::Live],
            ['state' => EventState::Paused],
            ['state' => EventState::Cancelled],
            ['state' => EventState::Completed],
            ['state' => EventState::Scheduled, 'payment_required' => true],
            ['payment_required' => false, 'participation_mode' => ParticipationMode::Individual],
        ] as $changes) {
            $event->forceFill($changes)->save();
            $this->rejected(fn () => $teams->create($event->creator, $event, 'New team'), 422);
            $this->rejected(fn () => $teams->join($actor, $event, $team->join_token), 422);
            $this->rejected(fn () => $teams->leave($actor, $event, $registration->id), 422);
            $this->rejected(fn () => $teams->assign($event->creator, $event, $registration->id, null), 422);
        }
        $this->assertSame($team->id, $registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_teams', 1);
    }

    public function test_unverified_participants_and_stale_registration_forms_cannot_gain_team_membership(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        $teams = new ManageTeams;
        $team = $teams->create($event->creator, $event, 'Joinable');
        $staleId = (string) Str::uuid7();
        $this->rejected(fn () => $teams->create($actor, $event, 'From stale form', $staleId), 422);
        $this->rejected(fn () => $teams->join($actor, $event, $team->join_token, $staleId), 422);
        $actor->email_verified_at = null;
        $actor->save();
        $this->rejected(fn () => $teams->join($actor, $event, $team->join_token), 403);
        $this->rejected(fn () => $teams->assign($event->creator, $event, $registration->id, $team->id), 403);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_teams', 1);
    }

    public function test_legacy_uuid4_event_and_user_keys_are_preserved_and_cascade_cleanup_still_works(): void
    {
        $actor = User::factory()->create(['id' => (string) Str::uuid()]);
        $event = $this->event(['id' => (string) Str::uuid()]);
        $registration = $this->registration($actor, $event);
        $team = (new ManageTeams)->create($actor, $event, 'Legacy event');
        $this->assertTrue(Str::isUuid($event->id, 4));
        $this->assertTrue(Str::isUuid($actor->id, 4));
        $this->assertSame($event->id, $team->trivia_event_id);
        $this->assertSame($actor->id, $team->created_by);
        $this->assertTrue(Str::isUuid($team->id, 7));

        $event->delete();
        $this->assertDatabaseMissing('event_teams', ['id' => $team->id]);
        $this->assertDatabaseMissing('event_registrations', ['id' => $registration->id]);
        $this->assertDatabaseHas('users', ['id' => $actor->id]);
    }

    public function test_deleting_a_team_creator_removes_only_their_membership_and_preserves_other_members(): void
    {
        $event = $this->event();
        $creator = User::factory()->create();
        $creatorRegistration = $this->registration($creator, $event);
        $other = User::factory()->create();
        $otherRegistration = $this->registration($other, $event);
        $teams = new ManageTeams;
        $team = $teams->create($creator, $event, 'Shared team');
        $teams->join($other, $event, $team->join_token);

        $creator->delete();
        $this->assertDatabaseMissing('event_registrations', ['id' => $creatorRegistration->id]);
        $this->assertNull($team->fresh()->created_by);
        $this->assertSame($team->id, $otherRegistration->fresh()->event_team_id);
        $this->assertDatabaseHas('trivia_events', ['id' => $event->id]);
    }

    public function test_the_team_migration_can_be_reversed_without_deleting_event_registrations(): void
    {
        $event = $this->event();
        $actor = User::factory()->create();
        $registration = $this->registration($actor, $event);
        (new ManageTeams)->create($actor, $event, 'Before rollback');
        $migration = require database_path('migrations/2026_12_06_010000_add_event_teams.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('event_teams'));
        $this->assertFalse(Schema::hasColumn('event_registrations', 'event_team_id'));
        $this->assertDatabaseHas('event_registrations', ['id' => $registration->id, 'user_id' => $actor->id]);
        $this->assertTrue(Schema::hasColumn('event_registrations', 'checked_in_at'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('event_registrations', 'event_team_id'));
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_teams', 0);
    }

    private function event(array $attributes = []): TriviaEvent
    {
        return TriviaEvent::factory()->create([
            'state' => EventState::Scheduled,
            'participation_mode' => ParticipationMode::Team,
            ...$attributes,
        ])->fresh();
    }

    private function registration(User $user, TriviaEvent $event): EventRegistration
    {
        $registration = new EventRegistration;
        $registration->event()->associate($event);
        $registration->user()->associate($user);
        $registration->save();

        return $registration;
    }

    private function rejected(callable $operation, int $expectedStatus): void
    {
        $exception = null;
        try {
            $operation();
        } catch (Throwable $caught) {
            $exception = $caught;
        }
        $this->assertNotNull($exception, 'Expected the team operation to be rejected.');
        $status = match (true) {
            $exception instanceof ValidationException => $exception->status,
            $exception instanceof AuthorizationException => $exception->status() ?? 403,
            $exception instanceof ModelNotFoundException => 404,
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            default => null,
        };
        $this->assertSame($expectedStatus, $status, $exception->getMessage());
    }
}
