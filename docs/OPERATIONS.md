# Operations

## Local checks

`php artisan trivia:doctor` checks database connectivity, expected migration
tables and M2 columns, private media storage read/write/delete, Redis
connectivity/cache round trips, Redis queue settings, and Reverb credentials. It returns a nonzero exit code on failure and does not print secrets.
It does **not** claim that a worker or browser subscriber is running. The local
home-page check and `npm run smoke` verify that delivery separately.

The diagnostics route requires both `APP_ENV=local` and
`TRIVIA_DIAGNOSTICS_ENABLED=true`, uses Laravel CSRF/session middleware, validates
a random UUID, and allows at most 12 requests/minute per IP. In production it is
unavailable even if the diagnostics environment flag is accidentally enabled.
Without a valid CSRF token the web middleware can reject a request before the
local-environment guard; it still cannot enqueue a probe. Workers also refuse
old probe jobs after switching out of local mode.

### M2 content audit

Run php artisan trivia:audit-content as the site user during a quiet maintenance
window. It is read-only and reports invalid scheduled events, missing/corrupted
media (including SHA-256 mismatches), shared references, and orphan files.
Incomplete drafts are not failures. Do not delete orphan files automatically:
first take a consistent database/media backup and reconcile references.

## Native Linux deployment foundation

Use your normal web server and PHP-FPM with the document root set to `public/`.
Only `storage/` and `bootstrap/cache/` require application write access, plus the
SQLite file/directory if you deliberately keep that development database.
Do not serve the repository root.

Configure `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-host`,
`SESSION_SECURE_COOKIE=true`, and `TRIVIA_DIAGNOSTICS_ENABLED=false`. Use MariaDB:

```dotenv
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=trivia
DB_USERNAME=trivia
DB_PASSWORD=your-own-database-password
```

Create the database/user with your usual administrative tooling. No database
account or secret is bundled. Apply migrations without development fixtures:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm ci
npm run build
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Build frontend assets before installing only production npm dependencies; Vite
is a build-time dependency. M3 includes participant admission, invitations,
teams, check-in and a live lobby. Full gameplay begins with M4; do not yet
advertise an independently playable trivia event.

Run these as your unprivileged application user under systemd or your existing
process supervisor, from the application working directory:

```bash
/usr/bin/php -d memory_limit=512M artisan queue:work redis --sleep=1 --tries=3 --timeout=60
/usr/bin/php -d memory_limit=512M artisan reverb:start
```

Use automatic restart, standard journal/log rotation, and a termination grace
period longer than the worker timeout. Queue `retry_after=90` exceeds the worker's
60-second timeout; the diagnostic job has its own 15-second timeout. Keep Redis
private, use a dedicated prefix/databases, and set persistence/backup policy as
appropriate when durable gameplay jobs are added. Do not expose a development
web or Vite server as the production server.

Reverb example behind your own TLS reverse proxy:

```dotenv
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_PUBLIC_HOST=trivia.example.org
REVERB_PUBLIC_PORT=443
REVERB_PUBLIC_SCHEME=https
REVERB_ALLOWED_ORIGINS=trivia.example.org
```

Forward WebSocket upgrades for `/app/` to Reverb. If routing the server-side
broadcast API through that proxy, also forward `/apps/`; with the loopback
configuration above, PHP reaches `/apps/` directly. Use hostnames, without schemes
or ports, in `REVERB_ALLOWED_ORIGINS`. Do not use a wildcard in production.
Reverb's public application key is not its secret.

After changing code/configuration, rebuild caches and restart long-running
workers and Reverb with your supervisor (or `queue:restart` / `reverb:restart`
when an automatic supervisor is already running). `trivia:reverb-init` never
rotates populated credentials. Back up the `.env`/application key separately from
Git and never commit it.

## Troubleshooting

- `trivia:doctor` fails database checks: verify the selected driver, permissions,
  connection fields, and `php artisan migrate:status`.
- Redis check fails: verify its service, port/auth, and prefix. Clear stale config
  with `php artisan config:clear` during local development.
- Browser cannot connect: verify Reverb, the **public** host/port/scheme, origin
  allowlist, and proxy upgrade support.
- Browser connects but delivery times out: run `queue:work redis`, inspect the
  worker/Reverb logs, and run `php artisan queue:failed`. A successful HTTP 202
  only means the probe was accepted for queueing.
- Old assets: stop Vite and remove a stale `public/hot` left after an unclean
  shutdown, then `npm run build`. Never cache the development hot-file in a release.

### M3.8 production verification

After a code-only M3.8 deployment, refresh Laravel route and view caches and
run `php85 artisan trivia:doctor`, `php85 artisan migrate:status`, and
`php85 artisan trivia:audit-content` as the site user. The content audit is
read-only; investigate reported media mismatches before release approval.
Periodic lobby snapshots execute as read-only transactions and must never
acquire an exclusive lock on `trivia_events`. Host mutations still serialize
through the event row. This is especially important for events with many
connected participants.

### Test isolation

Keep PHPUnit, `artisan test` and `composer test` out of the deployment
directory. Use CI or a separate development checkout with its own environment,
storage, credentials and uncached configuration. Tests can drop tables, reverse
migrations and purge users. DDL on MariaDB can implicitly commit changes
even inside a test transaction. Never clear the live cache to run the suite.

The default suite checks the resolved Laravel environment and database
before Laravel runs test migrations. Only SQLite `:memory:` is allowed, with
no URL or read/write overrides. Use array mail, cache and session drivers
and a sync queue. The separate concurrency tests in
`tests/Integration/MariaDbConcurrencyTest.php` use
an **ephemeral** MariaDB database named `trivia_test_m3_concurrency` and the
explicit guard `TRIVIA_MARIADB_CONCURRENCY=1` over TCP on `127.0.0.1`.
GitHub Actions provisions this
test database. Never point those tests at production or use production
credentials. SQLite tests are not a substitute for InnoDB locking behavior.

If a previous release's tests ran with live settings, stop writes and
preserve both the current database and the last pre-test backup. Check
the actual schema and data against an isolated restore. In particular,
direct migration calls can leave the M5 migration recorded while removing
`event_teams.captain_user_id`, team rows and registration links. Check
gameplay settings, question overrides and newly created accounts as well.
Migration status alone cannot confirm a successful recovery.

### Scheduling

M3 has no scheduled gameplay jobs. Introduce scheduling only when a later
milestone requires it.
