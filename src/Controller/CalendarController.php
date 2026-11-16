<?php

namespace App\Controller;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

final class CalendarController
{
    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.project_dir%/assets')]
        private readonly string $assetsDir,
    ) {
    }

    #[Route('/', name: 'unishare_home', methods: ['GET'])]
    public function home(): Response
    {
        return new Response($this->twig->render('calendar/index.html.twig'));
    }

    #[Route('/{asset}', name: 'unishare_asset', requirements: ['asset' => 'style\\.css|app\\.js|favicon-unistra-(16|32)px\\.png'], methods: ['GET'])]
    public function asset(string $asset): BinaryFileResponse
    {
        [$directory, $type] = match ($asset) {
            'style.css' => ['styles', 'text/css; charset=UTF-8'],
            'app.js' => ['js', 'text/javascript; charset=UTF-8'],
            default => ['images', 'image/png'],
        };

        return new BinaryFileResponse($this->assetsDir.'/'.$directory.'/'.$asset, 200, ['Content-Type' => $type]);
    }
}
