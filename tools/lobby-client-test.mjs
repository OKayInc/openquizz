import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

// Exercise the shipped controller with a small DOM/transport fixture. No browser
// package is needed; Blade rendering and the real private channel have separate tests.
const source = (await readFile(new URL('../resources/js/participant-lobby.js', import.meta.url), 'utf8'))
    .replace(/^import .*;\n/gm, '');
const flush = async () => { for (let i = 0; i < 12; i += 1) await Promise.resolve(); };
const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
};

class Element {
    dataset = {};
    textContent = '';
    hidden = false;
    disabled = false;
    value = '';
    children = [];
    attributes = {};
    replaceChildren(...children) { this.children = children; this.onReplace?.(); }
    removeAttribute(name) { delete this.attributes[name]; }
}

class Clock {
    now = 0;
    next = 0;
    timers = new Map();
    setTimeout = (callback, delay = 0) => {
        const id = ++this.next;
        this.timers.set(id, { callback, at: this.now + delay });
        return id;
    };
    clearTimeout = (id) => { this.timers.delete(id); };
    async tick(ms) {
        const end = this.now + ms;
        let turns = 0;
        while (true) {
            const next = [...this.timers.entries()].sort((a, b) => a[1].at - b[1].at).find(([, timer]) => timer.at <= end);
            if (!next) break;
            assert.ok(turns++ < 100, 'timer loop must remain bounded');
            this.now = next[1].at;
            this.timers.delete(next[0]);
            next[1].callback();
            await flush();
        }
        this.now = end;
        await flush();
    }
}

function state() {
    return {
        event: { id: 'event-one', name: 'Trivia night', state: 'scheduled', start_label: '19:00 America/Toronto', participation_mode: 'team', check_in_open: true },
        registration: { id: 'registration-one', checked_in_at: null, checked_in_label: null },
        team: { id: 'team-one', name: 'First team', join_token: 'a'.repeat(64), join_url: 'https://trivia.example.test/team/link', members: [{ name: 'Alice' }], rotate_url: '/team/rotate' },
        can: { change_team: true, check_in: true, rotate_team_link: true },
        links: { registration: '/registration' },
        synced_at: '2026-12-06T20:00:00Z',
    };
}

