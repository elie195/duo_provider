<?php

namespace OCA\Duo\Tests\Unit;

use Duo\DuoUniversal\Client;
use Duo\DuoUniversal\DuoException;
use OCA\Duo\Tests\FakeUser;
use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RenderTemplateTest extends TestCase {

    private const AUTH_URL = 'https://api-xxxx.duosecurity.com/oauth/v1/authorize?request=jwt';

    /** @return Client&MockObject */
    private function client(): Client {
        $client = $this->createMock(Client::class);
        $client->method('healthCheck')->willReturn(['stat' => 'OK']);
        $client->method('createAuthUrl')->willReturn(self::AUTH_URL);
        return $client;
    }

    private function render(Harness $h, ?Client $client = null): array {
        $tmpl = $h->testableService($client ?? $this->client())->renderTemplate(new FakeUser('alice'));
        return $tmpl->vars;
    }

    public function testFirstVisitStartsAuthentication(): void {
        $h = new Harness();
        $client = $this->client();
        $client->expects($this->once())
            ->method('createAuthUrl')
            ->with('alice', $this->callback(function ($state) use ($h) {
                return $state === $h->session->get('duo_nonce') && strlen($state) >= 22;
            }));

        $vars = $this->render($h, $client);

        $this->assertSame(self::AUTH_URL, $vars['duo_auth_url']);
        $this->assertFalse($vars['duo_code_pending']);
        $this->assertNull($vars['duo_error']);
        $this->assertSame('alice', $h->session->get('duo_username'));
    }

    public function testNetbiosDomainIsPrepended(): void {
        $h = new Harness();
        $h->config->app = ['netbiosEnabled' => '1', 'netbiosDomain' => 'CORP'];
        $client = $this->client();
        $client->expects($this->once())->method('createAuthUrl')->with('CORP\\alice', $this->anything());

        $this->render($h, $client);
    }

    public function testEachVisitIssuesAFreshNonce(): void {
        $h = new Harness();
        $this->render($h);
        $first = $h->session->get('duo_nonce');
        $this->render($h);
        $this->assertNotSame($first, $h->session->get('duo_nonce'));
    }

    public function testReturnWithMatchingStateStoresCode(): void {
        $h = new Harness(['duo_code' => 'CODE123', 'state' => 'nonce-abcdefghijklmnopqrstuvwxyz']);
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $vars = $this->render($h);

        $this->assertTrue($vars['duo_code_pending']);
        $this->assertSame('', $vars['duo_auth_url']);
        $this->assertSame('CODE123', $h->session->get('duo_code'));
        $this->assertFalse($h->session->exists('duo_nonce'), 'nonce is single-use');
    }

    public function testReturnWithWrongStateIsRejected(): void {
        $h = new Harness(['duo_code' => 'CODE123', 'state' => 'attacker-supplied-state-value']);
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $vars = $this->render($h);

        $this->assertFalse($vars['duo_code_pending']);
        $this->assertNull($h->session->get('duo_code'));
        $this->assertSame(self::AUTH_URL, $vars['duo_auth_url'], 'restarts authentication');
        $this->assertStringContainsString('state mismatch', $h->logger->errors[0][0]);
    }

    public function testCodeWithoutStateIsRejected(): void {
        // Previously the challenge page accepted ?duo_code= without any state.
        $h = new Harness(['duo_code' => 'CODE123']);
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $vars = $this->render($h);

        $this->assertFalse($vars['duo_code_pending']);
        $this->assertNull($h->session->get('duo_code'));
    }

    public function testCodeWithoutSavedNonceIsRejected(): void {
        $h = new Harness(['duo_code' => 'CODE123', 'state' => '']);

        $vars = $this->render($h);

        $this->assertFalse($vars['duo_code_pending']);
        $this->assertNull($h->session->get('duo_code'));
    }

    public function testHealthCheckFailureShowsError(): void {
        $h = new Harness();
        $client = $this->createMock(Client::class);
        $client->method('healthCheck')->willThrowException(new DuoException('Duo is down'));

        $vars = $this->render($h, $client);

        $this->assertTrue($vars['duo_error']);
        $this->assertStringContainsString('Duo is down', $h->logger->errors[0][0], 'details go to the log');
        $this->assertSame('', $vars['duo_auth_url']);
        $this->assertFalse($vars['duo_auto_redirect']);
    }

    // --- auto-redirect -------------------------------------------------

    public function testAutoRedirectOffByDefault(): void {
        $this->assertFalse($this->render(new Harness())['duo_auto_redirect']);
    }

    public function testAutoRedirectWhenEnabled(): void {
        $h = new Harness();
        $h->config->app = ['autoRedirect' => '1'];
        $this->assertTrue($this->render($h)['duo_auto_redirect']);
    }

    public function testNoAutoRedirectWhileCompleting(): void {
        $h = new Harness(['duo_code' => 'CODE123', 'state' => 'nonce-abcdefghijklmnopqrstuvwxyz']);
        $h->config->app = ['autoRedirect' => '1'];
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $this->assertFalse($this->render($h)['duo_auto_redirect']);
    }

    public function testNoAutoRedirectAfterStateMismatch(): void {
        $h = new Harness(['duo_code' => 'CODE123', 'state' => 'wrong-state-wrong-state-wrong']);
        $h->config->app = ['autoRedirect' => '1'];
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $this->assertFalse($this->render($h)['duo_auto_redirect']);
    }

    public function testNoAutoRedirectWhenDuoReturnsError(): void {
        $h = new Harness(['error' => 'access_denied', 'error_description' => 'User denied', 'state' => 'nonce-abcdefghijklmnopqrstuvwxyz']);
        $h->config->app = ['autoRedirect' => '1'];
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $this->assertFalse($this->render($h)['duo_auto_redirect']);
        $this->assertStringContainsString('access_denied', $h->logger->errors[0][0]);
    }

    public function testDuoErrorLoggedOncePerAttempt(): void {
        // Replaying the same error URL must not add log lines: the state
        // only matches the attempt it came from
        $h = new Harness(['error' => 'access_denied', 'state' => 'nonce-abcdefghijklmnopqrstuvwxyz']);
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $this->render($h);
        $this->render($h);
        $this->render($h);
        $this->assertCount(1, $h->logger->errors);
    }

    public function testDuoErrorWithoutMatchingStateIsNotLogged(): void {
        $h = new Harness(['error' => str_repeat('x', 5000)]);
        $h->config->app = ['autoRedirect' => '1'];

        $this->assertFalse($this->render($h)['duo_auto_redirect'], 'still no bounce back to Duo');
        $this->assertSame([], $h->logger->errors);
    }

    public function testDuoErrorLogIsTruncated(): void {
        $h = new Harness(['error' => str_repeat('e', 5000), 'error_description' => str_repeat('d', 5000), 'state' => 'nonce-abcdefghijklmnopqrstuvwxyz']);
        $h->session->set('duo_nonce', 'nonce-abcdefghijklmnopqrstuvwxyz');

        $this->render($h);
        $this->assertLessThan(400, strlen($h->logger->errors[0][0]));
    }

    public function testNoAutoRedirectOnceAfterFailedVerification(): void {
        $h = new Harness();
        $h->config->app = ['autoRedirect' => '1'];
        $h->session->set('duo_failed', true);

        $this->assertFalse($this->render($h)['duo_auto_redirect'], 'suppressed right after the failure');
        $this->assertFalse($h->session->exists('duo_failed'), 'flag is consumed');
        $this->assertTrue($this->render($h)['duo_auto_redirect'], 'back on for the next visit');
    }
}
