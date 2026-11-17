<?php

namespace App\Tests\Functional\Command;

use App\Command\SeedDemoCommand;
use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedDemoCommandTest extends TestCase
{
    public function testClearRemovesOnlyMarkedFixturesAndPreservesRealImports(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $db = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $db->insert('utilisateur', ['prenom' => 'Test', 'nom' => 'Exemples', 'email' => bin2hex(random_bytes(8)).'@example.invalid', 'mot_de_passe_hash' => 'unused', 'role' => 'ROLE_ENSEIGNANT', 'cree_le' => gmdate('Y-m-d H:i:s')]);
            $user = (int) $db->lastInsertId();
            $db->insert('calendrier_ade', ['utilisateur_id' => $user, 'url_ical_chiffree' => 'real-encrypted-link', 'statut_sync' => 'reussi']);
            $calendar = (int) $db->lastInsertId();
            foreach (['unishare-demo-test', 'real-import-hash'] as $uid) {
                $db->insert('creneau_cours', ['calendrier_id' => $calendar, 'uid_ical' => $uid, 'identifiant_occurrence' => 'test', 'date_locale' => '2026-11-17', 'debut_utc' => '2026-11-17 08:00:00', 'fin_utc' => '2026-11-17 09:00:00']);
            }
            $tripIds = [];
            foreach ([1, 2] as $index) {
                $db->insert('trajet', ['conducteur_id' => $user, 'date_locale' => '2026-11-17', 'sens' => $index === 1 ? 'aller' : 'retour', 'heure_depart' => '07:30:00', 'capacite' => 3, 'statut' => 'ouvert']);
                $tripIds[] = (int) $db->lastInsertId();
            }
            $db->executeStatement('INSERT INTO parametre (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)', ['demo_trajets', json_encode([$tripIds[0]])]);
            $tester = new CommandTester(new SeedDemoCommand($db));
            self::assertSame(0, $tester->execute(['--clear' => true]));
            self::assertFalse($db->fetchOne('SELECT id FROM trajet WHERE id = ?', [$tripIds[0]]));
            self::assertNotFalse($db->fetchOne('SELECT id FROM trajet WHERE id = ?', [$tripIds[1]]));
            self::assertSame(['real-import-hash'], $db->fetchFirstColumn('SELECT uid_ical FROM creneau_cours WHERE calendrier_id = ?', [$calendar]));
            self::assertSame('real-encrypted-link', $db->fetchOne('SELECT url_ical_chiffree FROM calendrier_ade WHERE id = ?', [$calendar]));
            self::assertNotFalse($db->fetchOne('SELECT id FROM utilisateur WHERE id = ?', [$user]));
        } finally {
            $db->rollBack();
            $kernel->shutdown();
        }
    }
}
