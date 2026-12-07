<?php

namespace Tests\Feature;

use App\Domain\Events\EventState;
use App\Domain\Gameplay\LiveGame;
use App\Domain\Gameplay\QuestionState;
use App\Domain\Questions\QuestionMedia;
use App\Models\TriviaEvent;
use App\Models\TriviaQuestion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LiveGameTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
    }

    private function game(int $count = 2): TriviaEvent
    {
        $event = TriviaEvent::factory()->create(['state' => EventState::Scheduled]);
        for ($i = 1; $i <= $count; $i++) {
            $question = new TriviaQuestion;
            $question->id = (string) Str::uuid7();
            $question->trivia_event_id = $event->id;
            $question->position = $i;
            $question->prompt = 'Question '.$i;
            $question->answer_type = 'text';
            $question->exact_answer = 'PRIVATE-ANSWER-'.$i;
            $question->save();
        }

        return $event;
    }

    public function test_gameplay_sequences_questions_and_never_leaks_unrevealed_answers(): void
    {
        $event = $this->game();
        $this->actingAs($event->creator);
        $url = route('game.command', $event);
        $this->postJson($url, ['action' => 'start'])->assertOk();
        $this->assertSame(EventState::Live, $event->fresh()->state);
        $rounds = $event->liveRounds()->orderBy('position')->get();
        $this->assertCount(2, $rounds);
        $this->assertTrue(Str::isUuid($rounds[0]->id));
        $this->postJson($url, ['action' => 'open', 'round_id' => $rounds[1]->id])->assertOk();
        $this->assertSame($rounds[1]->id, $event->fresh()->active_live_round_id);
        $this->postJson($url, ['action' => 'open'])->assertStatus(422);
        $this->getJson(route('game.state', $event))->assertOk()
            ->assertSee('Question 2')->assertDontSee('PRIVATE-ANSWER');
        $this->postJson($url, ['action' => 'close', 'round_id' => $rounds[1]->id])->assertOk();
        $this->postJson($url, ['action' => 'reveal', 'round_id' => $rounds[1]->id])->assertOk();
        $this->getJson(route('game.state', $event))->assertSee('PRIVATE-ANSWER-2');
        $this->postJson($url, ['action' => 'open'])->assertOk();
        $this->assertSame($rounds[0]->id, $event->fresh()->active_live_round_id);
        $this->postJson($url, ['action' => 'complete'])->assertStatus(422);
        $this->postJson($url, ['action' => 'void', 'round_id' => $rounds[0]->id])->assertOk();
        $this->postJson($url, ['action' => 'complete'])->assertOk();
        $this->assertSame(EventState::Completed, $event->fresh()->state);
    }

    public function test_pause_freezes_remaining_seconds_and_deadline_expiry_closes_once(): void
    {
        CarbonImmutable::setTestNow('2026-12-07T12:00:00Z');
        try {
            $event = $this->game(1);
            $this->actingAs($event->creator);
            $url = route('game.command', $event);
            $this->postJson($url, ['action' => 'start'])->assertOk();
            $this->postJson($url, ['action' => 'open'])->assertOk();
            CarbonImmutable::setTestNow('2026-12-07T12:00:10Z');
            $this->postJson($url, ['action' => 'pause'])->assertOk();
            $round = $event->liveRounds()->sole();
            $this->assertSame(20, $round->remaining_seconds);
            $this->assertNull($round->deadline_at);
            CarbonImmutable::setTestNow('2026-12-07T12:09:00Z');
            app(LiveGame::class)->expire($event, $round->id);
            $this->assertSame(QuestionState::Open, $round->fresh()->state);
            $this->postJson($url, ['action' => 'resume'])->assertOk();
            $this->assertSame('2026-12-07 12:09:20', $round->fresh()->deadline_at->format('Y-m-d H:i:s'));
            CarbonImmutable::setTestNow('2026-12-07T12:09:20Z');
            app(LiveGame::class)->expire($event, $round->id);
            app(LiveGame::class)->expire($event, $round->id);
            $this->assertSame(QuestionState::Closed, $round->fresh()->state);
            $this->postJson($url, ['action' => 'reveal', 'round_id' => $round->id])->assertOk();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_unassigned_hosts_and_unregistered_accounts_cannot_view_or_control_game(): void
    {
        $event = $this->game(1);
        Storage::fake(QuestionMedia::DISK);
        Storage::disk(QuestionMedia::DISK)->put('fixture.png', 'test-image');
        $event->questions()->sole()->images()->create([
            'path' => 'fixture.png', 'mime' => 'image/png',
            'size_bytes' => 10, 'sha256' => hash('sha256', 'test-image'),
            'position' => 1,
        ]);
        $stranger = User::factory()->create();
        $this->actingAs($stranger);
        $this->get(route('game.show', $event))->assertForbidden();
        $this->getJson(route('game.state', $event))->assertForbidden();
        $this->postJson(route('game.command', $event), ['action' => 'start'])->assertForbidden();
        $this->actingAs($event->creator);
        $this->postJson(route('game.command', $event), ['action' => 'start'])->assertOk();
        $this->postJson(route('game.command', $event), ['action' => 'open'])->assertOk();
        $mediaUrl = app(LiveGame::class)->snapshot($event->fresh(), true)['round']['question']['images'][0];
        $this->get($mediaUrl)->assertOk();
        $this->actingAs($stranger);
        $this->get($mediaUrl)->assertForbidden();
        $participant = User::factory()->create();
        $registration = $event->registrations()->make();
        $registration->user_id = $participant->id;
        $registration->save();
        $this->actingAs($participant);
        $this->get($mediaUrl)->assertOk();
        $this->getJson(route('game.state', $event))->assertOk()
            ->assertSee('Question 1')->assertDontSee('PRIVATE-ANSWER');
        $this->postJson(route('game.command', $event), ['action' => 'pause'])->assertForbidden();
    }
}
