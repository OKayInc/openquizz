<?php

namespace App\Domain\Gameplay;

use App\Domain\Events\EventState;
use App\Domain\Participants\ParticipationMode;
use App\Domain\Scoring\Scoreboard;
use App\Models\LiveRound;
use App\Models\PlayAttempt;
use App\Models\TriviaEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PlayState
{
    public function __construct(private readonly Scoreboard $board) {}

    /** Separate allowlists for the console, projection, spectator and each scoring identity. */
    public function snapshot(TriviaEvent $event, ?LiveRound $round, bool $host, ?User $viewer, CarbonImmutable $now, ?QuestionState $state): array
    {
        [$role,$id] = $viewer ? PlayRules::identity($event, $round, $viewer) : [$host ? 'host' : 'display', null];
        $active = $round && in_array($state, [QuestionState::Open, QuestionState::Closed], true);
        $buzzer = $round?->buzzer() ?? ($event->answer_mode === AnswerMode::Buzzer);
        $team = $event->participation_mode === ParticipationMode::Team;
        $running = in_array($event->state, [EventState::Live, EventState::Paused], true);
        $visible = $round && $state !== QuestionState::Voided;
        $attempt = $visible && $id ? $round->attempts()->where('contestant_id', $id)->first() : null;
        $won = $visible && $buzzer && PlayRules::won($round);
        $unresolved = $running && ! $active && ! $event->allow_ties && $this->board->tied($event);
        $result = [
            'role' => $role, 'team' => $team, 'won' => $won,
            'mode' => $buzzer ? 'buzzer' : 'direct',
            'delivery' => $round?->phone() ? 'phone' : 'verbal',
            'scoring' => ($round?->is_tiebreaker || $buzzer) ? 'first' : $event->scoring_mode,
            'tiebreaker' => (bool) $round?->is_tiebreaker,
            'needs_reserve' => $unresolved && ! $event->liveRounds()->where('state', 'pending')->exists(),
            'can_reveal' => $state === QuestionState::Closed && PlayRules::readyToReveal($round),
            ...PlayRules::permissions($event, $round, $role, $attempt, $viewer, $now),
        ];
        if ($id) {
            $result['score'] = $this->board->score($event, $id);
        }
        if ($attempt) {
            $result['attempt'] = $this->entry($round, $attempt, false, $viewer, $now);
        }
        if ($role === 'captain' && $visible) {
            $result['suggestions'] = DB::table('play_suggestions as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.live_round_id', $round->id)->where('s.contestant_id', $id)
                ->orderBy('s.submitted_at')->get(['u.name', 's.answer'])->all();
        }
        if ($visible && $buzzer) {
            $speaker = $active ? $round->attempts()->whereIn('status', ['speaking', 'answered', 'timeout'])->first() : null;
            if ($speaker) {
                $result['speaker'] = $speaker->user->name;
                $result['speech_deadline'] = $speaker->speech_deadline?->toISOString();
                $result['speech_remaining'] = $speaker->speech_remaining_us === null ? null : (int) ceil($speaker->speech_remaining_us / 1000000);
                if ($host) {
                    $result['host_key'] = $this->key($round);
                }
            }
            $last = $round->attempts()->where('status', 'judged')->whereNotNull('awarded')->orderByDesc('sequence')->first();
            if ($last) {
                $result['verdict'] = ['name' => $last->user->name, 'correct' => $last->correct];
            }
        }
        if ($active && $round->is_tiebreaker) {
            $previous = $event->liveRounds()->where('state', 'revealed')->orderByDesc('revealed_at')->orderByDesc('position')->first();
            if ($previous) {
                $result['previous_answer'] = 'Q'.$previous->position.' · '.$this->key($previous);
            }
        }
        if ($host || $event->state === EventState::Completed) {
            $rows = $this->board->standings($event);
            if ($event->state === EventState::Completed) {
                $result['winner'] = collect($rows)->where('rank', 1)->implode('name', ', ');
            }
        }
        if ($host) {
            $teams = $team ? $event->teams()->pluck('name', 'id')->all() : [];
            $result['can_complete'] = $running && ! $active && ! $unresolved && ! $event->liveRounds()->where('state', 'pending')->where('is_tiebreaker', false)->exists();
            $result['standings'] = $rows;
            $result['statistics'] = $this->board->statistics($event);
            $result['attempts'] = $visible ? $round->attempts()->with('user:id,name')->orderBy('sequence')->get()
                ->map(fn ($a) => $this->entry($round, $a, true, null, $now, $teams))->all() : [];
            $result['history'] = $event->liveRounds()->where('state', 'revealed')->when($round, fn ($q) => $q->where('id', '!=', $round->id))
                ->with(['attempts' => fn ($q) => $q->with('user:id,name')->whereNotNull('correct')->orderBy('sequence')])
                ->orderByDesc('revealed_at')->get()
                ->flatMap(fn ($r) => $r->attempts->filter(fn ($a) => ! $r->buzzer() || $a->status === 'judged')
                    ->map(fn ($a) => $this->entry($r, $a, true, null, $now, $teams)))->values()->all();
        }

        return $result;
    }

    private function entry(LiveRound $round, PlayAttempt $attempt, bool $host, ?User $viewer, CarbonImmutable $now, array $teams = []): array
    {
        $released = $round->buzzer() ? $attempt->status === 'judged' : $round->state === QuestionState::Revealed;
        $timedOut = $attempt->status === 'speaking' && $attempt->speech_deadline && $now->gte($attempt->speech_deadline);
        $name = $attempt->user->name;
        if (isset($teams[$attempt->contestant_id])) {
            $name = $teams[$attempt->contestant_id].' · '.$name;
        }

        return [
            'id' => $attempt->id, 'round_id' => $round->id, 'number' => $round->position,
            'name' => $name, 'sequence' => $attempt->sequence, 'is_mine' => $viewer?->id === $attempt->user_id,
            'answer' => $attempt->answer, 'answer_label' => $this->label($round, $attempt->answer),
            'status' => $timedOut ? 'timeout' : $attempt->status,
            'correct' => ($host || $released) ? ($timedOut ? false : $attempt->correct) : null,
            'awarded' => $released ? $attempt->awarded : null,
        ];
    }

    private function key(LiveRound $round): ?string
    {
        $key = $round->answer_snapshot;

        return $this->label($round, $key['exact_answer'] ?? $key['correct_option_ids'][0] ?? null);
    }

    private function label(LiveRound $round, ?string $answer): ?string
    {
        foreach ($round->question_snapshot['options'] ?? [] as $index => $option) {
            if ($answer === $option['id']) {
                return trim(chr(65 + $index).'. '.($option['label'] ?? ''));
            }
        }

        return $answer;
    }
}