function fixture() {
    const clock = new Clock();
    const selectors = new Map();
    const publicSelectors = new Set(['[data-lobby-sync]', '[data-sync-message]', '[data-sync-time]', '[data-sync-transport]', '[data-lobby-denied]', '[data-lobby-private]', '[data-manage-registration]']);
    const element = (selector) => {
        if (!selectors.has(selector)) selectors.set(selector, new Element());
        return selectors.get(selector);
    };
    for (const selector of [
        ...publicSelectors, '[data-lobby-event]', '[data-event-start]', '[data-event-state]', '[data-waiting-message]',
        '[data-check-in-status]', '[data-check-in-time]', '[data-check-in-policy]', '[data-check-in-form]',
        '[data-team-current]', '[data-team-missing]', '[data-team-join-area]', '[data-team-membership-controls]',
        '[data-team-closed]', '[data-team-name]', '[data-team-token]', '[data-team-members]',
        '[data-team-share] [data-share-url]', '[data-team-rotate-form]', '[data-team-action]', '[data-team-rotate-action]', '[data-check-in-action]',
    ]) element(selector);
    const expectedTeamInputs = [new Element(), new Element()];
    let privateCleared = false;
    element('[data-lobby-private]').children = [new Element()];
    element('[data-lobby-private]').onReplace = () => { privateCleared = true; };
    const panel = new Element();
    panel.dataset = {
        config: JSON.stringify({stateUrl:'/state',eventId:'event-one',registrationId:'registration-one',timezone:'America/Toronto',realtime:{key:'test-key',host:'localhost',port:8080,scheme:'http',channel:'events.event-one.participants'}}),
        initial: JSON.stringify(state()),
    };
    panel.querySelector = (selector) => privateCleared && !publicSelectors.has(selector) ? null : selectors.get(selector) ?? null;
    panel.querySelectorAll = (selector) => {
        if (selector === '[data-lobby-private]') return [element(selector)];
        if (privateCleared) return [];
        if (selector === '[data-expected-team-id]') return expectedTeamInputs;
        return selectors.has(selector) ? [element(selector)] : [];
    };
    const listeners = new Map();
    const addListener = (name, callback) => {
        if (!listeners.has(name)) listeners.set(name, []);
        listeners.get(name).push(callback);
    };
    const emit = async (name, event = {}) => {
        for (const callback of listeners.get(name) ?? []) callback(event);
        await flush();
    };
    const document = {
        hidden: false,
        getElementById: (id) => id === 'participant-lobby' ? panel : null,
        querySelector: () => ({ content: 'csrf-test' }),
        createElement: (tag) => Object.assign(new Element(), { tag }),
        addEventListener: addListener,
    };
    const navigator = { onLine: true };
    const window = { location: { origin: 'https://trivia.example.test' }, addEventListener: addListener };
    const connections = [];
    class Echo {
        constructor() {
            this.callbacks = new Map();
            this.connector = { pusher: { connection: { bind: (name, callback) => this.callbacks.set(name, callback) } } };
            connections.push(this);
        }
        private(channel) { this.channel = channel; return this; }
        subscribed(callback) { this.onSubscribed = callback; return this; }
        error(callback) { this.onError = callback; return this; }
        listen(name, callback) { this.callbacks.set(name, callback); return this; }
        disconnect() { this.disconnected = true; }
    }
    const requests = [];
    let concurrent = 0;
    let maxConcurrent = 0;
    const fetch = (url, options) => {
        assert.equal(url, '/state');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.cache, 'no-store');
        assert.equal(options.headers.Accept, 'application/json');
        assert.equal(options.headers['X-Requested-With'], 'XMLHttpRequest', 'background refreshes must not become navigation history');
        const headers = deferred();
        const request = { ignoreAbort: false, settled: false, body: null };
        const finish = () => {
            if (!request.settled) { request.settled = true; concurrent -= 1; }
        };
        request.respond = (payload, {status = 200, deferBody = false, redirected = false} = {}) => {
            if (deferBody) request.body = deferred();
            if (status !== 200 || redirected) finish();
            headers.resolve({
                status, redirected, ok: status >= 200 && status < 300,
                headers: {get: () => 'application/json'},
                json: async () => {
                    const data = request.body ? await request.body.promise : payload;
                    finish();
                    return structuredClone(data);
                },
            });
        };
        request.fail = () => { finish(); headers.reject(new Error('Connection unavailable')); };
        options.signal.addEventListener('abort', () => {
            if (request.ignoreAbort || request.settled) return;
            finish();
            const error = new DOMException('Aborted', 'AbortError');
            if (request.body) request.body.reject(error);
            else headers.reject(error);
        });
        requests.push(request);
        concurrent += 1;
        maxConcurrent = Math.max(maxConcurrent, concurrent);
        return headers.promise;
    };
    runInNewContext(source, {
        document, window, navigator, Echo, Pusher: class {}, fetch, URL, Intl, Date, AbortController,
        setTimeout: clock.setTimeout, clearTimeout: clock.clearTimeout,
        setShareLink: (card, url) => { if (card) card.dataset.shareUrl = url; },
    }, {filename: 'resources/js/participant-lobby.js'});
    return {clock, requests, element, panel, expectedTeamInputs, navigator, document, connections, emit, get maxConcurrent() { return maxConcurrent; }};
}

test('coalesces invalidations, preserves input, and renders untrusted names as text', async () => {
    const f = fixture();
    assert.equal(f.requests.length, 1);
    assert.equal(f.element('[data-check-in-action]').disabled, true);
    f.requests[0].respond(state());
    await flush();
    f.element('[data-team-action]').value = 'typed team name';
    await f.emit('online');
    await f.emit('online');
    f.connections[0].callbacks.get('.participant.lobby.changed')({event_id:'event-one'});
    await flush();
    assert.equal(f.requests.length, 2, 'only one refresh may be in flight');
    const update = state();
    update.event.name = '<img src=x onerror=alert(1)>';
    update.team.members = [{name:'<script>not HTML</script>'}];
    f.requests[1].respond(update);
    await flush();
    await f.clock.tick(100);
    assert.equal(f.requests.length, 3, 'queued invalidations collapse to one follow-up');
    f.requests[2].respond(update);
    await flush();
    assert.equal(f.maxConcurrent, 1);
    assert.equal(f.element('[data-lobby-event]').textContent, update.event.name);
    assert.equal(f.element('[data-team-members]').children[0].textContent, '<script>not HTML</script>');
    assert.equal(f.element('[data-team-action]').value, 'typed team name');
    assert.deepEqual(f.expectedTeamInputs.map((input) => input.value), ['team-one', 'team-one']);
    await f.emit('pagehide');
});

