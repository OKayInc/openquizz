# M1.14 — UUID primary keys and controlled account purge

M1.14 introduced UUIDv4 primary keys. Starting with M3, new application
entities receive UUIDv7 keys in the same `id` columns. Existing UUIDv4 records
keep their IDs, links and relationships until their normal deletion. Deploying
this generator change on a UUID-based installation requires no data migration
or purge.
Users, trivia events, invitations, audit records and all references to those
entities use UUIDs, including the user reference in database sessions.
The event_hosts composite primary key consists of two UUIDs.

Laravel-generated session tokens, password reset token storage, migration
bookkeeping, cache keys and queue infrastructure remain framework-managed.
In particular the built-in database queue expects an auto-increment job ID;
these framework-only records are not application entities or public URLs.
Do not change their schema without replacing the corresponding framework driver.

Use App\Models\Concerns\HasUuidPrimaryKey for all future Eloquent domain
entities. Use `Str::uuid7()` for primary keys in direct query-builder inserts.
Foreign keys always copy the referenced ID, whether it is UUIDv4 or UUIDv7.
Use uuid('id')->primary() and foreignUuid() for new domain migrations.
UUIDs are not access credentials; retain all authorization policies.

## Historical M1.14 upgrade from integer primary keys

This procedure applies only to test installations that still use integer keys.
The integer-to-UUID conversion is intentionally empty-schema only. It refuses to run if any
identity, event, audit, session or password-reset records remain. It does not
convert existing populated data, and a separate preservation migration would
be required if those records must be retained.

1. Back up the entire application database and preserve .env and APP_KEY.
2. Pull the change and clear cached config/routes.
3. Enter maintenance mode; stop queue and Reverb processes and ensure there
   are no in-flight requests or jobs writing application data.
4. Inspect the purge counts and explicitly approve the destructive operation.
5. Run the UUID migration, verify the schema and rerun tests.
6. Restart services and take the application out of maintenance mode.

    php artisan optimize:clear
    php artisan down
    php artisan trivia:purge-users --dry-run
    php artisan trivia:purge-users
    php artisan migrate --force
    php artisan test
    vendor/bin/pint --test
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan up

The purge deletes every user including system owners, all events, memberships,
invitations, audit history, password-reset tokens and database sessions, in a
transaction and in foreign-key-safe order. The default answer is no. Outside
tests the command requires maintenance mode and the standard M1 database
session configuration. It does not drop tables, clear Redis, delete queued jobs,
modify credentials or remove files. Use only on an isolated test deployment
with no pending user/event jobs. Register and verify a new account after
deployment, then run trivia:make-owner EMAIL.

The migration reconstructs the empty domain tables, preserving their fields,
constraints and indexes. MySQL/MariaDB DDL is not transactional; if migration
fails after it begins changing the schema, restore the backup rather than
rerunning blindly. Rollback also requires an empty schema; reverting code and
restoring the backup is the recovery path for a populated installation.

## Acceptance

- Confirm numeric routes are rejected; UUID routes work for authorized hosts.
- Verify signed email links contain UUID user IDs and are accepted.
- Repeat host invitation, acceptance, removal, event isolation and system-owner
  tests. UUIDs must appear in all foreign-key columns and audit records.
- Check both private broadcast channel patterns use UUID identifiers and reject
  numeric identifiers; run the existing local Redis/Reverb smoke test.
- Validate on the target MariaDB installation and the SQLite regression suite.

The purge command is intended for development/test resets, not routine
production user deletion or data-retention workflows.
