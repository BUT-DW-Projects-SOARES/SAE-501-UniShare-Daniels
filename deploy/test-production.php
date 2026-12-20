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
define('UNISHARE_QA_VERIFIED', true);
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
require __DIR__ . '/production-qa-http.php';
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
        require __DIR__ . '/production-qa-account.php';
    }
    if ($mode === 'all') {
        require __DIR__ . '/production-qa-rides.php';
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
