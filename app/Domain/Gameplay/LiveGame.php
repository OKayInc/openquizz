<?php

namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Domain\Participants\ContestantEligibility;
use App\Domain\Participants\LobbyUpdates;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Scoring\CatalogueStatistics;
use App\Domain\Scoring\EventStandings;
use App\Domain\Scoring\Scoreboard;
use App\Events\GameStateChanged;
use App\Models\LiveRound;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

final class LiveGame
{
    public function __construct(
        private readonly Scoreboard $board,
        private readonly FinalRounds $finals,
        private readonly PlayState $projection,
    ) {}

    /** Every writer takes the same event lock before it reads rounds or contestants. */
    public function command(User $actor, TriviaEvent $event, string $action, ?string $roundId = null): void
    {
        DB::transaction(function () use ($actor, $event, $action, $roundId): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $actor = $actor->fresh();
            PlayRules::authorizeHost($actor, $event);
            $now = CarbonImmutable::now();
            $active = $event->active_live_round_id ? $event->liveRounds()->findOrFail($event->active_live_round_id) : null;
            if ($active) {
                RoundClock::expire($event, $active, $now);
            }
            $running = in_array($event->state, [EventState::Live, EventState::Paused], true);
            switch ($action) {
                case 'start':
                    abort_unless($event->state === EventState::Scheduled, 422, 'Event is not scheduled.');
                    abort_if($event->payment_required, 422, 'Paid gameplay requires M7 admission verification.');
                    abort_if($event->liveRounds()->exists(), 422, 'Game is already initialized.');
                    $this->checkCaptains($event);
                    $questions = $event->questions()->with(['images', 'options', 'category'])->orderBy('position')->get();
                    abort_unless($questions->contains(fn ($q) => ! $q->is_tiebreaker), 422, 'An event needs a regular question.');
                    $ratings = (new CatalogueStatistics)->forList($questions->pluck('catalogue_version_id')->filter()->unique());
                    foreach ($questions->sortBy('is_tiebreaker')->values() as $index => $question) {
                        $this->finals->freeze($event, $question, $index + 1, $ratings[$question->catalogue_version_id]['difficulty'] ?? null);
                    }
                    $event->state = EventState::Live;
                    $event->check_in_open = false;
                    $event->save();
                    break;
                case 'pause':
                case 'resume':
                    $pause = $action === 'pause';
                    abort_unless($event->state === ($pause ? EventState::Live : EventState::Paused), 422);
                    if ($active && in_array($active->state, [QuestionState::Open, QuestionState::Closed], true)) {
                        $pause ? RoundClock::pause($active, $now) : RoundClock::resume($active, $now);
                    }
                    $event->state = $pause ? EventState::Paused : EventState::Live;
                    $event->save();
                    if (! $pause) {
                        $this->finals->advance($event, $actor);
                    }
                    break;
                case 'open':
                    abort_unless($event->state === EventState::Live, 422);
                    abort_if($event->liveRounds()->whereIn('state', ['open', 'closed'])->exists(), 422, 'Finish the current question first.');
                    $this->checkCaptains($event);
                    $round = $event->liveRounds()->where('state', 'pending')->where('is_tiebreaker', false)
                        ->when($roundId, fn ($q) => $q->whereKey($roundId))->orderBy('position')->first();
                    abort_unless($round, 422, 'No regular questions remain.');
                    RoundClock::open($event, $round, $this->board);
                    break;
                case 'close':
                case 'reveal':
                case 'void':
                    abort_unless($running && $active && $roundId === $active->id, 422, 'This is no longer the current round.');
                    if ($action === 'close') {
                        abort_unless($active->state === QuestionState::Open, 422);
                        RoundClock::close($active, $now);
                    } elseif ($action === 'reveal') {
                        abort_unless($active->state === QuestionState::Closed && PlayRules::readyToReveal($active), 422, 'Finish the buzzer queue before revealing the answer.');
                        $active->state = QuestionState::Revealed;
                        $active->revealed_at = $now;
                        $active->save();
                        $this->board->sync($event, $active, $actor);
                        $this->finals->advance($event, $actor);
                    } else {
                        abort_unless(in_array($active->state, [QuestionState::Open, QuestionState::Closed], true), 422);
                        $this->finals->discard($event, $active, $actor);
                        $this->finals->advance($event, $actor);
                    }
                    break;
                case 'complete':
                case 'cancel':
                    abort_unless($running, 422);
                    if ($action === 'complete') {
                        abort_if($event->liveRounds()->whereIn('state', ['open', 'closed'])->exists() ||
                            $event->liveRounds()->where('is_tiebreaker', false)->where('state', 'pending')->exists()
                            || $this->board->tied($event), 422, 'Finish the regular questions and resolve first place before completing.');
                    } elseif ($active && in_array($active->state, [QuestionState::Open, QuestionState::Closed], true)) {
                        $this->finals->discard($event, $active, $actor);
                    }
                    $event->liveRounds()->where('state', 'pending')->update(['state' => 'voided']);
                    $event->state = $action === 'complete' ? EventState::Completed : EventState::Cancelled;
                    $event->save();
                    if ($event->state === EventState::Completed) {
                        EventStandings::record($event, $this->board, $now);
                    }
                    break;
                default:
                    abort(422, 'Unsupported game action.');
            }
            AuditLog::record('game.'.$action, $actor, $event);
            $this->notify($event);
        }, 3);
    }

    private function checkCaptains(TriviaEvent $event): void
    {
        if ($event->participation_mode !== ParticipationMode::Team || $event->team_answer_mode !== 'captain') {
            return;
        }
        $players = $event->registrations()->whereNotNull('checked_in_at')
            ->whereNotIn('user_id', ContestantEligibility::conflictingUsers($event)->select('users.id'))->get()->groupBy('event_team_id');
        foreach ($event->teams()->whereKey($players->keys()->filter()->all())->get() as $team) {
            abort_unless($team->captain_user_id && $players[$team->id]->contains('user_id', $team->captain_user_id), 422, 'Designate a checked-in captain for '.$team->name.'.');
        }
    }

    public function expire(TriviaEvent $event, ?string $roundId = null): void
    {
        DB::transaction(function () use ($event, $roundId): void {
            $locked = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $round = $locked->liveRounds()->find($roundId ?? $locked->active_live_round_id);
            if ($round && RoundClock::expire($locked, $round, CarbonImmutable::now())) {
                $this->notify($locked);
            }
        }, 3);
    }

    private function notify(TriviaEvent $event): void
    {
        GameStateChanged::afterWrite($event->id);
        LobbyUpdates::notify($event);
    }

    /** Always an allowlist: no answer key or correctness fields before reveal. */
    public function snapshot(TriviaEvent $event, bool $host = false, ?User $participant = null): array
    {
        $rounds = $event->liveRounds()->orderBy('position')->get(['id', 'state', 'position', 'is_tiebreaker', 'opened_at']);
        $active = $event->active_live_round_id ? $event->liveRounds()->find($event->active_live_round_id) : null;
        $now = CarbonImmutable::now();
        $state = $active?->state;
        if ($state === QuestionState::Open && $event->state === EventState::Live && $active->deadline_at
            && $now->greaterThanOrEqualTo($active->deadline_at)) {
            $state = QuestionState::Closed;
        }
        $question = $active && $state !== QuestionState::Voided ? $active->question_snapshot : null;
        if ($question) {
            $question['images'] = array_map(fn (string $id): string => URL::temporarySignedRoute('game.media', $now->addHours(12), [$event, $active, 'prompt', $id]), $question['images']);
            $question['options'] = array_map(fn (array $option): array => [
                'id' => $option['id'], 'label' => $option['label'],
                'image_url' => $option['has_image']
                    ? URL::temporarySignedRoute('game.media', $now->addHours(12), [$event, $active, 'option', $option['id']]) : null,
            ], $question['options']);
        }
        $seconds = null;
        if ($state === QuestionState::Open) {
            $seconds = $event->state === EventState::Paused ? $active->remaining_seconds
                : max(0, (int) ceil(PlayRules::micros($now, $active->deadline_at) / 1000000));
        }
        $play = $this->projection->snapshot($event, $active, $host, $participant, $now, $state);
        $rounds = $rounds->reject(fn ($round) => $round->is_tiebreaker && ! $round->opened_at)->values();
        $data = [
            'play' => $play,
            'event' => ['id' => $event->id, 'name' => $event->name, 'state' => $event->state->value],
            'round' => $active ? [
                'id' => $active->id, 'number' => $active->position, 'state' => $state->value,
                'question' => $question, 'remaining_seconds' => $seconds,
                'deadline_at' => $state === QuestionState::Open && $event->state === EventState::Live
                    ? $active->deadline_at?->toISOString() : null,
                'answer' => $state === QuestionState::Revealed ? array_intersect_key($active->answer_snapshot, array_flip(['exact_answer', 'correct_option_ids'])) : null,
            ] : null,
            'total' => $rounds->count(),
            'done' => $rounds->filter(fn (LiveRound $r): bool => in_array($r->state, [QuestionState::Revealed, QuestionState::Voided], true))->count(),
            'server_time' => $now->toISOString(),
        ];
        if ($host) {
            $data['queue'] = $rounds->reject(fn ($r) => $r->is_tiebreaker)->values()->map(fn (LiveRound $r): array => ['id' => $r->id, 'number' => $r->position, 'state' => $r->state->value])->all();
        }

        return $data;
    }
}
