# Gameplay rules and state machines

## Requirements carried into M0

- The server/database are authoritative.
- Supported question formats: multiple-choice, exact text, exact number, exact date.
- Direct-answer and buzzer modes, with individual or team participation.
- A question may have several images. Multiple-choice options may themselves be images.
- A timely correct answer earns `+X`, an incorrect answer costs `-Y`, and no answer
  earns `0`. Require integer magnitudes with `0 < X < Y`. Negative totals are allowed.
- Each question has a deadline. Submissions must arrive before it. A browser clock
  or caller-supplied timestamp never extends the window.
- The host or system owner controls answer/result disclosure. Reaching the deadline
  closes answering; it does not automatically reveal the answer.
- Participants see only their own/team score. Any shared display disclosure must
  be an explicit host-controlled projection.
- Co-hosting permissions are per event. Paid/free admission and password protection
  are independent; a free event may be password protected.

## Event lifecycle implemented in M0

| Current state | Allowed next states |
| --- | --- |
| draft | scheduled, cancelled |
| scheduled | draft, live, cancelled |
| live | paused, completed, cancelled |
| paused | live, completed, cancelled |
| completed | none |
| cancelled | none |

These are M0 implementation defaults. `scheduled` means ready to start; it does
not automatically start the event at a wall-clock time. The host start command
will perform that transition. Invalid transitions throw `InvalidTransition`.
Self-transitions are rejected; an eventual idempotent command must return its
previous result rather than repeat a transition.

## Live question lifecycle implemented in M0

This describes a question's appearance in a game. It is separate from the future
question-bank draft/published lifecycle.

| Current state | Allowed next states |
| --- | --- |
| pending | open, voided |
| open | closed, voided |
| closed | revealed, voided |
| revealed | none |
| voided | none |

`closed` does not imply `revealed`. The host must explicitly request disclosure.
No automatic reopening after expiry or after disclosure. Voiding discards the
live question; future scoring services must define any corresponding reversals.

`AnswerWindow` accepts only when the event is `live`, the question is `open`, and
`opens_at <= server_now < deadline_at`. Exact deadline equality is rejected.
The domain object supports microsecond precision and time-zone-aware comparison.
A paused event rejects answers; M0 does not change its deadline on resume.
The future authoritative acceptance service must supply the server timestamp,
not a value read from participant input. A delayed close job cannot extend the
window because every acceptance checks the deadline independently.

## Required protections for later gameplay implementation

These are architectural requirements, not claims that M0 already implements a game.

- Freeze the question version, scoring configuration, and correct-answer snapshot
  for each live round. Editing a question bank must not change an active answer key.
- Authorize host/participant commands within the event and reject replayed or
  duplicated commands using persisted idempotency records and unique constraints.
- Allocate buzz order and answer acceptance atomically with the database. Do not
  trust client clocks, JavaScript click order, or Redis arrival order alone.
- Commit answer and score changes together. Repeated delivery must never score twice.
- Reconstruct state on reconnect; do not allow an expired submission because a
  participant disconnected. Responses before the deadline can still be judged later.
- Close/reveal/advance commands must remain consistent when co-hosts act at once.
- Keep correct answers out of participant and display payloads before disclosure.

## Choices to settle before implementing the corresponding gameplay use cases

The earlier roadmap had not approved these. M0 avoids silently implementing them:

1. First-buzz lockout vs. a retained ordered queue; whether an incorrect answer
   passes control to the next queued player or reopens buzzing.
2. Whether a buzzer winner's answer clock is separate, and whether pausing extends
   the deadline. The current acceptance rule grants no implicit extension.
3. Which team member may submit and whether submissions may be changed.
4. Exact-answer normalization: case, whitespace, accents, decimal representation,
   date format, aliases, and explicitly configured tolerances, if any. No fuzzy
   matching is implemented by M0.
5. Tie handling, late joining, reconnection identity, and host adjudication/appeals.

These decisions do not block foundation installation or its acceptance tests;
they must be resolved before the gameplay milestone is considered complete.
