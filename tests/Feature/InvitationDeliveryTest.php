<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Models\TriviaEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvitationDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_address_gets_an_individual_serializable_mail_job(): void
    {
        Bus::fake();
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $this->actingAs($event->creator);
        $this->post(route('events.invite', $event), ['email' => 'host-one@example.test;host-two@example.test'])
            ->assertSessionHasNoErrors();
        $this->post(route('events.participant-invitations.store', $event), ['email' => 'player-one@example.test,player-two@example.test'])
            ->assertSessionHasNoErrors();
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertCount(0, $transport->messages());
        Bus::assertDispatchedTimes(SendQueuedNotifications::class, 4);
        foreach (Bus::dispatched(SendQueuedNotifications::class) as $job) {
            $this->assertTrue($job->afterCommit);
            $this->assertSame(3, $job->tries);
            unserialize(serialize($job))->handle(app(ChannelManager::class));
        }

        $this->assertCount(4, $transport->messages());
        $recipients = [];
        foreach ($transport->messages() as $sent) {
            $message = $sent->getOriginalMessage();
            $this->assertCount(1, $message->getTo());
            $this->assertSame([], $message->getCc());
            $this->assertSame([], $message->getBcc());
            $recipients[] = $message->getTo()[0]->getAddress();
        }
        $this->assertEqualsCanonicalizing([
            'host-one@example.test', 'host-two@example.test',
            'player-one@example.test', 'player-two@example.test',
        ], $recipients);
    }

    public function test_cancelled_jobs_cannot_send_a_replacement_invitation_before_its_new_job(): void
    {
        Bus::fake();
        $this->freezeSecond();
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $this->actingAs($event->creator);
        $this->post(route('events.invite', $event), ['email' => 'host@example.test'])->assertSessionHasNoErrors();
        $this->post(route('events.participant-invitations.store', $event), ['email' => 'player@example.test'])->assertSessionHasNoErrors();
        $oldJobs = Bus::dispatched(SendQueuedNotifications::class)->all();
        $this->delete(route('events.invitations.cancel', [$event, $event->invitations()->sole()]))->assertSessionHasNoErrors();
        $this->delete(route('events.participant-invitations.destroy', [$event, $event->participantInvitations()->sole()]))->assertSessionHasNoErrors();
        $this->travel(1)->seconds();
        $this->post(route('events.invite', $event), ['email' => 'host@example.test'])->assertSessionHasNoErrors();
        $this->post(route('events.participant-invitations.store', $event), ['email' => 'player@example.test'])->assertSessionHasNoErrors();

        $transport = Mail::mailer('array')->getSymfonyTransport();
        foreach ($oldJobs as $job) {
            unserialize(serialize($job))->handle(app(ChannelManager::class));
        }
        $this->assertCount(0, $transport->messages());
        foreach (Bus::dispatched(SendQueuedNotifications::class)->slice(2) as $job) {
            unserialize(serialize($job))->handle(app(ChannelManager::class));
        }
        $this->assertCount(2, $transport->messages());
    }

    public function test_a_delayed_job_rechecks_authority_event_state_and_expiration(): void
    {
        Bus::fake();
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled])->fresh();
        $this->actingAs($event->creator);
        $this->post(route('events.invite', $event), ['email' => 'host@example.test'])->assertSessionHasNoErrors();
        $this->post(route('events.participant-invitations.store', $event), ['email' => 'player@example.test'])->assertSessionHasNoErrors();
        $jobs = Bus::dispatched(SendQueuedNotifications::class)->values();
        $event->hosts()->detach($event->created_by);
        $jobs[0]->handle(app(ChannelManager::class));
        $event->hosts()->attach($event->created_by);
        $event->state = EventState::Cancelled;
        $event->save();
        $jobs[1]->handle(app(ChannelManager::class));
        $event->state = EventState::Scheduled;
        $event->save();
        $this->travelTo($event->participantInvitations()->sole()->expires_at->addSecond());
        $jobs[1]->handle(app(ChannelManager::class));
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }
}
