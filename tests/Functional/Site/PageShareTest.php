<?php

namespace App\Tests\Functional\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PageShareTest extends WebTestCase
{
    #[DataProvider('publicPages')]
    public function testShareControlsAreRenderedOnlyOnPagesWithoutARouteToken(string $path, bool $shareable): void
    {
        $client = self::createClient();
        $client->request('GET', $path);
        self::assertResponseIsSuccessful();

        if ($shareable) {
            self::assertSelectorExists('#share-page');
        } else {
            self::assertSelectorNotExists('#share-page');
        }
    }

    public static function publicPages(): iterable
    {
        $token = str_repeat('0', 64);

        yield 'home' => ['/', true];
        yield 'password reset request' => ['/mot-de-passe-oublie', true];
        yield 'email verification link' => ['/validation/' . $token, false];
        yield 'password reset link' => ['/reset-mot-de-passe/' . $token, false];
    }
}
