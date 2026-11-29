<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\Integrity\TrustedTimestamper;
use PHPUnit\Framework\TestCase;

/** The RFC 3161 request carries only the hash (SHA-256, asking for the certificate), and only a «granted» answer is kept. */
final class TrustedTimestamperTest extends TestCase
{
    public function testTheRequestIsATimeStampReqForTheHashAlone(): void
    {
        $hash    = hash('sha256', 'cabeza de la cadena');
        $request = TrustedTimestamper::request($hash);

        self::assertSame("\x30", $request[0], 'a SEQUENCE');
        self::assertStringContainsString("\x02\x01\x01", $request, 'version 1');
        self::assertStringContainsString("\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x01", $request, 'SHA-256');
        self::assertStringContainsString("\x04\x20" . hex2bin($hash), $request, 'the hash, as the message imprint');
        self::assertStringEndsWith("\x01\x01\xFF", $request, 'the certificate asked for');
        self::assertNotSame($request, TrustedTimestamper::request($hash), 'a new nonce each time');
    }

    public function testOnlyAGrantedAnswerIsAccepted(): void
    {
        self::assertTrue(TrustedTimestamper::granted("\x30\x05\x30\x03\x02\x01\x00"), 'granted');
        self::assertTrue(TrustedTimestamper::granted("\x30\x05\x30\x03\x02\x01\x01"), 'granted with modifications');
        self::assertFalse(TrustedTimestamper::granted("\x30\x05\x30\x03\x02\x01\x02"), 'rejection');
        self::assertFalse(TrustedTimestamper::granted('<html>Not found</html>'), 'not DER at all');
        self::assertFalse(TrustedTimestamper::granted(''));
    }
}
