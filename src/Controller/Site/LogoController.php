<?php

namespace App\Controller\Site;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Fournit un logo public utilisable dans les courriels sans session authentifiée. */
final class LogoController
{
    #[Route('/logo.png', name: 'unishare_logo', methods: ['GET'])]
    public function logo(#[Autowire('%kernel.project_dir%')] string $directory): Response
    {
        return new Response(file_get_contents($directory . '/assets/images/favicon-unistra-32px.png'), 200, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
