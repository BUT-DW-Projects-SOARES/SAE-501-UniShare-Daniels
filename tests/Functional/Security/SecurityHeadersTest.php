<?php

namespace App\Tests\Functional\Security;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SecurityHeadersTest extends WebTestCase
{
    public function testEachDocumentHasItsOwnNonce(): void
    {
        $client = self::createClient();
        $previous = null;
        foreach (['/connexion', '/inscription'] as $url) {
            $page = $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $this->assertHeaders();
            $nonce = $page->filter('meta[name="csp-nonce"]')->attr('nonce');
            self::assertMatchesRegularExpression('~^[a-zA-Z0-9+/]{32}$~', $nonce);
            self::assertNotSame($previous, $nonce);
            $previous = $nonce;
            $scripts = $page->filter('script');
            self::assertGreaterThanOrEqual(2, $scripts->count());
            foreach ($scripts as $script) {
                self::assertSame($nonce, $script->getAttribute('nonce'));
            }
            $policy = $client->getResponse()->headers->get('Content-Security-Policy');
            self::assertStringContainsString("script-src 'self' 'strict-dynamic' 'nonce-$nonce';", $policy);
        }
    }

    public function testRedirectAndConfidentialLink(): void
    {
        $client = self::createClient();
        $client->request('GET', '/calendrier');
        self::assertResponseRedirects('/connexion');
        $this->assertHeaders();
        $client->request('GET', '/validation/' . str_repeat('a', 64));
        self::assertResponseIsSuccessful();
        $this->assertHeaders('no-referrer');
    }

    private function assertHeaders(string $referrer = 'strict-origin-when-cross-origin'): void
    {
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Referrer-Policy', $referrer);
        self::assertStringContainsString(
            "frame-ancestors 'none'",
            self::getClient()->getResponse()->headers->get('Content-Security-Policy'),
        );
    }
}
