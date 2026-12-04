<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Models\TriviaEvent;
use App\Models\User;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_and_health_routes_work_without_game_data(): void
    {
        $this->withoutVite();
        $this->get('/')
            ->assertOk()
            ->assertSee('Trivia System')
            ->assertSee('href="'.route('participants.index').'"', false);
        $this->get('/up')->assertOk();
    }

    public function test_fixtures_are_idempotent_with_event_scoped_host_membership(): void
    {
        $this->seed(FoundationSeeder::class);
        $this->seed(FoundationSeeder::class);
        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('trivia_events', 2);
        $this->assertSame(3, DB::table('event_hosts')->count());
        $this->assertTrue(User::where('email', 'owner@trivia.test')->firstOrFail()->is_system_owner);
        $this->assertSame(EventState::Draft, TriviaEvent::firstOrFail()->state);
    }

    public function test_fixtures_are_refused_in_production_even_when_explicitly_requested(): void
    {
        $this->app->instance('env', 'production');
        $this->expectException(LogicException::class);
        (new FoundationSeeder)->run();
    }

    public function test_production_home_does_not_expose_diagnostics(): void
    {
        $this->withoutVite();
        $this->app->instance('env', 'production');
        config(['trivia.diagnostics_enabled' => true, 'broadcasting.connections.reverb.secret' => 'private-test-secret']);
        $this->withSession(['_token' => 'test-session-token'])->withHeader('X-CSRF-TOKEN', 'test-session-token');
        $this->get('/')->assertOk()->assertDontSee('id="foundation-probe"', false)->assertDontSee('private-test-secret');
        $this->postJson('/_diagnostics/probe', ['probe_id' => fake()->uuid()])->assertNotFound();
    }
}
