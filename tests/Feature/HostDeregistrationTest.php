<?php

namespace Tests\Feature;

use App\Domain\Billing\RefundPolicy;
use App\Domain\Events\EventState;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostDeregistrationTest extends TestCase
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

    private function register(TriviaEvent $event, User $participant): EventRegistration
    {
        $registration = new EventRegistration;
        $registration->user()->associate($participant);
        $registration->event()->associate($event);
        $registration->save();

        return $registration;
    }

    public function test_cohost_can_remove_one_registration_after_confirmation_and_retry_cannot_remove_a_new_registration(): void
    {
        $event = $this->scheduled();
        $otherEvent = $this->scheduled();
        $cohost = User::factory()->create();
        $event->hosts()->attach($cohost->id);
        $participant = User::factory()->create();
        $entry = $this->register($event, $participant);
        $other = $this->register($otherEvent, $participant);
        $url = route('events.registrations.destroy', [$event, $entry->id]);

        $this->actingAs($cohost)->get(route('events.show', $event))->assertOk()->assertSee($url);
        $this->delete($url)->assertSessionHasErrors('confirm_removal');
        $this->assertDatabaseHas('event_registrations', ['id' => $entry->id]);
        $this->delete($url, ['confirm_removal' => 1])->assertRedirect();
        $this->assertDatabaseMissing('event_registrations', ['id' => $entry->id]);
        $this->assertDatabaseHas('event_registrations', ['id' => $other->id]);
        $this->assertDatabaseHas('event_deregistrations', [
            'registration_id' => $entry->id, 'removed_by' => $cohost->id, 'user_id' => $participant->id,
            'refund_policy' => null, 'refund_status' => 'not_applicable',
        ]);

        $this->actingAs($participant)->post(route('participants.store', $event))->assertRedirect();
        $replacement = $event->registrations()->sole();
        $this->actingAs($cohost)->delete($url, ['confirm_removal' => 1])->assertNotFound();
        $this->assertDatabaseHas('event_registrations', ['id' => $replacement->id]);
        $this->assertDatabaseCount('event_deregistrations', 1);
    }

    public function test_actions_are_private_event_scoped_and_closed_when_an_event_is_cancelled(): void
    {
        $event = $this->scheduled();
        $otherEvent = $this->scheduled();
        $participant = User::factory()->create();
        $entry = $this->register($event, $participant);
        $preview = route('events.registrations.confirm-clear', $event);
        $single = route('events.registrations.destroy', [$event, $entry->id]);
        $bulk = route('events.registrations.clear', $event);

        $this->get($preview)->assertRedirect(route('login'));
        foreach ([$participant, $otherEvent->creator] as $outsider) {
            $this->actingAs($outsider)->get($preview)->assertForbidden();
            $this->delete($single, ['confirm_removal' => 1])->assertForbidden();
            $this->delete($bulk, ['confirm_removal' => 1, 'snapshot' => str_repeat('a', 64)])->assertForbidden();
        }
        $this->get(route('participants.show', $event))->assertOk()->assertDontSee($single)->assertDontSee($preview);
        $this->actingAs($otherEvent->creator)
            ->delete(route('events.registrations.destroy', [$otherEvent, $entry->id]), ['confirm_removal' => 1])
            ->assertNotFound();

        $event->state = EventState::Cancelled;
        $event->save();
        $this->actingAs($event->creator)->get(route('events.show', $event))->assertOk()->assertDontSee($single)->assertDontSee($preview);
        $this->get($preview)->assertStatus(422);
        $this->delete($single, ['confirm_removal' => 1])->assertStatus(422);
        $this->assertDatabaseHas('event_registrations', ['id' => $entry->id]);
        $this->assertDatabaseCount('event_deregistrations', 0);
    }

    public function test_bulk_removal_verifies_the_roster_even_when_total_count_did_not_change(): void
    {
        $event = $this->scheduled();
        $other = $this->scheduled();
        $player = User::factory()->create();
        $this->register($event, $player);
        $this->register($event, User::factory()->create());
        $protected = $this->register($other, $player);
        $preview = route('events.registrations.confirm-clear', $event);
        $clear = route('events.registrations.clear', $event);

        $first = $this->actingAs($event->creator)->get($preview)->assertOk()->assertSeeText($event->name)->viewData('preview');
        $this->assertSame(2, $first['count']);
        $this->delete($clear, ['snapshot' => $first['snapshot']])->assertSessionHasErrors('confirm_removal');
        $this->assertSame(2, $event->registrations()->count());

        $this->actingAs($player)->delete(route('participants.destroy', $event), ['confirm_withdrawal' => 1])->assertRedirect();
        $this->post(route('participants.store', $event))->assertRedirect();
        $this->actingAs($event->creator)->delete($clear, ['confirm_removal' => 1, 'snapshot' => $first['snapshot']])->assertSessionHasErrors('snapshot');
        $this->assertSame(2, $event->registrations()->count());

        $owner = User::factory()->owner()->create();
        $updated = $this->actingAs($owner)->get($preview)->assertOk()->viewData('preview');
        $this->assertNotSame($first['snapshot'], $updated['snapshot']);
        $this->delete($clear, ['confirm_removal' => 1, 'snapshot' => $updated['snapshot']])->assertRedirect();
        $this->assertSame(0, $event->registrations()->count());
        $this->assertDatabaseHas('event_registrations', ['id' => $protected->id]);
        $this->assertDatabaseCount('event_deregistrations', 3);
        $this->get($preview)->assertOk()->assertSeeText('This event has no registered participants.');
    }

    public function test_paid_removal_applies_the_event_policy_and_preserves_the_account(): void
    {
        $event = $this->scheduled([
            'payment_required' => true, 'admission_price_minor' => 1000, 'admission_currency' => 'CAD',
            'refund_policy' => 'full_refund',
        ]);
        $participant = User::factory()->create();
        $entry = $this->register($event, $participant);

        $this->actingAs($event->creator)->get(route('events.show', $event))->assertOk()
            ->assertSeeText(RefundPolicy::termsDescription($event))->assertSeeText(RefundPolicy::notice($event))
            ->assertSee(RefundPolicy::quote($event));
        $this->get(route('events.registrations.confirm-clear', $event))->assertOk()
            ->assertSeeText(RefundPolicy::termsDescription($event))->assertSeeText(RefundPolicy::notice($event));
        $this->delete(route('events.registrations.destroy', [$event, $entry->id]), [
            'confirm_removal' => 1, 'refund_status' => 'refunded', 'refund_basis_points' => 0,
        ])->assertSessionHasErrors('refund_quote');
        $this->delete(route('events.registrations.destroy', [$event, $entry->id]), [
            'confirm_removal' => 1, 'refund_status' => 'refunded', 'refund_basis_points' => 0,
            'refund_quote' => RefundPolicy::quote($event),
        ])->assertRedirect();
        $this->assertDatabaseHas('event_deregistrations', [
            'registration_id' => $entry->id, 'user_id' => $participant->id,
            'removed_by' => $event->creator->id, 'refund_policy' => 'full_refund', 'refund_status' => 'awaiting_payment_check',
            'refund_basis_points' => 10000,
        ]);
        $this->assertDatabaseHas('users', ['id' => $participant->id]);
        $this->assertDatabaseMissing('event_registrations', ['id' => $entry->id]);

        $this->patch(route('events.publication.change', $event), ['action' => 'return_to_draft'])->assertRedirect();
        $this->patch(route('events.settings.update', $event), [
            'visibility' => 'public', 'participation_mode' => 'individual', 'answer_mode' => 'direct',
            'correct_points' => 10, 'incorrect_penalty' => 20, 'question_time_limit_seconds' => 30,
            'payment_required' => 1, 'admission_price' => '10.00', 'admission_currency' => 'CAD',
            'password_required' => 0, 'refund_policy' => 'no_refund',
        ])->assertRedirect(route('events.settings.edit', $event));
        $this->assertSame('no_refund', $event->fresh()->refund_policy);
        $this->assertDatabaseHas('event_deregistrations', [
            'registration_id' => $entry->id, 'refund_policy' => 'full_refund', 'refund_status' => 'awaiting_payment_check',
            'refund_basis_points' => 10000,
        ]);
    }

    public function test_bulk_paid_removal_preserves_no_refund_or_legacy_unspecified_policy(): void
    {
        $participant = User::factory()->create();
        foreach ([['no_refund', 'not_refundable'], [null, 'policy_unset']] as [$policy, $expectedStatus]) {
            $event = $this->scheduled([
                'payment_required' => true, 'admission_price_minor' => 1000, 'admission_currency' => 'CAD',
                'refund_policy' => $policy,
            ]);
            $entry = $this->register($event, $participant);
            $preview = $this->actingAs($event->creator)->get(route('events.registrations.confirm-clear', $event))
                ->assertOk()->assertSeeText(RefundPolicy::notice($event))->viewData('preview');
            $this->delete(route('events.registrations.clear', $event), [
                'confirm_removal' => 1, 'snapshot' => $preview['snapshot'],
            ])->assertRedirect();

            $this->assertDatabaseMissing('event_registrations', ['id' => $entry->id]);
            $this->assertDatabaseHas('event_deregistrations', [
                'registration_id' => $entry->id, 'refund_policy' => $policy, 'refund_status' => $expectedStatus,
                'refund_basis_points' => $policy === null ? null : 0,
            ]);
        }
    }

    public function test_paid_deregistrations_require_fresh_confirmation_after_a_refund_cutoff(): void
    {
        $start = CarbonImmutable::parse('2030-04-20 15:00:00', 'UTC');
        $this->travelTo($start->subDays(7));
        $event = $this->scheduled([
            'scheduled_at' => $start, 'payment_required' => true, 'admission_price_minor' => 2500, 'admission_currency' => 'CAD',
            'refund_policy' => 'custom', 'refund_terms' => [
                'base_bps' => 0,
                'tiers' => [['cutoff_minutes' => 10080, 'bps' => 10000], ['cutoff_minutes' => 2880, 'bps' => 5000]],
            ],
        ]);
        $player = User::factory()->create();
        $self = $this->register($event, $player);
        $hostTarget = $this->register($event, User::factory()->create());
        $bulkEntries = [$this->register($event, User::factory()->create()), $this->register($event, User::factory()->create())];
        $selfUrl = route('participants.destroy', $event);
        $hostUrl = route('events.registrations.destroy', [$event, $hostTarget->id]);
        $bulkUrl = route('events.registrations.clear', $event);
        $quote = RefundPolicy::quote($event);

        $this->get(route('participants.show', $event))->assertOk()
            ->assertSeeText(RefundPolicy::termsDescription($event))->assertSeeText(RefundPolicy::notice($event));
        $this->actingAs($player)->get(route('participants.form', $event))->assertOk()->assertSee($quote);
        $this->actingAs($event->creator)->get(route('events.show', $event))->assertOk()->assertSee($quote);
        $preview = $this->get(route('events.registrations.confirm-clear', $event))->assertOk()->viewData('preview');

        $this->travelTo($start->subDays(7)->addSecond());
        $newQuote = RefundPolicy::quote($event);
        $this->assertNotSame($quote, $newQuote);
        $this->delete($bulkUrl, ['snapshot' => $preview['snapshot'], 'confirm_removal' => 1])->assertSessionHasErrors('snapshot');
        $this->delete($hostUrl, ['refund_quote' => $quote, 'confirm_removal' => 1])->assertSessionHasErrors('refund_quote');
        $this->actingAs($player)->delete($selfUrl, ['registration_id' => $self->id, 'confirm_withdrawal' => 1, 'refund_quote' => $quote])
            ->assertSessionHasErrors('refund_quote');
        $this->assertDatabaseCount('event_deregistrations', 0);
        $this->assertDatabaseCount('event_registrations', 4);

        $this->get(route('participants.form', $event))->assertOk()->assertSee($newQuote)->assertSeeText(RefundPolicy::notice($event));
        $this->delete($selfUrl, [
            'registration_id' => $self->id, 'confirm_withdrawal' => 1, 'refund_quote' => $newQuote, 'refund_basis_points' => 10000,
        ])->assertRedirect(route('participants.show', $event));
        $this->assertDatabaseHas('event_deregistrations', ['registration_id' => $self->id, 'refund_basis_points' => 5000]);
        $this->get(route('dashboard'))->assertOk()->assertSeeText('50%');

        $this->actingAs($event->creator)->delete($hostUrl, ['refund_quote' => $newQuote, 'confirm_removal' => 1])->assertRedirect();
        $this->assertDatabaseHas('event_deregistrations', ['registration_id' => $hostTarget->id, 'refund_basis_points' => 5000]);
        $updated = $this->get(route('events.registrations.confirm-clear', $event))->assertOk()->viewData('preview');
        $this->assertSame(2, $updated['count']);
        $this->delete($bulkUrl, ['snapshot' => $updated['snapshot'], 'confirm_removal' => 1])->assertRedirect();
        foreach ($bulkEntries as $entry) {
            $this->assertDatabaseHas('event_deregistrations', ['registration_id' => $entry->id, 'refund_basis_points' => 5000]);
        }
        $this->assertDatabaseCount('event_registrations', 0);
    }
}
