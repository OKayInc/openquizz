# Trivia System

A self-hosted, open-source trivia system built with Laravel, Blade, Bootstrap 5,
ordinary JavaScript, Redis, and Laravel Echo/Reverb. MIT licensed.

**M6.2.5 — AI review and human acceptance.** Review staged OpenTDB/AI drafts or
owned catalogue versions, inspect evidence and proposed improvements, optionally
generate an illustration, and accept an edited private revision. Paid processing
requires an explicit start; existing credentials gain no spending permission.
See the [AI review and deployment guide](docs/M6.2.5.md).

**M6.2.4 — AI generation and ChatGPT/MCP integration.** Generate private question
batches manually, through the API, or on a schedule using a configurable OpenAI
provider. Connect ChatGPT through scoped OAuth to submit externally generated
questions without sharing the provider key. AI content remains staged for the
validation, enrichment and acceptance workflow in M6.2.5. See the
[generation, connection and upgrade guide](docs/M6.2.4.md).

**M6.2.3 — Authenticated catalogue API.** Named, scoped integration credentials
give trusted clients access to private question/revision creation, protected
graphics, staged imports, duplicate checks and authorized statistics. AI-review
requests record intent; M6.2.5 adds explicitly started processing and human acceptance. See the [API and upgrade guide](docs/M6.2.3.md) and
[OpenAPI contract](docs/openapi/catalogue-v1.json).

**M6.2.2 — Catalogue providers and staged imports.** Import CSV, JSON and modern
Excel files, or retrieve questions through the Open Trivia DB provider. Inspect
validation and duplicate results before saving file-imported questions privately.
OpenTDB content remains staged until the AI review and human acceptance in M6.2.5.
See the [provider and import guide](docs/M6.2.2.md).

**M6.2.1 — Manual catalogue management.** Authorized authors can create questions
directly in the catalogue, manage revisions and media, record the original
language and apply bulk actions. Draft events offer **Include from catalogue**
alongside **Add question**. See the [authoring and upgrade guide](docs/M6.2.1.md).
M6.2 also supports global review and importing approved free questions into
draft events. M6.3 lets players review their own and team results across
completed events. See the [catalogue and statistics guide](docs/M6.md).
M6.1 (Telegram) is deferred.

Hosts can run free events with individual players or teams, collect direct
answers, manage a buzzer queue
and control when results become visible. Players use their phones to answer.
A separate presentation view keeps the host console, answer key and private
scores off the big screen. First-place ties can trigger reserved questions.

See [M5 rules, deployment and acceptance](docs/M5.md), [live controls](docs/M4.md),
[registration and check-in](docs/M3.md), [event preparation](docs/M2.md) and
[accounts and hosting](docs/M1.md). M5 replaces M2 question-level scoring with
event-wide scoring. Paid gameplay is planned for M7.

## Requirements

- Git, PHP 8.3+ and Composer 2.7+; PHP 8.4/8.5 are also CI targets.
- Laravel's usual PHP extensions: ctype, curl, dom, fileinfo, filter, hash,
  mbstring, openssl, pcre, PDO, session, tokenizer, XML, zip; pdo_sqlite for tests and
  the quick start, pdo_mysql for MariaDB. Enable pcntl/posix for Linux workers.
- Node.js 22.12+ (Node.js 24 recommended), npm, and Redis 7+.
- SQLite for M0 development/tests. MariaDB configuration is available for the
  application; the separate CI job exercises competing MariaDB writers.

Install these using the packages appropriate for your Linux distribution. The
Composer Predis client avoids requiring a separate PHP Redis extension.

## Install and start

From an extracted starter archive, or a clone of your own repository:

```bash
cd trivia-system
composer install
cp .env.example .env
php artisan key:generate
php artisan trivia:reverb-init
touch database/database.sqlite
php artisan migrate --seed
npm ci
npm run build
php artisan test
```

