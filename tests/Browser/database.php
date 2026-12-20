<?php

use App\Kernel;
use Doctrine\DBAL\DriverManager;

require __DIR__ . '/config/bootstrap.php';

$id = $_SERVER['BROWSER_ID'] ?? '';
$action = PHP_SAPI === 'cli' ? $argv[1] : 'verify';
if (
    $_SERVER['APP_ENV'] !== 'test' ||
    $_SERVER['MAILER_DSN'] !== 'null://null' ||
    !preg_match('/^[a-f0-9]{16}$/D', $id)
) {
    throw new RuntimeException('Instance navigateur refusée.');
}
$expected = 'test_unishare_browser_' . $id . '_test';
$kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine')->getConnection();
$params = $db->getParams();
if (!in_array($params['host'], ['127.0.0.1', 'localhost', 'db', 'mariadb'], true) || $params['dbname'] !== $expected) {
    throw new RuntimeException('Base navigateur refusée.');
}

unset($params['dbname']);
$server = DriverManager::getConnection($params);
if ($action === 'create') {
    $server->executeStatement("CREATE DATABASE `$expected` CHARACTER SET utf8mb4");
    file_put_contents('created', $expected);
}
if ($db->fetchOne('SELECT DATABASE()') !== $expected || file_get_contents(__DIR__ . '/created') !== $expected) {
    throw new RuntimeException('Base navigateur inattendue.');
}
if ($action === 'histories') {
    $driver = $db->fetchOne("SELECT id FROM utilisateur WHERE email = 'florian.seitz@sae501.fr'");
    for ($i = 1; $i <= 51; ++$i) {
        $db->executeStatement(
            "INSERT INTO notification (utilisateur_id, type, contenu, cree_le, lue_le)
             VALUES (?, 'reservation', ?, '2025-01-01', '2025-01-01')",
            [$driver, 'Ancienne réservation ' . $i],
        );
        $db->executeStatement(
            "INSERT INTO trajet (conducteur_id, date_locale, sens, heure_depart, capacite, statut)
             VALUES (?, '2025-01-01', 'aller', '07:00', 2, 'annule')",
            [$driver],
        );
    }
}
if ($action === 'drop') {
    $server->executeStatement("DROP DATABASE `$expected`");
}
