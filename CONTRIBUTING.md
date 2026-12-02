# Contributing

Use the README installation steps and a feature branch. Keep a change focused,
include the behavior it changes and how you checked it, and update relevant docs.
Contributions to this project use the MIT license in LICENSE.

- Laravel conventions: thin controllers, authorization policies, validated inputs,
  application use cases for mutations, pure rules under `app/Domain`.
- Keep Blade, Bootstrap 5, and ordinary JavaScript. Do not add Livewire or an SPA.
- Every host operation must check the specific event. A global host flag is not
  a permission model. Never make owner privilege mass assignable.
- Preserve server authority, strict deadlines, score privacy, and idempotency.
- Broadcast explicit safe payloads after commit. Correct answers and another
  participant's scores must never be sent to an unauthorized client.
- Add tests for changed behavior, particularly boundaries, permissions, and
  concurrency. Run MariaDB concurrency tests when gameplay writes are introduced.
- Commit `composer.lock` and `package-lock.json`; use `composer install` and
  `npm ci` for reproducible installs. Explain dependency changes.
- Do not commit `.env`, credentials, generated dependencies, local databases,
  build output, logs, or production data.

Before submitting:

```bash
composer validate --strict
php artisan test
vendor/bin/pint
npm run build
```

For queue/Reverb changes, run the real `npm run smoke` test too. CI is useful,
but automated unit tests with fake queues do not prove actual delivery.
