import 'bootstrap';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import './refund-editor';
import './join-links';
import './participant-lobby';
import './live-game';
import './catalogue-editor';
import './question-classification';

const panel = document.getElementById('foundation-probe');
if (panel) {
    const settings = JSON.parse(panel.dataset.config);
    const button = document.getElementById('probe-send');
    const status = document.getElementById('probe-status');
    let pending = false;
    let attempted = false;
    let deadline;
    let subscribed = false;
    const show = (message, state = '') => {
        status.textContent = message;
        status.dataset.state = state;
    };
    if (!settings.key) {
        show('Configure Reverb with php artisan trivia:reverb-init, then reload.', 'failed');
    } else {
        window.Pusher = Pusher;
        const echo = new Echo({
            broadcaster: 'reverb', key: settings.key, wsHost: settings.host,
            wsPort: settings.port, wssPort: settings.port,
            forceTLS: settings.scheme === 'https', enabledTransports: ['ws', 'wss'],
        });
        const connection = echo.connector.pusher.connection;
        echo.channel(`diagnostics.${settings.probeId}`)
            .subscribed(() => {
                subscribed = true;
                button.disabled = pending || attempted;
                if (!pending && !attempted) show('Connected. Ready to test queue delivery.');
            })
            .listen('.infrastructure.probe.completed', (message) => {
                if (!pending || message.probe_id !== settings.probeId) return;
                clearTimeout(deadline);
                pending = false;
                button.disabled = true;
                button.textContent = 'Reload to test again';
                show(`Passed. Worker message received at ${message.processed_at}.`, 'passed');
            });
        connection.bind('state_change', ({ current }) => {
            if (current !== 'connected') {
                subscribed = false;
                button.disabled = true;
                if (['failed', 'unavailable', 'disconnected'].includes(current)) {
                    show('Reverb is unavailable. Check the service and its public host/port.', 'failed');
                }
            }
        });
        connection.bind('error', () => show('WebSocket connection failed. Check Reverb and allowed origins.', 'failed'));
        button.addEventListener('click', async () => {
            if (pending || attempted || !subscribed) return;
            attempted = true;
            pending = true;
            button.disabled = true;
            show('Waiting for the queue worker and WebSocket message…');
            deadline = setTimeout(() => {
                pending = false;
                button.disabled = true;
                button.textContent = 'Reload to test again';
                show('No message after 15 seconds. Check the queue worker and Reverb logs.', 'failed');
            }, 15000);
            try {
                const response = await fetch(settings.endpoint, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: JSON.stringify({ probe_id: settings.probeId }),
                });
                if (!response.ok) throw new Error(`Request failed (HTTP ${response.status}).`);
            } catch (error) {
                clearTimeout(deadline);
                pending = false;
                button.disabled = true;
                button.textContent = 'Reload to test again';
                show(error.message, 'failed');
            }
        });
        window.addEventListener('pagehide', () => { clearTimeout(deadline); echo.disconnect(); });
    }
}

for (const form of document.querySelectorAll('[data-question-editor]')) {
    const type = form.querySelector('[data-answer-type]');
    const sections = form.querySelectorAll('[data-answer-section]');
    const alternatives = form.querySelector('[data-alternatives]');
    const mode = form.querySelector('[data-default-mode]');
    const delivery = form.querySelector('[data-buzzer-delivery]');
    const update = () => {
        alternatives.hidden = alternatives.disabled = type.value !== 'text';
        delivery.hidden = (mode.value || mode.dataset.defaultMode) !== 'buzzer';
        for (const section of sections) {
            const active = section.dataset.answerSection === (type.value === 'multiple_choice' ? 'multiple_choice' : 'exact');
            section.hidden = !active;
            section.disabled = !active;
        }
    };
    type.addEventListener('change', update);
    mode.addEventListener('change', update);
    update();
}

for (const form of document.querySelectorAll('form[data-confirm]')) {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
}
