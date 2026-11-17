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

    public function testSessionOwnerCsrfExpirationRevocationAndNoPositionStorage(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $client->loginUser($owner);
        $page = $client->request('GET', '/calendrier');
        self::assertResponseIsSuccessful();
        $token = $page->filter('[data-iut-presence]')->attr('data-csrf');
        $data = [
            '_csrf_token' => $token,
            'latitude' => '48.81640',
            'longitude' => '7.78680',
            'accuracy' => '20',
            'id' => $other->getId(),
        ];
        $client->request('POST', '/compte/presence/confirmer', array_replace($data, ['_csrf_token' => 'invalid']));
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->expiry($owner));
        $before = time();
        $client->request('POST', '/compte/presence/confirmer', $data);
        self::assertResponseIsSuccessful();
        $response = $client->getResponse()->getContent();
        self::assertStringNotContainsString('48.81640', $response);
        self::assertStringNotContainsString('7.78680', $response);
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('iut', $this->lieu($owner));
        self::assertSame('IUT de Haguenau', json_decode($response, true)['label']);
        $until = new \DateTimeImmutable($this->expiry($owner), new \DateTimeZone('UTC'));
        self::assertGreaterThanOrEqual($before + 3600, $until->getTimestamp());
        self::assertLessThanOrEqual(time() + 3600, $until->getTimestamp());
        self::assertNull($this->expiry($other));
        $page = $client->request('GET', '/calendrier?date=2030-01-01');
        self::assertSame(1, $page->filter('.iut-presence-without-ade li')->count());
        self::assertSame(0, $page->filter('#presence .iut-presence-badge')->count());
        self::assertSame(
            0,
            $page
                ->filter('.iut-presence-without-ade .presence-track, .iut-presence-without-ade .presence-score')
                ->count(),
        );
        $client->request('POST', '/compte/presence/confirmer', array_replace($data, ['accuracy' => '101']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame($until->format('Y-m-d H:i:s'), $this->expiry($owner));
        $client->request('POST', '/compte/presence/retirer', ['_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->expiry($owner));
        $client->request('POST', '/compte/presence/retirer', ['_csrf_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->expiry($owner));
        self::assertNull($this->lieu($owner));
        self::assertSame(
            ['until' => null, 'lieu' => null, 'label' => null],
            json_decode($client->getResponse()->getContent(), true),
        );
        self::assertSame([], self::getContainer()->get(IutPresence::class)->current());
    }

    public function testOnlyTodayCardsReceiveBadgeAndExpiredOrInactiveUsersAreAbsent(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $service = self::getContainer()->get(IutPresence::class);
        $service->confirm($owner->getId(), 48.8164, 7.7868, 5);
        $this->db->insert('calendrier_ade', [
            'utilisateur_id' => $owner->getId(),
            'url_ical_chiffree' => '',
            'statut_sync' => 'reussi',
        ]);
        $calendar = (int) $this->db->lastInsertId();
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris'));
        foreach ([$today, $today->modify('+1 day')] as $day) {
            $this->db->insert('creneau_cours', [
                'calendrier_id' => $calendar,
                'uid_ical' => $day->format('Y-m-d'),
                'identifiant_occurrence' => 'once',
                'date_locale' => $day->format('Y-m-d'),
                'debut_utc' => $day->format('Y-m-d') . ' 08:00:00',
                'fin_utc' => $day->format('Y-m-d') . ' 09:00:00',
            ]);
        }
        $client->loginUser($owner);
        $page = $client->request('GET', '/calendrier');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $page->filter('#presence .iut-presence-badge')->count());
        self::assertSame(1, $page->filter('.iut-presence-without-ade li')->count());
        $this->db->update(
            'utilisateur',
            ['presence_iut_jusqua' => gmdate('Y-m-d H:i:s', time())],
            ['id' => $owner->getId()],
        );
        self::assertArrayNotHasKey($owner->getId(), $service->current());
        $page = $client->request('GET', '/calendrier');
        self::assertSame(0, $page->filter('#presence .iut-presence-badge')->count());
        $service->confirm($owner->getId(), 48.8164, 7.7868, 5);
        $this->db->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['id' => $owner->getId()]);
        self::assertArrayNotHasKey($owner->getId(), $service->current());
        $this->expectException(\DomainException::class);
        $service->confirm($owner->getId(), 48.8164, 7.7868, 5);
    }

    public function testAnonymousAndInactiveRequestsCannotMutateAndGetIsNotAllowed(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $client->request('POST', '/compte/presence/confirmer', [
            'latitude' => 48.8164,
            'longitude' => 7.7868,
            'accuracy' => 20,
        ]);
        self::assertResponseRedirects('/connexion');
        self::assertNull($this->expiry($owner));
        $client->loginUser($owner);
        $page = $client->request('GET', '/calendrier');
        $token = $page->filter('[data-iut-presence]')->attr('data-csrf');
        $client->request('GET', '/compte/presence/confirmer');
        self::assertResponseStatusCodeSame(405);
        $this->db->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['id' => $owner->getId()]);
        $client->request('POST', '/compte/presence/confirmer', [
            '_csrf_token' => $token,
            'latitude' => 48.8164,
            'longitude' => 7.7868,
            'accuracy' => 20,
        ]);
        self::assertResponseRedirects('/connexion');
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

    public function testRotondeLocationSwitchAndInvalidLocationsAreAtomic(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $client->loginUser($owner);
        $page = $client->request('GET', '/calendrier');
        $token = $page->filter('[data-iut-presence]')->attr('data-csrf');
        $data = [
            '_csrf_token' => $token,
            'latitude' => 48.5912264325338,
            'longitude' => 7.72610093327335,
            'accuracy' => 10,
            'lieu' => 'rotonde',
        ];
        $client->request('POST', '/compte/presence/confirmer', $data);
        self::assertResponseIsSuccessful();
        $response = json_decode($client->getResponse()->getContent(), true);
        self::assertSame('rotonde', $response['lieu']);
        self::assertSame('Rotonde P+R', $response['label']);
        self::assertSame(['until', 'lieu', 'label'], array_keys($response));
        $service = self::getContainer()->get(IutPresence::class);
        $signals = $service->current();
        self::assertSame('rotonde', $signals[$owner->getId()]['lieu']);
        self::assertSame('Rotonde P+R', $signals[$owner->getId()]['label']);
        self::assertSame(1, count($signals));
        $original = $this->expiry($owner);
        foreach (['', 'ROTONDE', 'unknown', ['iut']] as $invalid) {
            $client->request('POST', '/compte/presence/confirmer', array_replace($data, ['lieu' => $invalid]));
            self::assertResponseStatusCodeSame(422);
            self::assertSame($original, $this->expiry($owner));
            self::assertSame('rotonde', $this->lieu($owner));
        }
        $client->request('POST', '/compte/presence/confirmer', array_replace($data, ['lieu' => 'iut']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('rotonde', $this->lieu($owner));
        $client->request(
            'POST',
            '/compte/presence/confirmer',
            array_replace($data, ['lieu' => 'iut', 'latitude' => 48.8164, 'longitude' => 7.7868]),
        );
        self::assertResponseIsSuccessful();
        self::assertSame('iut', $this->lieu($owner));
        self::assertSame(1, count($service->current()));
        self::assertSame('IUT de Haguenau', $service->current()[$owner->getId()]['label']);
        $client->request('POST', '/compte/presence/retirer', ['_csrf_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->expiry($owner));
        self::assertNull($this->lieu($owner));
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
