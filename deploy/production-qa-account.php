<?php

if (PHP_SAPI !== 'cli' || !defined('UNISHARE_QA_VERIFIED')) {
    http_response_code(404);
    exit(2);
}

$ledger['password'] = bin2hex(random_bytes(18));
saveLedger();
$fixtureAttempted = true;
try {
    $registration->register($recipient, 'Vérification', 'Production', 'QA-PRODUCTION', $ledger['password']);
} finally {
    // Le secret aléatoire distingue le compte QA d’une inscription concurrente.
    $created = $db->fetchAssociative('SELECT id, mot_de_passe_hash FROM utilisateur WHERE email=?', [$recipient]);
    $fixturesStarted = $created !== false && password_verify($ledger['password'], $created['mot_de_passe_hash']);
}
$id = $fixturesStarted ? (int) $created['id'] : 0;
$ledger['owner'] = $id;
saveLedger();
check(
    'Inscription stockée et non approuvée',
    $id > 0 && $db->fetchOne('SELECT approuve_le FROM utilisateur WHERE id=?', [$id]) === null,
);
$path = mailPath('/validation/');
$page = http('owner', $path);
check('Lien e-mail de confirmation HTTPS', $page['status'] === 200);
$result = submit('owner', $path, $path, [
    'password' => $ledger['password'],
]);
check(
    'Confirmation par le formulaire publié',
    $db->fetchOne('SELECT email_verifie_le FROM utilisateur WHERE id=?', [$id]) !== null,
);
$blocked = login('owner', $recipient, $ledger['password']);
check('Accès refusé avant approbation', str_contains($blocked['url'], '/connexion'));
$ledger['admin'] = makeAccount('qa-admin-20261117@example.invalid', 'ROLE_ADMIN');
$ledger['passenger'] = makeAccount('qa-passenger-20261117@example.invalid');
$ledger['extra'] = makeAccount('qa-extra-20261117@example.invalid');
saveLedger();
check(
    'Connexion admin HTTPS',
    str_contains(login('admin', 'qa-admin-20261117@example.invalid', $ledger['password'])['url'], '/calendrier'),
);
$result = submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $id . '/approuver');
check('Approbation admin persistée', $db->fetchOne('SELECT approuve_le FROM utilisateur WHERE id=?', [$id]) !== null);
check(
    'Connexion enseignant HTTPS',
    str_contains(login('owner', $recipient, $ledger['password'])['url'], '/calendrier'),
);
$cookies = file($dir . '/owner.cookies');
check(
    'Cookie de session UniShare émis',
    (bool) array_filter($cookies, static fn($line) => str_contains($line, "\tUNISHARESESSID\t")),
);
check(
    'Cookie Se souvenir de moi émis',
    (bool) array_filter($cookies, static fn($line) => str_contains($line, "\tUNISHARE_REMEMBERME\t")),
);
$persistent = array_filter($cookies, static function ($line): bool {
    $parts = explode("\t", trim($line));
    return count($parts) < 7 || $parts[4] !== '0';
});
file_put_contents($dir . '/owner.cookies', implode('', $persistent));
check('Reconnexion par cookie persistant', str_contains(http('owner', '/compte')['url'], '/compte'));
$adminDenied = http('owner', '/admin');
// Symfony peut demander une reconnexion après une authentification par cookie persistant.
check(
    'Espace admin interdit aux enseignants',
    $adminDenied['status'] === 403 ||
        !str_starts_with(parse_url($adminDenied['url'], PHP_URL_PATH), parse_url($base, PHP_URL_PATH) . '/admin'),
);
foreach (['/compte', '/calendrier', '/trajets', '/notifications'] as $path) {
    $page = http('owner', $path);
    check('Page enseignant ' . $path, $page['status'] === 200 && $page['url'] === $base . $path);
}
submit('owner', '/compte', '/compte/compatibilite', [
    'attente_max_aller' => '30',
    'attente_max_retour' => '90',
]);
$tolerances = $db->fetchAssociative('SELECT attente_max_aller, attente_max_retour FROM utilisateur WHERE id=?', [$id]);
check(
    'Compatibilité : préférences personnelles persistées',
    (int) $tolerances['attente_max_aller'] === 30 && (int) $tolerances['attente_max_retour'] === 90,
);
check(
    'Compatibilité : CSRF exigé',
    http('owner', '/compte/compatibilite', [
        '_csrf_token' => 'invalid',
        'attente_max_aller' => '120',
        'attente_max_retour' => '120',
    ])['status'] === 403,
);
check('Push : clés VAPID privées opérationnelles', $pushConfiguration->publicKey() !== '');
$pushHandler = new GuzzleHttp\Handler\MockHandler([new GuzzleHttp\Psr7\Response(201)]);
$pushProbe = new App\Service\Notification\PushTransport($pushConfiguration, ['handler' => $pushHandler]);
$probeSubscription = [
    'endpoint' => 'https://fcm.googleapis.com/fcm/send/unishare-production-qa',
    'p256dh' => Minishlink\WebPush\VAPID::createVapidKeys()['publicKey'],
    'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
];
check(
    'Push : signature et chiffrement en production sans réseau',
    $pushProbe->send($probeSubscription) === 201 && $pushHandler->count() === 0,
);
$pushPage = http('owner', '/compte');
$pushDom = new DOMDocument();
@$pushDom->loadHTML('<?xml encoding="UTF-8">' . $pushPage['body']);
$pushPanel = (new DOMXPath($pushDom))->query('//*[@data-web-push]')->item(0);
check('Push : préférences accessibles en production', $pushPanel instanceof DOMElement);
$pushToken = $pushPanel->getAttribute('data-push-csrf');
check(
    'Push : CSRF exigé',
    http('owner', '/compte/push/activer', ['_csrf_token' => 'invalid', 'subscription' => '{}'])['status'] === 403,
);
check(
    'Push : endpoint privé refusé sans réseau',
    http('owner', '/compte/push/activer', [
        '_csrf_token' => $pushToken,
        'subscription' => json_encode(['endpoint' => 'https://127.0.0.1/private']),
    ])['status'] === 422,
);
$emailPreference = $db->fetchOne('SELECT notifications_email FROM utilisateur WHERE id=?', [$id]);
check(
    'Push : désactivation du compte',
    http('owner', '/compte/push/desactiver', ['_csrf_token' => $pushToken])['status'] === 200,
);
check(
    'Push : préférence e-mail conservée',
    $db->fetchOne('SELECT notifications_email FROM utilisateur WHERE id=?', [$id]) === $emailPreference,
);
foreach (['/admin', '/admin/utilisateurs', '/admin/trajets', '/admin/notifications', '/admin/configuration'] as $path) {
    $page = http('admin', $path);
    check('Page administration ' . $path, $page['status'] === 200 && $page['url'] === $base . $path);
}
$r = http('owner', '/compte/modifier/profil', ['_csrf_token' => 'incorrect', 'first_name' => 'Interdit']);
check('CSRF invalide refusé', $r['status'] === 403);
submit('owner', '/compte', '/compte/modifier/profil', [
    'first_name' => 'Vérification',
    'last_name' => 'Production',
    'ade_identifier' => 'QA-PROFIL-MODIFIE',
]);
check(
    'Profil persisté en base',
    $db->fetchOne('SELECT ade_identifiant FROM utilisateur WHERE id=?', [$id]) === 'QA-PROFIL-MODIFIE',
);
$calendarPage = http('owner', '/calendrier');
check(
    'Calendrier ADE sans signalement GPS',
    $calendarPage['status'] === 200 && !str_contains($calendarPage['body'], 'data-iut-presence'),
);
$db->update(
    'utilisateur',
    ['presence_lieu' => 'iut', 'presence_iut_jusqua' => gmdate('Y-m-d H:i:s', time() - 1)],
    ['id' => $id],
);
$application = new Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
$application
    ->find('app:purge-presences')
    ->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\BufferedOutput());
$state = $db->fetchAssociative('SELECT presence_lieu, presence_iut_jusqua FROM utilisateur WHERE id=?', [$id]);
check(
    'Présence : purge opérationnelle des expirations',
    $state === ['presence_lieu' => null, 'presence_iut_jusqua' => null],
);
submit('owner', '/compte', '/theme', [
    'theme' => 'sombre',
    'target' => parse_url($base, PHP_URL_PATH) . '/compte',
]);
check(
    'Préférence sombre persistée',
    $db->fetchOne('SELECT theme_preference FROM utilisateur WHERE id=?', [$id]) === 'sombre',
);
submit('owner', '/compte', '/theme', [
    'theme' => 'clair',
    'target' => parse_url($base, PHP_URL_PATH) . '/compte',
]);
check(
    'Préférence claire persistée',
    $db->fetchOne('SELECT theme_preference FROM utilisateur WHERE id=?', [$id]) === 'clair',
);
submit('owner', '/compte', '/deconnexion');
check('Déconnexion et accès privé bloqué', str_contains(http('owner', '/compte')['url'], '/connexion'));
login('owner', $recipient, $ledger['password']);
