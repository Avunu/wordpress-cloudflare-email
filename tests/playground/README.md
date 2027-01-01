# wp-playground tests

Runtime tests for the Cloudflare Email plugin, run against a real WordPress booted in
[wp-playground](https://wordpress.github.io/wordpress-playground/) (WASM PHP, no Docker). They
exist because the plugin's failure modes are **silent** — a broken asset manifest or a missing
table produces a blank/empty page with no error — so static checks (PHPStan, oxlint, tsc) can't
catch them.

This is a **separate npm package** from the repo root on purpose: its dependencies
(`@wp-playground/cli`, `playwright-core`) are heavy and must never enter the root
`package-lock.json` that the Nix build consumes.

## Prerequisites

- The plugin must be **built first**: run `npm run build` in the repo root (the tests mount and
  run the real `build/` output).
- Composer deps must be installed: run `composer install` in the repo root. The plugin's
  entrypoint bails out (no autoloader → no classes) without `vendor/autoload.php`, so the tests
  fail fast if it is missing.
- Node 22+.
- `npm install` in this directory.
- For the browser test only: a Chrome/Chromium binary. Defaults to
  `/run/current-system/sw/bin/google-chrome-stable`; override with `CHROME_PATH=/path/to/chrome`.
- PHP 8.4 is used automatically (WordPress enforces the plugin's `Requires PHP: 8.4` header on
  activation). Target a specific WordPress version with `WP_VERSION=7.0` (default: `latest`).

## Tests

| Script                | What it covers | Browser? |
| --------------------- | -------------- | -------- |
| `npm run test:assets` | **A** — `build/index.asset.php` declares the real WP handles, never lists an unregistered one (`wp-icons`), and the bundle has no un-shimmed `require("react")`. | no |
| `npm run test:e2e`    | **B** — `wp_mail()` → Cloudflare (mocked) → a `sent` row visible via the DB and the REST API; dropping the table self-heals via `Log::maybeUpgrade()`. | no |
| `npm run test:browser`| **C** — the log page actually **mounts** the DataViews app (guards the blank-page regression) and shows a sent email as a row. | yes |
| `npm run test:relay`  | **D** — `wp_mail()` through the email relay (mocked): the signature, the retry under one id, refusals, and a site with no Cloudflare credential. | no |
| `npm test`            | A + B + D (the browser-free gate). | no |

`api.cloudflare.com` is stubbed by `mu-plugins/mock-cloudflare.php` and the relay by `mu-plugins/mock-relay.php`; the plugin constants are
defined by `mu-plugins/00-cloudflare-config.php`.
