<?php

namespace App\Tests\Functional\Covoiturage;

use PHPUnit\Framework\Attributes\DataProvider;

trait RideReservationLocksTrait
{
    public static function bookingSelections(): iterable
    {
        yield 'deux sens' => ['aller_retour', 'Bonjour', ['retour', 'aller', 'commun']];
        yield 'aller seul' => ['aller', 'Bonjour', ['aller', 'commun']];
        yield 'retour seul' => ['retour', 'Bonjour', ['retour', 'commun']];
        yield 'sans texte' => ['aller_retour', " \u{200B}\t", []];
    }

    #[DataProvider('bookingSelections')]
    public function testProposalLocksSelectedAccountsBeforeTrips(string $direction, string $text, array $audience): void
    {
        $people = ['retour' => $this->teacher(), 'aller' => $this->teacher(), 'commun' => $this->teacher()];
        $driver = $this->teacher();
        $actor = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 3);
        foreach (['aller', 'retour'] as $leg) {
            $this->rides->changeReservation($people[$leg], $pair[$leg], true);
            $this->rides->changeReservation($people['commun'], $pair[$leg], true);
        }
        $locks = [];
        $this->observeRideLocks(static function (string $table, int $id) use (&$locks): void {
            $locks[] = $table === 'trajet' ? 'trajet' : $id;
        }, fn() => $this->rides->joinProposal($actor, $pair['aller'], $direction, $text));
        $expected = array_values(array_intersect_key($people, array_flip($audience)));
        $expected[] = $driver;
        $expected[] = $actor;
        self::assertContains('trajet', $locks);
        self::assertSame($expected, array_slice($locks, 0, array_search('trajet', $locks, true)));
        self::assertSame([...$expected, 'trajet'], array_values(array_unique($locks)));
        self::assertCount($direction === 'aller_retour' ? 2 : 1, $this->rides->myRides($actor));
        foreach ($people as $name => $id) {
            $count = $this->database->fetchOne(
                'SELECT COUNT(*) FROM notification WHERE acteur_id = ? AND utilisateur_id = ?',
                [$actor, $id],
            );
            $legs = $name === 'commun' && $direction === 'aller_retour' ? 2 : 1;
            self::assertSame(in_array($name, $audience, true) ? $legs : 0, (int) $count);
        }
    }

    public function testProposalRejectsParticipantLeavingBeforeFirstLock(): void
    {
        $driver = $this->teacher();
        $actor = $this->teacher();
        $other = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 3);
        $this->rides->changeReservation($other, $pair['retour'], true);
        $this->database->update('utilisateur', ['notifications_email' => 1], ['id' => $driver]);
        $queued = $this->database->fetchOne('SELECT COUNT(*) FROM ride_mail_outbox');
        $left = false;
        try {
            $this->observeRideLocks(function () use (&$left, $pair, $other): void {
                if (!$left) {
                    $left = true;
                    $this->database->update(
                        'reservation',
                        ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                        [
                            'trajet_id' => $pair['retour'],
                            'passager_id' => $other,
                        ],
                    );
                }
            }, fn() => $this->rides->joinProposal($actor, $pair['aller'], 'aller_retour', 'Bonjour'));
            self::fail('Le groupe du retour a changé.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Rechargez', $error->getMessage());
        }
        self::assertTrue($left);
        self::assertSame([], $this->rides->myRides($actor));
        self::assertFalse($this->database->fetchOne('SELECT id FROM notification WHERE acteur_id = ?', [$actor]));
        self::assertSame($queued, $this->database->fetchOne('SELECT COUNT(*) FROM ride_mail_outbox'));
    }

    public function testProposalKeepsOriginalRecipientsAcrossOuterRetry(): void
    {
        $driver = $this->teacher();
        $actor = $this->teacher();
        $other = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 3);
        $this->database->update('utilisateur', ['notifications_email' => 1], ['id' => $driver]);
        $queued = $this->database->fetchOne('SELECT COUNT(*) FROM ride_mail_outbox');
        $concurrent = \Doctrine\DBAL\DriverManager::getConnection($this->database->getParams());
        self::assertStringEndsWith('_test', (string) $concurrent->fetchOne('SELECT DATABASE()'));
        $attempts = 0;
        $locked = [];
        $this->database->commit();
        try {
            $this->observeRideLocks(function (string $table, int $id) use (
                &$attempts,
                &$locked,
                $driver,
                $concurrent,
                $pair,
                $other,
            ): void {
                if ($table !== 'utilisateur') {
                    return;
                }
                $locked[] = $id;
                if ($id === $driver && ++$attempts === 1) {
                    // Cette arrivée reste visible après l'annulation de la première tentative.
                    $concurrent->insert('reservation', [
                        'trajet_id' => $pair['retour'],
                        'passager_id' => $other,
                        'statut' => 'active',
                        'reserve_le' => gmdate('Y-m-d H:i:s'),
                    ]);
                    throw new class extends \RuntimeException implements \Doctrine\DBAL\Exception\RetryableException {};
                }
            }, fn() => $this->rides->joinProposal($actor, $pair['aller'], 'aller_retour', 'Bonjour'));
            self::fail('La reprise a élargi le groupe du retour.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Les participants ont changé', $error->getMessage());
            self::assertSame(2, $attempts);
            self::assertNotContains($other, $locked);
            self::assertFalse($concurrent->fetchOne('SELECT id FROM reservation WHERE passager_id = ?', [$actor]));
            self::assertFalse($concurrent->fetchOne('SELECT id FROM notification WHERE acteur_id = ?', [$actor]));
            self::assertSame($queued, $concurrent->fetchOne('SELECT COUNT(*) FROM ride_mail_outbox'));
        } finally {
            $concurrent->close();
            foreach (['aller', 'retour'] as $leg) {
                $this->database->delete('reservation', ['trajet_id' => $pair[$leg]]);
                $this->database->delete('trajet', ['id' => $pair[$leg]]);
            }
            foreach ([$driver, $actor, $other] as $user) {
                $this->database->delete('utilisateur', ['id' => $user]);
            }
        }
    }

    /** Observe les requêtes de la transaction de test, sans ouvrir de seconde connexion. */
    private function observeRideLocks(\Closure $observer, \Closure $booking): void
    {
        $pdo = $this->database->getNativeConnection();
        $original = $pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS);
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RideLockStatement::class, [$observer]]);
        try {
            $booking();
        } finally {
            $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, $original);
        }
    }
}

final class RideLockStatement extends \PDOStatement
{
    private int $id = 0;

    protected function __construct(private readonly \Closure $observer) {}

    public function bindValue(string|int $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        if ($param === 1 && is_numeric($value)) {
            $this->id = (int) $value;
        }
        return parent::bindValue($param, $value, $type);
    }

    public function execute(?array $params = null): bool
    {
        if (preg_match('/FROM (utilisateur|trajet) .*FOR UPDATE/is', $this->queryString, $match)) {
            ($this->observer)($match[1], $this->id);
        }
        return parent::execute($params);
    }
}
