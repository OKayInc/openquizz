# Trivia System

Read README.md and docs/M0.md before extending this application. M0 is a
foundation; do not claim it implements login or a playable game.

- Use the installed Laravel 13 APIs and retain PHP 8.3 compatibility.
- Preserve Blade, Bootstrap, ordinary JavaScript, Echo and Reverb. No Livewire.
- Identity/Events/Questions/Participants/Gameplay/Scoring/Billing are the module
  boundaries; keep domain rules independent of transports.
- Host authority is explicitly scoped to each event. The owner flag is not mass assignable.
- Generate UUIDv7 primary keys for new application entities. Use HasUuidPrimaryKey
  on models and Str::uuid7() for direct inserts. Foreign keys copy the referenced
  ID. Accept existing UUIDv4 IDs in routes, relationships, and lookups.
  Use uuid('id')->primary() and foreignUuid() in domain migrations. Framework
  infrastructure schemas are exempt where Laravel requires them.
- Treat database state, server deadlines, exact answers, and participant score
  privacy as invariants. Read docs/GAMEPLAY.md before implementing gameplay.
- Keep secrets and local/generated files out of Git.
- Test behavior and authorization boundaries. Run php artisan test and
  vendor/bin/pint after PHP changes; npm run build after frontend changes.
- Reverb/queue changes also require the actual npm run smoke integration check.
- Read CONTRIBUTING.md for contribution and dependency conventions.
