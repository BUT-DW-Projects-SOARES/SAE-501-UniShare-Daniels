<?php

namespace App\Tests\Functional\Command;

use App\Command\SeedDemoCommand;
use App\Command\SeedUsersCommand;
use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedDemoCommandTest extends TestCase
{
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

            self::assertSame(Command::SUCCESS, $toggle->execute(['--toggle-accounts' => true, '--clear' => true]));
            $getStatuses = static fn(): array => $db->fetchAllKeyValue(
                "SELECT email, suspendu_le FROM utilisateur WHERE email IN ('admin@sae501.fr', 'florian.seitz@sae501.fr', 'daniels.soares@sae501.fr') ORDER BY email",
            );
            $status = $getStatuses();
            self::assertCount(3, $status);
            self::assertNull($status['admin@sae501.fr']);
            self::assertNotNull($status['florian.seitz@sae501.fr']);
            self::assertNotNull($status['daniels.soares@sae501.fr']);
            self::assertSame(
                'real-ade-link',
                $db->fetchOne('SELECT url_ical_chiffree FROM calendrier_ade WHERE utilisateur_id = ?', [$teacherId]),
            );

            $local = new CommandTester(new SeedDemoCommand($db, 'dev'));
            self::assertSame(Command::SUCCESS, $local->execute(['--toggle-accounts' => true]));
            self::assertSame([null, null, null], array_values($getStatuses()));
        } finally {
            $db->rollBack();
            $kernel->shutdown();
        }
    }
}
