<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

/** Signs and verifies the exact request bytes with the endpoint's shared secret. */
final class Signature
{
    private const TOLERANCE_SECONDS = 300;

    public static function header(string $body, string $secret, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function verify(string $body, string $header, string $secret, int $now): bool
    {
        if (preg_match('/\At=([0-9]{1,12}),v1=[a-f0-9]{64}\z/', $header, $matches) !== 1) {
            return false;
        }
        $timestamp = (int) $matches[1];
        return abs($now - $timestamp) <= self::TOLERANCE_SECONDS
            && hash_equals(self::header($body, $secret, $timestamp), $header);
    }
}
