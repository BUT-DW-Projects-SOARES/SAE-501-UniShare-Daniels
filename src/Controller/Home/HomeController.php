<?php

namespace App\Controller\Home;

use App\Service\Common\PageView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


final class HomeController
{
    private const MEMBER_ROUTES = ['unishare_calendar', 'unishare_trips', 'unishare_account'];

    public function __construct(private readonly PageView $view, private readonly UrlGeneratorInterface $urls)
    {
    }

    #[Route('/', name: 'unishare_home', defaults: ['template' => 'home/index'], methods: ['GET'])]
    #[Route('/calendrier', name: 'unishare_calendar', defaults: ['template' => 'calendar/index'], methods: ['GET'])]
    #[Route('/trajets', name: 'unishare_trips', defaults: ['template' => 'trips/index'], methods: ['GET'])]
    #[Route('/compte', name: 'unishare_account', defaults: ['template' => 'account/index'], methods: ['GET'])]
    public function page(Request $request, string $template): Response
    {
        $route = $request->attributes->get('_route');
        $session = $request->getSession();
        if (in_array($route, self::MEMBER_ROUTES, true) && !$session->get('demo_signed_in')) {
            $session->set('demo_next_route', $route);

            return new RedirectResponse($this->urls->generate('unishare_login'));
        }

        return $this->view->render($request, $template);
    }
}
