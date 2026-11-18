<?php

namespace App\Tests\Functional\Database;

use App\Entity\Utilisateur;
use App\Kernel;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;

final class OrmPersistenceTest extends TestCase
{
    private Kernel $kernel;
    private OrmStore $orm;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->orm = new OrmStore($this->kernel->getContainer()->get('doctrine'));
        self::assertStringEndsWith('_test', $this->orm->connection()->fetchOne('SELECT DATABASE()'));
        $this->orm->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->orm->connection()->isTransactionActive()) {
            $this->orm->connection()->rollBack();
        }
        $this->kernel->shutdown();
    }

    public function testNestedDeadlockPreservesTheOriginalErrorAndAllowsOuterRetry(): void
    {
        $db = $this->orm->connection();
        $db->rollBack();
        $attempts = 0;
        $fixture = new \PDOException('Test deadlock');
        $fixture->errorInfo = ['40001', 1213, 'Test deadlock'];
        $error = new \Doctrine\DBAL\Exception\DeadlockException(
            \Doctrine\DBAL\Driver\PDO\Exception::new($fixture),
            null,
        );
        $value = $this->orm->transactionalWithRetry(function () use (&$attempts, $error): string {
            if (++$attempts === 1) {
                $this->orm->transactional(static function (\Doctrine\DBAL\Connection $db) use ($error): never {
                    // Imite l'annulation SQL complète avant le nettoyage des savepoints DBAL.
                    $db->executeStatement('ROLLBACK');
                    throw $error;
                });
            }

            return 'committed';
        });
        self::assertSame('committed', $value);
        self::assertSame(2, $attempts);
        self::assertFalse($db->isTransactionActive());
    }

    public function testNestedDeadlockStopsAWorkerThatWouldLoseItsAdvisoryLock(): void
    {
        $db = $this->orm->connection();
        $db->rollBack();
        $fixture = new \PDOException('Test deadlock');
        $fixture->errorInfo = ['40001', 1213, 'Test deadlock'];
        $error = new \Doctrine\DBAL\Exception\DeadlockException(
            \Doctrine\DBAL\Driver\PDO\Exception::new($fixture),
            null,
        );
        $attempts = 0;
        try {
            $this->orm->exclusive('deadlock-regression', function () use (&$attempts, $error): void {
                $this->orm->transactionalWithRetry(function () use (&$attempts, $error): void {
                    ++$attempts;
                    $this->orm->transactional(static function (\Doctrine\DBAL\Connection $db) use ($error): never {
                        $db->executeStatement('ROLLBACK');
                        throw $error;
                    });
                });
            });
            self::fail('Le worker doit s’arrêter si sa session SQL a été fermée.');
        } catch (\Doctrine\DBAL\Exception\ConnectionLost) {
            self::assertSame(1, $attempts);
            self::assertFalse($db->isConnected());
        }
    }

    public function testAllNineTablesRoundTripWithoutChangingCivilDatesOrUtcInstants(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Auckland');
        try {
            $user = $this->teacher();
            $id = $user->getId();
            $calendar = $this->orm->insert('calendrier_ade', [
                'utilisateur_id' => $id,
                'url_ical_chiffree' => 'encrypted',
                'statut_sync' => 'reussi',
                'derniere_reussite_le' => '2026-10-25 01:30:00',
            ]);
            foreach (['UID', 'uid'] as $uid) {
                $this->orm->insert('creneau_cours', [
                    'calendrier_id' => $calendar->getId(),
                    'uid_ical' => $uid,
                    'identifiant_occurrence' => 'once',
                    'date_locale' => '2026-10-25',
                    'debut_utc' => '2026-10-25 01:30:00',
                    'fin_utc' => '2026-10-25 02:30:00',
                ]);
            }
            $trip = $this->orm->insert('trajet', [
                'conducteur_id' => $id,
                'date_locale' => '2026-10-25',
                'sens' => 'aller',
                'heure_depart' => '07:30:00',
                'capacite' => 2,
                'statut' => 'ouvert',
            ]);
            $this->orm->insert('reservation', [
                'trajet_id' => $trip->getId(),
                'passager_id' => $id,
                'statut' => 'active',
                'reserve_le' => '2026-10-25 01:30:00',
            ]);
            $this->orm->insert('notification', [
                'utilisateur_id' => $id,
                'acteur_id' => $id,
                'type' => 'test',
                'contenu' => 'Test',
                'cree_le' => '2026-10-25 01:30:00',
            ]);
            $this->orm->insert('jeton_compte', [
                'utilisateur_id' => $id,
                'type' => 'validation_email',
                'jeton_hash' => str_repeat('a', 64),
                'expire_le' => '2026-10-25 01:30:00',
            ]);
            $this->orm->save(
                'changement_email',
                ['utilisateur_id' => $id],
                [
                    'nouvelle_adresse' => 'next@example.invalid',
                    'jeton_hash' => str_repeat('b', 64),
                    'expire_le' => '2026-10-25 01:30:00',
                ],
            );
            $this->orm->save(
                'changement_email',
                ['utilisateur_id' => $id],
                ['nouvelle_adresse' => 'updated@example.invalid'],
            );
            $this->orm->save('parametre', ['cle' => str_repeat('k', 80)], ['valeur' => str_repeat('v', 255)]);
            $this->orm->manager()->clear();

            $profile = $this->orm->one('utilisateur', ['id' => $id]);
            $blob = $profile['avatar'];
            self::assertSame("\x00\xffPNG\x00", is_resource($blob) ? stream_get_contents($blob) : $blob);
            self::assertSame('2026-10-25 01:30:00', $profile['cree_le']);
            $entity = $this->orm->manager()->getRepository(Utilisateur::class)->find($id);
            self::assertSame('UTC', $entity->getCreeLe()->getTimezone()->getName());
            self::assertCount(2, $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar->getId()]));
            self::assertSame('2026-10-25', $this->orm->one('trajet', ['id' => $trip->getId()])['date_locale']);
            self::assertSame('07:30:00', $this->orm->one('trajet', ['id' => $trip->getId()])['heure_depart']);
            self::assertSame(
                'updated@example.invalid',
                $this->orm->one('changement_email', ['utilisateur_id' => $id])['nouvelle_adresse'],
            );
            self::assertSame(
                str_repeat('v', 255),
                $this->orm->one('parametre', ['cle' => str_repeat('k', 80)])['valeur'],
            );
            self::assertSame(
                str_repeat('a', 64),
                $this->orm->one('jeton_compte', ['utilisateur_id' => $id])['jeton_hash'],
            );
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testFailedFlushResetsManagerAndKeepsTheSharedConnectionUsable(): void
    {
        $first = $this->teacher();
        $db = $this->orm->connection();
        try {
            $this->orm->transactional(fn() => $this->teacher($first->getEmail()));
            self::fail('Duplicate email should fail.');
        } catch (UniqueConstraintViolationException) {
            self::assertTrue($this->orm->manager()->isOpen());
            self::assertSame($db, $this->orm->connection());
            self::assertNotNull($this->teacher()->getId());
        }
    }

    public function testStandaloneFailedFlushRecoversWithoutReplacingTheConnection(): void
    {
        $db = $this->orm->connection();
        $db->rollBack();
        $first = $this->teacher();
        $next = null;
        try {
            try {
                $this->teacher($first->getEmail());
                self::fail('Duplicate email must fail.');
            } catch (UniqueConstraintViolationException) {
                self::assertTrue($this->orm->manager()->isOpen());
                self::assertSame($db, $this->orm->connection());
                self::assertFalse($db->isTransactionActive());
                $next = $this->teacher();
                self::assertNotNull($next->getId());
            }
        } finally {
            $db->delete('utilisateur', ['email' => $first->getEmail()]);
            if ($next !== null) {
                $db->delete('utilisateur', ['email' => $next->getEmail()]);
            }
        }
    }

    public function testAtomicUpsertsCreateAndRefreshAlreadyManagedEntities(): void
    {
        $user = $this->teacher();
        $id = $user->getId();
        $key = 'upsert-' . bin2hex(random_bytes(8));
        $setting = $this->orm->save('parametre', ['cle' => $key], ['valeur' => 'first']);
        self::assertSame($setting, $this->orm->save('parametre', ['cle' => $key], ['valeur' => 'next']));
        self::assertSame('next', $setting->getValeur());
        $calendar = $this->orm->save(
            'calendrier_ade',
            ['utilisateur_id' => $id],
            [
                'url_ical_chiffree' => 'first',
                'statut_sync' => 'reussi',
                'derniere_reussite_le' => '2026-11-17 08:00:00',
            ],
        );
        self::assertSame(
            $calendar,
            $this->orm->save(
                'calendrier_ade',
                ['utilisateur_id' => $id],
                ['url_ical_chiffree' => 'next', 'statut_sync' => 'echec'],
            ),
        );
        self::assertSame('next', $calendar->getUrlIcalChiffree());
        self::assertSame('2026-11-17 08:00:00', $calendar->getDerniereReussiteLe()->format('Y-m-d H:i:s'));
        $change = $this->orm->save(
            'changement_email',
            ['utilisateur_id' => $id],
            [
                'nouvelle_adresse' => 'first@example.invalid',
                'jeton_hash' => bin2hex(random_bytes(32)),
                'expire_le' => '2026-11-17 08:00:00',
            ],
        );
        self::assertSame(
            $change,
            $this->orm->save(
                'changement_email',
                ['utilisateur_id' => $id],
                ['nouvelle_adresse' => 'next@example.invalid'],
            ),
        );
        self::assertSame('next@example.invalid', $change->getNouvelleAdresse());
        $trip = $this->orm->insert('trajet', [
            'conducteur_id' => $id,
            'date_locale' => '2026-11-17',
            'sens' => 'aller',
            'heure_depart' => '08:00:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $criteria = ['trajet_id' => $trip->getId(), 'passager_id' => $id];
        $booking = $this->orm->save('reservation', $criteria, [
            'statut' => 'active',
            'reserve_le' => '2026-11-17 07:00:00',
        ]);
        self::assertSame(
            $booking,
            $this->orm->save('reservation', $criteria, [
                'statut' => 'annulee',
                'reserve_le' => '2026-11-17 07:00:00',
                'annule_le' => '2026-11-17 07:30:00',
            ]),
        );
        self::assertSame('annulee', $booking->getStatut());
    }

    public function testDeletingCalendarClearsEntitiesRemovedBySqlCascade(): void
    {
        $user = $this->teacher();
        $calendar = $this->orm->insert('calendrier_ade', [
            'utilisateur_id' => $user->getId(),
            'url_ical_chiffree' => '',
            'statut_sync' => 'en_attente',
        ]);
        $slot = $this->orm->insert('creneau_cours', [
            'calendrier_id' => $calendar->getId(),
            'uid_ical' => 'fixture',
            'identifiant_occurrence' => 'once',
            'date_locale' => '2026-11-17',
            'debut_utc' => '2026-11-17 08:00:00',
            'fin_utc' => '2026-11-17 09:00:00',
        ]);
        $this->orm->delete('calendrier_ade', ['id' => $calendar->getId()]);
        self::assertNull($this->orm->manager()->find(\App\Entity\CreneauCours::class, $slot->getId()));
    }

    public function testSecurityProjectionDoesNotHydrateAvatarAndStillRefreshesAccountRules(): void
    {
        $user = $this->teacher();
        $id = $user->getId();
        $email = $user->getEmail();
        $this->orm->update(
            'utilisateur',
            ['email_verifie_le' => '2020-01-01 00:00:00', 'approuve_le' => '2020-01-01 00:00:00'],
            ['id' => $id],
        );
        $this->orm->manager()->clear();
        $provider = new \App\Security\UserProvider($this->orm);
        $dto = $provider->loadUserByIdentifier($email);
        self::assertTrue($dto->hasAvatar());
        self::assertSame([], $this->orm->manager()->getUnitOfWork()->getIdentityMap());
        self::assertSame($id, $provider->refreshUser($dto)->getId());
        $this->orm->connection()->update('utilisateur', ['suspendu_le' => '2020-01-01 00:00:00'], ['id' => $id]);
        $this->expectException(\Symfony\Component\Security\Core\Exception\UserNotFoundException::class);
        $provider->refreshUser($dto);
    }

    private function teacher(?string $email = null): Utilisateur
    {
        return $this->orm->insert('utilisateur', [
            'email' => $email ?? bin2hex(random_bytes(8)) . '@example.invalid',
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => 'fixture-hash',
            'role' => 'ROLE_ENSEIGNANT',
            'cree_le' => '2026-10-25 01:30:00',
            'avatar' => "\x00\xffPNG\x00",
            'avatar_mime' => 'image/png',
        ]);
    }
}
