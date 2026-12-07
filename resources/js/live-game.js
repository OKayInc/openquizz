import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

const panel = document.getElementById('live-game');
if (panel) {
    const config = JSON.parse(panel.dataset.config);
    let snapshot = JSON.parse(panel.dataset.initial);
    panel.dataset.initial = '';
    let lastRefresh = Date.now();
    let pending = false;
    let connected = false;
    let stopped = false;
    let echo;
    let controller;
    const element = (selector) => panel.querySelector(selector);
    const text = (selector, value) => {
        const node = element(selector);
        if (node) node.textContent = value ?? '';
    };
    const reset = (node) => { if (node) node.replaceChildren(); };
    const render = () => {
        if (!snapshot || snapshot.event.id !== config.eventId) return;
        text('[data-game-state]', snapshot.event.state);
        const round = snapshot.round;
        const question = round?.question;
        text('[data-round-number]', round ? `Question ${round.number} / ${snapshot.total} · ${round.state}` : 'Waiting for the host');
        element('[data-question-area]').hidden = !question;
        text('[data-question-prompt]', question?.prompt);
        text('[data-game-message]', !round ? 'Waiting for the host to start.'
            : round.state === 'closed' ? 'Time is up. Waiting for answer reveal.'
                : snapshot.event.state === 'paused' ? 'Game paused by the host.'
                    : round.state === 'revealed' ? 'Answer revealed.'
                        : round.state === 'voided' ? 'Question voided.'
                            : round.state === 'open' ? 'Question open.' : 'Waiting for the next question.');
        const images = element('[data-question-images]');
        reset(images);
        for (const url of question?.images ?? []) {
            const image = document.createElement('img');
            image.src = url;
            image.alt = 'Question illustration';
            image.className = 'img-fluid rounded';
            image.style.maxHeight = '320px';
            images.append(image);
        }
        const options = element('[data-question-options]');
        reset(options);
        for (const [index, option] of (question?.options ?? []).entries()) {
            const wrapper = document.createElement('div');
            wrapper.className = 'col-md-6';
            const card = document.createElement('div');
            card.className = 'border rounded p-3 h-100 fs-4';
            const label = document.createElement('div');
            label.textContent = `${String.fromCharCode(65 + index)}. ${option.label ?? ''}`;
            card.append(label);
            if (option.image_url) {
                const image = document.createElement('img');
                image.src = option.image_url;
                image.alt = `Option ${index + 1}`;
                image.className = 'img-fluid rounded';
                card.append(image);
            }
            wrapper.append(card);
            options.append(wrapper);
        }
        const answerBox = element('[data-question-answer]');
        answerBox.hidden = !round?.answer;
        if (round?.answer) {
            const answer = round.answer;
            const choices = answer.correct_option_ids ?? [];
            const correctLabels = (question?.options ?? []).filter((option) => choices.includes(option.id)).map((option) => option.label ?? '(image answer)');
            answerBox.textContent = answer.exact_answer !== null
                ? `Answer: ${answer.exact_answer}`
                : `Correct option(s): ${correctLabels.join(', ') || 'none'}`;
        } else answerBox.textContent = '';
        const state = snapshot.event.state;
        const rs = round?.state;
        const finished = snapshot.done === snapshot.total && snapshot.total > 0;
        const nextSelect = element('[data-next-round]');
        if (nextSelect) {
            const selected = nextSelect.value;
            nextSelect.replaceChildren();
            for (const candidate of snapshot.queue ?? []) {
                if (candidate.state !== 'pending') continue;
                const option = document.createElement('option');
                option.value = candidate.id;
                option.textContent = `Question ${candidate.number}`;
                nextSelect.append(option);
            }
            if ([...nextSelect.options].some((option) => option.value === selected)) nextSelect.value = selected;
        }
        const enabled = {
            start: state === 'scheduled', pause: state === 'live', resume: state === 'paused',
            open: state === 'live' && (rs === undefined || rs === 'revealed' || rs === 'voided') && (snapshot.queue ?? []).some((q) => q.state === 'pending'),
            close: (state === 'live' || state === 'paused') && rs === 'open',
            reveal: (state === 'live' || state === 'paused') && rs === 'closed',
            void: (state === 'live' || state === 'paused') && (rs === 'open' || rs === 'closed'),
            complete: (state === 'live' || state === 'paused') && finished,
            cancel: state === 'live' || state === 'paused',
        };
        for (const button of panel.querySelectorAll('[data-game-action]')) {
            button.disabled = !navigator.onLine || !enabled[button.dataset.gameAction];
        }
        for (const input of panel.querySelectorAll('[data-round-id]')) input.value = round?.id ?? '';
    };
    const tick = () => {
        const round = snapshot?.round;
        let seconds = round?.remaining_seconds;
        if (round?.deadline_at && snapshot?.event.state === 'live') {
            const serverAtRead = Date.parse(snapshot.server_time);
            const deadline = Date.parse(round.deadline_at);
            const elapsed = (Date.now() - lastRefresh) / 1000;
            seconds = Math.max(0, Math.ceil((deadline - serverAtRead) / 1000 - elapsed));
        }
        text('[data-question-timer]', round?.state === 'open' && seconds != null ? `${seconds}s` : '');
    };
    const refresh = async () => {
        if (pending || stopped) return;
        pending = true;
        controller?.abort();
        controller = new AbortController();
        try {
            const response = await fetch(config.stateUrl, {
                headers: { Accept: 'application/json' }, credentials: 'same-origin',
                cache: 'no-store', signal: controller.signal,
            });
            if (response.status === 401 || response.status === 403 || response.status === 404) {
                stopped = true;
                snapshot = null;
                reset(element('[data-question-images]'));
                reset(element('[data-question-options]'));
                element('[data-question-area]').hidden = true;
                text('[data-game-connection]', 'Access revoked.');
                echo?.disconnect();
                return;
            }
            if (!response.ok) throw new Error('Unable to refresh.');
            const next = await response.json();
            if (next.event?.id !== config.eventId) throw new Error('Wrong event.');
            snapshot = next;
            lastRefresh = Date.now();
            text('[data-game-connection]', connected ? 'Live connection' : 'Polling for changes');
            render();
            tick();
        } catch {
            text('[data-game-connection]', 'Reconnecting…');
        } finally { pending = false; }
    };
    render();
    tick();
    const ticker = setInterval(tick, 250);
    const poller = setInterval(refresh, 5000);
    window.addEventListener('online', refresh);
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    if (config.realtime?.key) {
        window.Pusher = Pusher;
        echo = new Echo({
            broadcaster: 'reverb', key: config.realtime.key,
            wsHost: config.realtime.host, wsPort: config.realtime.port,
            wssPort: config.realtime.port, forceTLS: config.realtime.scheme === 'https',
            enabledTransports: ['ws','wss'],
        });
        echo.private(config.realtime.channel).listen('.game.changed', (message) => {
            if (message.event_id === config.eventId) refresh();
        });
        echo.connector.pusher.connection.bind('state_change', ({ current }) => {
            connected = current === 'connected';
            text('[data-game-connection]', connected ? 'Live connection' : 'Polling for changes');
            if (connected) refresh();
            render();
        });
    }
    window.addEventListener('pageshow', (event) => { if (event.persisted) window.location.reload(); });
    window.addEventListener('pagehide', () => {
        stopped = true;
        clearInterval(ticker);
        clearInterval(poller);
        controller?.abort();
        echo?.disconnect();
    });
}
