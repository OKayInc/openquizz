<?php

namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Scoring\Scoreboard;
use App\Events\GameStateChanged;
use App\Models\LiveRound;
use App\Models\PlayAttempt;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PlayService
{
    public function __construct(private readonly Scoreboard $board, private readonly FinalRounds $finals) {}

    /** One event lock serializes the queue, the two clocks, adjudication, and scoring. */
    public function act(User $actor, TriviaEvent $event, array $input): void
    {
        DB::transaction(function () use ($actor, $event, $input): void {
            $event = TriviaEvent::query()->lockForUpdate()->findOrFail($event->id);
            $now = CarbonImmutable::now();
            $actor = $actor->fresh();
            $action = $input['action'];
            $participant = in_array($action, ['buzz', 'submit', 'suggest'], true);
            if (! $participant) {
                PlayRules::authorizeHost($actor, $event);
            }
            $receipt = ['trivia_event_id' => $event->id, 'user_id' => $actor->id, 'request_id' => $input['request_id']];
            ksort($input);
            $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $prior = DB::table('play_commands')->where($receipt)->value('fingerprint');
            if ($prior) {
                abort_unless(hash_equals($prior, $hash), 409, 'Request ID already used for another command.');

                return;
            }
            abort_unless($event->state === EventState::Live, 422, 'The game must be live.');
            $attempt = null;
            $previous = null;
            if ($action === 'reserve') {
                $round = $this->finals->extra($event, $actor, $input['prompt'], $input['answer']);
            } else {
                $round = $event->liveRounds()->findOrFail($input['round_id']);
                abort_unless($action === 'correct' || $event->active_live_round_id === $round->id, 422, 'That question is no longer active.');
                RoundClock::expire($event, $round, $now);
                if ($participant) {
                    $attempt = $this->enter($event, $round, $actor, $input, $now);
                } else {
                    $attempt = $round->attempts()->findOrFail($input['attempt_id']);
                    $previous = $attempt->correct;
                    if ($action === 'correct') {
                        $this->correct($event, $round, $attempt, $actor, (bool) $input['correct'], $now);
                    } else {
                        $this->turn($event, $round, $attempt, $actor, $input, $now);
                    }
                }
            }
            DB::table('play_commands')->insert([
                ...$receipt, 'id' => (string) Str::uuid7(), 'action' => $action, 'fingerprint' => $hash,
                'attempt_id' => $attempt?->id, 'live_round_id' => $round->id, 'previous_correct' => $previous,
                'correct' => $attempt?->correct, 'reason' => $input['reason'] ?? null,
                'created_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $recipients = null;
            if ($participant) {
                $recipients = [$actor->id];
                if ($event->participation_mode === ParticipationMode::Team) {
                    $teamId = $attempt?->contestant_id ?? $event->registrations()->where('user_id', $actor->id)->value('event_team_id');
                    $recipients = $event->registrations()->where('event_team_id', $teamId)->whereNotNull('checked_in_at')->pluck('user_id')->all();
                }
            }
            GameStateChanged::afterWrite($event->id, $recipients);
        }, 3);
    }

    private function enter(TriviaEvent $event, LiveRound $round, User $actor, array $input, CarbonImmutable $now): ?PlayAttempt
    {
        [$role,$id] = PlayRules::identity($event, $round, $actor);
        abort_if(in_array($role, ['spectator', 'eliminated'], true), 403, 'You are watching this question.');
        $attempt = $round->attempts()->where('contestant_id', $id)->first();
        $permissions = PlayRules::permissions($event, $round, $role, $attempt, $actor, $now);
        $action = $input['action'];
        abort_unless($permissions['can_'.$action], 422, 'This entry is closed, reserved for the captain, or already locked.');
        if ($action !== 'buzz') {
            $answer = trim($input['answer']);
            $type = $round->question_snapshot['answer_type'];
            abort_unless(AnswerJudge::valid($type, $answer, $round->question_snapshot), 422, 'Enter a valid answer in the requested format.');
            if ($action === 'suggest') {
                $key = ['live_round_id' => $round->id, 'user_id' => $actor->id];
                DB::table('play_suggestions')->updateOrInsert($key, [
                    'id' => DB::table('play_suggestions')->where($key)->value('id') ?? (string) Str::uuid7(),
                    'contestant_id' => $id, 'answer' => $answer, 'submitted_at' => $now->format('Y-m-d H:i:s.u'),
                ]);

                return null;
            }
            // A retry, even with a fresh key, cannot push an unchanged entry backwards.
            if ($attempt && $attempt->answer === $answer) {
                return $attempt;
            }
        }
        $attempt ??= new PlayAttempt;
        $attempt->user_id = $actor->id;
        $attempt->contestant_id = $id;
        $attempt->live_round_id = $round->id;
        $elapsed = PlayRules::elapsed($round, $now);
        if ($action === 'buzz' || ! $round->buzzer()) {
            $attempt->sequence = 1 + (int) $round->attempts()->max('sequence');
        }
        if ($action === 'buzz') {
            $attempt->status = 'queued';
            $attempt->buzzed_at = $now;
            $attempt->buzz_ms = $elapsed;
        } else {
            $attempt->status = $round->buzzer() ? 'queued' : 'answered';
            $attempt->submitted_at = $now;
            $attempt->answer_ms = max(0, $elapsed - ($attempt->buzz_ms ?? 0));
            $attempt->answer = $answer;
            $attempt->correct = AnswerJudge::matches($type, $answer, $round->answer_snapshot);
        }
        $attempt->save();

        return $attempt;
    }

    private function turn(TriviaEvent $event, LiveRound $round, PlayAttempt $attempt, User $actor, array $input, CarbonImmutable $now): void
    {
        abort_unless($round->buzzer() && in_array($round->state, [QuestionState::Open, QuestionState::Closed], true) && ! PlayRules::won($round), 422, 'The buzzer round is finished.');
        $head = $round->attempts()->where('status', '!=', 'judged')->orderBy('sequence')->value('id');
        abort_unless($head === $attempt->id, 422, 'Only the first waiting contestant can take this turn.');
        switch ($input['action']) {
            case 'grant':
                abort_unless($attempt->status === 'queued', 422, 'The floor has already been granted.');
                abort_if($round->phone() && $attempt->answer === null && $round->state === QuestionState::Open, 422, 'Wait for the phone answer before granting the floor.');
                $attempt->status = 'speaking';
                $attempt->granted_at = $now;
                $attempt->speech_deadline = $now->addSeconds($event->speaking_seconds);
                $attempt->save();
                RoundClock::schedule($round, $attempt->speech_deadline);

                return;
            case 'spoken':
                abort_unless($attempt->status === 'speaking', 422, 'The speaking window is not open.');
                $attempt->status = 'answered';
                $attempt->spoken_at = $now;
                $attempt->answer_ms ??= max(0, $event->speaking_seconds * 1000 - intdiv(PlayRules::micros($now, $attempt->speech_deadline), 1000));
                $attempt->speech_deadline = null;
                $attempt->save();

                return;
            case 'judge':
                abort_unless(in_array($attempt->status, ['answered', 'timeout'], true), 422, 'First confirm that the contestant has spoken.');
                if ($attempt->status === 'timeout') {
                    abort_if($input['correct'] ?? false, 422, 'A speaking timeout is incorrect.');
                    $attempt->correct = false;
                } else {
                    $result = $input['correct'] ?? $attempt->correct;
                    abort_if($result === null, 422, 'Choose correct or incorrect.');
                    $attempt->correct = (bool) $result;
                }
                $attempt->status = 'judged';
                $attempt->judged_at = $now;
                $attempt->save();
                if ($attempt->correct && $round->state === QuestionState::Open) {
                    RoundClock::close($round, $now);
                }
                $this->board->sync($event, $round, $actor);

                return;
            default:
                abort(422);
        }
    }

    private function correct(TriviaEvent $event, LiveRound $round, PlayAttempt $attempt, User $actor, bool $correct, CarbonImmutable $now): void
    {
        abort_if($round->state === QuestionState::Voided, 422, 'Voided questions have no result.');
        abort_unless($round->buzzer() ? $attempt->status === 'judged' : $round->state === QuestionState::Revealed, 422, 'Only released results can be corrected.');
        abort_if($attempt->correct === $correct, 422, 'This is already the recorded result.');
        abort_if($round->buzzer() && $round->attempts()->whereIn('status', ['speaking', 'answered', 'timeout'])->exists(), 422, 'Finish the active turn before correcting another verdict.');
        $attempt->correct = $correct;
        $attempt->save();
        if ($round->buzzer() && $correct && $round->state === QuestionState::Open) {
            RoundClock::close($round, $now);
        }
        $this->board->sync($event, $round, $actor);
        $this->finals->advance($event, $actor);
    }
}
