<?php

namespace App\Tests\Functional\Command;

use App\Command\SeedDemoCommand;
use App\Command\SeedUsersCommand;
use App\Kernel;
use App\Service\Admin\AdminDashboardService;
use App\Service\Admin\AdminData;
use App\Service\Covoiturage\RideService;
use App\Service\Covoiturage\RideStatistics;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedDemoCommandTest extends TestCase
{
    public function testExistingExamplesKeepTheirReservationsWhenCapacitiesVary(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $db = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            foreach (['florian.seitz@sae501.fr', 'daniels.soares@sae501.fr', 'admin@sae501.fr'] as $email) {
                $db->executeStatement(
                    "INSERT INTO utilisateur (email, prenom, nom, mot_de_passe_hash, role, cree_le)
                     VALUES (?, 'Test', 'Exemples', 'unused', 'ROLE_ENSEIGNANT', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id = id",
                    [$email],
                );
            }
            $demo = $db->fetchOne('SELECT id FROM utilisateur WHERE email = ?', ['florian.seitz@sae501.fr']);
            $tokenHash = bin2hex(random_bytes(32));
            $db->insert('changement_email_envoi', [
                'utilisateur_id' => $demo,
                'nouvelle_adresse' => 'demo-change@example.invalid',
                'jeton_hash' => $tokenHash,
                'expire_le' => '2099-01-01 00:00:00',
            ]);
            $tester = new CommandTester(new SeedDemoCommand($db));
            self::assertSame(0, $tester->execute(['--reset' => true]));
            self::assertFalse(
                $db->fetchOne('SELECT jeton_hash FROM changement_email_envoi WHERE jeton_hash = ?', [$tokenHash]),
            );
            $ids = json_decode($db->fetchOne("SELECT valeur FROM parametre WHERE cle = 'demo_trajets'"), true);
            self::assertSame(
                [3, 2, 4, 1],
                array_map(
                    fn($id) => (int) $db->fetchOne('SELECT capacite FROM trajet WHERE id = ?', [$id]),
                    array_slice($ids, 0, 4),
                ),
            );
            $db->update('trajet', ['capacite' => 3], ['id' => $ids[3]]);
            foreach ([1, 2] as $index) {
                $db->insert('utilisateur', [
                    'email' => bin2hex(random_bytes(8)) . '@example.invalid',
                    'prenom' => 'Test',
                    'nom' => 'Passager',
                    'mot_de_passe_hash' => 'unused',
                    'role' => 'ROLE_ENSEIGNANT',
                    'cree_le' => gmdate('Y-m-d H:i:s'),
                ]);
                $db->insert('reservation', [
                    'trajet_id' => $ids[3],
                    'passager_id' => (int) $db->lastInsertId(),
                    'statut' => 'active',
                    'reserve_le' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            self::assertSame(0, $tester->execute([]));
            self::assertSame(3, (int) $db->fetchOne('SELECT capacite FROM trajet WHERE id = ?', [$ids[3]]));
            self::assertSame(
                2,
                (int) $db->fetchOne("SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut = 'active'", [
                    $ids[3],
                ]),
            );
            self::assertSame(
                $ids,
                json_decode($db->fetchOne("SELECT valeur FROM parametre WHERE cle = 'demo_trajets'"), true),
            );
        } finally {
            $db->rollBack();
            $kernel->shutdown();
        }
    }

    public function testClearRemovesOnlyMarkedFixturesAndPreservesRealImports(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $db = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $db->insert('utilisateur', [
                'prenom' => 'Test',
                'nom' => 'Exemples',
                'email' => bin2hex(random_bytes(8)) . '@example.invalid',
                'mot_de_passe_hash' => 'unused',
                'role' => 'ROLE_ENSEIGNANT',
                'cree_le' => gmdate('Y-m-d H:i:s'),
            ]);
            $user = (int) $db->lastInsertId();
            $tokenHash = bin2hex(random_bytes(32));
            $db->insert('changement_email_envoi', [
                'utilisateur_id' => $user,
                'nouvelle_adresse' => 'real-change@example.invalid',
                'jeton_hash' => $tokenHash,
                'expire_le' => '2099-01-01 00:00:00',
            ]);
            $db->insert('calendrier_ade', [
                'utilisateur_id' => $user,
                'url_ical_chiffree' => 'real-encrypted-link',
                'statut_sync' => 'reussi',
            ]);
            $calendar = (int) $db->lastInsertId();
            foreach (['unishare-demo-test', 'real-import-hash'] as $uid) {
                $db->insert('creneau_cours', [
                    'calendrier_id' => $calendar,
                    'uid_ical' => $uid,
                    'identifiant_occurrence' => 'test',
                    'date_locale' => '2026-11-17',
                    'debut_utc' => '2026-11-17 08:00:00',
                    'fin_utc' => '2026-11-17 09:00:00',
                ]);
            }
            $tripIds = [];
            foreach ([1, 2] as $index) {
                $db->insert('trajet', [
                    'conducteur_id' => $user,
                    'date_locale' => '2026-11-17',
                    'sens' => $index === 1 ? 'aller' : 'retour',
                    'heure_depart' => '07:30:00',
                    'capacite' => 3,
                    'statut' => 'ouvert',
                ]);
                $tripIds[] = (int) $db->lastInsertId();
            }
            $db->executeStatement(
                'INSERT INTO parametre (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)',
                ['demo_trajets', json_encode([$tripIds[0]])],
            );
            $tester = new CommandTester(new SeedDemoCommand($db));
            self::assertSame(0, $tester->execute(['--clear' => true]));
            self::assertFalse($db->fetchOne('SELECT id FROM trajet WHERE id = ?', [$tripIds[0]]));
            self::assertNotFalse($db->fetchOne('SELECT id FROM trajet WHERE id = ?', [$tripIds[1]]));
            self::assertSame(
                ['real-import-hash'],
                $db->fetchFirstColumn('SELECT uid_ical FROM creneau_cours WHERE calendrier_id = ?', [$calendar]),
            );
            self::assertSame(
                'real-encrypted-link',
                $db->fetchOne('SELECT url_ical_chiffree FROM calendrier_ade WHERE id = ?', [$calendar]),
            );
            self::assertNotFalse($db->fetchOne('SELECT id FROM utilisateur WHERE id = ?', [$user]));
            self::assertSame(
                $tokenHash,
                $db->fetchOne('SELECT jeton_hash FROM changement_email_envoi WHERE jeton_hash = ?', [$tokenHash]),
            );
        } finally {
            $db->rollBack();
            $kernel->shutdown();
        }
    }

    public function testPresentationToggleSuspendsOnlyDemoTeachersAndKeepsRealAde(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $db = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $seed = new CommandTester(new SeedUsersCommand($db, 'test', '', ''));
            self::assertSame(Command::SUCCESS, $seed->execute([]));
            $teacherId = $db->fetchOne('SELECT id FROM utilisateur WHERE email = ?', ['florian.seitz@sae501.fr']);
            $db->executeStatement(
                "INSERT INTO calendrier_ade (utilisateur_id, url_ical_chiffree, statut_sync)
                 VALUES (?, 'real-ade-link', 'reussi') ON DUPLICATE KEY UPDATE url_ical_chiffree = VALUES(url_ical_chiffree)",
                [$teacherId],
            );
            $blocked = new CommandTester(new SeedDemoCommand($db, 'prod'));
            self::assertSame(Command::FAILURE, $blocked->execute(['--toggle-accounts' => true]));
            $toggle = new CommandTester(new SeedDemoCommand($db, 'prod', true));
            self::assertSame(Command::SUCCESS, $toggle->execute(['--toggle-accounts' => true]));
            self::assertSame(
                0,
                (int) $db->fetchOne(
                    "SELECT COUNT(*) FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id
                 WHERE a.utilisateur_id = ? AND c.uid_ical LIKE 'unishare-demo-%'",
                    [$teacherId],
                ),
            );

            $services = $kernel->getContainer()->get('test.service_container');
            $rides = $services->get(RideService::class);
            $dashboard = $services->get(AdminDashboardService::class);
            $examplesOn = $dashboard->dashboard();
            $daniels = (int) $db->fetchOne('SELECT id FROM utilisateur WHERE email = ?', ['daniels.soares@sae501.fr']);
            $ids = json_decode($db->fetchOne("SELECT valeur FROM parametre WHERE cle = 'demo_trajets'"), true);
            self::assertCount(22, $ids);
            $extraProfiles = static fn(): array => $db->fetchFirstColumn(
                "SELECT suspendu_le FROM utilisateur WHERE email LIKE '%@demo.unishare.invalid'
                 AND role = 'ROLE_ENSEIGNANT' AND notifications_email = 0 ORDER BY email",
            );
            self::assertSame(array_fill(0, 5, null), $extraProfiles());
            self::assertSame(Command::SUCCESS, $toggle->execute(['--toggle-accounts' => true]));
            self::assertSame(
                $ids,
                json_decode($db->fetchOne("SELECT valeur FROM parametre WHERE cle = 'demo_trajets'"), true),
            );
            self::assertSame(
                ['invitee', 'invitee'],
                $db->fetchFirstColumn('SELECT statut FROM reservation WHERE trajet_id IN (?, ?) AND statut = ?', [
                    $ids[4],
                    $ids[5],
                    'invitee',
                ]),
            );
            self::assertSame(
                'refusee',
                $db->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ? AND passager_id = ?', [
                    $ids[6],
                    $daniels,
                ]),
            );
            $date = $db->fetchOne('SELECT date_locale FROM trajet WHERE id = ?', [$ids[1]]);
            self::assertTrue($rides->changeReservation($daniels, $ids[1], true, 'Test de la réservation'));
            self::assertTrue($rides->edit($ids[1], $date, 'aller', '07:55', 2, (int) $teacherId));
            $marked = $db->fetchFirstColumn("SELECT valeur FROM parametre WHERE LEFT(cle, 18) = 'demo_notification_'");
            self::assertGreaterThanOrEqual(10, count($marked));
            $db->insert('notification', [
                'utilisateur_id' => $daniels,
                'type' => 'reservation',
                'contenu' => 'Notification réelle, hors démonstration',
                'cree_le' => gmdate('Y-m-d H:i:s'),
            ]);
            $realNotification = (int) $db->lastInsertId();
            $dates = $rides->now();
            $currentReport = $services
                ->get(RideStatistics::class)
                ->report($dates->modify('first day of last month'), $dates, $daniels, true);
            self::assertGreaterThanOrEqual(2, $currentReport['personalMonth']['rides']);
            self::assertNotEmpty($currentReport['history']);

            self::assertSame(Command::SUCCESS, $toggle->execute(['--toggle-accounts' => true, '--clear' => true]));
            foreach ($marked as $id) {
                self::assertFalse($db->fetchOne('SELECT id FROM notification WHERE id = ?', [$id]));
            }
            self::assertNotFalse($db->fetchOne('SELECT id FROM notification WHERE id = ?', [$realNotification]));
            foreach ($ids as $id) {
                self::assertFalse($db->fetchOne('SELECT id FROM trajet WHERE id = ?', [$id]));
                self::assertFalse($db->fetchOne('SELECT id FROM reservation WHERE trajet_id = ?', [$id]));
            }
            $getStatuses = static fn(): array => $db->fetchAllKeyValue(
                "SELECT email, suspendu_le FROM utilisateur WHERE email IN ('admin@sae501.fr', 'florian.seitz@sae501.fr', 'daniels.soares@sae501.fr') ORDER BY email",
            );
            $status = $getStatuses();
            self::assertCount(3, $status);
            self::assertNull($status['admin@sae501.fr']);
            self::assertCount(5, array_filter($extraProfiles()));
            $examplesOff = $dashboard->dashboard();
            $users = $services->get(AdminData::class);
            $teacherEmail = 'florian.seitz@sae501.fr';
            self::assertSame([], $users->users($teacherEmail, '', 1)['rows']);
            self::assertCount(1, $users->users($teacherEmail, 'suspendu', 1, true)['rows']);
            self::assertCount(1, $users->users('admin@sae501.fr', 'actif', 1)['rows']);
            self::assertSame([], $users->users('admin@sae501.fr', '', 1, true)['rows']);
            self::assertSame((int) $examplesOff['comptes_total'] + 7, (int) $examplesOn['comptes_total']);
            self::assertSame((int) $examplesOff['comptes_actifs'] + 7, (int) $examplesOn['comptes_actifs']);
            self::assertGreaterThanOrEqual(1, (int) $examplesOff['comptes_actifs']);
            self::assertSame((int) $examplesOn['comptes_suspendus'], (int) $examplesOff['comptes_suspendus']);
            self::assertNotNull($status['florian.seitz@sae501.fr']);
            self::assertNotNull($status['daniels.soares@sae501.fr']);
            self::assertSame(
                'real-ade-link',
                $db->fetchOne('SELECT url_ical_chiffree FROM calendrier_ade WHERE utilisateur_id = ?', [$teacherId]),
            );

            $local = new CommandTester(new SeedDemoCommand($db, 'dev'));
            self::assertSame(Command::SUCCESS, $local->execute(['--toggle-accounts' => true]));
            self::assertSame([null, null, null], array_values($getStatuses()));
            self::assertSame(array_fill(0, 5, null), $extraProfiles());
            self::assertCount(1, $users->users($teacherEmail, 'actif', 1)['rows']);
        } finally {
            $db->rollBack();
            $kernel->shutdown();
        }
    }
}
