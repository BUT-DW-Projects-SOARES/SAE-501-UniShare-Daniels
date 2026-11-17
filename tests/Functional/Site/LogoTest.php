<?php

namespace App\Tests\Functional\Site;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LogoTest extends WebTestCase
{
    public function testMailFaviconIsPublicWithoutAuthentication(): void
    {
        $client = self::createClient();
        $client->request('GET', '/logo.png');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $dimensions = getimagesizefromstring($client->getResponse()->getContent());
        self::assertSame(32, $dimensions[0]);
        self::assertSame(32, $dimensions[1]);
    }
}
