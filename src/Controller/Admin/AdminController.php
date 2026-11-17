<?php

namespace App\Controller\Admin;

use App\Service\Common\PageView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Route('/admin')]
final class AdminController
{
    public function __construct(private readonly PageView $view, private readonly UrlGeneratorInterface $urls)
    {
    }

    #[Route('', name: 'unishare_admin', defaults: ['section' => 'index'], methods: ['GET'])]
    #[Route('/utilisateurs', name: 'unishare_admin_users', defaults: ['section' => 'users'], methods: ['GET'])]
    #[Route('/trajets', name: 'unishare_admin_trips', defaults: ['section' => 'trips'], methods: ['GET'])]
    #[Route('/notifications', name: 'unishare_admin_notifications', defaults: ['section' => 'notifications'], methods: ['GET'])]
    #[Route('/configuration', name: 'unishare_admin_config', defaults: ['section' => 'config'], methods: ['GET'])]
    public function page(Request $request, string $section): Response
    {
        $session = $request->getSession();
        if (!$session->get('demo_signed_in')) {
            $session->set('demo_next_route', $request->attributes->get('_route'));

            return new RedirectResponse($this->urls->generate('unishare_login'));
        }

        $users = [
            ['name' => 'Alex Renard', 'role' => 'Enseignant'],
            ['name' => 'Camille Martin', 'role' => 'Enseignante'],
            ['name' => 'Sophie Weber', 'role' => 'Enseignante'],
            ['name' => 'Thomas Meyer', 'role' => 'Enseignant'],
        ];
        $trips = [
            ['driver' => 'Sophie Weber', 'date' => '19 novembre 2026', 'out' => '07 h 30', 'back' => '18 h 10', 'seats' => 2],
            ['driver' => 'Thomas Meyer', 'date' => '19 novembre 2026', 'out' => '07 h 30', 'back' => '18 h 15', 'seats' => 2],
            ['driver' => 'Camille Martin', 'date' => '20 novembre 2026', 'out' => '07 h 15', 'back' => '16 h 15', 'seats' => 2],
        ];

        $response = $this->view->render($request, 'admin/'.$section, ['users' => $users, 'trips' => $trips]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
