<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Participants\ParticipationMode;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ParticipantRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function scheduled(array $attributes = []): TriviaEvent
    {
        return TriviaEvent::factory()->create(array_replace([
            'state' => EventState::Scheduled,
            'published_at' => now(),
        ], $attributes))->refresh();
    }

    public function test_public_listing_and_event_details_exclude_private_and_unpublished_events(): void
    {
        $public = $this->scheduled(['name' => 'Public trivia']);
        $private = $this->scheduled(['name' => 'Private secret event', 'visibility' => EventVisibility::InvitationOnly]);
        $draft = TriviaEvent::factory()->create(['name' => 'Draft secret event']);
        $cancelled = $this->scheduled(['name' => 'Cancelled secret event', 'state' => EventState::Cancelled]);
        $this->get(route('participants.index'))->assertOk()->assertSee('Public trivia')
            ->assertDontSee('Private secret event')->assertDontSee('Draft secret event')->assertDontSee('Cancelled secret event');
        $this->get(route('participants.show', $public))->assertOk()->assertSee('Public trivia');
        foreach ([$private, $draft, $cancelled] as $event) {
            $this->get(route('participants.show', $event))->assertNotFound();
        }
        $this->get('/join/1')->assertNotFound();
    }

    public function test_only_verified_accounts_can_register_and_duplicate_requests_are_idempotent(): void
    {
        $event = $this->scheduled();
        $url = route('participants.store', $event);
        $this->get(route('participants.form', $event))->assertRedirect(route('login'));
        $this->post($url)->assertRedirect(route('login'));
        $unverified = User::factory()->unverified()->create();
        $this->actingAs($unverified)->get(route('participants.form', $event))->assertRedirect(route('verification.notice'));
        $this->post($url)->assertRedirect(route('verification.notice'));
        $this->assertDatabaseCount('event_registrations', 0);

        $user = User::factory()->create();
        $this->actingAs($user)->post($url, ['user_id' => $event->creator->id, 'payment_satisfied' => true])->assertRedirect();
        $registration = $event->registrations()->sole();
        $this->assertTrue(Str::isUuid($registration->id, 7));
        $this->assertSame($user->id, $registration->user_id);
        $this->post($url)->assertRedirect();
        $this->assertDatabaseCount('event_registrations', 1);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->get(route('participants.form', $event))->assertOk()->assertSee('You are registered');
        $this->get(route('events.show', $event))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('participants.form', $event))->assertOk()->assertDontSee('You are registered');
    }

    public function test_v4_participant_can_register_for_an_existing_v4_event(): void
    {
        $eventId = '2c10ab76-b913-467b-bebd-9b0c6ea8acfa';
        $userId = '23defca2-f49b-40ab-a03b-12fc334029b0';
        $event = $this->scheduled(['id' => $eventId]);
        $user = User::factory()->create(['id' => $userId]);

        $this->actingAs($user)->post(route('participants.store', $eventId))->assertRedirect();
        $this->get(route('participants.form', $eventId))->assertOk()->assertSee('You are registered');

        $registration = $event->registrations()->sole();
        $this->assertTrue(Str::isUuid($registration->id, 7));
        $this->assertSame($eventId, $registration->trivia_event_id);
        $this->assertSame($userId, $registration->user_id);

        $audit = DB::table('audit_entries')->where('action', 'participant.registered')->sole();
        $this->assertTrue(Str::isUuid($audit->id, 7));
        $this->assertSame($eventId, $audit->trivia_event_id);
        $this->assertSame($userId, $audit->actor_id);
    }

    public function test_hosts_and_system_owners_can_see_current_participants_for_the_selected_event(): void
    {
        $event = $this->scheduled();
        $otherEvent = $this->scheduled();
        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost->id);
        $participant = User::factory()->create(['name' => 'First event participant']);
        $otherParticipant = User::factory()->create(['name' => 'Second event participant']);

        $this->actingAs($participant)->post(route('participants.store', $event))->assertRedirect();
        $this->actingAs($otherParticipant)->post(route('participants.store', $otherEvent))->assertRedirect();

        $hostUrl = route('events.show', $event);
        $owner = User::factory()->owner()->create();
        foreach ([$owner, $event->creator, $cohost] as $manager) {
            $this->actingAs($manager)->get($hostUrl)->assertOk()
                ->assertSeeText('Registered participants (1)')
                ->assertSeeText($participant->name)
                ->assertDontSeeText($participant->email)
                ->assertDontSeeText($otherParticipant->name);
        }

        $this->actingAs($otherEvent->creator)->get($hostUrl)->assertForbidden();
        $this->actingAs($participant)->get($hostUrl)->assertForbidden();
        $this->get(route('participants.show', $event))->assertOk()->assertDontSeeText($participant->name);

        $this->delete(route('participants.destroy', $event), ['confirm_withdrawal' => 1])->assertRedirect();
        $this->actingAs($owner)->get($hostUrl)->assertOk()
            ->assertSeeText('Registered participants (0)')
            ->assertSeeText('No participants have registered yet.')
            ->assertDontSeeText($participant->name);
    }

    public function test_free_password_gate_is_required_and_secrets_are_not_flashed(): void
    {
        $event = $this->scheduled(['password_hash' => Hash::make('event-secret-password')]);
        $this->actingAs(User::factory()->create());
        $url = route('participants.store', $event);
        $this->get(route('participants.form', $event))->assertOk()->assertSee('Event password')->assertDontSee($event->password_hash);
        $this->post($url, ['password_satisfied' => true])->assertSessionHasErrors('password');
        $this->post($url, ['password' => 'incorrect-secret'])->assertSessionHasErrors('password');
        $this->assertNull(session()->getOldInput('password'));
        $this->assertDatabaseCount('event_registrations', 0);
        $this->post($url, ['password' => 'event-secret-password'])->assertRedirect();
        $this->assertDatabaseCount('event_registrations', 1);
        $this->post($url)->assertRedirect();
        $this->assertDatabaseCount('event_registrations', 1);
    }

    public function test_unimplemented_and_closed_admission_paths_fail_closed(): void
    {
        $this->actingAs(User::factory()->owner()->create());
        foreach ([
            ['payment_required' => true, 'admission_price_minor' => 1000, 'admission_currency' => 'CAD'],
            ['payment_required' => true, 'admission_price_minor' => 1000, 'admission_currency' => 'CAD', 'password_hash' => Hash::make('event-secret-password')],
            ['participation_mode' => ParticipationMode::Team],
        ] as $attributes) {
            $event = $this->scheduled($attributes);
            $this->get(route('participants.form', $event))->assertStatus(422);
            $this->post(route('participants.store', $event), ['password' => 'event-secret-password', 'payment_satisfied' => true])->assertStatus(422);
        }
        foreach ([
            ['visibility' => EventVisibility::InvitationOnly],
            ['state' => EventState::Draft],
            ['state' => EventState::Cancelled],
            ['state' => EventState::Completed],
        ] as $attributes) {
            $event = $this->scheduled($attributes);
            $this->post(route('participants.store', $event))->assertNotFound();
        }
        $this->assertDatabaseCount('event_registrations', 0);
    }

    public function test_withdrawal_is_scoped_and_registered_events_cannot_return_to_draft(): void
    {
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($participant)->post(route('participants.store', $event))->assertRedirect();
        $this->actingAs($other)->delete(route('participants.destroy', $event), ['confirm_withdrawal' => 1, 'user_id' => $participant->id])->assertRedirect();
        $this->assertDatabaseCount('event_registrations', 1);
        $publication = route('events.publication.change', $event);
        $this->actingAs($event->creator)->patch($publication, ['action' => 'return_to_draft'])->assertSessionHasErrors('publication');
        $this->assertSame(EventState::Scheduled, $event->fresh()->state);
        $this->actingAs($participant)->delete(route('participants.destroy', $event))->assertSessionHasErrors('confirm_withdrawal');
        $this->delete(route('participants.destroy', $event), ['confirm_withdrawal' => 1])->assertRedirect();
        $this->assertDatabaseCount('event_registrations', 0);
        $this->actingAs($event->creator)->patch($publication, ['action' => 'return_to_draft'])->assertRedirect();
        $this->assertSame(EventState::Draft, $event->fresh()->state);
    }

    public function test_cancelled_events_preserve_registration_but_disable_access(): void
    {
        $event = $this->scheduled();
        $participant = User::factory()->create();
        $this->actingAs($participant)->post(route('participants.store', $event))->assertRedirect();
        $this->actingAs($event->creator)->patch(route('events.publication.change', $event), [
            'action' => 'cancel',
            'confirm_cancellation' => 1,
        ])->assertRedirect();
        $this->actingAs($participant)->get(route('participants.form', $event))->assertNotFound();
        $this->post(route('participants.store', $event))->assertNotFound();
        $this->assertDatabaseCount('event_registrations', 1);
        $this->artisan('trivia:purge-users', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('event_registrations', 1);
        $this->artisan('trivia:purge-users')->expectsConfirmation('Permanently delete every listed record?', 'yes')->assertSuccessful();
        $this->assertDatabaseCount('event_registrations', 0);
    }
}
