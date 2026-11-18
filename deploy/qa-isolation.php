<?php

use Doctrine\DBAL\Connection;

function qaBaseUrl(string $configured, string $expected): string
{
    $expected = rtrim($expected, '/');
    $parts = parse_url($expected);
    $host = strtolower(rtrim($parts['host'] ?? '', '.'));
    if (
        rtrim($configured, '/') !== $expected ||
        ($parts['scheme'] ?? '') !== 'https' ||
        !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
        filter_var($host, FILTER_VALIDATE_IP) ||
        $host === 'soares.etu.mmi-unistra.fr' ||
        isset($parts['user']) ||
        isset($parts['pass']) ||
        isset($parts['query']) ||
        isset($parts['fragment'])
    ) {
        throw new RuntimeException('Hôte HTTPS dédié à la recette requis.');
    }

    return $expected;
}

function assertQaDatabase(Connection $db, string $expected): void
{
    if (!preg_match('/^[A-Za-z0-9_]+_qa$/D', $expected)) {
        throw new RuntimeException('Nom de base QA avec suffixe _qa requis.');
    }
    $database = $db->fetchOne('SELECT DATABASE()');
    if ($database === 'soares_sae501_covoia' || $database !== $expected) {
        throw new RuntimeException('La base active ne correspond pas à la base QA dédiée.');
    }
}

function qaRequestUrl(string $base, string $url): string
{
    $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
    if (
        ($url !== $base && !str_starts_with($url, $base . '/') && !str_starts_with($url, $base . '?')) ||
        str_contains($path, '\\') ||
        preg_match('~/(?:\.|\.\.)(?:/|$)~', $path)
    ) {
        throw new RuntimeException('URL hors du site QA.');
    }

    return $url;
}

function qaMailPath(string $base, string $link): string
{
    return substr(qaRequestUrl($base, $link), strlen($base));
}
