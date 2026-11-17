<?php

use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/config/bootstrap.php';

try {
    $kernel = new Kernel('prod', false);
    $request = Request::create('https://soares.etu.mmi-unistra.fr/');
    $response = $kernel->handle($request, catch: false);
    if ($response->getStatusCode() !== 200) {
        throw new RuntimeException('Le rendu public répond HTTP ' . $response->getStatusCode());
    }
    $kernel->terminate($request, $response);
    echo "Le rendu public Symfony fonctionne.\n";
} catch (Throwable $error) {
    do {
        $message = preg_replace('~[a-z][a-z0-9+.-]*://\S+~i', '[URL masquée]', $error->getMessage());
        fwrite(STDERR, get_class($error) . ': ' . mb_substr($message, 0, 500) . "\n");
        $error = $error->getPrevious();
    } while ($error !== null);
    exit(1);
}
