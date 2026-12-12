import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { watchChanges } from './live-game-state.js';
import { createGameView } from './live-game-view.js';
import '../css/live-game.css';

const panel = document.getElementById('live-game');
if (panel) {
    const config = JSON.parse(panel.dataset.config);
    const view = createGameView(panel, config.host);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    let snapshot = JSON.parse(panel.dataset.initial);
    panel.dataset.initial = '';
    let synced = performance.now();
    let expiry;
    let lastRead = 0;
    let scheduledRead;
    // A projection and a host console can share one account's read limit.
    const minGap = config.host || !config.playUrl ? 1600 : 700;
    let pending = false;
    let queued = false;
    let writing = false;
    let connected = false;
    let stopped = false;
    let retry;
    let echo;
    let controller;

    function tick() {
        if (stopped) return;
        const deadline = view.tick(snapshot, performance.now() - synced);
        if (deadline && deadline !== expiry) {
            expiry = deadline;
            refresh();
        }
    }

    function stop(denied) {
        stopped = true;
        clearInterval(ticker);
        clearInterval(poller);
        clearTimeout(scheduledRead);
        controller?.abort();
        echo?.disconnect();
        if (denied) {
            snapshot = null;
            retry = null;
            panel.textContent = 'Access ended. Sign in again or return to the event lobby.';
        }
    }

    function invalidate() {
        if (stopped || scheduledRead || writing) return;
        scheduledRead = setTimeout(() => {
            scheduledRead = null;
            refresh();
        }, Math.max(0, lastRead + minGap - performance.now()));
    }

    // A burst of invalidations needs at most one trailing read. Never apply a
    // snapshot taken before a local command after that command has completed.
    async function refresh() {
        if (stopped || document.hidden || !navigator.onLine) return;
        if (pending || writing) {
            queued = true;
            return;
        }
        clearTimeout(scheduledRead);
        scheduledRead = null;
        lastRead = performance.now();
        pending = true;
        queued = false;
        controller = new AbortController();
        const { signal } = controller;
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(config.stateUrl, { headers, credentials: 'same-origin', cache: 'no-store', signal });
            if (signal.aborted || stopped) return;
            if (response.redirected || [401, 403, 404, 410, 419].includes(response.status)) return stop(true);
            if (!response.ok) throw new Error('Refresh unavailable');
            const next = await response.json();
            if (signal.aborted || stopped || !navigator.onLine) return;
            if (next.event?.id !== config.eventId || !next.play) throw new Error('Invalid snapshot');
            if (next.round?.id !== snapshot.round?.id) {
                retry = null;
                view.error();
                panel.querySelector('[data-reserve]')?.reset();
            }
            snapshot = next;
            synced = performance.now();
            view.render(snapshot);
            view.connection(connected ? 'Live connection' : 'Polling for changes');
            tick();
        } catch {
            if (!stopped) view.connection('Reconnecting…');
        } finally {
            clearTimeout(timeout);
            pending = false;
            if (queued) setTimeout(refresh, 150);
        }
    }

    async function send(url, payload) {
        if (!url || !payload || stopped || writing || !navigator.onLine) return;
        writing = true;
        controller?.abort();
        retry = null;
        view.error();
        view.lock(true);
        try {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin', signal: AbortSignal.timeout(10000),
                headers: { ...headers, 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
            });
            if (stopped) return;
            if (response.redirected || [401, 419].includes(response.status)) return stop(true);
            if (response.status >= 500) throw new Error('Server unavailable');
            if (response.ok && payload.action === 'suggest') view.suggested();
            if (!response.ok) {
                const data = await response.json().catch(() => ({}));
                if (!stopped) view.error(Object.values(data.errors ?? {}).flat()[0] ?? data.message ?? 'Action unavailable. Check the current round.');
            }
        } catch {
            if (stopped) return;
            // Retry only an explicit user request, carrying the identical
            // idempotency key so a lost response cannot reorder the entry.
            if (payload.request_id) retry = () => send(url, payload);
            view.error('Could not confirm this action. Check the current round.', Boolean(retry));
        } finally {
            writing = false;
            if (!stopped) {
                view.lock(!navigator.onLine);
                refresh();
            }
        }
    }

    function play(action) {
        if (action) send(config.playUrl, { request_id: crypto.randomUUID(), ...action });
    }

    panel.addEventListener('submit', (event) => {
        event.preventDefault();
        const form = event.target;
        if (form.id === 'answer-form' && !form.hidden) {
            const data = new FormData(form);
            play({ action: form.dataset.action, round_id: snapshot.round.id, answer: data.get('option') ?? data.get('answer') });
        } else if (form.matches('[data-reserve]')) {
            play({ action: 'reserve', ...Object.fromEntries(new FormData(form)) });
        } else if (form.matches('[data-correct-form]')) {
            const correction = view.readCorrection();
            if (correction && window.confirm('Correct this result and recalculate the standings?')) play(correction);
        }
    });

    const confirm = {
        start: 'Start the event? This freezes the questions and closes check-in.',
        void: 'Void this question and reverse all of its points?',
        cancel: 'Cancel the entire event? This cannot be undone.',
        complete: 'Complete the event? You will no longer be able to correct results.',
    };
    panel.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button || button.disabled || button.hidden) return;
        if (button.matches('[data-retry]')) return retry?.();
        const { action, command, attempt, correct } = button.dataset;
        if (command) {
            if (confirm[command] && !window.confirm(confirm[command])) return;
            const id = command === 'open' ? panel.querySelector('[data-next-round]').value : snapshot.round?.id;
            send(config.commandUrl, { action: command, round_id: id });
        } else if (action) {
            play({
                action, round_id: snapshot.round.id, attempt_id: attempt,
                correct: correct == null ? undefined : correct === 'true',
            });
        }
    });

    const ticker = setInterval(tick, 250);
    const poller = setInterval(invalidate, 5000);
    view.render(snapshot);
    view.lock(!navigator.onLine);
    tick();
    refresh();
    window.addEventListener('offline', () => {
        if (stopped) return;
        controller?.abort();
        view.lock(true);
        view.connection('Offline · No submissions');
    });
    window.addEventListener('online', () => {
        if (stopped) return;
        view.lock(writing);
        refresh();
    });
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    if (config.realtime?.key) {
        window.Pusher = Pusher;
        try {
            echo = new Echo({
                broadcaster: 'reverb', key: config.realtime.key,
                wsHost: config.realtime.host, wsPort: config.realtime.port, wssPort: config.realtime.port,
                forceTLS: config.realtime.scheme === 'https', enabledTransports: ['ws', 'wss'],
                auth: { headers: { 'X-CSRF-TOKEN': csrf } },
            });
            watchChanges(echo, config, invalidate, (ready) => { connected = ready; });
        } catch {
            echo?.disconnect();
            view.connection('Polling for changes');
        }
    }
    window.addEventListener('pageshow', (event) => { if (event.persisted) window.location.reload(); });
    window.addEventListener('pagehide', () => stop(false));
}
