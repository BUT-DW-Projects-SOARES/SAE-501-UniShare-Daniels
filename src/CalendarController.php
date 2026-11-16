<?php

namespace App;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class CalendarController
{
    #[Route('/', name: 'unishare_home', methods: ['GET'])]
    public function home(): Response
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/dist'), ['autoescape' => 'html']);
        return new Response($twig->render('index.html'));
    }

    #[Route('/{asset}', name: 'unishare_asset', requirements: ['asset' => 'style\\.css|app\\.js|favicon-unistra-(16|32)px\\.png'], methods: ['GET'])]
    public function asset(string $asset): BinaryFileResponse
    {
        $type = match ($asset) {
            'style.css' => 'text/css; charset=UTF-8',
            'app.js' => 'text/javascript; charset=UTF-8',
            default => 'image/png',
        };

        return new BinaryFileResponse(dirname(__DIR__).'/dist/'.$asset, 200, ['Content-Type' => $type]);
    }
}
