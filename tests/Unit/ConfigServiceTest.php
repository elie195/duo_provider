<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

class ConfigServiceTest extends TestCase {

    public function testSystemValuePassthrough(): void {
        $h = new Harness();
        $h->config->system = ['trusted_proxies' => ['10.0.0.1']];
        $this->assertSame(['10.0.0.1'], $h->configService->getSystemValue('trusted_proxies', []));
        $this->assertSame('fallback', $h->configService->getSystemValue('missing', 'fallback'));
    }

    public function testHasValueIgnoresEmptyValues(): void {
        $h = new Harness();
        $h->config->app = ['host' => 'api-x.duosecurity.com', 'ipList' => ''];
        $this->assertTrue($h->configService->hasValue('host'));
        $this->assertFalse($h->configService->hasValue('ipList'));
        $this->assertFalse($h->configService->hasValue('missing'));
    }

    public function testLogLevelsCarryAppContext(): void {
        $h = new Harness();
        $h->configService->log('boom');
        $h->configService->warn('careful');
        $this->assertSame([['boom', ['app' => 'duo']]], $h->logger->errors);
        $this->assertSame([['careful', ['app' => 'duo']]], $h->logger->warnings);
    }
}
