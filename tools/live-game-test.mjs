import assert from 'node:assert/strict';
import test from 'node:test';
import { answerLabel, controls, correctionChoices, decisionButtons, gameMessage, secondsLeft, watchChanges } from '../resources/js/live-game-state.js';

const snapshot = () => ({
    event: { state: 'live' },
    round: { id: 'round', state: 'open' },
    play: { mode: 'buzzer', delivery: 'phone', can_reveal: false, can_complete: false },
});

test('server-relative clocks are independent and freeze while paused', () => {
    const time = '2026-12-12T12:00:00.450000Z';
    assert.equal(secondsLeft(time, 1000, '2026-12-12T12:00:01.450000Z'), 0);
    assert.equal(secondsLeft(time, 1000, '2026-12-12T12:00:08.450000Z'), 7);
    assert.equal(secondsLeft(time, 120000, null, 7), 7);
    assert.equal(secondsLeft(time, 20000, null), null);
});

test('a closed queue still permits pending speech, without revealing the answer', () => {
    const state = snapshot();
    const head = { status: 'queued', answer: null };
    assert.deepEqual(decisionButtons(head, state.play, state.round), []);
    head.answer = '0';
    assert.equal(decisionButtons(head, state.play, state.round)[0][0], 'grant');
    head.answer = null;
    state.round.state = 'closed';
    assert.equal(decisionButtons(head, state.play, state.round)[0][0], 'grant');
    assert.equal(controls(state).reveal, false);
    head.status = 'speaking';
    assert.deepEqual(decisionButtons(head, state.play, state.round), [['spoken', 'Answer spoken']]);
    head.status = 'answered';
    assert.deepEqual(decisionButtons(head, state.play, state.round).map((x) => x[2]), [true, false]);
    head.status = 'timeout';
    assert.deepEqual(decisionButtons(head, state.play, state.round), [['judge', 'Release timeout penalty', false]]);
    state.play.can_reveal = true;
    assert.equal(controls(state).reveal, true);
});

test('a host can correct released results, without treating private evaluations as released', () => {
    const state = snapshot();
    const judged = { id: 'a', status: 'judged', correct: false };
    const typed = { id: 'b', status: 'answered', correct: true };
    const prior = { id: 'c', status: 'judged', correct: true };
    Object.assign(state.play, { attempts: [judged, typed], history: [prior] });
    assert.deepEqual(correctionChoices(state), [judged, prior]);
    assert.equal(decisionButtons(typed, state.play, state.round)[0][2], undefined);
    assert.equal(decisionButtons(typed, state.play, state.round)[1][2], false);
    state.round.state = 'revealed';
    state.play.mode = 'direct';
    assert.deepEqual(correctionChoices(state), [judged, typed, prior]);
});

test('spectators, teammates and tied contestants receive distinct guidance', () => {
    const state = snapshot();
    state.play.role = 'spectator';
    assert.match(gameMessage(state), /Watching only/);
    state.play.role = 'eliminated';
    assert.match(gameMessage(state), /tied leaders/);
    state.play.role = 'member';
    state.play.can_suggest = true;
    assert.match(gameMessage(state), /private suggestion/);
    state.play.attempt = { status: 'speaking', is_mine: false };
    assert.match(gameMessage(state), /teammate/);
    state.play.attempt.is_mine = true;
    assert.match(gameMessage(state), /out loud/);
});

test('reserved tie-breakers never enable normal opening or completion while awaiting replacement', () => {
    const state = snapshot();
    state.queue = [{ id: 'r2', state: 'pending' }];
    state.round.state = 'revealed';
    assert.equal(controls(state).open, true);
    state.play.needs_reserve = true;
    assert.equal(controls(state).open, false);
    assert.equal(controls(state).complete, false);
    assert.match(gameMessage(state), /First place/);
});

test('image-only and same-text options remain distinguishable by letter', () => {
    const question = { options: [{ id: 'x', label: null }, { id: 'y', label: 'Blue' }, { id: 'z', label: 'Blue' }] };
    assert.equal(answerLabel(question, 'x'), 'A');
    assert.equal(answerLabel(question, 'y'), 'B. Blue');
    assert.equal(answerLabel(question, 'z'), 'C. Blue');
    assert.equal(answerLabel({ options: [] }, '-0,1234'), '-0,1234');
});

test('no grant or correction is offered for a queued phone entry after a winner', () => {
    const state = snapshot();
    const late = { status: 'queued', answer: '42', correct: true };
    state.play.won = true;
    state.play.attempts = [late];
    state.play.attempt = late;
    state.round.state = 'closed';
    assert.deepEqual(decisionButtons(late, state.play, state.round), []);
    assert.match(gameMessage(state), /skipped without penalty/);
    state.round.state = 'revealed';
    assert.deepEqual(correctionChoices(state), []);
});

test('event and personal channels invalidate only the current game, and hosts subscribe once', () => {
    const channels = new Map();
    const echo = {
        connector: { pusher: { connection: { bind() {} } } },
        private(name) {
            const channel = {
                subscribed(callback) { this.ready = callback; return this; },
                error(callback) { this.failed = callback; return this; },
                listen(event, callback) { assert.equal(event, '.game.changed'); this.changed = callback; },
            };
            channels.set(name, channel);
            return channel;
        },
    };
    const config = { eventId: 'quiz', realtime: { channel: 'events.quiz.participants', personal: 'users.player' } };
    let calls = 0;
    let connected;
    watchChanges(echo, config, () => calls++, (v) => { connected = v; });
    const shared = channels.get(config.realtime.channel);
    const personal = channels.get(config.realtime.personal);
    shared.ready();
    assert.equal(connected, false);
    personal.ready();
    assert.equal(connected, true);
    personal.changed({ event_id: 'other' });
    assert.equal(calls, 2);
    shared.changed({ event_id: 'quiz' });
    personal.changed({ event_id: 'quiz' });
    assert.equal(calls, 4);
    personal.failed();
    assert.equal(connected, false);
    channels.clear();
    watchChanges(echo, { ...config, host: true }, () => {}, () => {});
    assert.equal(channels.size, 1);
});
