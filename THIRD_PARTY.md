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

## Locally generated QR codes

`resources/js/vendor/qrcodegen.js` contains Project Nayuki's MIT-licensed QR Code
generator, pinned to commit `9a217d443937f60cc56c1458c39a211d7f2d3af5`:
https://github.com/nayuki/QR-Code-generator/blob/9a217d443937f60cc56c1458c39a211d7f2d3af5/typescript-javascript/qrcodegen.ts

The upstream TypeScript was transformed to ordinary JavaScript with Node.js
24.22.3's `stripTypeScriptTypes(source, { mode: 'transform', sourceMap: false })`.
Its copyright and full MIT notice are retained, and an ES module export was
added. The encoder runs locally in the browser. Event and team links are never
sent to an external QR service. SVG rendering and download controls are application
code; the encoder is bundled by the existing Vite build.

## Country names and codes

`resources/data/countries.json` contains the two-letter country codes and
English names extracted from the iso-codes project's ISO 3166-1 dataset:
https://salsa.debian.org/iso-codes-team/iso-codes/-/blob/main/data/iso_3166-1.json

The extracted data uses `common_name` when available and `name` otherwise, and
is sorted by its display name. The source file's SHA-256 is recorded in the JSON
metadata. The dataset's copyright notice and LGPL-2.1-or-later license are
preserved in `resources/data/iso-codes-LICENSE.txt`. The country selector reads
this bundled data locally and requires no external lookup service.
