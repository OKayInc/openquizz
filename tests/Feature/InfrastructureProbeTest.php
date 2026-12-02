<?php

namespace Tests\Feature;

use App\Events\InfrastructureProbeCompleted;
use App\Jobs\RunInfrastructureProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class InfrastructureProbeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'local');
        config(['trivia.diagnostics_enabled' => true]);
        $this->withSession(['_token' => 'test-session-token'])->withHeader('X-CSRF-TOKEN', 'test-session-token');
    }

    public function test_probe_is_queued_and_not_run_inside_http_request(): void
    {
        Bus::fake();
        $id = (string) Str::uuid();
        $this->postJson('/_diagnostics/probe', ['probe_id' => $id])->assertAccepted()->assertJson(['queued' => true, 'probe_id' => $id]);
        Bus::assertDispatched(RunInfrastructureProbe::class, fn ($job) => $job->probeId === $id);
        Bus::assertNotDispatchedSync(RunInfrastructureProbe::class);
    }

    public function test_invalid_probe_ids_are_rejected_before_dispatch(): void
    {
        Bus::fake();
        $this->postJson('/_diagnostics/probe', ['probe_id' => 'events.1.hosts'])->assertUnprocessable();
        Bus::assertNothingDispatched();
    }

    public function test_disabled_diagnostics_do_not_enqueue_work(): void
    {
        config(['trivia.diagnostics_enabled' => false]);
        Bus::fake();
        $this->postJson('/_diagnostics/probe', ['probe_id' => (string) Str::uuid()])->assertNotFound();
        Bus::assertNothingDispatched();
    }

    public function test_worker_broadcasts_only_the_probe_identifier_and_server_time(): void
    {
        Event::fake([InfrastructureProbeCompleted::class]);
        $id = (string) Str::uuid();
        (new RunInfrastructureProbe($id))->handle();
        Event::assertDispatched(InfrastructureProbeCompleted::class, function ($event) use ($id): bool {
            $this->assertSame(['probe_id', 'processed_at'], array_keys($event->broadcastWith()));
            $this->assertSame('diagnostics.'.$id, $event->broadcastOn()[0]->name);

            return $event->probeId === $id;
        });
    }

    public function test_previously_queued_diagnostic_is_ignored_by_production_worker(): void
    {
        Event::fake();
        $this->app->instance('env', 'production');
        (new RunInfrastructureProbe((string) Str::uuid()))->handle();
        Event::assertNotDispatched(InfrastructureProbeCompleted::class);
    }
}
