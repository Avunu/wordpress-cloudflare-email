<?php

declare(strict_types=1);

namespace CloudflareEmail;

/**
 * Thin HTTP client for Cloudflare Email Sending, reached through the email relay when
 * CLOUDFLARE_EMAIL_RELAY_URL is set and through the REST API otherwise. The relay takes
 * the API's request body and answers in its shape, so only the URL and the authentication
 * differ. Uses the WordPress HTTP API (wp_remote_*) rather than cURL directly.
 *
 * @see https://developers.cloudflare.com/api/resources/email_sending/methods/send
 * @see https://docs.avunu.net/cloudflare-email/docs/reference/outbound-contract/
 */
final class Client
{
    private const BASE = 'https://api.cloudflare.com/client/v4';

    /** What the relay's send URL looks like; plain http only for a relay on this machine. */
    private const RELAY_URL = '#^(?:https://[^/?\#\s@]+|http://(?:localhost|127\.0\.0\.1)(?::\d+)?)/send/[a-z0-9][a-z0-9-]{0,62}$#D';

    /**
     * POST an email payload. Returns the Cloudflare `result` object
     * (delivered / permanent_bounces / queued) on success.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws ApiError on an error response.
     * @throws \RuntimeException when the request itself fails.
     */
    public static function send(array $payload): array
    {
        $json = (string) wp_json_encode($payload);

        if (Config::usesRelay()) {
            $response = self::relaySend($json);
        } else {
            $response = wp_remote_post(self::BASE . '/accounts/' . rawurlencode(Config::accountId()) . '/email/sending/send', [
                'headers' => [
                    'Authorization' => 'Bearer ' . Config::apiToken(),
                    'Content-Type'  => 'application/json',
                ],
                'body'    => $json,
                'timeout' => 30,
            ]);
        }

        if (is_wp_error($response)) {
            throw new \RuntimeException($response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw  = wp_remote_retrieve_body($response);
        $body = json_decode($raw, true);

        if ($code !== 200 || !is_array($body) || empty($body['success'])) {
            throw self::error(is_array($body) ? $body : null, $raw, (int) $code);
        }

        return is_array($body['result'] ?? null) ? $body['result'] : [];
    }

    /**
     * The signature of a request to the relay: `v1=` + hex HMAC-SHA256 over
     * "send.<timestamp>.<id>." followed by the body.
     */
    public static function signature(string $secret, string $timestamp, string $id, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', "send.{$timestamp}.{$id}.{$body}", $secret);
    }

    /**
     * Send through the relay, trying once more when no answer or a server error came back.
     * The second attempt carries the same id, which the relay recognises: a message that did
     * go out the first time is not sent again.
     *
     * @return array<string, mixed>|\WP_Error
     */
    private static function relaySend(string $json): array|\WP_Error
    {
        $id       = bin2hex(random_bytes(16));
        $response = self::relayPost('', $id, $json, 30);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) >= 500) {
            sleep(1);
            $response = self::relayPost('', $id, $json, 30);
        }

        return $response;
    }

    /**
     * One signed request. Redirects are not followed: the relay never answers with one, so it
     * is a login page in the way, and the message must not be replayed to it.
     *
     * @return array<string, mixed>|\WP_Error
     */
    private static function relayPost(string $path, string $id, string $body, int $timeout): array|\WP_Error
    {
        $url = Config::relayUrl();
        if (preg_match(self::RELAY_URL, $url) !== 1) {
            throw new \RuntimeException('CLOUDFLARE_EMAIL_RELAY_URL must look like https://<relay host>/send/<tenant> (https, the tenant in lower case, nothing after it).');
        }

        $timestamp = (string) time();

        return wp_remote_post($url . $path, [
            'headers'     => [
                'Accept'                  => 'application/json',
                'Content-Type'            => 'application/json',
                'X-Email-Relay-Id'        => $id,
                'X-Email-Relay-Timestamp' => $timestamp,
                'X-Email-Relay-Signature' => self::signature(Config::relaySecret(), $timestamp, $id, $body),
            ],
            'body'        => $body,
            'timeout'     => $timeout,
            'redirection' => 0,
        ]);
    }

