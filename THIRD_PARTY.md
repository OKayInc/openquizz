# Third-party components

The application scaffold was derived from https://github.com/laravel/laravel,
branch 13.x, commit `9ffef3b` (MIT license). Laravel is created by Taylor Otwell.
The Laravel/Reverb configuration files are adapted from their MIT-licensed
upstream distributions. This project preserves the corresponding attribution
in LICENSE. Bundled source does not include installed Composer/npm packages.

Runtime components include Laravel, Laravel Reverb, Predis, Bootstrap, Popper,
Laravel Echo, and Pusher's protocol libraries. Their complete versions, source
references, and package metadata are in the lockfiles. Each dependency retains
its own license after installation. Laravel Boost/Pint/PHPUnit and the Vite toolchain
are development tools; Boost is not needed to serve a production installation.

MIT is the initial M0 project license choice. The previous roadmap left the
license undecided; this starter makes that choice explicit.

## Reproducible WebSocket dependency

M0 requests a Git source install for `guzzlehttp/psr7`. During verification, the
downloaded distribution archive contained code that did not match its locked
2.13.2 source reference and rejected Ratchet's numeric WebSocket-version header.
Installing the exact locked Git commit resolved that discrepancy. No vendor
code is patched and no framework dependency is downgraded. A handshake regression
test and the real Reverb smoke test cover this boundary. Keep Git available for
`composer install`; the lockfile retains the verified upstream source commit.
