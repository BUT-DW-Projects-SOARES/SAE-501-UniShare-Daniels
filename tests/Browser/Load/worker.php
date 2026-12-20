<?php

use App\Security\User;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Persistence\OrmStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== 'verify') {
    exit(1);
}
require dirname(__DIR__) . '/database.php';

$rides = new RideService(
    new OrmStore($kernel->getContainer()->get('doctrine')),
    $kernel->getContainer()->get('test.service_container')->get(NotificationService::class),
);
$operation = $argv[2];
if ($operation === 'session') {
    $teacher = $db->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$argv[3]]);
    $client = new KernelBrowser($kernel);
    $client->loginUser(
        new User(
            (int) $teacher['id'],
            $teacher['email'],
            'Camille Test',
            $teacher['role'],
            $teacher['mot_de_passe_hash'],
        ),
    );
    $cookie = $client->getCookieJar()->get('UNISHARESESSID');
    echo $cookie->getName() . '=' . $cookie->getValue();
    exit();
}
if ($operation === 'trip') {
    echo $rides->propose((int) $argv[3], $argv[4], 'aller', '07:15', 1);
    exit();
}
if ($operation === 'check') {
    $bookings = $db->fetchFirstColumn("SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active'", [
        $argv[3],
    ]);
    exit(array_map('intval', $bookings) === [(int) $argv[4]] ? 0 : 1);
}
if ($operation === 'reserve') {
    fwrite(STDOUT, "ready\n");
    stream_set_timeout(STDIN, 30);
    if (fgets(STDIN) !== "go\n") {
        exit(1);
    }
    try {
        exit($rides->changeReservation((int) $argv[3], (int) $argv[4], true) ? 0 : 1);
    } catch (DomainException $error) {
        exit($error->getMessage() === 'Toutes les places sont réservées.' ? 2 : 1);
    }
}
if ($operation !== 'prepare') {
    exit(1);
}

$day = new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Paris'));
$date = $day->format('Y-m-d');
$users = [];
$hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
$now = gmdate('Y-m-d H:i:s');
for ($i = 0; $i < 80; ++$i) {
    $db->insert('utilisateur', [
        'email' => "charge$i@example.invalid",
        'prenom' => 'Camille',
        'nom' => 'Test',
        'mot_de_passe_hash' => $hash,
        'role' => 'ROLE_ENSEIGNANT',
        'email_verifie_le' => $now,
        'approuve_le' => $now,
        'cree_le' => $now,
        'notifications_email' => 0,
    ]);
    $users[] = $teacher = (int) $db->lastInsertId();
    if ($i >= 40) {
        continue;
    }
    $db->insert('calendrier_ade', [
        'utilisateur_id' => $teacher,
        'url_ical_chiffree' => 'fixture',
        'statut_sync' => 'reussi',
    ]);
    $calendar = (int) $db->lastInsertId();
    foreach ([[8, 12], [14, 16]] as [$start, $end]) {
        $db->insert('creneau_cours', [
            'calendrier_id' => $calendar,
            'uid_ical' => "charge-$teacher-$start",
            'identifiant_occurrence' => 'once',
            'date_locale' => $date,
            'debut_utc' => gmdate('Y-m-d H:i:s', $day->setTime($start, 0)->getTimestamp()),
            'fin_utc' => gmdate('Y-m-d H:i:s', $day->setTime($end, 0)->getTimestamp()),
        ]);
    }
}
for ($i = 0; $i < 8; ++$i) {
    $trip = $rides->propose($users[$i], $date, 'aller', '07:15', 2);
    if (!$rides->changeReservation($users[8 + $i], $trip, true)) {
        exit(1);
    }
}
echo json_encode(compact('users', 'date'), JSON_THROW_ON_ERROR);
