import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { setShareLink } from './join-links';

const panel = document.getElementById('participant-lobby');

if (panel) {
    const config = JSON.parse(panel.dataset.config);
    let snapshot = JSON.parse(panel.dataset.initial);
    panel.dataset.initial = '';
    let timer;
    let requestController;
    let inFlight = false;
    let refreshQueued = false;
    let active = true;
    let denied = false;
    let failures = 0;
    let lifecycle = 0;
    let echo;
    const sync = panel.querySelector('[data-lobby-sync]');
    const message = panel.querySelector('[data-sync-message]');
    const transport = panel.querySelector('[data-sync-transport]');
    const setText = (selector, value) => {
        const element = panel.querySelector(selector);
        if (element && element.textContent !== String(value ?? '')) element.textContent = value ?? '';
    };
    const show = (selector, visible) => {
        const element = panel.querySelector(selector);
        if (element) element.hidden = !visible;
    };
    const enableActions = (fresh) => {
        const allowed = fresh && active && !denied && navigator.onLine;
        panel.querySelectorAll('[data-team-action]').forEach((fieldset) => { fieldset.disabled = !allowed || !snapshot.can.change_team; });
        panel.querySelectorAll('[data-team-rotate-action]').forEach((fieldset) => { fieldset.disabled = !allowed || !snapshot.can.rotate_team_link; });
        panel.querySelectorAll('[data-check-in-action]').forEach((fieldset) => { fieldset.disabled = !allowed || !snapshot.can.check_in; });
    };
    const markStale = () => {
        if (denied) return;
        sync.dataset.state = 'stale';
        message.textContent = navigator.onLine
            ? 'Reconnecting… Your saved status will refresh when the connection returns.'
            : 'You are offline. Your registration and check-in remain saved.';
        enableActions(false);
    };
    const loseAccess = () => {
        denied = true;
        lifecycle += 1;
        clearTimeout(timer);
        requestController?.abort();
        echo?.disconnect();
        sync.dataset.state = 'denied';
        message.textContent = 'This lobby is no longer available for this session.';
        transport.textContent = '';
        panel.querySelectorAll('[data-lobby-private]').forEach((element) => element.replaceChildren());
        panel.dataset.initial = '';
        snapshot = null;
        show('[data-lobby-denied]', true);
    };
    const render = (next) => {
        if (next.event?.id !== config.eventId || next.registration?.id !== config.registrationId) {
            loseAccess();
            return;
        }
        snapshot = next;
        setText('[data-lobby-event]', next.event.name);
        setText('[data-event-start]', next.event.start_label);
        setText('[data-event-state]', next.event.state.charAt(0).toUpperCase() + next.event.state.slice(1));
        show('[data-game-join]', ['live', 'paused', 'completed'].includes(next.event.state));
        show('[data-manage-registration]', next.links.registration !== null);
        const waiting = {
            scheduled: 'Waiting for the host to start.',
            live: 'The event is live.',
            paused: 'The event is paused.',
            completed: 'The event has finished.',
            cancelled: 'The event has been cancelled.',
        };
        setText('[data-waiting-message]', waiting[next.event.state] ?? 'Waiting for an event update.');
        const checkedIn = next.registration.checked_in_at !== null;
        setText('[data-check-in-status]', checkedIn ? 'Checked in' : 'Not checked in');
        setText('[data-check-in-time]', next.registration.checked_in_label);
        const missingTeam = next.event.participation_mode === 'team' && next.team === null;
        const open = next.event.check_in_open && next.event.state === 'scheduled';
        setText('[data-check-in-policy]', checkedIn
            ? 'You are checked in. Keep this lobby open for event updates.'
            : missingTeam
                ? 'Join or create a team before checking in.'
                : open
                    ? 'Check-in is open. Confirm when you are ready to participate.'
                    : 'Participant check-in is closed. Contact the event host if you need help.');
        show('[data-check-in-form]', next.can.check_in);
        show('[data-team-current]', next.team !== null);
        show('[data-team-missing]', next.team === null);
        show('[data-team-join-area]', next.can.change_team);
        show('[data-team-membership-controls]', next.can.change_team);
        show('[data-team-closed]', !next.can.change_team);
        setText('[data-team-name]', next.team?.name);
        setText('[data-team-token]', next.team?.join_token);
        panel.querySelectorAll('[data-expected-team-id]').forEach((input) => { input.value = next.team?.id ?? ''; });
        const members = panel.querySelector('[data-team-members]');
        if (members) {
            const names = next.team?.members?.map((member) => member.name + (member.captain ? ' (captain)' : '')) ?? [];
            if (members.dataset.names !== JSON.stringify(names)) {
                members.replaceChildren(...names.map((name) => {
                    const item = document.createElement('li');
                    item.textContent = name;
                    return item;
                }));
                members.dataset.names = JSON.stringify(names);
            }
        }
        const teamShare = panel.querySelector('[data-team-share] [data-share-url]');
        setShareLink(teamShare, next.team?.join_url ?? '', 'Invite teammates');
        const rotateForm = panel.querySelector('[data-team-rotate-form]');
        if (rotateForm) {
            const url = next.team?.rotate_url ? new URL(next.team.rotate_url, window.location.origin) : null;
            if (url?.origin === window.location.origin) rotateForm.action = url.href;
            else rotateForm.removeAttribute('action');
        }
        sync.dataset.state = 'ready';
        message.textContent = 'Up to date. Your registration and check-in are saved.';
        try {
            const when = new Intl.DateTimeFormat(undefined, { timeZone: config.timezone, dateStyle: 'medium', timeStyle: 'medium' }).format(new Date(next.synced_at));
            setText('[data-sync-time]', `Last refreshed: ${when} (${config.timezone}).`);
        } catch {
            setText('[data-sync-time]', 'Last refreshed just now.');
        }
        enableActions(true);
    };
    const schedule = (delay = 15000) => {
        clearTimeout(timer);
        if (active && !denied && !document.hidden) timer = setTimeout(refresh, delay);
    };
    async function refresh() {
        if (!active || denied || document.hidden) return;
        if (inFlight) {
            refreshQueued = true;
            return;
        }
        clearTimeout(timer);
        if (!navigator.onLine) {
            markStale();
            schedule(15000);
            return;
        }
        inFlight = true;
        const startedInLifecycle = lifecycle;
        requestController = new AbortController();
        const timeout = setTimeout(() => requestController?.abort(), 10000);
        try {
            const response = await fetch(config.stateUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: requestController.signal,
            });
            if (!active || denied || !navigator.onLine || startedInLifecycle !== lifecycle) return;
            if (response.redirected || [401, 403, 404, 410, 419].includes(response.status)) {
                loseAccess();
                return;
            }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Snapshot unavailable');
            const next = await response.json();
            if (!active || denied || !navigator.onLine || startedInLifecycle !== lifecycle) return;
            render(next);
            failures = 0;
        } catch {
            if (active && !denied && startedInLifecycle === lifecycle) {
                failures += 1;
                markStale();
            }
        } finally {
            clearTimeout(timeout);
            inFlight = false;
            requestController = null;
            if (refreshQueued) {
                refreshQueued = false;
                schedule(100);
            } else {
                schedule(failures ? Math.min(60000, 5000 * 2 ** Math.min(failures - 1, 4)) : 15000);
            }
        }
    }
    const connectRealtime = () => {
        if (echo || denied || !config.realtime?.key) return;
        const settings = config.realtime;
        window.Pusher = Pusher;
        try {
            echo = new Echo({
                broadcaster: 'reverb', key: settings.key, wsHost: settings.host,
                wsPort: settings.port, wssPort: settings.port,
                forceTLS: settings.scheme === 'https', enabledTransports: ['ws', 'wss'],
                authEndpoint: '/broadcasting/auth',
                auth: { headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } },
            });
            echo.private(settings.channel)
                .subscribed(() => {
                    transport.textContent = 'Live updates connected.';
                    refresh();
                })
                .error(() => {
                    transport.textContent = 'Checking for updates periodically.';
                    refresh();
                })
                .listen('.participant.lobby.changed', (event) => {
                    if (event.event_id === config.eventId) refresh();
                });
            echo.connector.pusher.connection.bind('state_change', ({ current }) => {
                if (!active || denied) return;
                if (current === 'connected') refresh();
                else if (['unavailable', 'disconnected', 'failed'].includes(current)) transport.textContent = 'Live updates reconnecting. Checking for updates periodically.';
            });
        } catch {
            echo?.disconnect();
            echo = null;
            transport.textContent = 'Checking for updates periodically.';
        }
    };
    window.addEventListener('offline', () => {
        lifecycle += 1;
        requestController?.abort();
        markStale();
    });
    window.addEventListener('online', () => { failures = 0; refresh(); });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(timer);
        else { markStale(); refresh(); }
    });
    window.addEventListener('pagehide', () => {
        active = false;
        lifecycle += 1;
        clearTimeout(timer);
        requestController?.abort();
        echo?.disconnect();
        echo = null;
        markStale();
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted || denied) return;
        active = true;
        connectRealtime();
        refresh();
    });
    enableActions(false);
    connectRealtime();
    refresh();
}
