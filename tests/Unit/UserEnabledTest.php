<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Tests\FakeUser;
use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

/** userEnabled() returns true when the user must complete Duo. */
class UserEnabledTest extends TestCase {

    private function harness(array $app, string $remoteAddr = '8.8.8.8', array $server = []): Harness {
        $h = new Harness([], $server + ['REMOTE_ADDR' => $remoteAddr]);
        $h->config->app = $app;
        return $h;
    }

    public function testGloballyDisabled(): void {
        $h = $this->harness(['globalEnabled' => '']);
        $this->assertFalse($h->service()->userEnabled(new FakeUser()));
    }

    public function testGloballyEnabledNoBypass(): void {
        $h = $this->harness(['globalEnabled' => '1']);
        $this->assertTrue($h->service()->userEnabled(new FakeUser()));
    }

    public function testLdapBypassSkipsLdapUsers(): void {
        $h = $this->harness(['globalEnabled' => '1', 'ldapEnabled' => '1']);
        $this->assertFalse($h->service()->userEnabled(new FakeUser('bob', 'LDAP')));
        $this->assertTrue($h->service()->userEnabled(new FakeUser('carol', 'Database')));
    }

    /**
     * @dataProvider ipBypassCases
     */
    public function testIpBypass(string $ipList, string $networkList, string $remoteAddr, array $server, bool $expectDuo): void {
        $h = $this->harness([
            'globalEnabled' => '1',
            'ipEnabled'     => '1',
            'ipList'        => $ipList,
            'networkList'   => $networkList,
        ], $remoteAddr, $server);
        $this->assertSame($expectDuo, $h->service()->userEnabled(new FakeUser()));
    }

    public function ipBypassCases(): array {
        return [
            'listed IP bypasses'              => ['192.168.1.50', '', '192.168.1.50', [], false],
            'listed network bypasses'         => ['', '10.10.0.0/16', '10.10.3.4', [], false],
            'unlisted IP needs Duo'           => ['192.168.1.50', '10.10.0.0/16', '8.8.8.8', [], true],
            'empty lists need Duo'            => ['', '', '8.8.8.8', [], true],
            'whitespace in lists is ignored'  => [' 192.168.1.50 , ', '', '192.168.1.50', [], false],
            // Regressions for the two bypasses fixed in 3.0.3
            'IPv6 client with empty network list needs Duo' => ['192.168.1.50', '', '2001:db8::1', [], true],
            'spoofed XFF does not bypass'     => ['192.168.1.50', '', '8.8.8.8', ['HTTP_X_FORWARDED_FOR' => '192.168.1.50'], true],
            'IPv6 exact match bypasses'       => ['2001:db8::1', '', '2001:db8::1', [], false],
        ];
    }
}
