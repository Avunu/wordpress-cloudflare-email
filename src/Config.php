<?php

declare(strict_types=1);

namespace CloudflareEmail;

/**
 * Reads plugin configuration from wp-config.php constants or, when a constant
 * is not defined, from the environment variable of the same name. There is no
 * admin settings screen by design — this is the whole configuration surface.
 */
final class Config
{
    public static function isConfigured(): bool
    {
        return self::usesRelay()
            ? self::relaySecret() !== ''
            : self::accountId() !== '' && self::apiToken() !== '';
    }

    /**
     * Whether mail goes through the email relay instead of the Cloudflare API. The URL alone
     * decides, so a relay with a missing secret is "not configured" rather than quietly sent
     * with an API token left over from before.
     */
    public static function usesRelay(): bool
    {
        return self::relayUrl() !== '';
    }

    /** The relay's send URL for this site: https://<relay host>/send/<tenant>. */
    public static function relayUrl(): string
    {
        return rtrim(trim(self::string('CLOUDFLARE_EMAIL_RELAY_URL')), '/');
    }

    /** The secret shared with the relay, which signs every request. */
    public static function relaySecret(): string
    {
        return trim(self::string('CLOUDFLARE_EMAIL_RELAY_SECRET'));
    }

    public static function accountId(): string
    {
        return trim(self::string('CLOUDFLARE_EMAIL_ACCOUNT_ID'));
    }

    public static function apiToken(): string
    {
        return trim(self::string('CLOUDFLARE_EMAIL_API_TOKEN'));
    }

    public static function fromAddress(): ?string
    {
        $from = self::string('CLOUDFLARE_EMAIL_FROM');
        return $from !== '' ? $from : null;
    }

    public static function fromName(): ?string
    {
        $name = self::string('CLOUDFLARE_EMAIL_FROM_NAME');
        return $name !== '' ? $name : null;
    }

    /**
     * Whether successful sends are logged. Failures are always logged regardless.
     * Defaults to true; set CLOUDFLARE_EMAIL_LOG to a falsey value to disable.
     */
    public static function logSuccesses(): bool
    {
        return self::bool('CLOUDFLARE_EMAIL_LOG', true);
    }

    /** Whether CLOUDFLARE_EMAIL_FROM replaces the sender another plugin sets too. */
    public static function forceFrom(): bool
    {
        return self::bool('CLOUDFLARE_EMAIL_FORCE_FROM', false);
    }

    private static function bool(string $name, bool $default): bool
    {
        $value = self::value($name);
        if ($value === null) {
            return $default;
        }
        if (is_string($value)) {
            // An environment variable is always a string, and "false" is truthy.
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        }
        return (bool) $value;
    }

    /**
     * Days to retain log rows before the daily prune deletes them. 0 = keep forever.
     */
    public static function retentionDays(): int
    {
        // A constant keeps its PHP cast, as before: false, null and '' mean 0.
        if (defined('CLOUDFLARE_EMAIL_LOG_RETENTION_DAYS')) {
            return max(0, (int) constant('CLOUDFLARE_EMAIL_LOG_RETENTION_DAYS'));
        }

        $env = getenv('CLOUDFLARE_EMAIL_LOG_RETENTION_DAYS');
        if (is_string($env) && is_numeric($env)) {
            return max(0, (int) $env);
        }
        return 30;
    }

    /**
     * The constant when defined, else a non-empty environment variable of the
     * same name, else null.
     */
    private static function value(string $name): mixed
    {
        if (defined($name)) {
            return constant($name);
        }

        $env = getenv($name);
        return is_string($env) && $env !== '' ? $env : null;
    }

    private static function string(string $name): string
    {
        $value = self::value($name);
        return is_scalar($value) ? (string) $value : '';
    }
}
