<?php

if (PHP_SAPI !== 'cli' || !defined('UNISHARE_QA_VERIFIED')) {
    http_response_code(404);
    exit(2);
}

$id = $ledger['owner'];
$adeUrl = base64_decode($argv[4] ?? '', true) ?: '';
check('Source ADE Unistra', parse_url($adeUrl, PHP_URL_HOST) === 'adecons.unistra.fr');
$count = $calendar->sync($id, $adeUrl);
check('Import ADE réel en production', $count > 0);
check('Lien ADE chiffré et relisible', $calendar->link($id) === $adeUrl);
$db->update(
    'calendrier_ade',
    ['derniere_tentative_le' => gmdate('Y-m-d H:i:s', time() - 86401)],
    ['utilisateur_id' => $id],
);
$orm->manager()->clear();
$calendarSnapshot = $db->fetchAssociative('SELECT * FROM calendrier_ade WHERE utilisateur_id=?', [$id]);
check('ADE : synchronisation du lien existant sans ressaisie', $calendar->syncExisting($calendarSnapshot) === 'reussi');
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
    (int) $db->fetchOne("SELECT COUNT(*) FROM reservation WHERE trajet_id=? AND statut='active'", [$trip]) === 1 &&
        $notifications->countUnread($id) > 0,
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
    (int) $db->fetchOne("SELECT COUNT(*) FROM reservation WHERE trajet_id=? AND statut='active'", [$trip]) === 0,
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
        (int) $db->fetchOne("SELECT COUNT(*) FROM notification WHERE utilisateur_id=? AND type='trajet_annule'", [
            $ledger['passenger'],
        ]) === 1,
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
check('Photo privée pour les visiteurs', str_contains(http('visitor', '/compte/photo/' . $id)['url'], '/connexion'));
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
check('Suspension admin persistée', $db->fetchOne('SELECT suspendu_le FROM utilisateur WHERE id=?', [$id]) !== null);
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
$db->update('utilisateur', ['email' => 'qa-owner-20261117@example.invalid', 'notifications_email' => 0], ['id' => $id]);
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
check('Nettoyage administratif des notifications', (int) $db->fetchOne('SELECT COUNT(*) FROM notification') === 0);
check('Messages capturés réellement acceptés par SMTP', ($ledger['smtp_accepted'] ?? 0) === count($ledger['mails']));
$ledger['flows_completed'] = true;
