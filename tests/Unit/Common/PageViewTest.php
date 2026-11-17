<?php

namespace App\Tests\Unit\Common;

use App\Service\Common\PageView;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PageViewTest extends TestCase
{
    public function testLoginRendersAndReusesTheSessionToken(): void
    {
        $twig = new Environment(new ArrayLoader(['security/login.html.twig' => '{{ token }}']));
        $view = new PageView($twig);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        $first = $view->render($request, 'security/login')->getContent();
        $second = $view->render($request, 'security/login')->getContent();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
        self::assertSame($first, $request->getSession()->get('demo_token'));
        self::assertSame($first, $second);
    }
}
