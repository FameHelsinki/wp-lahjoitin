<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Unit;

use Fame\WordPress\Lahjoitukset\Webhooks\Signature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase
{
    public function testSignedBytesAndFiveMinuteTimestampWindowMatchTheSender(): void
    {
        $body = '{"version":1}';
        $secret = 'whsec_signature_test';
        $timestamp = 1700000000;
        $header = 't=1700000000,v1=13cf768b4a9ee719ca9509a9916a06b5f8dfcff6859145e853f661630772299b';
        self::assertSame($header, Signature::header($body, $secret, $timestamp));
        self::assertTrue(Signature::verify($body, $header, $secret, $timestamp - 300));
        self::assertTrue(Signature::verify($body, $header, $secret, $timestamp + 300));
        self::assertFalse(Signature::verify($body, $header, $secret, $timestamp - 301));
        self::assertFalse(Signature::verify($body, $header, $secret, $timestamp + 301));
        self::assertFalse(Signature::verify($body . "\n", $header, $secret, $timestamp));
    }
}
