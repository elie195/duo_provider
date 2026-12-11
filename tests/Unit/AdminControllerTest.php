<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Controller\AdminController;
use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

class AdminControllerTest extends TestCase {

    private function controller(Harness $h): AdminController {
        return new AdminController('duo', $h->request, $h->configService);
    }

    public function testSaveSettingsStoresEverything(): void {
        $h = new Harness();
        $response = $this->controller($h)->saveSettings(
            str_repeat('D', 20), str_repeat('s', 40), 'api-x.duosecurity.com',
            true, true, false, '192.168.1.50', '10.0.0.0/8', 'CORP', true, true
        );

        $this->assertSame(['status' => 'success'], $response->getData());
        $this->assertSame('api-x.duosecurity.com', $h->config->app['host']);
        $this->assertSame('1', $h->config->app['globalEnabled']);
        $this->assertSame('', $h->config->app['ldapEnabled']);
        $this->assertSame('192.168.1.50', $h->config->app['ipList']);
        $this->assertSame('10.0.0.0/8', $h->config->app['networkList']);
        $this->assertSame('CORP', $h->config->app['netbiosDomain']);
        $this->assertSame('1', $h->config->app['autoRedirect']);
    }

    public function testAutoRedirectDefaultsToOff(): void {
        // Older admin JS (cached) won't send autoRedirect at all
        $h = new Harness();
        $this->controller($h)->saveSettings('id', 'secret', 'host', true, false, false, '', '', '', false);
        $this->assertSame('', $h->config->app['autoRedirect']);
    }

    public function testResetClearsAllSettings(): void {
        $h = new Harness();
        $h->config->app = ['host' => 'x', 'autoRedirect' => '1'];
        $this->controller($h)->resetSettings();
        $this->assertSame([], $h->config->app);
    }
}
