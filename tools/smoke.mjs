import WebSocket from 'ws';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomBytes, randomUUID } from 'node:crypto';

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

// Exercise the real authenticated participant channel as well as the public
// infrastructure probe. These disposable fixtures are forbidden in production.
const fixtureBootstrap = String.raw`
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->environment('local') || ! config('trivia.diagnostics_enabled')) {
    throw new RuntimeException('Participant smoke fixtures require enabled local diagnostics.');
}
if (config('queue.default') !== 'redis' || config('broadcasting.default') !== 'reverb') {
    throw new RuntimeException('Participant smoke requires Redis and Reverb.');
}
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
`;
const fixturePhp = (code, input) => JSON.parse(execFileSync(process.env.SMOKE_PHP_BINARY ?? 'php', ['-r', fixtureBootstrap + code], {
    input: JSON.stringify(input), encoding: 'utf8', timeout: 15000, stdio: ['pipe', 'pipe', 'inherit'],
}));

function httpSession() {
    const jar = new Map();
    let token;
    return {
        async request(path, { method = 'GET', json, form, headers: requestHeaders = {} } = {}) {
            const headers = { Accept: json === undefined ? 'text/html' : 'application/json', ...requestHeaders };
            if (jar.size) headers.Cookie = [...jar].map(([name, value]) => `${name}=${value}`).join('; ');
            if (token) headers['X-CSRF-TOKEN'] = token;
            if (json !== undefined) headers['Content-Type'] = 'application/json';
            if (form !== undefined) headers['Content-Type'] = 'application/x-www-form-urlencoded';
            const response = await fetch(new URL(path, base), {
                method, redirect: 'manual', headers,
                body: json === undefined ? (form === undefined ? undefined : new URLSearchParams(form)) : JSON.stringify(json),
                signal: AbortSignal.timeout(10000),
            });
            for (const cookie of response.headers.getSetCookie()) {
                const pair = cookie.split(';')[0];
                const split = pair.indexOf('=');
                jar.set(pair.slice(0, split), pair.slice(split + 1));
            }
            return response;
        },
        async login(email, password) {
            let response = await this.request('/login');
            assert.equal(response.status, 200);
            token = (await response.text()).match(/name="csrf-token" content="([^"]+)"/)?.[1];
            assert.ok(token, 'Login page must expose the CSRF token.');
            response = await this.request('/login', { method: 'POST', form: { email, password } });
            assert.equal(response.status, 302, await response.text());
            response = await this.request('/account');
            assert.equal(response.status, 200, 'Smoke participant must have an authenticated session.');
            token = (await response.text()).match(/name="csrf-token" content="([^"]+)"/)?.[1];
            assert.ok(token, 'Regenerated session must expose its new CSRF token.');
        },
    };
}

