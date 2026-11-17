<?php

namespace App\Tests\Unit\Common;

use App\Security\User;
use App\Service\Common\PageView;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PageViewTest extends TestCase
{
    public function testSignedInViewShowsTheAccountNameAndDisallowsCaching(): void
    {
        $twig = new Environment(new ArrayLoader(['account/index.html.twig' => '{{ accountName }}']));
        $security = $this->createStub(Security::class);
        $security
            ->method('getUser')
            ->willReturn(new User(1, 'florian@example.test', 'Florian SEITZ', 'ROLE_ENSEIGNANT', 'hash'));

        $response = (new PageView($twig, $security))->render(new Request(), 'account/index');

        self::assertSame('Florian SEITZ', $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
}
