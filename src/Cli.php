<?php

declare(strict_types=1);

namespace CloudflareEmail;

use WP_CLI;

/**
 * WP-CLI helpers. Since there is no settings screen, these provide the
 * verification/smoke-test surface.
 *
 *   wp cloudflare-email verify
 *   wp cloudflare-email send-test you@example.com
 */
final class Cli
{
    public static function register(): void
    {
        WP_CLI::add_command('cloudflare-email verify', [self::class, 'verify']);
        WP_CLI::add_command('cloudflare-email send-test', [self::class, 'sendTest']);
    }

    /**
     * Verify the configured relay secret or Cloudflare API token. Sends nothing.
     */
    public static function verify(): void
    {
        if (!Config::isConfigured()) {
            WP_CLI::error('Not configured — set CLOUDFLARE_EMAIL_RELAY_URL and CLOUDFLARE_EMAIL_RELAY_SECRET, or CLOUDFLARE_EMAIL_ACCOUNT_ID and CLOUDFLARE_EMAIL_API_TOKEN, as wp-config.php constants or environment variables.');
        }

        WP_CLI::log(Config::usesRelay() ? 'Relay:      ' . Config::relayUrl() : 'Account ID: ' . Config::accountId());
        WP_CLI::log('From:       ' . (Config::fromAddress() ?? '(WordPress default)'));

        $result = Client::verify();
        if ($result['valid']) {
            WP_CLI::success($result['message']);
        } else {
            WP_CLI::error($result['message']);
        }
    }

    /**
     * Send a test email through the normal wp_mail() path (exercises logging too).
     *
     * @param array<int, string> $args
     */
    public static function sendTest(array $args): void
    {
        $to = $args[0] ?? '';
        if ($to === '' || !is_email($to)) {
            WP_CLI::error('Usage: wp cloudflare-email send-test <valid-email-address>');
        }

        $sent = wp_mail(
            $to,
            'Cloudflare Email test',
            "<p>This is a test message sent via Cloudflare Email Sending.</p>",
            ['Content-Type: text/html; charset=UTF-8']
        );

        if ($sent) {
            WP_CLI::success("Test email dispatched to {$to}. Check Tools → Cloudflare Email for the log entry.");
        } else {
            WP_CLI::error("Send failed. Check Tools → Cloudflare Email for the logged error.");
        }
    }
}
