<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Provider\DuoProvider;
use OCA\Duo\Service\DuoService;
use OCA\Duo\Tests\FakeUser;
use OCP\Template;
use OCP\Util;
use PHPUnit\Framework\TestCase;

class DuoProviderTest extends TestCase {

    protected function setUp(): void {
        Util::$scripts = [];
        Util::$styles = [];
    }

    public function testIdentity(): void {
        $provider = new DuoProvider($this->createMock(DuoService::class));
        $this->assertSame('duo', $provider->getId());
        $this->assertSame('Duo', $provider->getDisplayName());
    }

    public function testEnabledForUserDelegatesToService(): void {
        $user = new FakeUser();
        $service = $this->createMock(DuoService::class);
        $service->expects($this->once())->method('userEnabled')->with($user)->willReturn(true);

        $this->assertTrue((new DuoProvider($service))->isTwoFactorAuthEnabledForUser($user));
    }

    public function testVerifyChallengeDelegatesToService(): void {
        $user = new FakeUser();
        $service = $this->createMock(DuoService::class);
        $service->expects($this->once())->method('validateChallenge')->with($user, 'x')->willReturn(false);

        $this->assertFalse((new DuoProvider($service))->verifyChallenge($user, 'x'));
    }

    public function testGetTemplateLoadsChallengeScript(): void {
        $tmpl = new Template('duo', 'challenge');
        $service = $this->createMock(DuoService::class);
        $service->method('renderTemplate')->willReturn($tmpl);

        $this->assertSame($tmpl, (new DuoProvider($service))->getTemplate(new FakeUser()));
        $this->assertContains(['duo', 'duo'], Util::$scripts, 'js/duo.js submits the form / auto-redirects');
        $this->assertContains(['duo', 'style'], Util::$styles);
    }
}
