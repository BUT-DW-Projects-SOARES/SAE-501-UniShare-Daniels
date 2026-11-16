<?php

use App\Kernel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/config/bootstrap.php';

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$pages = [
    '/' => 'UniShare',
    '/app.js' => 'weekDays',
    '/style.css' => 'presence-sticky',
];

foreach ($pages as $path => $expected) {
    $response = $kernel->handle(Request::create($path));
    $body = $response instanceof BinaryFileResponse
        ? file_get_contents($response->getFile()->getPathname())
        : $response->getContent();

    if ($response->getStatusCode() !== 200 || !is_string($body) || !str_contains($body, $expected)) {
        throw new RuntimeException('Réponse inattendue pour '.$path);
    }
}

$kernel->shutdown();
echo "Page, JavaScript et CSS vérifiés.\n";
