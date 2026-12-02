import WebSocket from 'ws';
import assert from 'node:assert/strict';

// A local integration test; it never starts or reconfigures production services.
const base = process.env.SMOKE_BASE_URL ?? 'http://127.0.0.1:8000';
const page = await fetch(base);
assert.equal(page.status, 200, 'The application must respond.');
const html = await page.text();
const attribute = html.match(/id="foundation-probe"[^>]*data-config="([^"]+)"/);
assert.ok(attribute, 'Enable local diagnostics: APP_ENV=local, TRIVIA_DIAGNOSTICS_ENABLED=true.');
const decoded = attribute[1].replaceAll('&quot;', '"').replaceAll('&#039;', "'").replaceAll('&amp;', '&').replaceAll('&lt;', '<').replaceAll('&gt;', '>');
const settings = JSON.parse(decoded);
const csrf = html.match(/name="csrf-token" content="([^"]+)"/)?.[1];
assert.ok(csrf, 'CSRF token must be present.');
const cookies = page.headers.getSetCookie().map(cookie => cookie.split(';')[0]).join('; ');
const socket = new WebSocket(`${settings.scheme === 'https' ? 'wss' : 'ws'}://${settings.host}:${settings.port}/app/${settings.key}?protocol=7&client=m0-smoke&version=1.0`, { origin: new URL(base).origin });
const channel = `diagnostics.${settings.probeId}`;
let queued = false;
try {
    await new Promise((resolve, reject) => {
        const timeout = setTimeout(() => reject(new Error('No queued WebSocket delivery within 15 seconds.')), 15000);
        const finish = (error) => { clearTimeout(timeout); error ? reject(error) : resolve(); };
        socket.on('error', finish);
        socket.on('message', async raw => {
            try {
                const message = JSON.parse(raw.toString());
                if (message.event === 'pusher:connection_established') {
                    socket.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel } }));
                } else if (message.event === 'pusher_internal:subscription_succeeded') {
                    const response = await fetch(new URL(settings.endpoint, base), {
                        method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, Cookie: cookies },
                        body: JSON.stringify({ probe_id: settings.probeId }),
                    });
                    assert.equal(response.status, 202, await response.text());
                    queued = true;
                } else if (message.event === 'infrastructure.probe.completed') {
                    assert.equal(message.channel, channel);
                    const data = typeof message.data === 'string' ? JSON.parse(message.data) : message.data;
                    assert.equal(data.probe_id, settings.probeId);
                    assert.ok(!Number.isNaN(Date.parse(data.processed_at)));
                    finish();
                } else if (message.event === 'pusher:error') {
                    finish(new Error(JSON.stringify(message.data)));
                }
            } catch (error) { finish(error); }
        });
    });
    // The worker may beat the HTTP response; both must have completed.
    for (let i = 0; !queued && i < 30; i++) await new Promise(resolve => setTimeout(resolve, 100));
    assert.equal(queued, true, 'The application must accept the queued request.');
    console.log('PASS: HTTP + CSRF session → Redis queue worker → Reverb → WebSocket subscriber');
} finally {
    socket.close();
}