let participantFixture;
const smokePassword = randomBytes(24).toString('hex');
const smokeTag = randomUUID();
const participantHttp = httpSession();
const hostHttp = httpSession();
try {
    participantFixture = fixturePhp(String.raw`
$result = Illuminate\Support\Facades\DB::transaction(function () use ($input): array {
    $host = new App\Models\User;
    $host->forceFill(['name' => 'Smoke host', 'email' => 'm3-smoke-host-'.$input['tag'].'@example.test',
        'password' => $input['password'], 'timezone' => 'UTC', 'email_verified_at' => now()])->save();
    $participant = new App\Models\User;
    $participant->forceFill(['name' => 'Smoke participant', 'email' => 'm3-smoke-player-'.$input['tag'].'@example.test',
        'password' => $input['password'], 'timezone' => 'America/Toronto', 'email_verified_at' => now()])->save();
    $event = new App\Models\TriviaEvent;
    $event->forceFill(['name' => 'M3 temporary participant smoke '.$input['tag'], 'created_by' => $host->id,
        'state' => 'scheduled', 'published_at' => now(), 'check_in_open' => true])->save();
    $event->hosts()->attach($host->id);
    $registration = new App\Models\EventRegistration;
    $registration->event()->associate($event);
    $registration->user()->associate($participant);
    $registration->save();
    return ['host_id' => $host->id, 'host_email' => $host->email, 'user_id' => $participant->id,
        'email' => $participant->email, 'event_id' => $event->id, 'registration_id' => $registration->id,
        'lobby' => route('participants.lobby', $event, false),
        'snapshot' => route('participants.lobby.snapshot', $event, false),
        'check_in' => route('participants.check-in', $event, false),
        'attendance' => route('events.registrations.check-in', [$event, $registration], false),
        'withdraw' => route('participants.destroy', $event, false)];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
`, { tag: smokeTag, password: smokePassword });

    await participantHttp.login(participantFixture.email, smokePassword);
    const lobbyPage = await participantHttp.request(participantFixture.lobby);
    assert.equal(lobbyPage.status, 200, await lobbyPage.text());
    assert.match(lobbyPage.headers.get('cache-control'), /no-store/);
    const browserVisit = await participantHttp.request(participantFixture.snapshot);
    assert.equal(browserVisit.status, 302, 'Opening the state URL in a browser must recover to the lobby.');
    assert.equal(browserVisit.headers.get('location'), new URL(participantFixture.lobby, base).href);
    const poll = { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
    const snapshot = async () => {
        const response = await participantHttp.request(participantFixture.snapshot, poll);
        assert.equal(response.status, 200, 'Participant must receive its authoritative lobby state.');
        assert.match(response.headers.get('cache-control'), /no-store/);
        const value = await response.json();
        assert.equal(value.event.id, participantFixture.event_id);
        assert.equal(value.registration.id, participantFixture.registration_id);
        return value;
    };
    assert.equal((await snapshot()).registration.checked_in_at, null);
    const privateChannel = `private-events.${participantFixture.event_id}.participants`;
    const guestAuthorization = await fetch(new URL('/broadcasting/auth', base), {
        method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf, Cookie: cookies },
        body: JSON.stringify({ socket_id: '123.456', channel_name: privateChannel }),
        signal: AbortSignal.timeout(10000),
    });
    assert.equal(guestAuthorization.status, 403, 'A guest must not authorize the participant channel.');

    const receiveChange = async (mutate, listenChannel = privateChannel, eventName = 'participant.lobby.changed') => {
        const subscriber = new WebSocket(`${settings.scheme === 'https' ? 'wss' : 'ws'}://${settings.host}:${settings.port}/app/${settings.key}?protocol=7&client=m3-smoke&version=1.0`, { origin: new URL(base).origin });
        let mutation;
        try {
            await new Promise((resolve, reject) => {
                const timeout = setTimeout(() => reject(new Error('No private participant-channel delivery within 20 seconds.')), 20000);
                const finish = error => { clearTimeout(timeout); error ? reject(error) : resolve(); };
                subscriber.on('error', finish);
                subscriber.on('message', async raw => {
                    try {
                        const message = JSON.parse(raw.toString());
                        const data = typeof message.data === 'string' ? JSON.parse(message.data) : message.data;
                        if (message.event === 'pusher:connection_established') {
                            const auth = await participantHttp.request('/broadcasting/auth', {
                                method: 'POST', json: { socket_id: data.socket_id, channel_name: listenChannel },
                            });
                            const authorization = await auth.text();
                            assert.equal(auth.status, 200, authorization);
                            subscriber.send(JSON.stringify({
                                event: 'pusher:subscribe',
                                data: { channel: listenChannel, auth: JSON.parse(authorization).auth },
                            }));
                        } else if (message.event === 'pusher_internal:subscription_succeeded') {
                            assert.equal(message.channel, listenChannel);
                            mutation = mutate();
                            await mutation;
                        } else if (message.event === eventName) {
                            assert.equal(message.channel, listenChannel);
                            assert.deepEqual(data, { event_id: participantFixture.event_id });
                            finish();
                        } else if (message.event === 'pusher:error') {
                            finish(new Error(JSON.stringify(data)));
                        }
                    } catch (error) { finish(error); }
                });
            });
            assert.ok(mutation, 'The authenticated HTTP mutation must have run.');
            await mutation;
        } finally {
            subscriber.close();
            // Let an in-flight HTTP mutation settle before fixture cleanup runs.
            // Its own fetch has a bounded timeout; the test failure is retained.
            if (mutation) await mutation.catch(() => {});
        }
    };

    await receiveChange(async () => {
        const response = await participantHttp.request(participantFixture.check_in, {
            method: 'POST', json: { registration_id: participantFixture.registration_id, confirm_check_in: 1, expected_team_id: null },
        });
        assert.equal(response.status, 302, await response.text());
    });
    const checkedInAt = (await snapshot()).registration.checked_in_at;
    assert.ok(!Number.isNaN(Date.parse(checkedInAt)));

    // A fresh socket must reauthorize after reconnect. Persisted attendance is
    // restored by HTTP and the next host change arrives on the new socket.
    await hostHttp.login(participantFixture.host_email, smokePassword);
    assert.equal((await snapshot()).registration.checked_in_at, checkedInAt);
    await receiveChange(async () => {
        const response = await hostHttp.request(participantFixture.attendance, { method: 'PATCH', json: { present: false } });
        assert.equal(response.status, 302, await response.text());
    });
    assert.equal((await snapshot()).registration.checked_in_at, null);
    const withdrawal = await participantHttp.request(participantFixture.withdraw, {
        method: 'DELETE', json: { registration_id: participantFixture.registration_id, confirm_withdrawal: 1 },
    });
    assert.equal(withdrawal.status, 302, await withdrawal.text());
    assert.equal((await participantHttp.request(participantFixture.snapshot)).status, 404);
    assert.equal((await participantHttp.request(participantFixture.snapshot, poll)).status, 404);
    const afterWithdrawal = await participantHttp.request('/broadcasting/auth', {
        method: 'POST', json: { socket_id: '123.456', channel_name: privateChannel },
    });
    assert.equal(afterWithdrawal.status, 403, 'Withdrawal must revoke new channel authorization.');
    console.log('PASS: authenticated participant → check-in → Redis → private Reverb channel → reconnect → fresh snapshot → withdrawal revocation');

    // Re-enroll the disposable player exclusively in this local fixture. Listen
    // on the personal channel for a submission, and the shared one for reveal.
    const game = fixturePhp(String.raw`
$event = App\Models\TriviaEvent::findOrFail($input['event_id']);
$event->registrations()->make()->forceFill(['user_id' => $input['user_id'], 'checked_in_at' => now()])->save();
$question = $event->questions()->make(['prompt'=>'Name this city', 'answer_type'=>'text',
    'exact_answer'=>'Montréal', 'answer_mode'=>'direct', 'time_limit_seconds'=>90]);
$question->position=1;
$question->save();
echo json_encode(['state'=>route('game.state',$event,false),'play'=>route('game.play',$event,false),
    'command'=>route('game.command',$event,false)], JSON_THROW_ON_ERROR);
`, participantFixture);
    const command = async (action, round_id = null) => {
        const response = await hostHttp.request(game.command, {method: 'POST', json: { action, round_id }});
        assert.equal(response.status, 200, await response.text());
    };
    const readGame = async () => {
        const response = await participantHttp.request(game.state, poll);
        assert.equal(response.status, 200);
        const data = await response.json();
        assert.equal(data.play.standings, undefined);
        return data;
    };
    await command('start');
    await command('open');
    const round = (await readGame()).round.id;
    await receiveChange(async () => {
        const response = await participantHttp.request(game.play, {
            method: 'POST', json: {action: 'submit', request_id: randomUUID(), round_id: round, answer: 'montreal'},
        });
        assert.equal(response.status, 200, await response.text());
    }, 'private-users.' + participantFixture.user_id, 'game.changed');
    const hidden = await readGame();
    assert.equal(hidden.play.attempt.correct, null);
    assert.equal(hidden.play.score, 0);
    assert.equal(hidden.round.answer, null);
    await command('close', round);
    await receiveChange(() => command('reveal', round), privateChannel, 'game.changed');
    const revealed = await readGame();
    assert.equal(revealed.play.attempt.correct, true);
    assert.equal(revealed.play.score, 10);
    assert.equal(revealed.round.answer.exact_answer, 'Montréal');
    await command('complete', round);
    console.log('PASS: personal game channel → private answer → host reveal → own score only');
} finally {
    if (participantFixture) {
        fixturePhp(String.raw`
Illuminate\Support\Facades\DB::transaction(function () use ($input): void {
    Illuminate\Support\Facades\DB::table('audit_entries')->where('trivia_event_id', $input['event_id'])->delete();
    Illuminate\Support\Facades\DB::table('event_deregistrations')->where('trivia_event_id', $input['event_id'])->delete();
    App\Models\LiveRound::where('trivia_event_id', $input['event_id'])->delete();
    App\Models\TriviaEvent::whereKey($input['event_id'])->delete();
    Illuminate\Support\Facades\DB::table('sessions')->whereIn('user_id', [$input['host_id'], $input['user_id']])->delete();
    App\Models\User::whereIn('id', [$input['host_id'], $input['user_id']])->delete();
});
echo 'true';
`, participantFixture);
    }
}
