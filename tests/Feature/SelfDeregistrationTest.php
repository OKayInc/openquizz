<?php

namespace Tests\Feature;

use App\Domain\Billing\RefundPolicy;
use App\Domain\Events\EventState;
use App\Domain\Events\EventVisibility;
use App\Domain\Participants\ParticipationMode;
use App\Models\EventRegistration;
use App\Models\TriviaEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SelfDeregistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_participant_can_find_and_withdraw_their_paid_private_registration(): void
    {
        $event = TriviaEvent::factory()->create([
            'name' => 'Private paid team event',
            'state' => EventState::Scheduled,
            'visibility' => EventVisibility::InvitationOnly,
            'participation_mode' => ParticipationMode::Team,
            'payment_required' => true,
            'refund_policy' => 'full_refund',
            'admission_price_minor' => 2500,
            'admission_currency' => 'CAD',
        ]);
        $participant = User::factory()->create();
        $registration = new EventRegistration;
        $registration->user()->associate($participant);
        $event->registrations()->save($registration);
        $form = route('participants.form', $event);
        $withdraw = route('participants.destroy', $event);
        $request = ['registration_id' => $registration->id, 'confirm_withdrawal' => 1, 'refund_quote' => RefundPolicy::quote($event)];

        $this->get($form)->assertRedirect(route('login'));
        $this->delete($withdraw, $request)->assertRedirect(route('login'));
        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get(route('dashboard'))->assertOk()->assertDontSeeText($event->name);
        $this->get($form)->assertNotFound();
        $this->delete($withdraw, $request)->assertNotFound();
        $this->assertDatabaseHas('event_registrations', ['id' => $registration->id]);

        $this->actingAs($participant)->get(route('dashboard'))->assertOk()->assertSeeText('My registrations')->assertSee($form);
        $this->get(route('participants.show', $event))->assertNotFound();
        $this->get($form)->assertOk()->assertSeeText('Withdraw registration')
            ->assertSeeText(RefundPolicy::termsDescription($event))
            ->assertSeeText(RefundPolicy::notice($event))
            ->assertSee($request['refund_quote'])
            ->assertSee($registration->id)->assertDontSeeText('Register for event');
        $this->delete($withdraw, ['registration_id' => $registration->id])->assertSessionHasErrors('confirm_withdrawal');
        $this->delete($withdraw, ['registration_id' => $registration->id, 'confirm_withdrawal' => 1])
            ->assertSessionHasErrors('refund_quote');
        $this->delete($withdraw, $request)->assertRedirect(route('dashboard'));
        $this->assertDatabaseMissing('event_registrations', ['id' => $registration->id]);
        $this->assertDatabaseCount('event_deregistrations', 1);
        $this->assertDatabaseHas('event_deregistrations', ['refund_status' => 'awaiting_payment_check', 'refund_basis_points' => 10000]);
        $this->get(route('dashboard'))->assertOk()->assertDontSee($form)
            ->assertSeeText('Paid deregistrations')->assertSeeText($event->name)
            ->assertSeeText('100%')->assertSeeText(RefundPolicy::statusLabel('awaiting_payment_check'));
        $this->get($form)->assertNotFound();

        $this->actingAs($outsider)->get(route('dashboard'))->assertOk()
            ->assertDontSeeText($event->name)->assertDontSeeText('Paid deregistrations');
        $this->get(route('events.show', $event))->assertForbidden();
        $this->actingAs($event->creator)->get(route('events.show', $event))->assertOk()
            ->assertSeeText($participant->name)->assertSeeText('100%')->assertSeeText(RefundPolicy::statusLabel('awaiting_payment_check'));
        $otherEvent = TriviaEvent::factory()->create(['created_by' => $event->created_by]);
        $this->get(route('events.show', $otherEvent))->assertOk()
            ->assertDontSeeText($participant->name)->assertDontSeeText('Paid deregistrations');
    }

    public function test_duplicate_withdrawal_and_stale_form_cannot_remove_a_new_registration(): void
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled]);
        $participant = User::factory()->create();
        $this->actingAs($participant)->post(route('participants.store', $event))->assertRedirect();
        $first = $event->registrations()->sole();
        $withdraw = route('participants.destroy', $event);
        $original = ['registration_id' => $first->id, 'confirm_withdrawal' => 1];
        $this->get(route('participants.show', $event))->assertOk()->assertSeeText('Manage my registration');

        $this->delete($withdraw, $original)->assertRedirect(route('participants.show', $event));
        $this->delete($withdraw, $original)->assertRedirect();
        $this->assertDatabaseCount('event_deregistrations', 1);
        $this->post(route('participants.store', $event))->assertRedirect();
        $second = $event->registrations()->sole();
        $this->assertNotSame($first->id, $second->id);

        $this->delete($withdraw, $original)->assertRedirect();
        $this->delete($withdraw, ['confirm_withdrawal' => 1])->assertSessionHasErrors('registration_id');
        $this->assertDatabaseHas('event_registrations', ['id' => $second->id]);
        $this->assertDatabaseCount('event_deregistrations', 1);
        $this->assertDatabaseCount('audit_entries', 3);
        $this->get(route('dashboard'))->assertOk()->assertDontSeeText('Paid deregistrations');
    }
}
