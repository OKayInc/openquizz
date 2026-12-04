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
