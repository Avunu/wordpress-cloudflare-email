<?php

declare(strict_types=1);

namespace CloudflareEmail;

/**
 * A non-success response from the Cloudflare API or the email relay. Carries the error
 * identifiers it returned (`email.sending.error.email.recipient_suppressed` from the API,
 * `E_RECIPIENT_SUPPRESSED` from the relay) so callers can react to a
 * specific failure instead of matching on the human-readable message.
 */
final class ApiError extends \RuntimeException
{
    private const RECIPIENT_SUPPRESSED = ['email.sending.error.email.recipient_suppressed', 'E_RECIPIENT_SUPPRESSED'];

    /**
     * @param array<int, string> $identifiers
     */
    public function __construct(string $message, public readonly int $status, public readonly array $identifiers = [])
    {
        parent::__construct($message, $status);
    }

    /** Whether the message was refused because a recipient is on the suppression list. */
    public function isSuppression(): bool
    {
        return array_intersect(self::RECIPIENT_SUPPRESSED, $this->identifiers) !== [];
    }
}
