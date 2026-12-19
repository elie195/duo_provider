<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Controller\AdminController;
use OCA\Duo\Tests\FakeUser;
use OCA\Duo\Tests\FakeUserSession;
use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

class AdminControllerTest extends TestCase {

    private function controller(Harness $h): AdminController {
        return new AdminController('duo', $h->request, $h->configService, new FakeUserSession(new FakeUser('root')));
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

    public function testResetClearsAllSettingsAndLogsIt(): void {
        $h = new Harness();
        $h->config->app = ['host' => 'x', 'autoRedirect' => '1'];
        $this->controller($h)->resetSettings();
        $this->assertSame([], $h->config->app);
        $this->assertCount(1, $h->logger->warnings);
        $this->assertStringContainsString('cleared by root', $h->logger->warnings[0][0]);
    }

    public function testChangesAreLoggedWithoutTheSecret(): void {
        $h = new Harness();
        $secret = str_repeat('s', 40);
        $h->config->app = ['globalEnabled' => '1', 'ipEnabled' => '', 'ipList' => '', 'client_secret' => 'old-secret'];

        $this->controller($h)->saveSettings(
            'DIXXXXXXXXXXXXXXXXXX', $secret, 'api-x.duosecurity.com',
            false, true, false, '192.168.1.50', '', '', false
        );

        $this->assertCount(1, $h->logger->warnings, 'one line per save');
        $line = $h->logger->warnings[0][0];
        $this->assertStringContainsString('changed by root', $line);
        $this->assertStringContainsString('globalEnabled on -> off', $line);
        $this->assertStringContainsString('ipEnabled off -> on', $line);
        $this->assertStringContainsString("ipList '' -> '192.168.1.50'", $line);
        $this->assertStringContainsString('client_secret changed', $line);
        $this->assertStringNotContainsString($secret, $line);
        $this->assertStringNotContainsString('old-secret', $line);
    }

    public function testSavingUnchangedSettingsLogsNothing(): void {
        $h = new Harness();
        $args = ['DIXXXXXXXXXXXXXXXXXX', str_repeat('s', 40), 'api-x.duosecurity.com', true, false, false, '', '', '', false, false];
        $this->controller($h)->saveSettings(...$args);
        $h->logger->warnings = [];

        $this->controller($h)->saveSettings(...$args);
        $this->assertSame([], $h->logger->warnings);
    }
}
