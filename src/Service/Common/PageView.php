<?php

namespace App\Service\Common;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final class PageView
{
    public function __construct(private readonly Environment $twig)
    {
    }

    public function render(Request $request, string $template, array $context = []): Response
    {
        $session = $request->getSession();
        $signedIn = (bool) $session->get('demo_signed_in');
        $token = $session->get('demo_token');
        if (!$token && ($signedIn || $template === 'security/login')) {
            $token = bin2hex(random_bytes(32));
            $session->set('demo_token', $token);
        }

        return new Response($this->twig->render($template.'.html.twig', ['signedIn' => $signedIn, 'accountName' => $signedIn ? 'Alex Renard' : null, 'token' => $token] + $context));
    }
}
