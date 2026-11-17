<?php

namespace App\Tests\Functional\Site;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LogoTest extends WebTestCase
{
    public function testMailLogoIsPublicAndUsesTheFullSizePng(): void
    {
        $client = self::createClient();
        $client->request('GET', '/logo.png');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $dimensions = getimagesizefromstring($client->getResponse()->getContent());
        self::assertSame(128, $dimensions[0]);
        self::assertSame(128, $dimensions[1]);
    }
}
