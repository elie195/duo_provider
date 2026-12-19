<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

class IpInRangeTest extends TestCase {

    /**
     * @dataProvider cases
     */
    public function testIpInRange(string $ip, string $range, bool $expected): void {
        $service = (new Harness())->service();
        $this->assertSame($expected, $service->ip_in_range($ip, $range));
    }

    public function cases(): array {
        return [
            'inside /24'                    => ['192.168.1.77', '192.168.1.0/24', true],
            'outside /24'                   => ['192.168.2.77', '192.168.1.0/24', false],
            'bare IP means /32, match'      => ['10.0.0.1', '10.0.0.1', true],
            'bare IP means /32, no match'   => ['10.0.0.2', '10.0.0.1', false],
            'inside /16'                    => ['10.10.200.3', '10.10.0.0/16', true],
            '/0 matches everything'         => ['8.8.8.8', '0.0.0.0/0', true],
            // Regression: ip2long() returns false for IPv6/empty input and
            // false & mask == 0 used to match an empty range entry.
            'IPv6 vs empty range'           => ['2001:db8::1', '', false],
            'IPv6 vs IPv4 range'            => ['2001:db8::1', '10.0.0.0/8', false],
            'empty IP'                      => ['', '10.0.0.0/8', false],
            'invalid range'                 => ['10.0.0.1', 'not-an-ip/8', false],
            'netmask over 32'               => ['10.0.0.1', '10.0.0.0/33', false],
            'non-numeric netmask'           => ['10.0.0.1', '10.0.0.0/abc', false],
        ];
    }
}
