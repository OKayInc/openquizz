# Changelog

## Unreleased — M6.2 question catalogue and M6.3 participant statistics

Private question collections, moderated global listings, independent draft
copies and version-specific difficulty and response statistics. Private
individual and team history, category reports, eligibility snapshots and
final standings. See [upgrade notes](docs/M6.md) for the three migrations.

## Unreleased — M3 UUIDv7 primary keys

New application records receive UUIDv7 primary keys. Existing UUIDv4 records,
foreign keys and public links continue to work without a data migration.

## Unreleased — M1.14 UUID primary keys

UUID v4 domain primary and foreign keys, numeric route/channel rejection,
and a guarded CLI account/event purge for empty-schema upgrades.

## Unreleased — M1 accounts and host management

Verified accounts, password recovery and profile settings, CLI owner provisioning,
creation eligibility, draft events, scoped co-host invitations and revocation,
audit records, and authorization regression tests.

## 0.0.0 — M0 foundation — 2026-10-18

Initial Laravel 13 foundation with Blade/Bootstrap, event-scoped host access,
domain state/scoring/deadline/admission primitives, Redis queues/cache,
Reverb/Echo delivery diagnostics, fixtures, tests, CI, and operational docs.
