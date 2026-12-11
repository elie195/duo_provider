<?php

namespace OCA\Duo\Tests\Unit;

use Duo\DuoUniversal\Client;
use Duo\DuoUniversal\DuoException;
use OCA\Duo\Tests\FakeUser;
use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

class ValidateChallengeTest extends TestCase {

    private function pending(Harness $h, string $uid = 'alice'): void {
        $h->session->set('duo_code', 'CODE123');
        $h->session->set('duo_username', $uid);
    }

    public function testSuccessfulExchange(): void {
        $h = new Harness();
        $this->pending($h);
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('exchangeAuthorizationCodeFor2FAResult')
            ->with('CODE123', 'alice')
            ->willReturn(['preferred_username' => 'alice']);

        $this->assertTrue($h->testableService($client)->validateChallenge(new FakeUser('alice'), 'ignored'));
        $this->assertFalse($h->session->exists('duo_code'), 'code is single-use');
        $this->assertFalse($h->session->exists('duo_failed'));
    }

    public function testExchangeUsesNetbiosName(): void {
        $h = new Harness();
        $h->config->app = ['netbiosEnabled' => '1', 'netbiosDomain' => 'CORP'];
        $this->pending($h);
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('exchangeAuthorizationCodeFor2FAResult')
            ->with('CODE123', 'CORP\\alice');

        $this->assertTrue($h->testableService($client)->validateChallenge(new FakeUser('alice'), ''));
    }

    public function testRejectedExchangeFails(): void {
        $h = new Harness();
        $this->pending($h);
        $client = $this->createMock(Client::class);
        $client->method('exchangeAuthorizationCodeFor2FAResult')
            ->willThrowException(new DuoException('The username is invalid.'));

        $this->assertFalse($h->testableService($client)->validateChallenge(new FakeUser('alice'), ''));
        $this->assertTrue($h->session->get('duo_failed'), 'suppresses the next auto-redirect');
        $this->assertFalse($h->session->exists('duo_code'));
    }

    public function testNoCodeFails(): void {
        $h = new Harness();
        $h->session->set('duo_username', 'alice');
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('exchangeAuthorizationCodeFor2FAResult');

        $this->assertFalse($h->testableService($client)->validateChallenge(new FakeUser('alice'), ''));
        $this->assertTrue($h->session->get('duo_failed'));
    }

    public function testCodeIssuedForAnotherUserFails(): void {
        $h = new Harness();
        $this->pending($h, 'mallory');
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('exchangeAuthorizationCodeFor2FAResult');

        $this->assertFalse($h->testableService($client)->validateChallenge(new FakeUser('alice'), ''));
    }
}
