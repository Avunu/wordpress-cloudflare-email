# Cloudflare Email

Route **all** WordPress email through [Cloudflare Email Sending](https://developers.cloudflare.com/email-service/), directly or by way of the [email relay](https://github.com/Avunu/email-relay-worker), and keep a searchable log of every message. Configured entirely through `wp-config.php` constants or environment variables — there is no settings screen.

- **Tiny surface.** No admin settings; the only screen is the log viewer (**Tools → Cloudflare Email**), built with WordPress DataViews.
- **Drop-in.** Hooks `wp_mail()` without redefining it — every plugin/theme that sends mail is routed automatically, with Cc/Bcc/Reply-To/custom headers/inline images preserved.
- **Logged.** Every send (and every failure) is recorded; view, resend, or delete from the log.
- **Self-updating.** Pulls new versions straight from GitHub Releases, or install it with Composer as `avunu/cloudflare-email`.

## Requirements

- WordPress 7.0+ (the log viewer relies on the WordPress Design System tokens that core 7.0 ships) and PHP 8.4+.
- A Cloudflare account with **Email Sending** enabled for your sending domain (see [Cloudflare's setup guide](https://developers.cloudflare.com/email-service/); `npx wrangler email sending enable yourdomain.com`).
- Either a tenant on an [email relay](https://docs.avunu.net/cloudflare-email/docs/adapters/wordpress/), or a Cloudflare **API token** with the Email Sending permission.

Deliverability records (SPF/DKIM/DMARC) and domain onboarding are managed in Cloudflare — this plugin only sends.

## Configuration

Add to `wp-config.php`:

```php
// Required, one of two. Through the email relay (no Cloudflare API token on the site):
define('CLOUDFLARE_EMAIL_RELAY_URL',    'https://<relay host>/send/<tenant>');
define('CLOUDFLARE_EMAIL_RELAY_SECRET', 'the-secret-this-site-shares-with-the-relay');

// ... or straight to the Cloudflare API:
define('CLOUDFLARE_EMAIL_ACCOUNT_ID', 'your-cloudflare-account-id');
define('CLOUDFLARE_EMAIL_API_TOKEN',  'token-with-email-sending-permission');

// Recommended — the From domain must be onboarded to Cloudflare Email Sending.
// (WordPress otherwise defaults to wordpress@<site-domain>, which is usually unverified.)
define('CLOUDFLARE_EMAIL_FROM',      'no-reply@your-verified-domain.com');
define('CLOUDFLARE_EMAIL_FROM_NAME', 'Your Site');

// Optional
define('CLOUDFLARE_EMAIL_FORCE_FROM', true);        // send from CLOUDFLARE_EMAIL_FROM even when a plugin
                                                    // such as WooCommerce sets its own; default false
define('CLOUDFLARE_EMAIL_LOG', false);              // stop logging *successful* sends
                                                    // (failures are always logged); default true
define('CLOUDFLARE_EMAIL_LOG_RETENTION_DAYS', 30);  // auto-prune window; 0 = keep forever
```

Every setting can instead be an environment variable of the same name (a Bedrock `.env`, a container's environment). A defined constant wins; an empty variable counts as unset; `CLOUDFLARE_EMAIL_LOG` accepts `true`/`false`, `1`/`0`, `yes`/`no`, `on`/`off`.

```bash
CLOUDFLARE_EMAIL_ACCOUNT_ID=your-cloudflare-account-id
CLOUDFLARE_EMAIL_API_TOKEN=token-with-email-sending-permission
CLOUDFLARE_EMAIL_FROM=no-reply@your-verified-domain.com
```

The relay is used whenever `CLOUDFLARE_EMAIL_RELAY_URL` is set, even if an account ID and token are set too. The relay keeps the Cloudflare access; the site only holds a secret that signs its own messages and can only send from the domains the relay allows it. Generate the secret with `openssl rand -hex 32` and have it set as the `secret` of this site's tenant on the relay.

When the required settings are absent the plugin does nothing and WordPress mail continues through its normal transport. In production wp-admin shows a notice saying so; outside production (`WP_ENVIRONMENT_TYPE` other than `production`) it stays quiet, since that is the expected state — a development shell catches mail in Mailpit, a staging site may have no account.

If Cloudflare rejects a message (e.g. an unverified sender, or a custom header it disallows) the send is logged as **failed** and `wp_mail()` returns `false` — there is no silent fallback.

The one exception is a **suppressed recipient** (an address on your account's suppression list after a hard bounce or spam complaint). Cloudflare rejects the whole message without saying which recipient is suppressed, so the plugin reads the suppression list, drops those addresses, and re-sends to everyone else with To/Cc/Bcc otherwise unchanged. That send is logged as **partial**, `wp_mail()` returns `true`, and the site admin email is told who missed out. Resending a partial entry from the log retries only the dropped recipients. This needs the API token to be able to read Email Sending suppressions; if it can't, the message is not sent and the admin is told why. Through the relay the plugin cannot read the suppression list, so a message to several people is not sent to any of them when one is suppressed; turn on _Drop suppressed recipients_ for the domain in Cloudflare to have it delivered to the others. Change or disable the notice recipient with:

```php
add_filter('cloudflare_email_suppression_notice_to', fn () => 'ops@example.com'); // '' turns notices off
```

To adjust the outgoing payload, filter it:

```php
add_filter('cloudflare_email_payload', function (array $payload) {
    unset($payload['headers']['X-Some-Header']);
    return $payload;
});
```

## Verifying

With [WP-CLI](https://wp-cli.org/):

```bash
wp cloudflare-email verify              # check the relay secret or the API token
wp cloudflare-email send-test you@example.com
```

Then open **Tools → Cloudflare Email** to see the log entry.

## Development

The log viewer is a **TypeScript** DataViews app bundled with [rolldown](https://rolldown.rs/); the dev shell and release build are driven by [Nix](https://nixos.org/) (with [direnv](https://direnv.net/)):

```bash
direnv allow          # or: nix develop
composer install      # PHP deps (plugin-update-checker)
composer install --working-dir=tests/tools   # PHPStan stubs + WordPress extension
composer phpstan      # static analysis (level 8)
npm install           # JS deps (rolldown, typescript, oxlint, @wordpress/dataviews)
uv tool install prek && prek install   # git hooks (.pre-commit-config.yaml); no nix needed
npm run dev           # watch-build the DataViews app (rolldown --watch)
npm run build         # production bundle -> build/
npm run check         # oxfmt + oxlint + type-aware oxlint + tsc (the CI gate)
```

`npm run build` emits `build/index.js` (IIFE), `build/index.asset.php` (the WordPress
dependency manifest), and `build/index.css` (the DataViews stylesheet).
`@wordpress/dataviews` and its non-core deps are bundled; every other `@wordpress/*`
package resolves to its core `wp.*` global at runtime.

Linting/formatting use the [OXC](https://oxc.rs/) toolchain — `oxlint` (all categories
at error, plus a type-aware pass via `oxlint-tsgolint`) and `oxfmt`. `npm run check`
runs the full gate; `npm run lint:fix` / `npm run format` apply autofixes. The same
gate runs in CI on every push and pull request.

Build the distributable, self-contained zip (bundles `vendor/` and the compiled `build/`):

```bash
nix build .#zip -L    # -> result/cloudflare-email.zip
```

## Installing with Composer

```bash
composer require avunu/cloudflare-email
```

The package has type `wordpress-plugin`, so `composer/installers` puts it in the plugins directory (`web/app/plugins/cloudflare-email` on Bedrock), and its dependencies load through the project's autoloader. Under Composer, and on any site with `DISALLOW_FILE_MODS`, the GitHub self-updater is not loaded. The Composer package is built from the git tag, which does not contain the compiled log viewer (`build/`): mail sending and logging work, but **Tools → Cloudflare Email** shows a "log viewer assets are missing" notice. Use the release zip where the log viewer is needed.

## Releasing

Commits to `main` follow [Conventional Commits](https://www.conventionalcommits.org/). [Release Please](https://github.com/googleapis/release-please) maintains a release PR; merging it bumps the version in `.release-please-manifest.json`, `package.json`, and the plugin header (`composer.json` has no version: the tag is the Packagist release), updates `CHANGELOG.md`, tags `vX.Y.Z`, and the release workflow builds `cloudflare-email.zip` with Nix and attaches it to the GitHub Release. Client sites self-update from that asset via [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker).

## Part of the Cloudflare Email suite

Four open-source projects work together to give business systems email without SMTP credentials or IMAP polling. Their shared documentation, the inbound contract and its test vectors live in the suite repository, [Avunu/cloudflare-email](https://github.com/Avunu/cloudflare-email), published at [docs.avunu.net/cloudflare-email/](https://docs.avunu.net/cloudflare-email/):

| Project                                                                           | Role                                                                                                                       |
| --------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| [email-relay-worker](https://github.com/Avunu/email-relay-worker)                 | Multi-tenant Worker: stores each inbound message and delivers it with signed, retried requests; sends for the same systems |
| [cloudflare_email_delivery](https://github.com/Avunu/cloudflare_email_delivery)   | Frappe and ERPNext adapter                                                                                                 |
| [mail_cloudflare](https://github.com/Avunu/mail-addons/tree/18.0/mail_cloudflare) | Odoo adapter                                                                                                               |
| [wordpress-cloudflare-email](https://github.com/Avunu/wordpress-cloudflare-email) | WordPress plugin: outbound mail and a delivery log                                                                         |

Need it set up for your business? [Avunu](https://avunu.net) can help.

## License

MIT © Avunu LLC
