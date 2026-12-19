<?php

namespace OCA\Duo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Renders templates/challenge.php. js/duo.js depends on the element ids and
 * the data-auto-redirect attribute checked here.
 */
class ChallengeTemplateTest extends TestCase {

    private function render(array $vars): string {
        $_ = $vars + ['duo_error' => null, 'duo_code_pending' => false, 'duo_auth_url' => '', 'duo_auto_redirect' => false];
        $l = new class {
            public function t($text) { return $text; }
        };
        ob_start();
        include __DIR__ . '/../../templates/challenge.php';
        return ob_get_clean();
    }

    public function testButtonLinksToDuo(): void {
        $html = $this->render(['duo_auth_url' => 'https://duo.example/authorize?a=1&b=2']);
        $this->assertStringContainsString('id="duo-auth-link"', $html);
        $this->assertStringContainsString('href="https://duo.example/authorize?a=1&amp;b=2"', $html, 'URL is escaped');
        $this->assertStringContainsString('data-auto-redirect="0"', $html);
        $this->assertStringNotContainsString('duo-verify-form', $html);
    }

    public function testAutoRedirectFlag(): void {
        $html = $this->render(['duo_auth_url' => 'https://duo.example/a', 'duo_auto_redirect' => true]);
        $this->assertStringContainsString('data-auto-redirect="1"', $html);
    }

    public function testPendingCodeRendersSelfSubmittingForm(): void {
        $html = $this->render(['duo_code_pending' => true]);
        $this->assertStringContainsString('id="duo-verify-form"', $html);
        $this->assertStringContainsString('method="POST"', $html);
        $this->assertStringContainsString('name="challenge"', $html);
        $this->assertStringNotContainsString('duo-auth-link', $html);
    }

    public function testErrorShowsGenericMessageOnly(): void {
        $html = $this->render(['duo_error' => true]);
        $this->assertStringContainsString('Duo authentication is currently unavailable.', $html);
        $this->assertStringContainsString('contact your administrator', $html);
        $this->assertStringNotContainsString('duo-auth-link', $html);
        $this->assertStringNotContainsString('duo-verify-form', $html);
    }

    public function testNoInlineScripts(): void {
        // ownCloud's CSP blocks inline scripts; behavior must live in js/duo.js
        foreach ([['duo_auth_url' => 'https://duo.example/a'], ['duo_code_pending' => true]] as $vars) {
            $this->assertStringNotContainsString('<script', $this->render($vars));
        }
    }
}
