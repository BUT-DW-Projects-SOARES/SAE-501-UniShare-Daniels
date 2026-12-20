<?php

$imports = require dirname(__DIR__) . '/importmap.php';
$versions = [];
foreach ($imports as $name => $entry) {
    if (!isset($entry['version']) && isset($entry['path']) && str_starts_with($entry['path'], './')) {
        continue;
    }

    $parts = explode('/', $name);
    $package = str_starts_with($name, '@') ? implode('/', array_slice($parts, 0, 2)) : $parts[0];
    $version = $entry['version'] ?? '';
    if (!preg_match('/^\d+\.\d+\.\d+$/D', $version)) {
        fwrite(STDERR, "Version importmap à vérifier pour $name.\n");
        exit(2);
    }
    if (!in_array($version, $versions[$package] ?? [], true)) {
        $versions[$package][] = $version;
    }
}

if (!$versions) {
    fwrite(STDERR, "Inventaire importmap vide.\n");
    exit(2);
}

$request = curl_init('https://registry.npmjs.org/-/npm/v1/security/advisories/bulk');
curl_setopt_array($request, [
    CURLOPT_POSTFIELDS => json_encode($versions, JSON_THROW_ON_ERROR),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
]);
$result = curl_exec($request);
$status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
$advisories = is_string($result) ? json_decode($result) : null;
if ($status !== 200 || !is_object($advisories)) {
    fwrite(STDERR, "Audit importmap indisponible (registre npm, HTTP $status).\n");
    exit(2);
}

foreach ($advisories as $package => $alerts) {
    if (!isset($versions[$package]) || !is_array($alerts) || !$alerts) {
        fwrite(STDERR, "Réponse inattendue du registre npm.\n");
        exit(2);
    }
    foreach ($alerts as $alert) {
        if (
            !is_object($alert) ||
            !is_string($alert->title ?? null) ||
            trim($alert->title) === '' ||
            !is_string($alert->url ?? null) ||
            trim($alert->url) === ''
        ) {
            fwrite(STDERR, "Réponse inattendue du registre npm.\n");
            exit(2);
        }
        fwrite(STDERR, "$package : $alert->title ($alert->url)\n");
    }
}
if ((array) $advisories) {
    exit(1);
}
echo count($versions) . " bibliothèques importmap sans avis connu.\n";
