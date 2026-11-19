<?php

namespace App\Tests\Functional\Presence;

use App\Command\PurgePresenceCommand;
use App\Security\User;
use App\Service\Admin\AdminUserService;
use App\Service\Presence\IutPresence;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PresenceTest extends WebTestCase
{
    private Connection $db;
    private array $ids = [];

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->ids as $id) {
                $this->db->delete('utilisateur', ['id' => $id]);
            }
        }
        parent::tearDown();
    }

    public function testCalendarKeepsAdeWithoutOfferingOrAcceptingGpsSignals(): void
    {
        $client = self::createClient();
        $owner = $this->account();
        $client->loginUser($owner);
        $client->request('GET', '/calendrier');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#presence');
        self::assertSelectorNotExists('[data-iut-presence]');

        $client->request('POST', '/compte/presence/confirmer');
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->expiry($owner));
    }

    public function testAllInactiveAccountStatesRefuseMutationAndDisappearFromCurrentSignals(): void
    {
        self::createClient();
        $owner = $this->account();
        $service = self::getContainer()->get(IutPresence::class);
        $service->confirm($owner->getId(), 48.8164, 7.7868, 5);
        $original = $this->expiry($owner);
        $now = gmdate('Y-m-d H:i:s');
        $active = ['email_verifie_le' => $now, 'approuve_le' => $now, 'suspendu_le' => null, 'anonymise_le' => null];
        foreach (
            [
                ['email_verifie_le' => null, 'approuve_le' => null],
                ['approuve_le' => null],
                ['suspendu_le' => $now],
                ['anonymise_le' => $now],
            ]
            as $flags
        ) {
            $this->db->update('utilisateur', array_replace($active, $flags), ['id' => $owner->getId()]);
            self::assertArrayNotHasKey($owner->getId(), $service->current());
            foreach (['confirmer', 'retirer'] as $action) {
                try {
                    if ($action === 'confirmer') {
                        $service->confirm($owner->getId(), 48.8164, 7.7868, 5);
                    } else {
                        $service->revoke($owner->getId());
                    }
                    self::fail('Un compte inactif ne peut pas modifier un signalement.');
                } catch (\DomainException $error) {
                    self::assertStringContainsString('compte', $error->getMessage());
                }
                self::assertSame($original, $this->expiry($owner));
            }
        }
    }

    public function testPurgeAndAnonymisationClearPresence(): void
    {
        self::createClient();
        $owner = $this->account();
        $admin = $this->account('ROLE_ADMIN');
        $other = $this->account();
        $service = self::getContainer()->get(IutPresence::class);
        $service->confirm($owner->getId(), 48.5912264325338, 7.72610093327335, 5, 'rotonde');
        $service->confirm($other->getId(), 48.5912264325338, 7.72610093327335, 5, 'rotonde');
        $this->db->update(
            'utilisateur',
            ['presence_iut_jusqua' => gmdate('Y-m-d H:i:s', time() - 1)],
            ['id' => $owner->getId()],
        );
        $tester = new CommandTester(new PurgePresenceCommand($this->db));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertNotNull($this->expiry($owner));
        self::assertSame(0, $tester->execute([]));
        self::assertNull($this->expiry($owner));
        self::assertNull($this->lieu($owner));
        self::assertNotNull($this->expiry($other));
        self::assertSame('rotonde', $this->lieu($other));
        self::getContainer()->get(AdminUserService::class)->changeUser($admin->getId(), $other->getId(), 'anonymiser');
        self::assertNull($this->expiry($other));
        self::assertNull($this->lieu($other));
    }

    public function testThreeDemoAccountsCanSignalAndResetRemovesTheirPresence(): void
    {
        self::createClient();
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT DATABASE()'));
        $this->db->beginTransaction();
        try {
            $service = self::getContainer()->get(IutPresence::class);
            foreach (['florian.seitz@sae501.fr', 'daniels.soares@sae501.fr', 'admin@sae501.fr'] as $email) {
                $this->db->executeStatement(
                    "INSERT INTO utilisateur (email, prenom, nom, mot_de_passe_hash, role, email_verifie_le, approuve_le, cree_le)
                    VALUES (?, 'Test', 'Démo', 'unused', 'ROLE_ENSEIGNANT', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())
                    ON DUPLICATE KEY UPDATE email_verifie_le = UTC_TIMESTAMP(), approuve_le = UTC_TIMESTAMP(), suspendu_le = NULL, anonymise_le = NULL",
                    [$email],
                );
                $id = (int) $this->db->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$email]);
                $service->confirm($id, 48.5912264325338, 7.72610093327335, 10, 'rotonde');
                self::assertArrayHasKey($id, $service->current());
            }
            $command = new CommandTester(new \App\Command\SeedDemoCommand($this->db));
            self::assertSame(0, $command->execute(['--reset' => true]));
            self::assertSame(
                0,
                (int) $this->db->fetchOne(
                    "SELECT COUNT(*) FROM utilisateur WHERE email IN ('florian.seitz@sae501.fr', 'daniels.soares@sae501.fr', 'admin@sae501.fr') AND (presence_iut_jusqua IS NOT NULL OR presence_lieu IS NOT NULL)",
                ),
            );
        } finally {
            $this->db->rollBack();
        }
    }

    public function testPurgeClearsDanglingLocationWithoutExpiration(): void
    {
        self::createClient();
        $owner = $this->account();
        $this->db->update('utilisateur', ['presence_lieu' => 'rotonde'], ['id' => $owner->getId()]);
        self::assertArrayNotHasKey($owner->getId(), self::getContainer()->get(IutPresence::class)->current());
        $tester = new CommandTester(new PurgePresenceCommand($this->db));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertSame('rotonde', $this->lieu($owner));
        self::assertSame(0, $tester->execute([]));
        self::assertNull($this->lieu($owner));
    }

    public function testDatabaseRestrictsPresenceLocationEnum(): void
    {
        self::createClient();
        $owner = $this->account();
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->db->update('utilisateur', ['presence_lieu' => 'invalid'], ['id' => $owner->getId()]);
    }

    private function lieu(User $user): ?string
    {
        return $this->db->fetchOne('SELECT presence_lieu FROM utilisateur WHERE id = ?', [$user->getId()]);
    }

    private function expiry(User $user): ?string
    {
        return $this->db->fetchOne('SELECT presence_iut_jusqua FROM utilisateur WHERE id = ?', [$user->getId()]);
    }

    private function account(string $role = 'ROLE_ENSEIGNANT'): User
    {
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT DATABASE()'));
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Test',
            'nom' => 'Présence',
            'mot_de_passe_hash' => 'unused',
            'role' => $role,
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'cree_le' => $now,
        ]);
        $this->ids[] = $id = (int) $this->db->lastInsertId();
        return new User($id, $email, 'Test Présence', $role, 'unused');
    }
}
