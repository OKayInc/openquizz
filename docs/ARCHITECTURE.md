# Architecture — M0

One Laravel application owns authoritative state. HTTP, a future Telegram bot,
and future external interfaces are adapters to the same application use cases.
The browser never determines the winner of a buzzer race or awards points.

## Module boundaries

| Module | Implemented in M0 | Responsibilities in later milestones |
| --- | --- | --- |
| Identity | Role vocabulary, system-owner flag, event policy | Authentication, owner provisioning, invitations |
| Events | Event model, host membership, lifecycle enum | Event CRUD, schedules, invitations, lifecycle persistence |
| Questions | Exact answer-type vocabulary | Bank, multiple question images, image answer options, validation |
| Participants | Individual/team vocabulary | Registration, roster, team membership, team score visibility |
| Gameplay | Question lifecycle and answer-window rule | Atomic buzzes, submissions, timers, host commands, projections |
| Scoring | ScoreRules and AnswerOutcome | Idempotent score ledger, results, explicit score disclosure |
| Billing | Independent payment/password gate predicate | Event admission, payment providers, refunds |

Pure rules live in `app/Domain`. Eloquent models, policies, controllers, jobs,
and events retain Laravel's standard locations. Avoid empty service interfaces:
add application use cases when there is a real operation to implement.

## Identity and event authorization

`users.is_system_owner` is the only global privilege flag. It is not mass
assignable. Host and participant are event-scoped roles, not mutually exclusive
global user types. A person may host one event and participate in another.

`event_hosts` has a composite primary key `(trivia_event_id, user_id)` and foreign
keys. Hosts can manage/invite co-hosts only for their assigned events. Sharing
one event never grants access to another host's other events. `created_by` is
creation provenance, not an implicit permission: the creation use case in M1
must attach its creator as a host in the same transaction. The M0 factory and
fixtures already do so. Host removal takes effect on the next policy check.

This foundation does not expose event mutation HTTP endpoints. Consequently,
M0's enum methods are transition validators, not a transactional game engine.
M1/gameplay services must authorize the actor, acquire the database lock, validate
the transition and invariants, persist, then publish after commit. Calling
`transitionTo` alone does not write the database.

## Realtime boundaries

- `private-events.{id}.hosts`: only assigned hosts and the system owner.
- `private-users.{id}`: only that authenticated user. No automatic owner bypass.
- `diagnostics.{random-uuid}`: public, local-only diagnostic messages containing
  only a probe identifier and server timestamp. Never reuse it for game data.

Participant/team channels and a display projection are intentionally absent
until their authorization and sanitization can be implemented. Never broadcast
Eloquent models wholesale. Questions' correct answers and other participants'
scores must not be sent to an unauthorized client and merely hidden with CSS.

WebSockets carry notifications/projections. HTTP/application commands will carry
authenticated state-changing requests. Reverb client events are disabled so a
client cannot impersonate authoritative game updates. Database state remains the
truth after disconnect/reconnect; Redis is infrastructure, not the score ledger.

## Storage and infrastructure

SQLite provides a quick M0 installation and isolated tests. MariaDB is the intended
multi-user deployment database. Test locking/race semantics on MariaDB when
implementing gameplay; SQLite tests cannot prove concurrent buzzer fairness.

Redis supplies cache and queues. `after_commit=true` prevents broadcasting jobs
from observing uncommitted data. This is not a transactional outbox or an exactly-once
promise: future gameplay must use idempotency keys, unique constraints, and a
recovery strategy for failures between database commit and queue delivery.

Reverb is self-hosted. Its internal HTTP endpoint and public browser WebSocket
endpoint have separate environment variables. PHP secrets are never included in
the browser settings. Frontend assets contain no credentials; only the public
application key is emitted at runtime for the local diagnostic.

## Telegram readiness

A future adapter will validate Telegram identities and event membership, then
call the same application commands as the browser. Do not create a second game
engine in bot handlers. A Telegram mini app may reuse the web participant UI.
Transport latency and competition fairness remain game-design considerations;
M0 does not promise equal timing across different networks or transports.
