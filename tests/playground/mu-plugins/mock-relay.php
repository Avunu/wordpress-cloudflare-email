<?php

/**
 * Test-only mock of the email relay (https://relay.test/send/site). Checks the signature on its
 * own, records every request, and remembers the ids it has sent, as the relay does. A test sets
 * $GLOBALS['relay_mock_answers'] to a list of answers to give before behaving: 'lost' sends the
 * message but loses the answer, an integer answers with that status.
 */

declare(strict_types=1);

const RELAY_MOCK_SECRET = 'relay-test-secret-0123456789';

add_filter('pre_http_request', static function ($pre, array $args, string $url) {
    if (!str_starts_with($url, 'https://relay.test/')) {
        return $pre;
    }

    $answer = static fn(int $code, ?string $error = null, ?array $result = null): array => [
        'headers'  => [],
        'body'     => $code === 302 ? '<html>login</html>' : (string) wp_json_encode([
            'success'  => $error === null,
            'errors'   => $error === null ? [] : [['code' => $error, 'message' => 'mock']],
            'messages' => [],
            'result'   => $result,
        ]),
        'response' => ['code' => $code, 'message' => ''],
        'cookies'  => [],
        'filename' => null,
    ];

    $headers = (array) $args['headers'];
    $body    = (string) $args['body'];
    $id      = (string) ($headers['X-Email-Relay-Id'] ?? '');
    $time    = (string) ($headers['X-Email-Relay-Timestamp'] ?? '');
    $GLOBALS['relay_mock_requests'][] = [
        'url'         => $url,
        'id'          => $id,
        'auth'        => $headers['Authorization'] ?? null,
        'redirection' => $args['redirection'],
        'mail'        => json_decode($body, true),
    ];

    $expected = 'v1=' . hash_hmac('sha256', 'send.' . $time . '.' . $id . '.' . $body, RELAY_MOCK_SECRET);
    if (
        !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $id)
        || abs(time() - (int) $time) > 300
        || !hash_equals($expected, (string) ($headers['X-Email-Relay-Signature'] ?? ''))
    ) {
        return $answer(401, 'E_UNAUTHORIZED');
    }
    if (str_ends_with($url, '/verify')) {
        return $answer(200, null, ['tenant' => 'site', 'domains' => ['example.com']]);
    }

    $next = array_shift($GLOBALS['relay_mock_answers']);
    if (is_int($next)) {
        return $answer($next, 'E_UPSTREAM');
    }
    $recipients = array_merge(...array_map(
        static fn(string $field): array => (array) (json_decode($body, true)[$field] ?? []),
        ['to', 'cc', 'bcc']
    ));
    if (preg_grep('/suppressed/i', $recipients)) {
        return $answer(422, 'E_RECIPIENT_SUPPRESSED');
    }
    $GLOBALS['relay_mock_sent'][$id] = ($GLOBALS['relay_mock_sent'][$id] ?? 0) ?: 1;
    return $next === 'lost'
        ? new WP_Error('http_request_failed', 'Operation timed out')
        : $answer(200, null, ['delivered' => [], 'queued' => $recipients, 'permanent_bounces' => []]);
}, 10, 3);
