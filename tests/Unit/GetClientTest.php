<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

/**
 * Client IP resolution for IP Bypass. Forwarding headers must only be
 * honored from trusted proxies, read right to left, and anything ambiguous
 * must fail closed (empty result, so no bypass).
 */
class GetClientTest extends TestCase {

    private const PROXY = '10.10.0.5';

    /**
     * @dataProvider cases
     */
    public function testGetClient(array $server, array $system, array $expected, bool $expectWarning): void {
        $h = new Harness([], $server);
        $h->config->system = $system;

        $this->assertSame($expected, $h->service()->getClient());
        $this->assertSame($expectWarning, count($h->logger->warnings) > 0, 'warning logged');
    }

    public function testUntrustedForwardingWarnsOncePerSessionAndPeer(): void {
        $h = new Harness([], ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '192.168.1.50']);

        $this->assertSame([], $h->service()->getClient());
        $this->assertSame([], $h->service()->getClient());
        $this->assertCount(1, $h->logger->warnings, 'repeat request in the same session logs nothing');
        $this->assertStringContainsString('RemoteIPInternalProxy', $h->logger->warnings[0][0]);

        $h->request->server['REMOTE_ADDR'] = '10.10.0.9';
        $this->assertSame([], $h->service()->getClient());
        $this->assertCount(2, $h->logger->warnings, 'a different peer logs again');
    }

    public function testUntrustedForwardingStillWarnsWhenSessionIsClosed(): void {
        $h = new Harness([], ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '192.168.1.50']);
        $h->session = new class extends \OCA\Duo\Tests\FakeSession {
            public function set($key, $value) { throw new \RuntimeException('Session has been closed'); }
        };

        $this->assertSame([], $h->service()->getClient());
        $this->assertSame([], $h->service()->getClient());
        $this->assertCount(2, $h->logger->warnings);
    }

    public function cases(): array {
        $trusted = ['trusted_proxies' => [self::PROXY]];
        return [
            'direct connection' => [
                ['REMOTE_ADDR' => '192.168.1.50'], [], ['192.168.1.50'], false,
            ],
            'direct IPv6 connection' => [
                ['REMOTE_ADDR' => '2001:db8::1'], [], ['2001:db8::1'], false,
            ],
            'no REMOTE_ADDR' => [
                [], [], [], false,
            ],
            'invalid REMOTE_ADDR' => [
                ['REMOTE_ADDR' => 'garbage'], [], [], false,
            ],
            'spoofed XFF from an untrusted client fails closed' => [
                ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'], [], [], true,
            ],
            'proxy missing from trusted_proxies fails closed' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '8.8.8.8'], [], [], true,
            ],
            'trusted proxy: client taken from header' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '192.168.1.50'], $trusted, ['192.168.1.50'], false,
            ],
            'trusted proxy: client-prepended value ignored (rightmost wins)' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '192.168.1.50, 8.8.8.8'], $trusted, ['8.8.8.8'], false,
            ],
            'chain of trusted proxies is skipped' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '192.168.1.50, 10.10.0.6'],
                ['trusted_proxies' => [self::PROXY, '10.10.0.6']], ['192.168.1.50'], false,
            ],
            'trusted proxy with malformed header fails closed' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => 'unknown'], $trusted, [], false,
            ],
            'trusted proxy without header fails closed' => [
                ['REMOTE_ADDR' => self::PROXY], $trusted, [], false,
            ],
            'all entries trusted fails closed' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => self::PROXY], $trusted, [], false,
            ],
            'custom forwarded_for_headers is used instead of XFF' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_REAL_IP' => '192.168.1.50', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8'],
                ['trusted_proxies' => [self::PROXY], 'forwarded_for_headers' => ['HTTP_X_REAL_IP']], ['192.168.1.50'], false,
            ],
            'non-array trusted_proxies is ignored' => [
                ['REMOTE_ADDR' => self::PROXY, 'HTTP_X_FORWARDED_FOR' => '8.8.8.8'], ['trusted_proxies' => self::PROXY], [], true,
            ],
        ];
    }
}
