<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\ClientIp;
use PHPUnit\Framework\TestCase;

/**
 * In production every request reaches PHP through Caddy, so REMOTE_ADDR is the
 * proxy's address. Rate limits and the activity log need the real client.
 */
final class ClientIpTest extends TestCase
{
    private const PROXIES = '172.16.0.0/12,10.0.0.0/8';

    public function testDirectRequestUsesRemoteAddr(): void
    {
        self::assertSame('203.0.113.9', ClientIp::resolve(['REMOTE_ADDR' => '203.0.113.9'], self::PROXIES));
    }

    public function testRequestThroughTrustedProxyUsesForwardedClient(): void
    {
        $server = ['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'];
        self::assertSame('198.51.100.7', ClientIp::resolve($server, self::PROXIES));
    }

    public function testForwardedHeaderFromUntrustedSourceIsIgnored(): void
    {
        // A client talking to PHP directly cannot pick its own address.
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];
        self::assertSame('203.0.113.9', ClientIp::resolve($server, self::PROXIES));
    }

    public function testSpoofedLeftmostEntryIsNotTrusted(): void
    {
        // The client sent "X-Forwarded-For: 1.2.3.4"; the proxy appended the real address.
        $server = ['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7'];
        self::assertSame('198.51.100.7', ClientIp::resolve($server, self::PROXIES));
    }

    public function testChainedTrustedProxiesAreSkipped(): void
    {
        $server = ['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7, 10.0.0.5'];
        self::assertSame('198.51.100.7', ClientIp::resolve($server, self::PROXIES));
    }

    public function testGarbageInForwardedHeaderFallsBackToProxy(): void
    {
        $server = ['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_FOR' => "not-an-ip, ' OR 1=1"];
        self::assertSame('172.18.0.3', ClientIp::resolve($server, self::PROXIES));
    }

    public function testNoTrustedProxiesMeansRemoteAddrOnly(): void
    {
        $server = ['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'];
        self::assertSame('172.18.0.3', ClientIp::resolve($server, ''));
    }

    public function testIpv6ClientAndProxy(): void
    {
        $server = ['REMOTE_ADDR' => 'fd00::2', 'HTTP_X_FORWARDED_FOR' => '2001:db8::1'];
        self::assertSame('2001:db8::1', ClientIp::resolve($server, 'fd00::/8'));
    }

    public function testMissingRemoteAddr(): void
    {
        self::assertSame('0.0.0.0', ClientIp::resolve([], self::PROXIES));
    }

    public function testForwardedProtoOnlyFromTrustedProxy(): void
    {
        self::assertTrue(ClientIp::isHttps(['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_PROTO' => 'https'], self::PROXIES));
        self::assertFalse(ClientIp::isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'], self::PROXIES));
        self::assertTrue(ClientIp::isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on'], self::PROXIES));
    }

    public function testInvalidTrustedProxyEntriesAreIgnored(): void
    {
        $server = ['REMOTE_ADDR' => '172.18.0.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'];
        self::assertSame('172.18.0.3', ClientIp::resolve($server, 'nonsense, 172.18.0.0/99'));
    }
}
