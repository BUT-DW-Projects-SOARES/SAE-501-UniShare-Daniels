<?php

namespace App\Command;

use App\Security\User;
use App\Service\Covoiturage\DemoFixtures;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Marque les exemples pour permettre leur retrait sans toucher aux données réelles. */
#[AsCommand(name: 'app:seed-demo', description: 'Gérer les exemples de présentation')]
final class SeedDemoCommand extends Command
{
    private const EXTRA_TEACHERS = [
        'alice' => ['Alice', 'MERCIER', 8, 16],
        'noe' => ['Noé', 'LAMBERT', 7, 15],
        'maya' => ['Maya', 'RIVIÈRE', 9, 17],
        'lina' => ['Lina', 'MOREAU', 10, 18],
        'hugo' => ['Hugo', 'PERRIN', 11, 19],
    ];
    private const EXTRA_FIXTURES_KEY = 'demo_profils_supplementaires';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $environment = 'dev',
        private readonly bool $allowProduction = false,
    ) {
        parent::__construct();
    }

    public function isAvailable(): bool
    {
        return $this->environment === 'dev' || $this->allowProduction;
    }

    protected function configure(): void
    {
        $this->addOption('reset', null, InputOption::VALUE_NONE, 'Recréer les exemples de présentation');
        $this->addOption('clear', null, InputOption::VALUE_NONE, 'Supprimer les données de présentation');
        $this->addOption(
            'toggle-accounts',
            null,
            InputOption::VALUE_NONE,
            'Activer les enseignants démo ou les suspendre avec --clear',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $database = (string) $this->connection->fetchOne('SELECT DATABASE()');
        if (!$this->isAvailable() || ($database === 'soares_sae501_covoia' && !$this->allowProduction)) {
            $output->writeln('<error>Les exemples ne sont pas disponibles sur cette installation.</error>');

            return Command::FAILURE;
        }

        $toggleAccounts = (bool) $input->getOption('toggle-accounts');
        if ($input->getOption('clear')) {
            $this->connection->transactional(static function (Connection $db) use ($toggleAccounts): void {
                $recorded = $db->fetchOne('SELECT valeur FROM parametre WHERE cle = ? FOR UPDATE', [
                    DemoFixtures::TRIPS_KEY,
                ]);
                self::setTeacherAccountsActive($db, false, $toggleAccounts);
                self::removeRides(
                    $db,
                    $recorded === false ? [] : json_decode($recorded, true, flags: JSON_THROW_ON_ERROR),
                );
                $db->executeStatement("DELETE FROM creneau_cours WHERE uid_ical LIKE 'unishare-demo-%'");
                $db->executeStatement(
                    "DELETE a FROM calendrier_ade a JOIN utilisateur u ON u.id = a.utilisateur_id
                     WHERE u.email IN (?) AND a.url_ical_chiffree = ''
                     AND NOT EXISTS (SELECT 1 FROM creneau_cours c WHERE c.calendrier_id = a.id)",
                    [[...User::DEMO_TEACHER_ADDRESSES, ...self::extraEmails(), 'admin@sae501.fr']],
                    [ArrayParameterType::STRING],
                );
                $db->delete('parametre', ['cle' => DemoFixtures::TRIPS_KEY]);
                $db->delete('parametre', ['cle' => self::EXTRA_FIXTURES_KEY]);
            });
            $output->writeln('Les exemples ont été supprimés.');

            return Command::SUCCESS;
        }

        $driver = $this->connection->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [
            'florian.seitz@sae501.fr',
        ]);
        $passenger = $this->connection->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [
            'daniels.soares@sae501.fr',
        ]);
        $admin = $this->connection->fetchOne('SELECT id FROM utilisateur WHERE email = ?', ['admin@sae501.fr']);
        if ($driver === false || $passenger === false || $admin === false) {
            $output->writeln('<error>Lancez php bin/console app:seed-users avant de créer les trajets.</error>');

            return Command::FAILURE;
        }

        $reset = $input->getOption('reset');
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $this->connection->transactional(static function (Connection $db) use (
            $driver,
            $passenger,
            $admin,
            $reset,
            $today,
            $toggleAccounts,
        ): void {
            if ($reset && !$toggleAccounts) {
                foreach ([$driver, $passenger, $admin] as $demoId) {
                    $db->delete('push_subscription', ['utilisateur_id' => $demoId]);
                    $db->update(
                        'utilisateur',
                        ['presence_iut_jusqua' => null, 'presence_lieu' => null, 'notifications_push' => 0],
                        ['id' => $demoId],
                    );
                    $db->delete('changement_email_envoi', ['utilisateur_id' => $demoId]);
                    $db->delete('changement_email', ['utilisateur_id' => $demoId]);
                }
            }
            $db->executeStatement(
                "INSERT INTO parametre (cle, valeur) VALUES (?, '[]') ON DUPLICATE KEY UPDATE cle = cle",
                [DemoFixtures::TRIPS_KEY],
            );
            $recorded = $db->fetchOne('SELECT valeur FROM parametre WHERE cle = ? FOR UPDATE', [
                DemoFixtures::TRIPS_KEY,
            ]);
            if ($toggleAccounts) {
                self::setTeacherAccountsActive($db, true);
            }
            $ids = json_decode($recorded, true, flags: JSON_THROW_ON_ERROR);
            if ($ids && !$reset) {
                foreach (array_slice($ids, 0, 4) as $index => $id) {
                    $occupied = (int) $db->fetchOne(
                        "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')",
                        [$id],
                    );
                    $db->update('trajet', ['capacite' => max([3, 2, 4, 1][$index % 4], $occupied)], ['id' => $id]);
                }
                if ($db->fetchOne('SELECT valeur FROM parametre WHERE cle = ?', [self::EXTRA_FIXTURES_KEY]) !== false) {
                    return;
                }
            } else {
                self::removeRides($db, $ids);
                self::seedPresence($db, $today, (int) $driver, 8, 16);
                self::seedPresence($db, $today, (int) $passenger, 9, 17);
                self::seedPresence($db, $today, (int) $admin, 8, 17);
                $ids = self::seedRides($db, $today, (int) $driver, (int) $passenger, (int) $admin);
                self::seedNotifications($db, $today, (int) $driver, (int) $passenger, (int) $admin);
            }

            $ids = [...$ids, ...self::seedExtraFixtures($db, $today, (int) $passenger)];
            $db->executeStatement(
                "INSERT INTO parametre (cle, valeur) VALUES (?, '1') ON DUPLICATE KEY UPDATE valeur = '1'",
                [self::EXTRA_FIXTURES_KEY],
            );
            $db->update(
                'parametre',
                ['valeur' => json_encode($ids, JSON_THROW_ON_ERROR)],
                ['cle' => DemoFixtures::TRIPS_KEY],
            );
        });

        $output->writeln('Les trajets de présentation sont prêts.');

        return Command::SUCCESS;
    }

    private static function seedPresence(
        Connection $db,
        DateTimeImmutable $today,
        int $userId,
        int $first,
        int $last,
    ): void {
        $db->executeStatement(
            "INSERT INTO calendrier_ade (utilisateur_id, url_ical_chiffree, statut_sync)
             VALUES (?, '', 'en_attente') ON DUPLICATE KEY UPDATE utilisateur_id = utilisateur_id",
            [$userId],
        );
        $calendar = $db->fetchAssociative(
            'SELECT id, url_ical_chiffree FROM calendrier_ade WHERE utilisateur_id = ? FOR UPDATE',
            [$userId],
        );
        if ($calendar['url_ical_chiffree'] !== '') {
            return;
        }
        $calendarId = $calendar['id'];
        $db->executeStatement("DELETE FROM creneau_cours WHERE calendrier_id = ? AND uid_ical LIKE 'unishare-demo-%'", [
            $calendarId,
        ]);
        foreach ([0, 1, 2, 3, 4] as $days) {
            $date = $today->modify('+' . $days . ' days')->format('Y-m-d');
            foreach ([[$first, 12], [14, $last]] as $index => [$start, $end]) {
                $from = new DateTimeImmutable(
                    $date . ' ' . sprintf('%02d:00', $start),
                    new DateTimeZone('Europe/Paris'),
                );
                $until = new DateTimeImmutable(
                    $date . ' ' . sprintf('%02d:00', $end),
                    new DateTimeZone('Europe/Paris'),
                );
                $db->insert('creneau_cours', [
                    'calendrier_id' => $calendarId,
                    'uid_ical' => 'unishare-demo-' . $userId . '-' . $days . '-' . $index,
                    'identifiant_occurrence' => 'once',
                    'date_locale' => $date,
                    'debut_utc' => $from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    'fin_utc' => $until->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    private static function extraEmails(): array
    {
        return array_map(
            static fn(string $alias): string => $alias . '@' . User::DEMO_FIXTURE_DOMAIN,
            array_keys(self::EXTRA_TEACHERS),
        );
    }

    private static function seedExtraFixtures(Connection $db, DateTimeImmutable $today, int $daniels): array
    {
        $teacherHash = $db->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE id = ?', [$daniels]);
        $profiles = [];
        foreach (self::EXTRA_TEACHERS as $alias => [$firstName, $lastName, $firstHour, $lastHour]) {
            $email = $alias . '@' . User::DEMO_FIXTURE_DOMAIN;
            $db->executeStatement(
                "INSERT INTO utilisateur
                 (email, prenom, nom, mot_de_passe_hash, role, email_verifie_le, approuve_le, cree_le, notifications_email)
                 VALUES (?, ?, ?, ?, 'ROLE_ENSEIGNANT', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)
                 ON DUPLICATE KEY UPDATE mot_de_passe_hash = VALUES(mot_de_passe_hash), suspendu_le = NULL,
                     notifications_email = 0",
                [$email, $firstName, $lastName, $teacherHash],
            );
            $profiles[$alias] = (int) $db->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$email]);
            self::seedPresence($db, $today, $profiles[$alias], $firstHour, $lastHour);
        }

        $tomorrow = $today->modify('+1 day');
        $invitationDate = $today->modify('+4 days');
        $ids = self::persistRides($db, [
            [$tomorrow, $profiles['alice'], 'aller', '07:55', 2, [$profiles['maya']]],
            [$tomorrow, $profiles['alice'], 'retour', '17:55', 3, []],
            [$tomorrow, $profiles['noe'], 'aller', '07:45', 1, [$profiles['lina']]],
            [$tomorrow, $profiles['hugo'], 'retour', '18:20', 2, [$profiles['lina'], $profiles['maya']]],
            [$invitationDate, $profiles['maya'], 'retour', '17:35', 2, [], null, 'ouvert', [$daniels => 'invitee']],
        ]);
        self::storeDemoNotification(
            $db,
            $daniels,
            $profiles['maya'],
            'trajet_invitation',
            'Maya RIVIÈRE vous invite au retour du ' .
                $invitationDate->format('d/m/Y') .
                ' à 17:35. Répondez dans Mes trajets.',
            gmdate('Y-m-d H:i:s'),
            false,
        );

        return $ids;
    }

    private static function removeRides(Connection $database, array $ids): void
    {
        foreach ($ids as $id) {
            $database->delete('reservation', ['trajet_id' => $id]);
            $database->delete('trajet', ['id' => $id]);
        }
        DemoFixtures::removeNotifications($database);
    }

    private static function seedRides(
        Connection $database,
        DateTimeImmutable $today,
        int $florian,
        int $daniels,
        int $admin,
    ): array {
        $tomorrow = $today->modify('+1 day');
        $dayAfter = $today->modify('+2 days');
        $endOfWeek = $today->modify('+4 days');
        $firstGroup = bin2hex(random_bytes(16));
        $secondGroup = bin2hex(random_bytes(16));
        $examples = [
            [$today, $florian, 'retour', '19:30', 3, [$daniels]],
            [$tomorrow, $florian, 'aller', '07:30', 2, [$admin], $firstGroup],
            [$tomorrow, $florian, 'retour', '17:15', 4, [$daniels], $firstGroup],
            [$today->modify('+3 days'), $florian, 'aller', '08:30', 1, [], null, 'ouvert', [$daniels => 'invitee']],
            [$dayAfter, $daniels, 'aller', '08:10', 3, [$admin], $secondGroup, 'ouvert', [$florian => 'invitee']],
            [$dayAfter, $daniels, 'retour', '17:45', 2, [$admin], $secondGroup, 'ouvert', [$florian => 'invitee']],
            [$endOfWeek, $admin, 'retour', '16:45', 3, [$florian], null, 'ouvert', [$daniels => 'refusee']],
            [$endOfWeek, $admin, 'aller', '08:30', 3, [$daniels], null, 'annule'],
            [$today->modify('-2 days'), $admin, 'aller', '07:45', 3, [$florian, $daniels]],
            [$today->modify('-2 days'), $admin, 'retour', '17:10', 3, [$florian]],
            [$today->modify('-7 days'), $daniels, 'aller', '08:00', 2, [$admin]],
        ];
        for ($month = 1; $month <= 3; ++$month) {
            $date = $today->modify('first day of -' . $month . ' months')->modify('+10 days');
            $examples[] = [$date, $florian, 'aller', '08:00', 3, [$daniels]];
            $examples[] = [$date, $daniels, 'retour', '17:30', 3, [$florian, $admin]];
        }

        return self::persistRides($database, $examples);
    }

    private static function persistRides(Connection $database, array $examples): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ids = [];
        foreach ($examples as $example) {
            [$date, $driver, $direction, $time, $capacity, $passengers] = $example;
            $status = $example[7] ?? 'ouvert';
            $database->insert('trajet', [
                'conducteur_id' => $driver,
                'date_locale' => $date->format('Y-m-d'),
                'sens' => $direction,
                'heure_depart' => $time . ':00',
                'capacite' => $capacity,
                'statut' => $status,
                'groupe_aller_retour' => $example[6] ?? null,
            ]);
            $id = (int) $database->lastInsertId();
            $ids[] = $id;
            $reservations =
                array_fill_keys($passengers, $status === 'annule' ? 'annulee' : 'active') + ($example[8] ?? []);
            foreach ($reservations as $passenger => $reservationStatus) {
                $reservedAt = $date->modify('-1 day')->setTime(8, 0)->setTimezone(new DateTimeZone('UTC'));
                $database->insert('reservation', [
                    'trajet_id' => $id,
                    'passager_id' => $passenger,
                    'statut' => $reservationStatus,
                    'reserve_le' => min($reservedAt, $now->modify('-1 hour'))->format('Y-m-d H:i:s'),
                    'annule_le' => in_array($reservationStatus, ['annulee', 'refusee'], true)
                        ? $now->format('Y-m-d H:i:s')
                        : null,
                ]);
            }
        }

        return $ids;
    }

    private static function seedNotifications(
        Connection $database,
        DateTimeImmutable $today,
        int $florian,
        int $daniels,
        int $admin,
    ): void {
        $tomorrow = $today->modify('+1 day')->format('d/m/Y');
        $dayAfter = $today->modify('+2 days')->format('d/m/Y');
        $endOfWeek = $today->modify('+4 days')->format('d/m/Y');
        $thirdDay = $today->modify('+3 days')->format('d/m/Y');
        $examples = [
            [
                $florian,
                $daniels,
                'trajet_invitation',
                'Daniels SOARES vous invite à l’aller du ' . $dayAfter . ' à 08:10. Répondez dans Mes trajets.',
            ],
            [
                $florian,
                $daniels,
                'trajet_invitation',
                'Daniels SOARES vous invite au retour du ' . $dayAfter . ' à 17:45. Répondez dans Mes trajets.',
            ],
            [
                $daniels,
                $florian,
                'trajet_invitation',
                'Florian SEITZ vous invite à l’aller du ' . $thirdDay . ' à 08:30. Répondez dans Mes trajets.',
            ],
            [
                $florian,
                $daniels,
                'trajet_invitation_acceptee',
                'Daniels SOARES a accepté votre invitation pour le retour du ' . $tomorrow . ' à 17:15.',
            ],
            [
                $admin,
                $daniels,
                'trajet_invitation_refusee',
                'Daniels SOARES a refusé votre invitation pour le retour du ' .
                $endOfWeek .
                ' à 16:45. Une place a été libérée.',
            ],
            [
                $florian,
                $admin,
                'reservation',
                'Une place a été réservée sur votre aller du ' .
                $tomorrow .
                ' à 07:30. Commentaire : rendez-vous à l’entrée du parking.',
            ],
            [
                $florian,
                $admin,
                'trajet_modifie',
                'Le retour du ' . $endOfWeek . ' part maintenant à 16:45 au lieu de 16:30.',
            ],
            [
                $daniels,
                $florian,
                'reservation',
                'Votre place est réservée pour le retour du ' . $tomorrow . ' à 17:15.',
            ],
            [$daniels, $admin, 'trajet_annule', 'Le trajet aller du ' . $endOfWeek . ' à 08:30 a été annulé.'],
            [
                $admin,
                $daniels,
                'trajet_modifie',
                'Le retour du ' . $dayAfter . ' part maintenant à 17:45 au lieu de 17:30.',
            ],
            [
                $admin,
                $daniels,
                'reservation_annulee',
                'Une réservation a été annulée sur votre trajet du ' . $endOfWeek . '.',
            ],
        ];
        foreach ($examples as $index => [$recipient, $actor, $type, $message]) {
            $created = gmdate('Y-m-d H:i:s', time() - 60 * ($index + 1));
            self::storeDemoNotification($database, $recipient, $actor, $type, $message, $created, $index % 2 !== 0);
        }
    }

    private static function storeDemoNotification(
        Connection $database,
        int $recipient,
        int $actor,
        string $type,
        string $message,
        string $created,
        bool $read,
    ): void {
        $database->insert('notification', [
            'utilisateur_id' => $recipient,
            'acteur_id' => $actor,
            'type' => $type,
            'contenu' => 'Exemple · ' . $message,
            'cree_le' => $created,
            'lue_le' => $read ? $created : null,
        ]);
        DemoFixtures::markNotification($database, (int) $database->lastInsertId());
    }

    private static function setTeacherAccountsActive(Connection $db, bool $active, bool $includeBase = true): void
    {
        // Le compte admin reste accessible pour réactiver les exemples.
        $db->executeStatement(
            'UPDATE utilisateur SET suspendu_le = ' .
                ($active ? 'NULL' : 'COALESCE(suspendu_le, UTC_TIMESTAMP())') .
                " WHERE email IN (?) AND role = 'ROLE_ENSEIGNANT' AND anonymise_le IS NULL",
            [[...$includeBase ? User::DEMO_TEACHER_ADDRESSES : [], ...self::extraEmails()]],
            [ArrayParameterType::STRING],
        );
    }
}
