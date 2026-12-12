<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EventSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function settings(array $overrides = []): array
    {
        return array_replace([
            'description' => 'A team trivia night.',
            'scheduled_at' => '2027-01-12T00:30',
            'visibility' => 'invitation_only',
            'payment_required' => '0',
            'password_required' => '1',
            'password' => 'test-event-password',
            'participation_mode' => 'team',
            'answer_mode' => 'direct',
            'correct_points' => '15',
            'incorrect_penalty' => '25',
            'question_time_limit_seconds' => '45',
        ], $overrides);
    }

    public function test_draft_defaults_and_free_password_protected_configuration(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create()->fresh();
        $this->assertSame('UTC', $event->timezone);
        $this->assertSame(10, $event->correct_points);
        $this->assertSame(20, $event->incorrect_penalty);
        $this->assertSame('individual', $event->participation_mode->value);
        $this->assertSame('buzzer', $event->answer_mode->value);
        $this->actingAs($event->creator)->get(route('events.settings.edit', $event))->assertOk();
        $this->patch(route('events.settings.update', $event), $this->settings([
            'state' => 'live',
            'created_by' => User::factory()->create()->id,
        ]))->assertRedirect(route('events.settings.edit', $event));
        $event = $event->fresh();
        $this->assertSame('draft', $event->state->value);
        $this->assertSame('team', $event->participation_mode->value);
        $this->assertSame('direct', $event->answer_mode->value);
        $this->assertSame('invitation_only', $event->visibility->value);
        $this->assertSame('2027-01-12T00:30', $event->scheduled_at->utc()->format('Y-m-d\TH:i'));
        $this->assertSame(15, $event->scoreRules()->correctPoints);
        $this->assertSame(25, $event->scoreRules()->incorrectPenalty);
        $this->assertSame(45, $event->question_time_limit_seconds);
        $this->assertFalse($event->admissionRules()->paymentRequired);
        $this->assertTrue($event->admissionRules()->passwordRequired);
        $this->assertTrue(Hash::check('test-event-password', $event->password_hash));
        $this->assertArrayNotHasKey('password_hash', $event->toArray());
        $this->get(route('events.settings.edit', $event))->assertOk()->assertDontSee($event->password_hash);
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.configured', 'trivia_event_id' => $event->id]);
    }

    public function test_gameplay_rules_are_event_scoped_and_validated(): void
    {
        $event = TriviaEvent::factory()->create()->fresh();
        $url = route('events.settings.update', $event);
        $this->assertSame('all', $event->scoring_mode);
        $this->assertSame('any', $event->team_answer_mode);
        $this->assertTrue($event->allow_ties);
        $this->assertSame(10, $event->speaking_seconds);
        $settings = $this->settings(['scoring_mode' => 'first', 'team_answer_mode' => 'captain', 'allow_ties' => '0', 'speaking_seconds' => 15]);
        $this->actingAs($event->creator)->patch($url, $settings)->assertSessionHasNoErrors();
        $this->patchJson($url, $this->settings(['scoring_mode' => 'extra', 'team_answer_mode' => 'all', 'allow_ties' => 'sometimes', 'speaking_seconds' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors(['scoring_mode', 'team_answer_mode', 'allow_ties', 'speaking_seconds']);
        $event->refresh();
        $this->assertSame('first', $event->scoring_mode);
        $this->assertSame('captain', $event->team_answer_mode);
        $this->assertFalse($event->allow_ties);
        $this->assertSame(15, $event->speaking_seconds);
    }

    public function test_event_inherits_its_creators_zone_once_and_its_host_can_schedule_in_another_zone(): void
    {
        $this->withoutVite();
        $host = User::factory()->create(['timezone' => 'America/Toronto', 'can_create_events' => true]);
        $this->actingAs($host)->post(route('events.store'), ['name' => 'Paris trivia'])->assertRedirect();
        $event = TriviaEvent::sole();
        $this->assertSame('America/Toronto', $event->timezone);
        $settings = $this->settings([
            'scheduled_at' => '2027-07-15T20:30',
            'visibility' => 'public',
            'participation_mode' => 'individual',
        ]);
        $url = route('events.settings.update', $event);
        $this->patch($url, $settings)->assertSessionHasNoErrors();
        $this->assertSame('2027-07-16 00:30:00', $event->fresh()->getRawOriginal('scheduled_at'));

        $this->put(route('timezone.update'), ['timezone' => 'Asia/Kathmandu'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('trivia_events', [
            'id' => $event->id, 'timezone' => 'America/Toronto', 'scheduled_at' => '2027-07-16 00:30:00',
        ]);
        $this->patch($url, $settings + ['timezone' => 'Europe/Paris'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('trivia_events', [
            'id' => $event->id, 'timezone' => 'Europe/Paris', 'scheduled_at' => '2027-07-15 18:30:00',
        ]);
        $this->assertSame('Asia/Kathmandu', $host->fresh()->timezone);
    }

    public function test_cohost_edits_in_event_time_and_participant_sees_the_same_start_in_their_own_timezone(): void
    {
        $this->withoutVite();
        $event = TriviaEvent::factory()->create(['timezone' => 'Europe/Paris', 'scheduled_at' => '2027-07-15 18:30:00']);
        $cohost = User::factory()->create(['timezone' => 'America/Vancouver']);
        $event->hosts()->attach($cohost);
        $this->actingAs($cohost)->get(route('events.settings.edit', $event))->assertOk()->assertSee('2027-07-15T20:30');
        $this->patch(route('events.settings.update', $event), $this->settings([
            'scheduled_at' => '2027-07-15T20:30', 'visibility' => 'public', 'participation_mode' => 'individual',
        ]))->assertSessionHasNoErrors();
        $event->refresh();
        $this->assertSame('2027-07-15 18:30:00', $event->getRawOriginal('scheduled_at'));
        $this->assertSame('Europe/Paris', $event->timezone);
        $event->state = EventState::Scheduled;
        $event->save();
        $this->get(route('events.publication.review', $event))->assertOk()->assertSeeText('2027-07-15 20:30 Europe/Paris (UTC+02:00)');
        $this->actingAs(User::factory()->create(['timezone' => 'America/Vancouver']));
        foreach ([route('participants.index'), route('participants.show', $event), route('participants.form', $event)] as $page) {
            $this->get($page)->assertOk()->assertSeeText('2027-07-15 11:30 America/Vancouver (UTC-07:00)');
        }
    }

    public function test_invalid_zone_and_spring_gap_cannot_replace_a_saved_start(): void
    {
        $event = TriviaEvent::factory()->create(['scheduled_at' => '2027-05-01 11:00:00']);
        $url = route('events.settings.update', $event);
        $this->actingAs($event->creator)->patch($url, $this->settings(['timezone' => 'Unknown/Zone']))
            ->assertSessionHasErrors('timezone');
        $this->patch($url, $this->settings(['timezone' => 'America/Toronto', 'scheduled_at' => '2027-03-14T02:30']))
            ->assertSessionHasErrors('scheduled_at');
        $this->assertDatabaseHas('trivia_events', [
            'id' => $event->id, 'timezone' => 'UTC', 'scheduled_at' => '2027-05-01 11:00:00',
        ]);
    }

    public function test_fall_back_requires_a_choice_and_preserves_the_saved_occurrence_on_an_unrelated_edit(): void
    {
        $event = TriviaEvent::factory()->create();
        $url = route('events.settings.update', $event);
        $settings = $this->settings(['timezone' => 'America/Toronto', 'scheduled_at' => '2027-11-07T01:30']);
        $this->actingAs($event->creator)->patch($url, $settings)->assertSessionHasErrors('scheduled_occurrence');
        $this->assertNull($event->fresh()->scheduled_at);
        foreach (['first' => '05:30:00', 'second' => '06:30:00'] as $occurrence => $utc) {
            $this->patch($url, $settings + ['scheduled_occurrence' => $occurrence])->assertSessionHasNoErrors();
            $this->assertSame('2027-11-07 '.$utc, $event->fresh()->getRawOriginal('scheduled_at'));
        }
        $settings['description'] = 'A new description';
        $this->patch($url, $settings)->assertSessionHasNoErrors();
        $this->assertSame('2027-11-07 06:30:00', $event->fresh()->getRawOriginal('scheduled_at'));
    }

    public function test_password_can_be_kept_rotated_or_disabled_independent_of_payment(): void
    {
        $event = TriviaEvent::factory()->create();
        $url = route('events.settings.update', $event);
        $this->actingAs($event->creator)->patch($url, $this->settings())->assertRedirect();
        $hash = $event->fresh()->password_hash;
        $this->patch($url, $this->settings(['password' => null, 'payment_required' => '1']))->assertRedirect();
        $this->assertSame($hash, $event->fresh()->password_hash);
        $this->assertTrue($event->fresh()->admissionRules()->paymentRequired);
        $this->patch($url, $this->settings(['password' => 'another-password']))->assertRedirect();
        $this->assertTrue(Hash::check('another-password', $event->fresh()->password_hash));
        $this->patch($url, $this->settings(['password' => null, 'password_required' => '0']))->assertRedirect();
        $this->assertNull($event->fresh()->password_hash);
    }

    public function test_validation_rejects_invalid_score_time_modes_and_missing_new_password(): void
    {
        $event = TriviaEvent::factory()->create();
        $url = route('events.settings.update', $event);
        $this->actingAs($event->creator)->patch($url, $this->settings([
            'incorrect_penalty' => '15',
            'question_time_limit_seconds' => '0',
            'answer_mode' => 'invalid',
            'scheduled_at' => '2027-02-31T10:00',
        ]))->assertSessionHasErrors(['incorrect_penalty', 'question_time_limit_seconds', 'answer_mode', 'scheduled_at']);
        $this->patch($url, $this->settings(['password' => null]))->assertSessionHasErrors('password');
        $this->assertSame(10, $event->fresh()->correct_points);
        $this->assertNull($event->fresh()->password_hash);
    }

    public function test_event_scope_revocation_owner_and_draft_lock(): void
    {
        $event = TriviaEvent::factory()->create();
        $cohost = User::factory()->create();
        $outsider = User::factory()->create();
        $owner = User::factory()->owner()->create();
        $url = route('events.settings.update', $event);
        $this->actingAs($outsider)->get(route('events.settings.edit', $event))->assertForbidden();
        $this->patch($url, $this->settings())->assertForbidden();
        $event->hosts()->attach($cohost);
        $this->actingAs($cohost)->patch($url, $this->settings())->assertRedirect();
        $event->hosts()->detach($cohost);
        $this->patch($url, $this->settings())->assertForbidden();
        $this->actingAs($owner)->patch($url, $this->settings())->assertRedirect();
        $event->state = EventState::Scheduled;
        $event->save();
        $this->get(route('events.settings.edit', $event))->assertStatus(422);
        $this->patch($url, $this->settings())->assertStatus(422);
    }
}