    /**
     * Every entry on the account's Email Sending suppression list. Cloudflare's
     * `recipient_suppressed` error does not say which recipient is suppressed, so
     * this is how the mailer finds out. Requires the token to be able to read
     * suppressions; throws (like any API failure) when it cannot.
     *
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException
     * @see https://developers.cloudflare.com/api/resources/email_sending/subresources/suppressions/methods/list/
     */
    public static function suppressions(): array
    {
        $url     = self::BASE . '/accounts/' . rawurlencode(Config::accountId()) . '/email/sending/suppressions';
        $entries = [];

        // Bounded so a pathological response cannot loop forever.
        for ($page = 1; $page <= 50; $page++) {
            $response = wp_remote_get(add_query_arg(['page' => $page, 'per_page' => 1000], $url), [
                'headers' => ['Authorization' => 'Bearer ' . Config::apiToken()],
                'timeout' => 15,
            ]);

            if (is_wp_error($response)) {
                throw new \RuntimeException($response->get_error_message());
            }

            $code = wp_remote_retrieve_response_code($response);
            $raw  = wp_remote_retrieve_body($response);
            $body = json_decode($raw, true);

            if ($code !== 200 || !is_array($body) || empty($body['success'])) {
                throw self::error(is_array($body) ? $body : null, $raw, (int) $code);
            }

            $result = is_array($body['result'] ?? null) ? array_values(array_filter($body['result'], 'is_array')) : [];
            $entries = array_merge($entries, $result);

            $totalPages = (int) ($body['result_info']['total_pages'] ?? 0);
            if ($result === [] || $page >= $totalPages) {
                break;
            }
        }

        return $entries;
    }

    /**
     * Check the credentials without sending: the secret with the relay, or the token with the API.
     *
     * @return array{valid: bool, message: string}
     */
    public static function verify(): array
    {
        return Config::usesRelay() ? self::verifyRelay() : self::verifyToken();
    }

    /**
     * @return array{valid: bool, message: string}
     */
    private static function verifyRelay(): array
    {
        try {
            $response = self::relayPost('/verify', bin2hex(random_bytes(16)), '', 15);
        } catch (\RuntimeException $e) {
            return ['valid' => false, 'message' => $e->getMessage()];
        }

        if (is_wp_error($response)) {
            return ['valid' => false, 'message' => $response->get_error_message()];
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw  = wp_remote_retrieve_body($response);
        $body = json_decode($raw, true);

        if ($code !== 200 || !is_array($body) || empty($body['success'])) {
            return ['valid' => false, 'message' => self::error(is_array($body) ? $body : null, $raw, (int) $code)->getMessage()];
        }

        $domains = array_filter((array) ($body['result']['domains'] ?? []), 'is_string');
        return ['valid' => true, 'message' => 'The relay accepted the secret. This site may send from: ' . implode(', ', $domains)];
    }

    /**
     * @return array{valid: bool, message: string}
     */
    private static function verifyToken(): array
    {
        $response = wp_remote_get(self::BASE . '/user/tokens/verify', [
            'headers' => ['Authorization' => 'Bearer ' . Config::apiToken()],
            'timeout' => 15,
        ]);

        if (is_wp_error($response)) {
            return ['valid' => false, 'message' => $response->get_error_message()];
        }

        $code = wp_remote_retrieve_response_code($response);
        $raw  = wp_remote_retrieve_body($response);
        $body = json_decode($raw, true);

        if ($code === 200 && is_array($body) && !empty($body['success'])) {
            $status = (string) ($body['result']['status'] ?? 'active');
            return ['valid' => $status === 'active', 'message' => 'Token status: ' . $status];
        }

        return ['valid' => false, 'message' => self::error(is_array($body) ? $body : null, $raw, (int) $code)->getMessage()];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private static function error(?array $body, string $raw, int $code): ApiError
    {
        $service = Config::usesRelay() ? 'Email relay' : 'Cloudflare API';

        if (is_array($body) && !empty($body['errors']) && is_array($body['errors'])) {
            $messages = [];
            $codes    = [];
            foreach (array_filter($body['errors'], 'is_array') as $error) {
                $message = (string) ($error['message'] ?? '');
                // The API identifies an error in its message and numbers the code; the relay
                // names the code (E_...) and explains it in the message.
                if (is_string($error['code'] ?? null) && $error['code'] !== '') {
                    $codes[] = $error['code'];
                    $message = trim($error['code'] . ' ' . $message);
                }
                if ($message !== '') {
                    $messages[] = $message;
                }
            }
            if ($messages) {
                return new ApiError(sprintf('%s error %d: %s', $service, $code, implode('; ', $messages)), $code, [...$messages, ...$codes]);
            }
        }

        // What is not JSON may be a whole web page (a login page, a proxy's error).
        $detail = $raw !== '' ? mb_substr($raw, 0, 500) : 'unknown error';
        return new ApiError(sprintf('%s error %d: %s', $service, $code, $detail), $code);
    }
}
