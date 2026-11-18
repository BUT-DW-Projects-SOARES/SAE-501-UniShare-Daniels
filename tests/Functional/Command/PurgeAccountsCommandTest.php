<?php

namespace App\Tests\Functional\Command;

use App\Command\PurgeAccountsCommand;
use App\Kernel;
use App\Service\Persistence\OrmStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PurgeAccountsCommandTest extends TestCase
{
    public function testPurgeRemovesExpiredEmailChangeRequestsFromVerifiedAccounts(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $orm = new OrmStore($kernel->getContainer()->get('doctrine'));
        $db = $orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $requests = [];
            foreach (['2020-01-01 00:00:00', '2099-01-01 00:00:00'] as $expiration) {
                $user = $orm->insert('utilisateur', [
                    'email' => bin2hex(random_bytes(8)) . '@example.invalid',
                    'prenom' => 'Camille',
                    'nom' => 'Purge',
                    'mot_de_passe_hash' => 'fixture',
                    'role' => 'ROLE_ENSEIGNANT',
                    'cree_le' => '2020-01-01 00:00:00',
                    'email_verifie_le' => '2020-01-01 00:00:00',
                    'approuve_le' => '2020-01-01 00:00:00',
                ]);
                foreach (['changement_email', 'changement_email_envoi'] as $table) {
                    $hash = bin2hex(random_bytes(32));
                    $db->insert($table, [
                        'utilisateur_id' => $user->getId(),
                        'nouvelle_adresse' => 'next@example.invalid',
                        'jeton_hash' => $hash,
                        'expire_le' => $expiration,
                    ]);
                    $requests[] = [$table, $hash, $expiration];
                }
            }
            $command = new CommandTester(new PurgeAccountsCommand($orm));
            self::assertSame(0, $command->execute(['--dry-run' => true]));
            foreach ($requests as [$table, $hash, $expiration]) {
                self::assertSame(
                    $expiration,
                    $db->fetchOne('SELECT expire_le FROM ' . $table . ' WHERE jeton_hash = ?', [$hash]),
                );
            }

            self::assertSame(0, $command->execute([]));
            foreach ($requests as [$table, $hash, $expiration]) {
                self::assertSame(
                    $expiration === '2020-01-01 00:00:00' ? false : $expiration,
                    $db->fetchOne('SELECT expire_le FROM ' . $table . ' WHERE jeton_hash = ?', [$hash]),
                );
            }
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $kernel->shutdown();
        }
    }

    public function testPurgeRemovesOnlyExpiredResetTokensWithoutFinalization(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $orm = new OrmStore($kernel->getContainer()->get('doctrine'));
        $db = $orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $user = $orm->insert('utilisateur', [
                'email' => bin2hex(random_bytes(8)) . '@example.invalid',
                'prenom' => 'Camille',
                'nom' => 'Purge',
                'mot_de_passe_hash' => 'fixture',
                'role' => 'ROLE_ENSEIGNANT',
                'cree_le' => '2020-01-01 00:00:00',
                'email_verifie_le' => '2020-01-01 00:00:00',
                'approuve_le' => '2020-01-01 00:00:00',
            ]);
            $expired = '2020-01-01 00:00:00';
            $future = '2099-01-01 00:00:00';
            $ids = [];
            foreach (
                [
                    'expired' => ['reinitialisation', $expired],
                    'pending' => ['reinitialisation', $expired],
                    'confirmed' => ['reinitialisation', $expired],
                    'valid' => ['reinitialisation', $future],
                    'validation' => ['validation_email', $expired],
                ]
                as $case => [$type, $expires]
            ) {
                $ids[$case] = $orm
                    ->insert('jeton_compte', [
                        'utilisateur_id' => $user->getId(),
                        'type' => $type,
                        'jeton_hash' => bin2hex(random_bytes(32)),
                        'expire_le' => $expires,
                    ])
                    ->getId();
            }
            $db->insert('jeton_finalisation', [
                'jeton_id' => $ids['pending'],
                'envoye' => null,
                'disponible_le' => $expired,
            ]);
            $db->insert('jeton_finalisation', [
                'jeton_id' => $ids['confirmed'],
                'envoye' => 1,
                'disponible_le' => $expired,
            ]);
            $tokens = fn(): array => $db->fetchFirstColumn(
                'SELECT id FROM jeton_compte WHERE utilisateur_id = ? ORDER BY id',
                [$user->getId()],
            );
            $jobs = fn(): array => $db->fetchAllAssociative(
                'SELECT jeton_id, envoye, disponible_le FROM jeton_finalisation WHERE jeton_id IN (?, ?) ORDER BY jeton_id',
                [$ids['pending'], $ids['confirmed']],
            );
            $initialJobs = $jobs();
            $command = new CommandTester(new PurgeAccountsCommand($orm));
            self::assertSame(0, $command->execute(['--dry-run' => true]));
            self::assertSame(array_values($ids), $tokens());
            self::assertSame($initialJobs, $jobs());

            self::assertSame(0, $command->execute([]));
            unset($ids['expired']);
            self::assertSame(array_values($ids), $tokens());
            self::assertSame($initialJobs, $jobs());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $kernel->shutdown();
        }
    }

    public function testPurgeAndSimulationShareTheConservativeSelection(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $orm = new OrmStore($kernel->getContainer()->get('doctrine'));
        $db = $orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $newUser = static function (array $extra = []) use ($orm): int {
                $user = $orm->insert(
                    'utilisateur',
                    $extra + [
                        'email' => bin2hex(random_bytes(8)) . '@example.invalid',
                        'prenom' => 'Camille',
                        'nom' => 'Purge',
                        'mot_de_passe_hash' => 'fixture',
                        'role' => 'ROLE_ENSEIGNANT',
                        'cree_le' => '2020-01-01 00:00:00',
                    ],
                );
                return $user->getId();
            };
            $token = static function (int $id, string $expiration = '2020-01-01 00:00:00') use ($orm): void {
                $orm->insert('jeton_compte', [
                    'utilisateur_id' => $id,
                    'type' => 'validation_email',
                    'jeton_hash' => bin2hex(random_bytes(32)),
                    'expire_le' => $expiration,
                ]);
            };
            $expired = $newUser();
            $token($expired);
            $token($expired);
            $oldRequest = bin2hex(random_bytes(32));
            $db->insert('changement_email_envoi', [
                'utilisateur_id' => $expired,
                'nouvelle_adresse' => 'expired@example.invalid',
                'jeton_hash' => $oldRequest,
                'expire_le' => '2020-01-01 00:00:00',
            ]);
            $replaced = $orm->rows('jeton_compte', ['utilisateur_id' => $expired])[0];
            $orm->update('jeton_compte', ['utilise_le' => '2019-12-20 00:00:00'], ['id' => $replaced['id']]);
            $kept = [];
            $protectedTokens = [];
            foreach ([false, true] as $mixed) {
                $id = $newUser();
                if ($mixed) {
                    $token($id);
                }
                $orm->insert('jeton_compte', [
                    'utilisateur_id' => $id,
                    'type' => 'reinitialisation',
                    'jeton_hash' => bin2hex(random_bytes(32)),
                    'expire_le' => '2000-01-01 00:00:00',
                ]);
                $kept[] = $id;
                $protectedTokens[$id] = $orm->rows('jeton_compte', ['utilisateur_id' => $id], ['id' => 'ASC']);
            }

            $kept[] = $newUser();
            $recent = $newUser();
            $token($recent);
            $token($recent, '2099-01-01 00:00:00');
            $kept[] = $recent;
            foreach (
                [
                    ['email_verifie_le' => '2020-01-01 00:00:00'],
                    ['email_verifie_le' => '2020-01-01 00:00:00', 'approuve_le' => '2020-01-01 00:00:00'],
                    ['role' => 'ROLE_ADMIN'],
                    ['suspendu_le' => '2020-01-01 00:00:00'],
                ]
                as $extra
            ) {
                $id = $newUser($extra);
                $token($id);
                $kept[] = $id;
            }
            foreach (
                [
                    'calendrier_ade',
                    'trajet',
                    'reservation',
                    'notification',
                    'acteur',
                    'changement_email',
                    'changement_email_envoi',
                ]
                as $link
            ) {
                $id = $newUser();
                $token($id);
                $kept[] = $id;
                if ($link === 'calendrier_ade') {
                    $orm->insert($link, [
                        'utilisateur_id' => $id,
                        'url_ical_chiffree' => '',
                        'statut_sync' => 'en_attente',
                    ]);
                } elseif ($link === 'trajet' || $link === 'reservation') {
                    $trip = $orm->insert('trajet', [
                        'conducteur_id' => $link === 'trajet' ? $id : $recent,
                        'date_locale' => '2020-01-01',
                        'sens' => 'aller',
                        'heure_depart' => '08:00:00',
                        'capacite' => 1,
                        'statut' => 'annule',
                    ]);
                    if ($link === 'reservation') {
                        $orm->insert($link, [
                            'trajet_id' => $trip->getId(),
                            'passager_id' => $id,
                            'statut' => 'annulee',
                            'reserve_le' => '2020-01-01 00:00:00',
                            'annule_le' => '2020-01-01 00:00:00',
                        ]);
                    }
                } elseif (in_array($link, ['changement_email', 'changement_email_envoi'], true)) {
                    $db->insert($link, [
                        'utilisateur_id' => $id,
                        'nouvelle_adresse' => 'next@example.invalid',
                        'jeton_hash' => bin2hex(random_bytes(32)),
                        'expire_le' => $link === 'changement_email' ? '2020-01-01 00:00:00' : '2099-01-01 00:00:00',
                    ]);
                } else {
                    $orm->insert('notification', [
                        'utilisateur_id' => $link === 'notification' ? $id : $recent,
                        'acteur_id' => $link === 'acteur' ? $id : null,
                        'type' => 'test',
                        'contenu' => 'Test',
                        'cree_le' => '2020-01-01 00:00:00',
                    ]);
                }
            }
            // Un compte de démonstration reste protégé même avec des données incohérentes.
            $demo = $orm->one('utilisateur', ['email' => 'daniels.soares@sae501.fr']);
            if ($demo !== null) {
                $orm->update('utilisateur', ['email_verifie_le' => null, 'approuve_le' => null], ['id' => $demo['id']]);
                $token($demo['id']);
                $kept[] = $demo['id'];
            }
            $command = new CommandTester(new PurgeAccountsCommand($orm));
            self::assertSame(0, $command->execute(['--dry-run' => true]));
            self::assertNotNull($orm->one('utilisateur', ['id' => $expired]));
            self::assertCount(2, $orm->rows('jeton_compte', ['utilisateur_id' => $expired]));
            self::assertSame(
                $oldRequest,
                $db->fetchOne('SELECT jeton_hash FROM changement_email_envoi WHERE jeton_hash = ?', [$oldRequest]),
            );
            foreach ($protectedTokens as $id => $tokens) {
                self::assertSame($tokens, $orm->rows('jeton_compte', ['utilisateur_id' => $id], ['id' => 'ASC']));
            }
            $simulation = (int) $command->getDisplay();
            self::assertGreaterThanOrEqual(1, $simulation);
            self::assertSame(0, $command->execute([]));
            self::assertSame($simulation, (int) $command->getDisplay());
            self::assertNull($orm->one('utilisateur', ['id' => $expired]));
            self::assertSame([], $orm->rows('jeton_compte', ['utilisateur_id' => $expired]));
            self::assertFalse(
                $db->fetchOne('SELECT jeton_hash FROM changement_email_envoi WHERE jeton_hash = ?', [$oldRequest]),
            );
            foreach ($kept as $id) {
                self::assertNotNull($orm->one('utilisateur', ['id' => $id]));
            }
            foreach ($protectedTokens as $id => $tokens) {
                self::assertSame($tokens, $orm->rows('jeton_compte', ['utilisateur_id' => $id], ['id' => 'ASC']));
            }
            $command->execute([]);
            self::assertStringStartsWith('0 inscription', $command->getDisplay());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $kernel->shutdown();
        }
    }
}
