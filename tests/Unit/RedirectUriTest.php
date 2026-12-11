<?php

namespace OCA\Duo\Tests\Unit;

use OCA\Duo\Tests\Harness;
use PHPUnit\Framework\TestCase;

/**
 * Duo must send users back to ownCloud's core 2FA challenge route, not to a
 * standalone PHP file (issue #28: pretty URLs, symlinked app folders, nginx).
 */
class RedirectUriTest extends TestCase {

    public function testDuoRedirectsBackToTheCoreChallengeRoute(): void {
        $h = new Harness();
        $h->config->app = [
            'client_id'     => str_repeat('D', 20),
            'client_secret' => str_repeat('s', 40),
            'host'          => 'api-xxxxxxxx.duosecurity.com',
        ];

        // Build the real SDK client (no network access needed for createAuthUrl)
        $build = new \ReflectionMethod($h->service(), 'buildDuoClient');
        $build->setAccessible(true);
        $client = $build->invoke($h->service());
        $authUrl = $client->createAuthUrl('alice', str_repeat('n', 32));

        $this->assertSame(
            [['core.TwoFactorChallenge.showChallenge', ['challengeProviderId' => 'duo']]],
            array_slice($h->urlGenerator->calls, -1)
        );

        // The auth URL carries a JWT whose payload holds the redirect_uri
        parse_str((string)parse_url($authUrl, PHP_URL_QUERY), $query);
        $payload = json_decode(base64_decode(strtr(explode('.', $query['request'])[1], '-_', '+/')), true);
        $this->assertSame($h->urlGenerator->url, $payload['redirect_uri']);
        $this->assertStringNotContainsString('duo_callback.php', $payload['redirect_uri']);
    }
}
