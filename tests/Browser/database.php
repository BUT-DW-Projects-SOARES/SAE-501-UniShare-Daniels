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
$kernel = new Kernel($_SERVER['APP_ENV'], true);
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
if ($action === 'drop') {
    $server->executeStatement("DROP DATABASE `$expected`");
}
