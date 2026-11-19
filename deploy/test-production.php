<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
umask(0077);
$recipient = base64_decode($argv[2] ?? '', true) ?: '';
if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || ($argv[3] ?? '') !== 'reset-keep-demo') {
    exit(2);
}
set_exception_handler(static function (Throwable $error): void {
    echo 'ERROR ' . get_class($error) . "\n";
    exit(1);
});
require getcwd() . '/config/bootstrap.php';
require __DIR__ . '/qa-isolation.php';
$base = qaBaseUrl(envValue('APP_PUBLIC_URL'), base64_decode($argv[5] ?? '', true) ?: '');
$kernel = new App\Kernel('prod', false);
$kernel->boot();
$container = $kernel->getContainer();
$db = $container->get('doctrine')->getConnection();
assertQaDatabase($db, base64_decode($argv[6] ?? '', true) ?: '');
$dir = getcwd() . '/var/isolated-qa-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$ledgerPath = $dir . '/ledger.json';
$ledger = is_file($ledgerPath) ? json_decode(file_get_contents($ledgerPath), true) : ['checks' => [], 'mails' => []];
function saveLedger(): void
{
    global $ledger, $ledgerPath;
    file_put_contents($ledgerPath, json_encode($ledger, JSON_PRETTY_PRINT));
}
function check(string $name, bool $success): void
{
    global $ledger;
    $ledger['checks'][$name] = $success;
    saveLedger();
    echo ($success ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$success) {
        throw new RuntimeException($name);
    }
}
function envValue(string $name): string
{
    return $_ENV[$name] ?? ($_SERVER[$name] ?? getenv($name)) ?: '';
}
$dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
$dispatcher->addListener(Symfony\Component\Mailer\Event\MessageEvent::class, function ($event): void {
    global $ledger, $recipient;
    $message = $event->getMessage();
    foreach ($event->getEnvelope()->getRecipients() as $address) {
        if ($address->getAddress() !== $recipient) {
            throw new RuntimeException('Destinataire hors test');
        }
    }
    $ledger['mails'][] = [
        'subject' => $message->getSubject(),
        'text' => $message->getTextBody(),
        'html' => $message->getHtmlBody(),
    ];
    saveLedger();
});
$dispatcher->addListener(Symfony\Component\Mailer\Event\SentMessageEvent::class, function (): void {
    global $ledger;
    $ledger['smtp_accepted'] = ($ledger['smtp_accepted'] ?? 0) + 1;
    saveLedger();
});
$transportFactory = new Symfony\Component\Mailer\Transport([
    new App\Service\Notification\UniShareSmtpTransportFactory($dispatcher),
    ...Symfony\Component\Mailer\Transport::getDefaultFactories($dispatcher),
]);
$buildServices = require __DIR__ . '/production-qa-services.php';
[
    'orm' => $orm,
    'settings' => $settings,
    'mailer' => $mailer,
    'pushConfiguration' => $pushConfiguration,
    'notifications' => $notifications,
    'rides' => $rides,
    'rideMails' => $rideMails,
    'profile' => $profile,
    'registration' => $registration,
    'reset' => $reset,
    'calendar' => $calendar,
] = $buildServices($container, envValue(...), $transportFactory, $dispatcher);
function http(string $session, string $path, ?array $fields = null): array
{
    global $base, $dir;
    $url = qaRequestUrl($base, str_starts_with($path, '/') ? $base . $path : $path);
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEFILE => $dir . '/' . $session . '.cookies',
        CURLOPT_COOKIEJAR => $dir . '/' . $session . '.cookies',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    if ($fields !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,
            array_filter($fields, static fn($value) => $value instanceof CURLFile)
                ? $fields
                : http_build_query($fields),
        );
    }
    for ($redirects = 0; $redirects <= 5; ++$redirects) {
        $body = curl_exec($curl);
        if ($body === false) {
            throw new RuntimeException('Requête HTTPS échouée');
        }
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $location = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
        if (!in_array($status, [301, 302, 303, 307, 308], true) || !$location) {
            return ['body' => $body, 'status' => $status, 'url' => $url];
        }
        $url = qaRequestUrl($base, $location);
        curl_setopt($curl, CURLOPT_URL, $url);
        if (in_array($status, [301, 302, 303], true)) {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
        }
    }
    throw new RuntimeException('Trop de redirections HTTPS.');
}
function token(array $page, string $actionPart): string
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $page['body']);
    $xp = new DOMXPath($dom);
    foreach ($xp->query('//form') as $form) {
        if (str_contains($form->getAttribute('action'), $actionPart)) {
            foreach ($xp->query('.//input[@name="_csrf_token"]', $form) as $input) {
                return $input->getAttribute('value');
            }
        }
    }
    throw new RuntimeException('Formulaire introuvable: ' . $actionPart);
}
function submit(string $session, string $pagePath, string $action, array $fields = []): array
{
    $page = http($session, $pagePath);
    $fields['_csrf_token'] = token($page, $action);
    return http($session, $action, $fields);
}
function mailPath(string $contains): string
{
    global $base, $ledger;
    foreach (array_reverse($ledger['mails']) as $mail) {
        if (preg_match('~https://[^\s]+' . preg_quote($contains, '~') . '[^\s]*~u', $mail['text'], $match)) {
            return qaMailPath($base, $match[0]);
        }
    }
    throw new RuntimeException('Lien mail absent');
}
function login(string $session, string $email, string $password): array
{
    return submit($session, '/connexion', '/connexion', [
        'email' => $email,
        'password' => $password,
        '_remember_me' => '1',
    ]);
}
function makeAccount(string $email, string $role = 'ROLE_ENSEIGNANT'): int
{
    global $db, $ledger;
    $db->insert('utilisateur', [
        'email' => $email,
        'prenom' => 'Vérification',
        'nom' => 'UniShare',
        'mot_de_passe_hash' => password_hash($ledger['password'], PASSWORD_DEFAULT),
        'role' => $role,
        'email_verifie_le' => gmdate('Y-m-d H:i:s'),
        'approuve_le' => gmdate('Y-m-d H:i:s'),
        'notifications_email' => 0,
    ]);
    return (int) $db->lastInsertId();
}
$mode = $argv[1] ?? 'report';
$failed = false;
$fixtureAttempted = false;
$fixturesStarted = false;
$demo = ['admin@sae501.fr', 'florian.seitz@sae501.fr', 'daniels.soares@sae501.fr'];
try {
    if (in_array($mode, ['account', 'all'], true)) {
        check(
            'Adresse de test initialement disponible',
            !$db->fetchOne('SELECT id FROM utilisateur WHERE email=?', [$recipient]),
        );
    }
    if (in_array($mode, ['prepare', 'all'], true)) {
        // Une réservation et son trajet doivent provenir du même instantané.
        $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $snapshot = $db->transactional(static function (\Doctrine\DBAL\Connection $db): array {
            $snapshot = [];
            foreach ($db->fetchFirstColumn('SHOW TABLES') as $table) {
                $rows = $db->fetchAllAssociative('SELECT * FROM `' . $table . '`');
                foreach ($rows as &$row) {
                    foreach ($row as &$value) {
                        if (is_resource($value)) {
                            $value = stream_get_contents($value);
                        }
                    }
                }
                unset($row, $value);
                $snapshot[$table] = $rows;
            }
            return $snapshot;
        });
        $backup = serialize($snapshot);
        check('Sauvegarde privée avant tests', file_put_contents($dir . '/before.bin', $backup) === strlen($backup));
        unset($backup);
        if ($mode === 'all') {
            $preserved = array_values(
                array_filter($snapshot['utilisateur'], static fn($row) => in_array($row['email'], $demo, true)),
            );
            check('Trois comptes démo sauvegardés avant nettoyage', count($preserved) === 3);
        }
        check('Transport SMTP réel', in_array($mailer->transport(), ['smtp', 'smtps'], true));
        check(
            'E-mail IUT de diagnostic accepté par SMTP',
            $mailer->send(
                $recipient,
                'UniShare : vérification de production',
                'Test demandé : connexion SMTP et modèle IUT. Les données de vérification seront supprimées après les essais.',
                $base . '/connexion',
                'Ouvrir UniShare',
            ),
        );
    }
    if (in_array($mode, ['account', 'all'], true)) {
        $ledger['password'] = bin2hex(random_bytes(18));
        saveLedger();
        $fixtureAttempted = true;
        try {
            $registration->register($recipient, 'Vérification', 'Production', 'QA-PRODUCTION', $ledger['password']);
        } finally {
            // Le secret aléatoire distingue le compte QA d’une inscription concurrente.
            $created = $db->fetchAssociative('SELECT id, mot_de_passe_hash FROM utilisateur WHERE email=?', [
                $recipient,
            ]);
            $fixturesStarted =
                $created !== false && password_verify($ledger['password'], $created['mot_de_passe_hash']);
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
            'password_confirmation' => $ledger['password'],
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
            str_contains(
                login('admin', 'qa-admin-20261117@example.invalid', $ledger['password'])['url'],
                '/calendrier',
            ),
        );
        $result = submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $id . '/approuver');
        check(
            'Approbation admin persistée',
            $db->fetchOne('SELECT approuve_le FROM utilisateur WHERE id=?', [$id]) !== null,
        );
        check(
            'Connexion enseignant HTTPS',
            str_contains(login('owner', $recipient, $ledger['password'])['url'], '/calendrier'),
        );
        $cookies = file($dir . '/owner.cookies');
        check(
            'Cookie Se souvenir de moi émis',
            (bool) array_filter($cookies, static fn($line) => str_contains($line, "\tREMEMBERME\t")),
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
                !str_starts_with(
                    parse_url($adminDenied['url'], PHP_URL_PATH),
                    parse_url($base, PHP_URL_PATH) . '/admin',
                ),
        );
        foreach (['/compte', '/calendrier', '/trajets', '/notifications'] as $path) {
            $page = http('owner', $path);
            check('Page enseignant ' . $path, $page['status'] === 200 && $page['url'] === $base . $path);
        }
        submit('owner', '/compte', '/compte/compatibilite', [
            'attente_max_aller' => '30',
            'attente_max_retour' => '90',
        ]);
        $tolerances = $db->fetchAssociative(
            'SELECT attente_max_aller, attente_max_retour FROM utilisateur WHERE id=?',
            [$id],
        );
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
            http('owner', '/compte/push/activer', ['_csrf_token' => 'invalid', 'subscription' => '{}'])['status'] ===
                403,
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
        foreach (
            ['/admin', '/admin/utilisateurs', '/admin/trajets', '/admin/notifications', '/admin/configuration']
            as $path
        ) {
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
        $presencePage = http('owner', '/calendrier');
        preg_match('/data-csrf="([^"]+)"/', $presencePage['body'], $presenceToken);
        check('Jeton de présence disponible en HTTPS', isset($presenceToken[1]));
        $presenceToken = html_entity_decode($presenceToken[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $position = ['latitude' => '48.81640', 'longitude' => '7.78680', 'accuracy' => '10', 'lieu' => 'iut'];
        $r = http('owner', '/compte/presence/confirmer', ['_csrf_token' => 'incorrect'] + $position);
        check('Présence : CSRF invalide refusé', $r['status'] === 403);
        $r = http(
            'owner',
            '/compte/presence/confirmer',
            ['_csrf_token' => $presenceToken, 'accuracy' => '101'] + $position,
        );
        check('Présence : position imprécise refusée', $r['status'] === 422);
        $r = http('owner', '/compte/presence/confirmer', ['_csrf_token' => $presenceToken] + $position);
        $signal = json_decode($r['body'], true);
        check(
            'Présence IUT : API HTTPS et lieu persisté',
            $r['status'] === 200 &&
                ($signal['lieu'] ?? '') === 'iut' &&
                $db->fetchOne('SELECT presence_lieu FROM utilisateur WHERE id=?', [$id]) === 'iut',
        );
        check('Présence : expiration à une heure', abs(strtotime($signal['until']) - time() - 3600) < 15);
        $r = http('owner', '/compte/presence/confirmer', [
            '_csrf_token' => $presenceToken,
            'latitude' => '48.5912264325338',
            'longitude' => '7.72610093327335',
            'accuracy' => '10',
            'lieu' => 'rotonde',
        ]);
        $signal = json_decode($r['body'], true);
        check(
            'Présence Rotonde : remplacement du lieu sans historique',
            $r['status'] === 200 &&
                ($signal['lieu'] ?? '') === 'rotonde' &&
                $db->fetchOne('SELECT presence_lieu FROM utilisateur WHERE id=?', [$id]) === 'rotonde',
        );
        $r = http('owner', '/compte/presence/retirer', ['_csrf_token' => $presenceToken]);
        $state = $db->fetchAssociative('SELECT presence_lieu, presence_iut_jusqua FROM utilisateur WHERE id=?', [$id]);
        check(
            'Présence : retrait immédiat des deux champs',
            $r['status'] === 200 && $state === ['presence_lieu' => null, 'presence_iut_jusqua' => null],
        );
        $db->update(
            'utilisateur',
            ['presence_lieu' => 'iut', 'presence_iut_jusqua' => gmdate('Y-m-d H:i:s', time() - 1)],
            ['id' => $id],
        );
        $application = new Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
        $application
            ->find('app:purge-presences')
            ->run(
                new Symfony\Component\Console\Input\ArrayInput([]),
                new Symfony\Component\Console\Output\BufferedOutput(),
            );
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
    }
    if ($mode === 'all') {
        $id = $ledger['owner'];
        $adeUrl = base64_decode($argv[4] ?? '', true) ?: '';
        check('Source ADE Unistra', parse_url($adeUrl, PHP_URL_HOST) === 'adecons.unistra.fr');
        $count = $calendar->sync($id, $adeUrl);
        check('Import ADE réel en production', $count > 0);
        check('Lien ADE chiffré et relisible', $calendar->link($id) === $adeUrl);
        $db->update(
            'calendrier_ade',
            ['derniere_tentative_le' => gmdate('Y-m-d H:i:s', time() - 1801)],
            ['utilisateur_id' => $id],
        );
        $orm->manager()->clear();
        $calendarSnapshot = $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE utilisateur_id=?', [$id]);
        check(
            'ADE : synchronisation du lien existant sans ressaisie',
            $calendar->syncExisting($calendarSnapshot) === 'reussi',
        );
        $syncCommand = new Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
        check(
            'ADE : commande planifiée disponible en simulation',
            $syncCommand
                ->find('app:sync-calendriers-ade')
                ->run(
                    new Symfony\Component\Console\Input\ArrayInput(['--dry-run' => true, '--limit' => '1']),
                    new Symfony\Component\Console\Output\BufferedOutput(),
                ) === 0,
        );
        $date = $db->fetchOne(
            'SELECT MIN(date_locale) FROM creneau_cours c JOIN calendrier_ade a ON a.id=c.calendrier_id WHERE a.utilisateur_id=? AND date_locale>CURDATE()',
            [$id],
        );
        check('Présence future issue du planning réel', is_string($date));
        foreach (['passenger', 'extra'] as $who) {
            $db->insert('calendrier_ade', [
                'utilisateur_id' => $ledger[$who],
                'url_ical_chiffree' => '',
                'statut_sync' => 'reussi',
            ]);
            $calendarId = (int) $db->lastInsertId();
            $db->insert('creneau_cours', [
                'calendrier_id' => $calendarId,
                'uid_ical' => 'production-qa',
                'identifiant_occurrence' => 'presence',
                'date_locale' => $date,
                'debut_utc' => $date . ' 08:00:00',
                'fin_utc' => $date . ' 16:00:00',
            ]);
        }
        $ledger['date'] = $date;
        saveLedger();
        $day = '/calendrier?date=' . $date;
        submit('owner', $day, '/trajets/proposer', [
            'date' => $date,
            'direction' => 'aller_retour',
            'departure' => '07:30',
            'return_time' => '17:30',
            'capacity' => '1',
        ]);
        $trip = (int) $db->fetchOne('SELECT id FROM trajet WHERE conducteur_id=? AND date_locale=? AND sens=?', [
            $id,
            $date,
            'aller',
        ]);
        check('Création du trajet par HTTPS', $trip > 0);
        $roundTrip = $db->fetchAssociative(
            'SELECT id, groupe_aller_retour FROM trajet WHERE conducteur_id=? AND date_locale=? AND sens=?',
            [$id, $date, 'retour'],
        );
        check(
            'Aller-retour : deux propositions liées en une publication',
            $roundTrip &&
                $roundTrip['groupe_aller_retour'] !== null &&
                $roundTrip['groupe_aller_retour'] ===
                    $db->fetchOne('SELECT groupe_aller_retour FROM trajet WHERE id=?', [$trip]),
        );
        check(
            'Connexion du passager',
            str_contains(
                login('passenger', 'qa-passenger-20261117@example.invalid', $ledger['password'])['url'],
                '/calendrier',
            ),
        );
        submit('passenger', $day, '/trajets/' . $trip . '/rejoindre');
        check(
            'Réservation et notification en base',
            (int) $db->fetchOne("SELECT COUNT(*) FROM reservation WHERE trajet_id=? AND statut='active'", [$trip]) ===
                1 && $notifications->countUnread($id) > 0,
        );
        check(
            'Réservation : courriel inscrit dans la file',
            (int) $db->fetchOne(
                "SELECT COUNT(*) FROM ride_mail_outbox m JOIN notification n ON n.id=m.notification_id
                 WHERE n.utilisateur_id=? AND n.type='reservation' AND m.etat='en_attente'",
                [$id],
            ) === 1,
        );
        $rides->changeReservation($ledger['passenger'], $trip, true);
        check(
            'Réservation sans doublon',
            (int) $db->fetchOne('SELECT COUNT(*) FROM reservation WHERE trajet_id=?', [$trip]) === 1,
        );
        $fullRejected = false;
        try {
            $rides->changeReservation($ledger['extra'], $trip, true);
        } catch (DomainException) {
            $fullRejected = true;
        }
        check('Dernière place protégée', $fullRejected);
        check(
            'Participants visibles pour le conducteur',
            str_contains(http('owner', '/trajets')['body'], 'Vérification UniShare'),
        );
        $teachers = $rides->presence($date, $id);
        $offers = $rides->offers($date, $id, $teachers);
        check('Compatibilités réelles calculées', count($teachers) > 0 && count($offers) > 0);
        check(
            'Aller-retour : réservation aller indépendante',
            (int) $db->fetchOne("SELECT COUNT(*) FROM reservation WHERE trajet_id=? AND statut='active'", [
                $roundTrip['id'],
            ]) === 0,
        );
        submit('passenger', $day, '/trajets/' . $trip . '/quitter');
        check(
            'Place libérée après départ',
            (int) $db->fetchOne("SELECT COUNT(*) FROM reservation WHERE trajet_id=? AND statut='active'", [$trip]) ===
                0,
        );
        submit('passenger', $day, '/trajets/' . $trip . '/rejoindre');
        submit('admin', '/admin/trajets/' . $trip, '/admin/trajets/' . $trip . '/modifier', [
            'date' => $date,
            'sens' => 'aller',
            'heure' => '07:45',
            'capacite' => '1',
        ]);
        check(
            'Modification administrative persistée',
            str_starts_with($db->fetchOne('SELECT heure_depart FROM trajet WHERE id=?', [$trip]), '07:45'),
        );
        submit('admin', '/admin/trajets/' . $trip, '/admin/trajets/' . $trip . '/annuler');
        check(
            'Annulation et information des participants',
            $db->fetchOne('SELECT statut FROM trajet WHERE id=?', [$trip]) === 'annule' &&
                (int) $db->fetchOne(
                    "SELECT COUNT(*) FROM notification WHERE utilisateur_id=? AND type='trajet_annule'",
                    [$ledger['passenger']],
                ) === 1,
        );
        submit('admin', '/admin/trajets/' . $trip, '/admin/trajets/' . $trip . '/supprimer');
        check('Suppression du trajet annulé', !$db->fetchOne('SELECT id FROM trajet WHERE id=?', [$trip]));
        check(
            'Aller-retour : retour conservé après annulation de l’aller',
            $db->fetchOne('SELECT statut FROM trajet WHERE id=?', [$roundTrip['id']]) === 'ouvert',
        );
        $smtpBeforeRideMails = $ledger['smtp_accepted'] ?? 0;
        $sent = $rideMails->run()['sent'];
        check(
            'Courriels de covoiturage envoyés par le worker après commit',
            $sent > 0 && ($ledger['smtp_accepted'] ?? 0) === $smtpBeforeRideMails + $sent,
        );
        submit('owner', '/notifications', '/notifications/tout-lire');
        check('Notifications marquées lues', $notifications->countUnread($id) === 0);
        submit('owner', '/notifications', '/notifications/vider');
        check('Historique personnel vidé', $notifications->listForUser($id) === []);
        $image = imagecreatetruecolor(16, 16);
        imagepng($image, $dir . '/photo.png');
        imagedestroy($image);
        submit('owner', '/compte', '/compte/modifier/photo', [
            'avatar' => new CURLFile($dir . '/photo.png', 'image/png', 'photo.png'),
        ]);
        check('Photo téléversée et servie', str_starts_with(http('owner', '/compte/photo/' . $id)['body'], "\x89PNG"));
        check(
            'Photo privée pour les visiteurs',
            str_contains(http('visitor', '/compte/photo/' . $id)['url'], '/connexion'),
        );
        submit('owner', '/compte', '/compte/modifier/supprimer-photo');
        check('Suppression de la photo', $profile->avatar($id) === null);
        $calendarPage = http('admin', '/admin/utilisateurs/' . $id . '/calendrier');
        check(
            'Consultation ADE réservée à l’admin',
            $calendarPage['status'] === 200 &&
                !str_contains($calendarPage['body'], $adeUrl) &&
                http('passenger', '/admin/utilisateurs/' . $id . '/calendrier')['status'] === 403,
        );
        submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $id . '/suspendre');
        check(
            'Suspension admin persistée',
            $db->fetchOne('SELECT suspendu_le FROM utilisateur WHERE id=?', [$id]) !== null,
        );
        check('Compte suspendu déconnecté', str_contains(http('owner', '/compte')['url'], '/connexion'));
        submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $id . '/reactiver');
        check('Réactivation admin', $db->fetchOne('SELECT suspendu_le FROM utilisateur WHERE id=?', [$id]) === null);
        login('owner', $recipient, $ledger['password']);
        submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $id . '/promouvoir');
        check('Promotion admin', $db->fetchOne('SELECT role FROM utilisateur WHERE id=?', [$id]) === 'ROLE_ADMIN');
        submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $id . '/retrograder');
        check(
            'Retour au rôle enseignant',
            $db->fetchOne('SELECT role FROM utilisateur WHERE id=?', [$id]) === 'ROLE_ENSEIGNANT',
        );
        submit('admin', '/admin/configuration', '/admin/configuration/reglages/general', [
            'platform_name' => 'UniShare',
        ]);
        check('Enregistrement des réglages', $settings->text('platform_name') === 'UniShare');
        check('Réinitialisation envoyée par SMTP', $reset->requestForEmail($recipient));
        $path = mailPath('/reset-mot-de-passe/');
        $newPassword = bin2hex(random_bytes(18));
        submit('reset', $path, $path, ['password' => $newPassword, 'password_confirmation' => $newPassword]);
        check(
            'Nouveau mot de passe après lien e-mail',
            str_contains(login('owner', $recipient, $newPassword)['url'], '/calendrier'),
        );
        check('Lien de réinitialisation à usage unique', !$reset->reset(basename($path), $ledger['password']));
        $nextPassword = bin2hex(random_bytes(18));
        submit('owner', '/compte', '/compte/modifier/mot-de-passe', [
            'current_password' => $newPassword,
            'password' => $nextPassword,
            'password_confirmation' => $nextPassword,
        ]);
        check(
            'Changement du mot de passe via Mon compte',
            str_contains(login('owner', $recipient, $nextPassword)['url'], '/calendrier'),
        );
        submit('owner', '/compte', '/compte/modifier/supprimer-calendrier');
        check(
            'Suppression complète du planning',
            $calendar->link($id) === '' &&
                !(int) $db->fetchOne('SELECT COUNT(*) FROM calendrier_ade WHERE utilisateur_id=?', [$id]),
        );
        $db->update(
            'utilisateur',
            ['email' => 'qa-owner-20261117@example.invalid', 'notifications_email' => 0],
            ['id' => $id],
        );
        $profile->requestEmail($ledger['passenger'], $ledger['password'], $recipient);
        $path = mailPath('/compte/confirmer-email/');
        check(
            'Ancienne adresse active avant confirmation',
            $db->fetchOne('SELECT email FROM utilisateur WHERE id=?', [$ledger['passenger']]) ===
                'qa-passenger-20261117@example.invalid',
        );
        $profile->confirmEmail($ledger['extra'], basename($path));
        check(
            'Confirmation e-mail liée au titulaire',
            $db->fetchOne('SELECT email FROM utilisateur WHERE id=?', [$ledger['passenger']]) ===
                'qa-passenger-20261117@example.invalid',
        );
        submit('passenger', $path, $path);
        check(
            'Changement e-mail confirmé par HTTPS',
            $db->fetchOne('SELECT email FROM utilisateur WHERE id=?', [$ledger['passenger']]) === $recipient,
        );
        submit('admin', '/admin/utilisateurs', '/admin/utilisateurs/' . $ledger['extra'] . '/anonymiser');
        check(
            'Suppression utilisateur par anonymisation',
            $db->fetchOne('SELECT anonymise_le FROM utilisateur WHERE id=?', [$ledger['extra']]) !== null,
        );
        submit('admin', '/admin/notifications', '/admin/notifications/nettoyer');
        check(
            'Nettoyage administratif des notifications',
            (int) $db->fetchOne('SELECT COUNT(*) FROM notification') === 0,
        );
        check(
            'Messages capturés réellement acceptés par SMTP',
            ($ledger['smtp_accepted'] ?? 0) === count($ledger['mails']),
        );
        $ledger['flows_completed'] = true;
    }
    if (in_array($mode, ['report', 'all'], true)) {
        echo json_encode(
            ['checks' => $ledger['checks'], 'mails_generated' => count($ledger['mails'])],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
        ) . "\n";
    }
    saveLedger();
} catch (Throwable $error) {
    saveLedger();
    echo 'ERROR ' . get_class($error) . "\n";
    $failed = true;
    // Aucune restauration n'est nécessaire avant la première écriture.
    if (!$fixtureAttempted && is_file($dir . '/before.bin')) {
        unlink($dir . '/before.bin');
    }
}
if ($mode === 'all' && $fixturesStarted) {
    try {
        $db->transactional(function () use ($db, $demo, $preserved, $snapshot): void {
            foreach (
                [
                    'push_outbox',
                    'ride_mail_outbox',
                    'push_subscription',
                    'notification',
                    'reservation',
                    'trajet',
                    'creneau_cours',
                    'calendrier_ade',
                    'changement_email',
                    'changement_email_envoi',
                    'jeton_finalisation',
                    'jeton_compte',
                ]
                as $table
            ) {
                $db->executeStatement('DELETE FROM `' . $table . '`');
            }
            $db->executeStatement('DELETE FROM utilisateur WHERE email NOT IN (?,?,?)', $demo);
            foreach ($preserved as $row) {
                $id = $row['id'];
                unset($row['id']);
                $row['presence_iut_jusqua'] = null;
                $row['presence_lieu'] = null;
                $row['notifications_push'] = 0;
                $db->update('utilisateur', $row, ['id' => $id]);
            }
            $db->executeStatement('DELETE FROM parametre');
            foreach ($snapshot['parametre'] as $row) {
                $db->insert('parametre', $row);
            }
        });
        check(
            'Remise à zéro : uniquement les trois comptes démo',
            (int) $db->fetchOne('SELECT COUNT(*) FROM utilisateur') === 3,
        );
        foreach (
            [
                'push_outbox',
                'ride_mail_outbox',
                'push_subscription',
                'notification',
                'reservation',
                'trajet',
                'creneau_cours',
                'calendrier_ade',
                'changement_email',
                'changement_email_envoi',
                'jeton_finalisation',
                'jeton_compte',
            ]
            as $table
        ) {
            check('Base vide : ' . $table, (int) $db->fetchOne('SELECT COUNT(*) FROM `' . $table . '`') === 0);
        }
        foreach ($demo as $email) {
            $password = filter_var(envValue('DEMO_USE_LOCAL_PASSWORD'), FILTER_VALIDATE_BOOLEAN)
                ? 'demo1234'
                : ($email === 'admin@sae501.fr'
                    ? envValue('DEMO_ADMIN_PASSWORD')
                    : envValue('DEMO_ACCOUNT_PASSWORD'));
            check(
                'Connexion compte démo ' . $email,
                str_contains(login('demo-' . md5($email), $email, $password)['url'], '/calendrier'),
            );
        }
        file_put_contents(
            $dir . '/report.json',
            json_encode(
                [
                    'success' => !$failed,
                    'flows_completed' => $ledger['flows_completed'] ?? false,
                    'checks' => $ledger['checks'],
                    'smtp_accepted' => $ledger['smtp_accepted'] ?? 0,
                ],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
            ),
        );
        foreach (glob($dir . '/*.cookies') as $file) {
            unlink($file);
        }
        if (is_file($dir . '/photo.png')) {
            unlink($dir . '/photo.png');
        }
        if (is_file($ledgerPath)) {
            unlink($ledgerPath);
        }
    } catch (Throwable $error) {
        echo 'RESET ERROR ' . get_class($error) . "\n";
        $failed = true;
    }
}
echo 'QA_RESULT ' .
    json_encode(
        [
            'success' => !$failed,
            'flows_completed' => $ledger['flows_completed'] ?? false,
            'checks' => count($ledger['checks']),
            'failed' => array_keys(array_filter($ledger['checks'], static fn($value) => !$value)),
        ],
        JSON_UNESCAPED_UNICODE,
    ) .
    "\n";
exit($failed ? 1 : 0);