The `cp` and `key:generate` commands above are for a **new installation**. Preserve
an existing `.env` and application key when upgrading. `trivia:reverb-init` only
fills missing Reverb credentials and never prints or rotates existing secrets.

Start your Redis service, then:

```bash
php artisan trivia:doctor
composer run dev
```

Open <http://127.0.0.1:8000>. **Send test** checks real delivery through the HTTP
request, Redis queue worker, Reverb, and Laravel Echo in the browser. Each page
load has a new diagnostic identifier; reload to repeat the test.

`composer run dev` runs the development web server, Redis worker, Reverb, and
Vite together. To run these separately:

```bash
php artisan serve --host=127.0.0.1 --port=8000
php artisan queue:work redis --sleep=1 --tries=3 --timeout=60
php artisan reverb:start
npm run dev
```

Run each command in a separate terminal. Alternatively, build assets with
`npm run build` and omit the Vite development process. Stop an old Vite process
before testing a production asset build.

With the application, Redis worker, and Reverb running, the CLI integration check is:

```bash
npm run smoke
```

Set `SMOKE_BASE_URL=http://127.0.0.1:8001` if using a different application URL.
The smoke test uses a real CSRF-protected session and fails without WebSocket
receipt; it does not merely check that a job was dispatched.

## What M0 includes

- Seven domain boundaries: identity, events, questions, participants, gameplay,
  scoring, and billing.
- Event and live-question state machines; exclusive server-side answer deadlines.
- `+X` correct / `-Y` incorrect / `0` unanswered, with `0 < X < Y` enforced.
- User/event migrations and a unique many-to-many host association. System-owner
  authority is global; a host's authority is limited to explicitly assigned events.
- Authorization policies and private host/user broadcast channels.
- Redis cache/queues with jobs dispatched after successful database commits;
  Reverb server and Echo client configuration.
- An accessible, responsive Blade/Bootstrap foundation page with a local-only
  end-to-end diagnostic, plus `trivia:doctor` for infrastructure configuration.
- Idempotent local/test fixtures, unit/feature tests, a live integration check,
  dependency lockfiles, and GitHub Actions CI configuration.

There is no Livewire, frontend SPA, paid broadcasting account, or Docker dependency.
The Pusher libraries here implement Reverb's protocol; they do not require a Pusher
subscription. Telegram can later adapt the same application commands; no bot or
Telegram credentials are needed for M0.

## Fixtures and access

`php artisan db:seed` adds four fixture identities and two events in `local` or
`testing`. Host A and host B share event 1; only host B manages event 2. Fixture
passwords are random and are not printed. Fixture passwords are not intended for login. For production owner provisioning,
register and verify an account, then use `php artisan trivia:make-owner EMAIL`.
The explicit fixture seeder refuses production execution, even with `--force`.

## Development checks

Run the suite only in a separate development checkout or CI. It deliberately
reverses migrations, drops tables and tests account purging. Never run it in
a deployed directory. For a live site use the [operations checks](docs/OPERATIONS.md).

```bash
composer validate --strict
php artisan test
composer lint
npm run test:client
npm run build
php artisan view:cache
```

The default suite requires in-memory SQLite, array cache, mail and sessions,
and a synchronous queue. It refuses cached Laravel configuration. Keep the
deployment cache intact and use an uncached local checkout for testing.
`npm run smoke` is the separate real-service check.
See [M0 acceptance](docs/M0.md), [architecture](docs/ARCHITECTURE.md),
[gameplay rules](docs/GAMEPLAY.md), and [operations](docs/OPERATIONS.md).
Contributions follow [CONTRIBUTING.md](CONTRIBUTING.md).

## Create your repository

The archive contains source and lockfiles, not a remote repository or its history.
After extraction, create your own Git repository and make the initial commit:

```bash
git init -b main
git add .
git commit -m "Implement M0 foundation"
```

The ignored `.env`, databases, dependencies, logs, and build artifacts stay local.
The application began from the official Laravel 13 skeleton; see
[THIRD_PARTY.md](THIRD_PARTY.md) for attribution.
