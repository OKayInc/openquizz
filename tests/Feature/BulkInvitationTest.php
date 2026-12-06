<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Models\ParticipantInvitation;
use App\Models\TriviaEvent;
use App\Models\User;
use App\Notifications\HostInvited;
use App\Notifications\ParticipantInvited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class BulkInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Notification::fake();
    }

    public function test_participant_lists_accept_all_separators_and_send_one_invitation_per_normalized_address(): void
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $addresses = ['one@example.test', 'two@example.test', 'three@example.test'];
        $this->actingAs($event->creator)->post(route('events.participant-invitations.store', $event), [
            'email' => " ONE@example.test, two@example.test;\r\nthree@example.test\none@example.test ",
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('invitation_results', [
                ['email' => $addresses[0], 'status' => 'Queued'],
                ['email' => $addresses[1], 'status' => 'Queued'],
                ['email' => $addresses[2], 'status' => 'Queued'],
            ]);
        $this->assertEqualsCanonicalizing($addresses, $event->participantInvitations()->pluck('email')->all());
        Notification::assertCount(3);
        foreach ($addresses as $email) {
            $invitation = $event->participantInvitations()->where('email', $email)->sole();
            Notification::assertSentOnDemand(ParticipantInvited::class, fn ($message, $channels, $recipient) => $recipient->routes['mail'] === $email
                && $message->toMail($recipient)->actionUrl === $invitation->reviewUrl());
        }
        $this->assertDatabaseCount('event_registrations', 0);

        $this->post(route('events.participant-invitations.store', $event), ['email' => implode(';', $addresses)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('participant_invitations', 3);
        Notification::assertCount(3);
    }

    public function test_cohost_lists_deduplicate_addresses_and_keep_the_existing_resend_flow(): void
    {
        $event = TriviaEvent::factory()->create();
        $this->actingAs($event->creator)->post(route('events.invite', $event), [
            'email' => " FIRST@example.test;second@example.test,\nfirst@example.test ",
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('host_invitations', 2);
        Notification::assertCount(2);
        foreach (['first@example.test', 'second@example.test'] as $email) {
            Notification::assertSentOnDemand(HostInvited::class, fn ($message, $channels, $recipient) => $recipient->routes['mail'] === $email);
        }
        $this->assertSame(1, $event->hosts()->count());

        $this->post(route('events.invite', $event), ['email' => 'first@example.test'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('host_invitations', 2);
        Notification::assertCount(3);
    }

    public function test_both_forms_validate_the_entire_list_and_recipient_limit_before_issuing_any_invitations(): void
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $overLimit = implode(';', array_map(fn (int $number): string => 'person'.$number.'@example.test', range(1, 101)));
        $this->actingAs($event->creator);
        foreach (['events.invite', 'events.participant-invitations.store'] as $route) {
            foreach (['valid@example.test, invalid-address', 'valid@example.test;0', $overLimit, ['one@example.test', 'two@example.test']] as $input) {
                $this->post(route($route, $event), ['email' => $input])->assertSessionHasErrors('email');
            }
        }
        $this->assertDatabaseCount('host_invitations', 0);
        $this->assertDatabaseCount('participant_invitations', 0);
        Notification::assertNothingSent();

        $atLimit = implode(';', array_map(fn (int $number): string => 'person'.$number.'@example.test', range(1, 100)));
        $this->post(route('events.participant-invitations.store', $event), ['email' => $atLimit.';PERSON1@example.test'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('participant_invitations', 100);
        Notification::assertCount(100);
    }

    public function test_a_blocked_recipient_is_reported_and_other_recipients_can_still_be_invited(): void
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $hostEmail = $event->creator->email;
        $this->actingAs($event->creator);
        foreach (['events.invite' => HostInvited::class, 'events.participant-invitations.store' => ParticipantInvited::class] as $route => $notification) {
            $response = $this->post(route($route, $event), ['email' => $hostEmail.';new@example.test']);
            $response->assertRedirect()->assertSessionHasErrors('email')
                ->assertSessionHas('invitation_results', [
                    ['email' => $hostEmail, 'status' => 'Could not invite'],
                    ['email' => 'new@example.test', 'status' => 'Queued'],
                ]);
            $this->assertStringContainsString($hostEmail, session('errors')->first('email'));
            Notification::assertSentOnDemand($notification, fn ($message, $channels, $recipient) => $recipient->routes['mail'] === 'new@example.test');
        }
        $this->assertDatabaseCount('host_invitations', 1);
        $this->assertDatabaseCount('participant_invitations', 1);
    }

    public function test_bulk_invitation_does_not_extend_event_management_permissions(): void
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $this->actingAs(User::factory()->create());
        foreach (['events.invite', 'events.participant-invitations.store'] as $route) {
            $this->post(route($route, $event), ['email' => 'one@example.test;two@example.test'])->assertForbidden();
        }
        $this->assertDatabaseCount('host_invitations', 0);
        $this->assertDatabaseCount('participant_invitations', 0);
        Notification::assertNothingSent();
    }

    public function test_a_queue_failure_keeps_other_invitations_and_the_failed_participant_can_be_retried(): void
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        Notification::shouldReceive('send')->once()->with(
            Mockery::on(fn ($recipient) => $recipient->routes['mail'] === 'queued@example.test'),
            Mockery::type(ParticipantInvited::class)
        );
        Notification::shouldReceive('send')->once()->with(
            Mockery::on(fn ($recipient) => $recipient->routes['mail'] === 'retry@example.test'),
            Mockery::type(ParticipantInvited::class)
        )->andThrow(new RuntimeException('Queue unavailable'));

        $this->actingAs($event->creator)->post(route('events.participant-invitations.store', $event), [
            'email' => 'queued@example.test;retry@example.test',
        ])->assertRedirect()->assertSessionHasErrors('email');
        $this->assertDatabaseHas('participant_invitations', ['email' => 'queued@example.test', 'status' => 'pending']);
        $failed = ParticipantInvitation::where('email', 'retry@example.test')->sole();
        $this->assertSame('revoked', $failed->status);

        Notification::fake();
        $this->post(route('events.participant-invitations.store', $event), ['email' => 'retry@example.test'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $replacement = ParticipantInvitation::where('email', 'retry@example.test')->where('status', 'pending')->sole();
        $this->assertNotSame($failed->id, $replacement->id);
        Notification::assertSentOnDemand(ParticipantInvited::class);
        Notification::assertCount(1);
    }
}
