<?php

namespace App\Controller\Home;

use App\Service\Common\PageView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Conserve un accueil public distinct du calendrier réservé aux comptes actifs. */
final class HomeController
{
    public function __construct(private readonly PageView $view) {}

    #[Route('/', name: 'unishare_home', defaults: ['template' => 'home/index'], methods: ['GET'])]
    public function page(Request $request, string $template): Response
    {
        return $this->view->render($request, $template);
    }
}
