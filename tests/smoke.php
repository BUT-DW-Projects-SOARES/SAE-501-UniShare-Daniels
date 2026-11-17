<?php

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/config/bootstrap.php';

$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$pages = [
    '/' => 'UniShare',
    '/connexion' => 'id="login-form"',
    '/plan-du-site' => 'Plan du site',
    '/mentions-legales' => 'Mentions légales',
    '/credits' => 'Crédits',
    '/aide' => 'Aide',
    '/recherche?q=reservation' => 'Points de rendez-vous, export iCal ADE',
];

foreach ($pages as $path => $expected) {
    $response = $kernel->handle(Request::create($path));
    $body = $response->getContent();

    if ($response->getStatusCode() !== 200 || !is_string($body) || !str_contains($body, $expected)) {
        throw new RuntimeException('Réponse inattendue pour ' . $path);
    }
}

foreach (['/calendrier', '/admin', '/admin/utilisateurs'] as $path) {
    $response = $kernel->handle(Request::create($path));
    if (
        $response->getStatusCode() !== 302 ||
        parse_url($response->headers->get('Location') ?? '', PHP_URL_PATH) !== '/connexion'
    ) {
        throw new RuntimeException('Une session est requise pour ' . $path);
    }
}

$kernel->shutdown();
echo "Pages publiques et routes protégées vérifiées.\n";
