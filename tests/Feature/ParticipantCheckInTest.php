<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Domain\Participants\ManageTeams;
use App\Domain\Participants\ParticipationMode;
use App\Events\ParticipantLobbyChanged;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ParticipantCheckInTest extends TestCase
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

    public function test_hosts_open_self_check_in_and_can_mark_or_undo_attendance_independently(): void
    {
        $this->freezeSecond();
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost);
        $registration = $this->register($event, $participant);
        $settings = route('events.check-in.update', $event);
        $attendance = route('events.registrations.check-in', [$event, $registration]);

        $this->assertFalse($event->check_in_open);
        $this->actingAs($cohost)->patch($settings, ['check_in_open' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($event->fresh()->check_in_open);
        $this->patch($attendance, ['present' => true])->assertSessionHasNoErrors()->assertRedirect();
        $checkedIn = $registration->fresh();
        $this->assertTrue($checkedIn->checked_in_at->equalTo(now()));
        $this->assertSame($cohost->id, $checkedIn->checked_in_by);

        $auditCount = DB::table('audit_entries')->count();
        $this->travel(10)->seconds();
        $this->patch($attendance, ['present' => true])->assertSessionHasNoErrors();
        $this->assertSame($checkedIn->checked_in_at->toISOString(), $registration->fresh()->checked_in_at->toISOString());
        $this->assertSame($auditCount, DB::table('audit_entries')->count());

        $this->patch($settings, ['check_in_open' => false])->assertSessionHasNoErrors();
        $this->assertNotNull($registration->fresh()->checked_in_at);
        $this->patch($attendance, ['present' => false])->assertSessionHasNoErrors();
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertNull($registration->fresh()->checked_in_by);
        $this->patch($attendance, ['present' => true])->assertSessionHasNoErrors();
        $this->assertNotNull($registration->fresh()->checked_in_at);
    }

    public function test_self_check_in_requires_an_open_window_confirmation_and_current_registration(): void
    {
        $this->freezeSecond();
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $other = User::factory()->create();
        $registration = $this->register($event, $participant);
        $otherRegistration = $this->register($event, $other);
        $url = route('participants.check-in', $event);
        $input = ['registration_id' => $registration->id, 'confirm_check_in' => 1, 'expected_team_id' => null];

        $this->actingAs($participant)->postJson($url, $input)->assertUnprocessable();
        $event->forceFill(['check_in_open' => true])->save();
        $this->postJson($url, ['registration_id' => $registration->id, 'expected_team_id' => null])->assertUnprocessable();
        $this->postJson($url, ['registration_id' => $registration->id, 'confirm_check_in' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_team_id');
        $this->postJson($url, ['registration_id' => $otherRegistration->id, 'confirm_check_in' => 1, 'expected_team_id' => null])->assertNotFound();
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertNull($otherRegistration->fresh()->checked_in_at);

        $this->post($url, $input + ['user_id' => $other->id, 'checked_in_by' => $event->created_by])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($registration->fresh()->checked_in_at->equalTo(now()));
        $this->assertSame($participant->id, $registration->fresh()->checked_in_by);
        $auditCount = DB::table('audit_entries')->count();
        $this->travel(1)->minutes();
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->assertSame($auditCount, DB::table('audit_entries')->count());
        $event->forceFill(['check_in_open' => false])->save();
        $this->post($url, $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($auditCount, DB::table('audit_entries')->count());
        $this->assertNull($otherRegistration->fresh()->checked_in_at);
    }

    public function test_check_in_management_is_scoped_to_the_event_and_verified_accounts(): void
    {
        $event = $this->scheduled(['check_in_open' => true]);
        $otherEvent = $this->scheduled(['check_in_open' => true]);
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $otherRegistration = $this->register($otherEvent, $participant);
        $settings = route('events.check-in.update', $event);
        $attendance = route('events.registrations.check-in', [$event, $registration]);

        $this->actingAs($otherEvent->creator)->patchJson($settings, ['check_in_open' => false])->assertForbidden();
        $this->patchJson($attendance, ['present' => true])->assertForbidden();
        $this->actingAs($participant)->patchJson($attendance, ['present' => true])->assertForbidden();
        $this->patchJson($settings, ['check_in_open' => false])->assertForbidden();
        $this->actingAs($event->creator)
            ->patchJson(route('events.registrations.check-in', [$event, $otherRegistration]), ['present' => true])->assertNotFound();
        $participant->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($participant->fresh())->postJson(route('participants.check-in', $event), [
            'registration_id' => $registration->id, 'confirm_check_in' => 1, 'expected_team_id' => null,
        ])->assertForbidden();
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertTrue($event->fresh()->check_in_open);
    }

    public function test_team_membership_is_required_for_check_in_and_membership_changes_clear_it(): void
    {
        $event = $this->scheduled(['participation_mode' => ParticipationMode::Team, 'check_in_open' => true]);
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $attendance = route('events.registrations.check-in', [$event, $registration]);
        $self = route('participants.check-in', $event);
        $input = ['registration_id' => $registration->id, 'confirm_check_in' => 1, 'expected_team_id' => null];

        $this->actingAs($event->creator)->patchJson($attendance, ['present' => true])->assertUnprocessable();
        $this->actingAs($participant)->postJson($self, $input)->assertUnprocessable();
        $team = app(ManageTeams::class)->create($participant, $event, 'Northern Lights');
        $input['expected_team_id'] = $team->id;
        $this->post($self, $input)->assertSessionHasNoErrors();
        $this->assertNotNull($registration->fresh()->checked_in_at);

        app(ManageTeams::class)->leave($participant, $event, $registration->id, $team->id);
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertNull($registration->fresh()->checked_in_by);
        $this->assertNull($registration->fresh()->event_team_id);
        $this->assertDatabaseCount('event_registrations', 1);
        $this->assertDatabaseCount('event_deregistrations', 0);
        app(ManageTeams::class)->join($participant, $event, $team->join_token);
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->post($self, $input)->assertSessionHasNoErrors();
        $this->assertNotNull($registration->fresh()->checked_in_at);
    }

    public function test_stale_self_check_in_cannot_mark_a_reassigned_team_until_the_participant_reviews_it(): void
    {
        $event = $this->scheduled(['participation_mode' => ParticipationMode::Team, 'check_in_open' => true]);
        $participant = User::factory()->create();
        $registration = $this->register($event, $participant);
        $teams = app(ManageTeams::class);
        $firstTeam = $teams->create($participant, $event, 'Original team');
        $nextTeam = $teams->create($event->creator, $event, 'Reassigned team');
        $oldForm = [
            'registration_id' => $registration->id,
            'expected_team_id' => $firstTeam->id,
            'confirm_check_in' => 1,
        ];
        $teams->assign($event->creator, $event, $registration->id, $nextTeam->id);

        $this->actingAs($participant)->postJson(route('participants.check-in', $event), $oldForm)->assertUnprocessable();
        $this->assertSame($nextTeam->id, $registration->fresh()->event_team_id);
        $this->assertNull($registration->fresh()->checked_in_at);
        $this->assertNull($registration->fresh()->checked_in_by);
        $this->assertDatabaseMissing('audit_entries', [
            'trivia_event_id' => $event->id,
            'subject_user_id' => $participant->id,
            'action' => 'participant.checked_in',
        ]);

        $this->post(route('participants.check-in', $event), array_replace($oldForm, [
            'expected_team_id' => $nextTeam->id,
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($registration->fresh()->checked_in_at);
        $this->assertSame($participant->id, $registration->fresh()->checked_in_by);
    }

    public function test_late_admission_and_captain_rotation_require_a_host_and_a_gap_before_a_regular_question(): void
    {
        $event = $this->scheduled(['participation_mode' => 'team', 'team_answer_mode' => 'captain']);
        $host = $event->creator;
        $player = User::factory()->create();
        $entry = $this->register($event, $player);
        $teams = app(ManageTeams::class);
        $team = $teams->create($host, $event, 'Toronto');
        $teams->join($player, $event, $team->join_token);
        $event->forceFill(['state' => EventState::Live])->save();
        foreach ([1, 2] as $position) {
            $question = $event->questions()->make(['prompt' => 'Country?', 'answer_type' => 'text', 'exact_answer' => 'Canada']);
            $question->position = $position;
            $question->save();
            $event->liveRounds()->make()->forceFill([
                'trivia_question_id' => $question->id, 'position' => $position,
                'state' => $position === 1 ? 'open' : 'pending', 'duration_seconds' => 30,
                'question_snapshot' => [], 'answer_snapshot' => [],
            ])->save();
        }
        $attendance = route('events.registrations.check-in', [$event, $entry]);
        $captain = route('events.teams.captain', [$event, $team]);
        $this->actingAs($host)->patchJson($attendance, ['present' => true])->assertUnprocessable();
        $event->liveRounds()->where('position', 1)->update(['state' => 'closed']);
        $this->patchJson($attendance, ['present' => true])->assertUnprocessable();
        $event->liveRounds()->where('position', 1)->update(['state' => 'revealed']);
        $this->actingAs($player)->postJson(route('participants.check-in', $event), [
            'registration_id' => $entry->id, 'confirm_check_in' => 1, 'expected_team_id' => $team->id,
        ])->assertUnprocessable();
        $this->actingAs($host)->patchJson($captain, ['registration_id' => $entry->id])->assertUnprocessable();
        $this->get(route('events.show', $event))->assertOk()->assertSee('Check in late arrivals');
        $this->patch($attendance, ['present' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($entry->fresh()->checked_in_at);
        $this->patchJson($attendance, ['present' => false])->assertUnprocessable();
        $this->patch($captain, ['registration_id' => $entry->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($player->id, $team->fresh()->captain_user_id);
        $event->liveRounds()->where('position', 2)->update(['is_tiebreaker' => true]);
        $this->patchJson($attendance, ['present' => true])->assertUnprocessable();
    }

    public function test_paid_closed_and_host_conflicting_registrations_cannot_be_checked_in(): void
    {
        $participant = User::factory()->create();
        foreach ([
            ['payment_required' => true],
            ['state' => EventState::Live],
            ['state' => EventState::Paused],
            ['state' => EventState::Cancelled],
            ['state' => EventState::Completed],
        ] as $attributes) {
            $event = $this->scheduled($attributes + ['check_in_open' => true]);
            $registration = $this->register($event, $participant);
            $this->actingAs($participant)->postJson(route('participants.check-in', $event), [
                'registration_id' => $registration->id, 'confirm_check_in' => 1, 'expected_team_id' => null,
            ])->assertUnprocessable();
            $this->actingAs($event->creator)->patchJson(route('events.registrations.check-in', [$event, $registration]), ['present' => true])->assertUnprocessable();
            $this->assertNull($registration->fresh()->checked_in_at);
        }

        $event = $this->scheduled(['check_in_open' => true]);
        $registration = $this->register($event, $participant);
        AuditLog::record('host.removed', $event->creator, $event, $participant);
        $this->actingAs($participant)->postJson(route('participants.check-in', $event), [
            'registration_id' => $registration->id, 'confirm_check_in' => 1, 'expected_team_id' => null,
        ])->assertForbidden();
        $this->actingAs($event->creator)->patchJson(route('events.registrations.check-in', [$event, $registration]), ['present' => true])->assertForbidden();
        $this->assertNull($registration->fresh()->checked_in_at);
    }

    public function test_withdrawal_and_reregistration_do_not_reuse_attendance_or_accept_an_old_form(): void
    {
        $event = $this->scheduled(['check_in_open' => true, 'id' => '2c10ab76-b913-467b-bebd-9b0c6ea8acfa']);
        $participant = User::factory()->create(['id' => '23defca2-f49b-40ab-a03b-12fc334029b0']);
        $this->actingAs($participant)->post(route('participants.store', $event))->assertSessionHasNoErrors();
        $first = $event->registrations()->sole();
        $input = ['registration_id' => $first->id, 'confirm_check_in' => 1, 'expected_team_id' => null];
        $this->post(route('participants.check-in', $event), $input)->assertSessionHasNoErrors();
        $this->delete(route('participants.destroy', $event), ['registration_id' => $first->id, 'confirm_withdrawal' => 1])->assertSessionHasNoErrors();
        $this->post(route('participants.store', $event))->assertSessionHasNoErrors();
        $replacement = $event->registrations()->sole();
        $this->assertNotSame($first->id, $replacement->id);
        $this->assertNull($replacement->checked_in_at);
        $this->postJson(route('participants.check-in', $event), $input)->assertNotFound();
        $this->assertNull($replacement->fresh()->checked_in_at);
        $this->post(route('participants.check-in', $event), [
            'registration_id' => $replacement->id, 'confirm_check_in' => 1, 'expected_team_id' => null,
        ])->assertSessionHasNoErrors();
        $this->assertNotNull($replacement->fresh()->checked_in_at);
    }
}
