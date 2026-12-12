// The client only displays the server's projection. It never grades an entry
// or advances the queue, even when the local countdown reaches zero.
export function secondsLeft(serverTime, elapsedMs, deadline, frozenSeconds) {
    if (!deadline) return frozenSeconds ?? null;
    return Math.max(0, Math.ceil((Date.parse(deadline) - Date.parse(serverTime) - elapsedMs) / 1000));
}

export function controls({ event, round, play, queue }) {
    const live = event.state === 'live';
    const active = live || event.state === 'paused';
    const pending = queue?.some((item) => item.state === 'pending');
    const between = !round || ['revealed', 'voided'].includes(round.state);
    return {
        start: event.state === 'scheduled',
        pause: live,
        resume: event.state === 'paused',
        open: live && between && pending && !play.needs_reserve,
        close: active && round?.state === 'open',
        reveal: active && play.can_reveal,
        void: active && !between,
        complete: active && play.can_complete,
        cancel: active,
    };
}

export function gameMessage({ event, round, play }) {
    if (event.state === 'cancelled') return 'The event was cancelled.';
    if (event.state === 'completed') return 'The event has ended.';
    if (event.state === 'paused') return 'The host paused the game. Timers are frozen.';
    if (play.needs_reserve) return 'First place is tied. Waiting for the next tie-breaker.';
    if (play.role === 'spectator') return 'Watching only. You have not checked in.';
    if (play.role === 'eliminated') return 'Only tied leaders can play this tie-breaker.';
    if (!round) return event.state === 'scheduled' ? 'Waiting for the event to start.' : 'Waiting for the first question.';
    if (round.state === 'voided') return 'Question voided. This round does not count.';
    if (play.won && play.attempt?.status === 'queued') return 'Another contestant answered correctly. Your turn was skipped without penalty.';
    if (round.state === 'revealed') return 'The host revealed the answer.';
    if (play.attempt?.status === 'speaking') {
        return play.attempt.is_mine ? 'You have the floor. Say your answer out loud.' : 'Your teammate has the floor.';
    }
    if (play.can_suggest) return 'Send a private suggestion. Your captain submits the team answer.';
    if (play.attempt?.status === 'queued') {
        return play.delivery === 'phone' && play.can_submit && !play.attempt.answer
            ? 'Buzz received. Enter your answer before the question closes.'
            : 'You are in the queue. Wait for the host to call on you.';
    }
    if (play.mode === 'buzzer' && ['answered', 'timeout'].includes(play.attempt?.status)) {
        return 'Waiting for the host to release your result.';
    }
    if (round.state === 'closed') return play.mode === 'buzzer' && !play.can_reveal
        ? 'Buzzing is closed. Contestants already in the queue keep their turn.'
        : 'Entries are closed. Waiting for the host to reveal the answer.';
    if (play.can_buzz) return play.delivery === 'phone'
        ? 'Buzz first, then submit your answer privately.'
        : 'Buzz in when you know the answer. Speak when the host calls on you.';
    if (play.role === 'member') return 'Only your captain can answer for the team.';
    if (play.tiebreaker) return 'The first correct answer wins first place. Regular scores stay unchanged.';
    if (play.mode === 'direct' && play.scoring === 'first') {
        return 'The first correct entry wins. Earlier wrong entries incur penalties.';
    }
    return play.mode === 'direct' ? 'Every submitted answer counts.' : 'The buzzer queue is open.';
}

export function answerLabel(question, value) {
    const index = question?.options?.findIndex(({ id }) => id === value) ?? -1;
    if (index < 0) return value ?? '';
    const label = question.options[index].label;
    return String.fromCharCode(65 + index) + (label ? '. ' + label : '');
}

export function correctionChoices({ play, round }) {
    const current = (play.attempts ?? []).filter((attempt) => attempt.correct != null && round?.state !== 'voided'
        && (attempt.status === 'judged' || (play.mode === 'direct' && round?.state === 'revealed')));
    return [...current, ...(play.history ?? [])];
}

export function decisionButtons(attempt, play, round) {
    if (play.won || !['open', 'closed'].includes(round.state)) return [];
    if (attempt.status === 'speaking') return [['spoken', 'Answer spoken']];
    if (attempt.status === 'timeout') return [['judge', 'Release timeout penalty', false]];
    if (attempt.status === 'answered') {
        if (attempt.correct != null) {
            return [
                ['judge', 'Release ' + (attempt.correct ? 'correct' : 'incorrect') + ' result'],
                ['judge', 'Override as ' + (attempt.correct ? 'incorrect' : 'correct'), !attempt.correct],
            ];
        }
        return [['judge', 'Mark correct', true], ['judge', 'Mark incorrect', false]];
    }
    if (attempt.status === 'queued') {
        if (play.delivery === 'phone' && !attempt.answer && round.state === 'open') return [];
        return [['grant', 'Give the floor']];
    }
    return [];
}

// Private user messages invalidate only this event. Both subscriptions use
// the same coalescer, and neither message is trusted as a game snapshot.
export function watchChanges(echo, config, invalidate, connection) {
    const channels = [config.realtime.channel];
    if (!config.host && config.realtime.personal) channels.push(config.realtime.personal);
    const ready = new Set();
    for (const channel of channels) {
        echo.private(channel)
            .subscribed(() => {
                ready.add(channel);
                connection(ready.size === channels.length);
                invalidate();
            })
            .error(() => {
                ready.delete(channel);
                connection(false);
            })
            .listen('.game.changed', (message) => {
                if (message.event_id === config.eventId) invalidate();
            });
    }
    echo.connector.pusher.connection.bind('state_change', ({ current }) => {
        if (current !== 'connected') {
            ready.clear();
            connection(false);
        }
    });
}
