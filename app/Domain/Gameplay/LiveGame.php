<?php
namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use App\Domain\Identity\AuditLog;
use App\Domain\Participants\LobbyUpdates;
use App\Events\GameStateChanged;
use App\Jobs\ExpireLiveRound;
use App\Models\LiveRound;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

final class LiveGame
{
    /** Serializes host commands against competing hosts and expiry jobs. */
    public function command(User $actor, TriviaEvent $event, string $action, ?string $roundId = null): void
    {
        DB::transaction(function () use ($actor, $event, $action, $roundId): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            Gate::forUser($actor->fresh())->authorize('manage', $event);
            $now = CarbonImmutable::now();
            $open = $event->liveRounds()->where('state', 'open')->first();
            if ($open && $event->state === EventState::Live && $open->deadline_at && $now->greaterThanOrEqualTo($open->deadline_at)) {
                $this->close($open, $open->deadline_at);
            }

            switch ($action) {
                case 'start':
                    abort_unless($event->state === EventState::Scheduled, 422, 'Event is not scheduled.');
                    abort_if($event->payment_required, 422, 'Paid gameplay requires M7 admission verification.');
                    abort_if($event->liveRounds()->exists(), 422, 'Game is already initialized.');
                    $questions = $event->questions()->with(['images','options'])->orderBy('position')->get();
                    abort_if($questions->isEmpty(), 422, 'An event needs questions to start.');
                    foreach ($questions as $index => $question) {
                        $round = new LiveRound;
                        $round->id = (string) Str::uuid7();
                        $round->trivia_event_id = $event->id;
                        $round->trivia_question_id = $question->id;
                        $round->position = $index + 1;
                        $round->state = QuestionState::Pending;
                        $round->duration_seconds = $question->timeLimitSeconds();
                        $round->question_snapshot = [
                            'prompt' => $question->prompt,
                            'answer_type' => $question->answer_type->value,
                            'images' => $question->images->pluck('id')->all(),
                            'options' => $question->options->map(fn ($o): array => [
                                'id' => $o->id, 'label' => $o->label,
                                'has_image' => $o->image_path !== null,
                            ])->all(),
                        ];
                        $round->answer_snapshot = [
                            'exact_answer' => $question->exact_answer,
                            'correct_option_ids' => $question->options->filter(fn ($o): bool => $o->is_correct)->pluck('id')->all(),
                            'correct_points' => $question->correct_points ?? $event->correct_points,
                            'incorrect_penalty' => $question->incorrect_penalty ?? $event->incorrect_penalty,
                        ];
                        $round->save();
                    }
                    $event->state = EventState::Live;
                    $event->check_in_open = false;
                    $event->save();
                    break;
                case 'pause':
                    abort_unless($event->state === EventState::Live, 422);
                    if ($open && $open->state === QuestionState::Open) {
                        $open->remaining_seconds = max(0, (int) ceil((float) $open->deadline_at->format('U.u') - (float) $now->format('U.u')));
                        $open->deadline_at = null;
                        $open->save();
                    }
                    $event->state = EventState::Paused;
                    $event->save();
                    break;
                case 'resume':
                    abort_unless($event->state === EventState::Paused, 422);
                    if ($open && $open->state === QuestionState::Open) {
                        $remaining = $open->remaining_seconds ?? 0;
                        if ($remaining <= 0) {
                            $this->close($open, $now);
                        } else {
                            $open->deadline_at = $now->addSeconds($remaining);
                            $open->remaining_seconds = null;
                            $open->save();
                            $this->scheduleExpiry($open);
                        }
                    }
                    $event->state = EventState::Live;
                    $event->save();
                    break;
                case 'open':
                    abort_unless($event->state === EventState::Live, 422);
                    abort_if($event->liveRounds()->whereIn('state', ['open','closed'])->exists(), 422, 'Finish the current question first.');
                    $next = $event->liveRounds()->where('state', 'pending')->orderBy('position')->first();
                    abort_if($next === null, 422, 'No questions remain.');
                    $last = $event->liveRounds()->where('position','<',$next->position)->orderByDesc('position')->first();
                    abort_if($last && ! in_array($last->state, [QuestionState::Revealed, QuestionState::Voided], true), 422, 'Previous question is unfinished.');
                    $next->state = QuestionState::Open;
                    $next->opened_at = $now;
                    $next->deadline_at = $now->addSeconds($next->duration_seconds);
                    $next->save();
                    $this->scheduleExpiry($next);
                    break;
                case 'close':
                case 'reveal':
                case 'void':
                    $round = $event->liveRounds()->whereKey($roundId)->firstOrFail();
                    abort_unless(in_array($event->state, [EventState::Live, EventState::Paused], true), 422);
                    if ($action === 'close') {
                        abort_unless($round->state === QuestionState::Open, 422);
                        $this->close($round, $now);
                    } elseif ($action === 'reveal') {
                        abort_unless($round->state === QuestionState::Closed, 422);
                        $round->state = QuestionState::Revealed;
                        $round->revealed_at = $now;
                        $round->save();
                    } else {
                        abort_unless(in_array($round->state, [QuestionState::Pending, QuestionState::Open, QuestionState::Closed], true), 422);
                        $round->state = QuestionState::Voided;
                        $round->deadline_at = null;
                        $round->remaining_seconds = null;
                        $round->save();
                    }
                    break;
                case 'complete':
                case 'cancel':
                    abort_unless(in_array($event->state, [EventState::Live, EventState::Paused], true), 422);
                    if ($action === 'complete') {
                        abort_if($event->liveRounds()->whereNotIn('state', ['revealed','voided'])->exists(), 422, 'Finish all questions before completing the event.');
                    } else {
                        $event->liveRounds()->whereIn('state', ['pending','open','closed'])
                            ->update(['state'=>'voided','deadline_at'=>null,'remaining_seconds'=>null]);
                    }
                    $event->state = $action === 'complete' ? EventState::Completed : EventState::Cancelled;
                    $event->save();
                    break;
                default:
                    abort(422, 'Unsupported game action.');
            }

            AuditLog::record('game.'.$action, $actor, $event);
            $this->notify($event);
        }, 3);
    }

    /** Idempotent, safe to invoke by a delayed queue job or a recovery sweep. */
    public function expire(TriviaEvent $event, ?string $roundId = null): void
    {
        DB::transaction(function () use ($event, $roundId): void {
            $locked = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($locked->state !== EventState::Live) return;
            $round = $locked->liveRounds()->where('state','open')
                ->when($roundId, fn ($query) => $query->whereKey($roundId))->first();
            if (!$round || !$round->deadline_at || now()->lessThan($round->deadline_at)) return;
            $this->close($round, $round->deadline_at);
            $this->notify($locked);
        }, 3);
    }

    private function close(LiveRound $round, CarbonImmutable $at): void
    {
        $round->state = QuestionState::Closed;
        $round->closed_at = $at;
        $round->deadline_at = null;
        $round->remaining_seconds = null;
        $round->save();
    }

    private function scheduleExpiry(LiveRound $round): void
    {
        $id = $round->id;
        $eventId = $round->trivia_event_id;
        $deadline = $round->deadline_at;
        DB::afterCommit(fn () => ExpireLiveRound::dispatch($eventId, $id)->delay($deadline));
    }

    private function notify(TriviaEvent $event): void
    {
        $id = $event->id;
        DB::afterCommit(function () use ($id): void {
            try { GameStateChanged::dispatch($id); }
            catch (Throwable $exception) { report($exception); }
        });
        LobbyUpdates::notify($event);
    }

    /** Always an allowlist: no answer key or correctness fields before reveal. */
    public function snapshot(TriviaEvent $event, bool $host = false): array
    {
        $rounds = $event->liveRounds()->orderBy('position')->get();
        $active = $rounds->first(fn (LiveRound $r): bool => in_array($r->state, [QuestionState::Open, QuestionState::Closed], true))
            ?? $rounds->filter(fn (LiveRound $r): bool => in_array($r->state, [QuestionState::Revealed, QuestionState::Voided], true))->last();
        $now = CarbonImmutable::now();
        $state = $active?->state;
        if ($state === QuestionState::Open && $event->state === EventState::Live && $active->deadline_at
            && $now->greaterThanOrEqualTo($active->deadline_at)) $state = QuestionState::Closed;
        $question = $active && $state !== QuestionState::Voided ? $active->question_snapshot : null;
        if ($question) {
            $question['images'] = array_map(fn (string $id): string =>
                URL::temporarySignedRoute('game.media', $now->addHours(12), [$event, $active, 'prompt', $id]), $question['images']);
            $question['options'] = array_map(fn (array $option): array => [
                'id'=>$option['id'], 'label'=>$option['label'],
                'image_url'=>$option['has_image']
                    ? URL::temporarySignedRoute('game.media', $now->addHours(12), [$event, $active, 'option', $option['id']]) : null,
            ], $question['options']);
        }
        $seconds = null;
        if ($state === QuestionState::Open) {
            $seconds = $event->state === EventState::Paused ? $active->remaining_seconds
                : max(0, (int) ceil((float) $active->deadline_at->format('U.u') - (float) $now->format('U.u')));
        }
        $data = [
            'event'=>['id'=>$event->id,'name'=>$event->name,'state'=>$event->state->value],
            'round'=>$active ? [
                'id'=>$active->id,'number'=>$active->position,'state'=>$state->value,
                'question'=>$question,'remaining_seconds'=>$seconds,
                'deadline_at'=>$state === QuestionState::Open && $event->state === EventState::Live
                    ? $active->deadline_at?->toIso8601String() : null,
                'answer'=>$state === QuestionState::Revealed ? $active->answer_snapshot : null,
            ] : null,
            'total'=>$rounds->count(),
            'done'=>$rounds->filter(fn (LiveRound $r): bool =>
                in_array($r->state, [QuestionState::Revealed, QuestionState::Voided], true))->count(),
            'server_time'=>$now->toIso8601String(),
        ];
        if ($host) $data['queue'] = $rounds->map(fn (LiveRound $r): array =>
            ['id'=>$r->id,'number'=>$r->position,'state'=>$r->state->value])->all();
        return $data;
    }
}
