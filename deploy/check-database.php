<?php

use App\Kernel;

require dirname(__DIR__) . '/config/bootstrap.php';

try {
    $kernel = new Kernel('prod', false);
    $kernel->boot();
    $connection = $kernel->getContainer()->get('doctrine')->getConnection();
    $database = $connection->fetchOne('SELECT DATABASE()');
} catch (Throwable) {
    fwrite(STDERR, "La connexion à la base de production UniShare a échoué.\n");
    exit(1);
}

if ($database !== 'soares_sae501_covoia') {
    fwrite(STDERR, "La connexion Doctrine ne cible pas la base de production UniShare.\n");
    exit(1);
}
