<?php

namespace App\Tests\Unit\Common;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\AppVariable;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ToastTest extends TestCase
{
    public function testFeedbackIsEscapedDisplayedOnceAndKeepsRegistrationControlState(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->getFlashBag()->add('account_success', 'Votre profil a été enregistré.');
        $session->getFlashBag()->add('admin_error', '<script>contenu</script>');
        $session->getFlashBag()->add('registration_submitted', true);
        $request = new Request();
        $request->setSession($session);
        $requests = new RequestStack();
        $requests->push($request);
        $app = new AppVariable();
        $app->setRequestStack($requests);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']);
        $twig->addGlobal('app', $app);

        $html = $twig->render('partials/_toasts.html.twig');
        $page = new Crawler($html);
        self::assertCount(2, $page->filter('[data-toast]'));
        self::assertSame('5000', $page->filter('.toast-success')->attr('data-toast-autohide'));
        self::assertSame('alert', $page->filter('.toast-error')->attr('role'));
        self::assertNull($page->filter('.toast-error')->attr('data-toast-autohide'));
        self::assertSame('<script>contenu</script>', trim($page->filter('.toast-error .toast-message')->text()));
        self::assertCount(0, $page->filter('script'));
        self::assertSame('', trim($twig->render('partials/_toasts.html.twig')));
        self::assertSame([true], $session->getFlashBag()->get('registration_submitted'));
    }
}