test('offline late responses cannot reenable actions; reconnect restores authoritative attendance', async () => {
    const f = fixture();
    const present = state();
    present.registration.checked_in_at = '2026-12-06T20:01:00Z';
    present.registration.checked_in_label = '15:01 America/Toronto';
    present.can.check_in = false;
    f.requests[0].respond(present);
    await flush();
    await f.emit('online');
    const old = f.requests[1];
    old.ignoreAbort = true;
    old.respond(state(), {deferBody:true});
    await flush();
    f.navigator.onLine = false;
    await f.emit('offline');
    old.body.resolve(state());
    await flush();
    assert.equal(f.element('[data-lobby-sync]').dataset.state, 'stale');
    assert.equal(f.element('[data-check-in-status]').textContent, 'Checked in');
    assert.equal(f.element('[data-team-action]').disabled, true);
    f.navigator.onLine = true;
    await f.emit('online');
    const replacement = state();
    replacement.team.id = 'team-two';
    replacement.team.name = 'New team';
    f.requests.at(-1).respond(replacement);
    await flush();
    assert.equal(f.element('[data-team-name]').textContent, 'New team');
    assert.equal(f.element('[data-check-in-status]').textContent, 'Not checked in');
    assert.equal(f.element('[data-check-in-action]').disabled, false);
    assert.deepEqual(f.expectedTeamInputs.map((input) => input.value), ['team-two', 'team-two']);
    await f.emit('pagehide');
});

test('suspends polling and reconnects from bfcache without committing a pre-suspend response', async () => {
    const f = fixture();
    f.requests[0].respond(state());
    await flush();
    await f.emit('online');
    const stale = f.requests[1];
    stale.ignoreAbort = true;
    stale.respond(state(), {deferBody:true});
    await flush();
    await f.emit('pagehide', {persisted:true});
    await f.clock.tick(20000);
    assert.equal(f.requests.length, 2, 'suspended pages do not poll');
    assert.equal(f.connections[0].disconnected, true);
    await f.emit('pageshow', {persisted:true});
    const misleading = state();
    misleading.team.name = 'Stale pre-suspend name';
    stale.body.resolve(misleading);
    await flush();
    assert.notEqual(f.element('[data-team-name]').textContent, misleading.team.name);
    assert.equal(f.element('[data-team-action]').disabled, true);
    await f.clock.tick(100);
    assert.equal(f.requests.length, 3);
    assert.equal(f.connections.length, 2);
    const fresh = state();
    fresh.team.name = 'Current server team';
    f.requests[2].respond(fresh);
    await flush();
    assert.equal(f.element('[data-team-name]').textContent, 'Current server team');
    assert.equal(f.element('[data-team-action]').disabled, false);
    await f.emit('pagehide');
});

test('revoked access clears private data and stops refreshes even after network events', async () => {
    const f = fixture();
    f.requests[0].respond(state());
    await flush();
    await f.emit('online');
    f.requests[1].respond({}, {status:403});
    await flush();
    assert.equal(f.element('[data-lobby-private]').children.length, 0);
    assert.equal(f.panel.dataset.initial, '');
    assert.equal(f.element('[data-lobby-sync]').dataset.state, 'denied');
    assert.equal(f.element('[data-lobby-denied]').hidden, false);
    assert.equal(f.connections[0].disconnected, true);
    await f.emit('online');
    await f.emit('pageshow', {persisted:true});
    await f.clock.tick(120000);
    assert.equal(f.requests.length, 2);
});

test('network failures back off, and a replacement registration cannot reuse an open lobby', async () => {
    const f = fixture();
    f.requests[0].fail();
    await flush();
    assert.equal(f.element('[data-lobby-sync]').dataset.state, 'stale');
    await f.clock.tick(4999);
    assert.equal(f.requests.length, 1);
    await f.clock.tick(1);
    assert.equal(f.requests.length, 2);
    f.requests[1].fail();
    await flush();
    await f.clock.tick(9999);
    assert.equal(f.requests.length, 2);
    await f.clock.tick(1);
    assert.equal(f.requests.length, 3);
    const different = state();
    different.registration.id = 'replacement-registration';
    f.requests[2].respond(different);
    await flush();
    assert.equal(f.element('[data-lobby-sync]').dataset.state, 'denied');
    assert.equal(f.element('[data-lobby-private]').children.length, 0);
});
