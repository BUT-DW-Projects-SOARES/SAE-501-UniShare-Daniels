<?php

namespace App\Command;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Marque les exemples pour permettre leur retrait sans toucher aux données réelles. */
#[AsCommand(name: 'app:seed-demo', description: 'Gérer les trajets et créneaux de présentation')]
final class SeedDemoCommand extends Command
{
    private const FIXTURE_KEY = 'demo_trajets';

    private const TEACHER_EMAILS = ['florian.seitz@sae501.fr', 'daniels.soares@sae501.fr'];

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
        $this->addOption(
            'reset',
            null,
            InputOption::VALUE_NONE,
            'Recréer les trajets de présentation et leurs réservations',
        );
        $this->addOption(
            'clear',
            null,
            InputOption::VALUE_NONE,
            'Supprimer uniquement les trajets et créneaux de présentation',
        );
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
                if ($toggleAccounts) {
                    self::setTeacherAccountsActive($db, false);
                }
                $recorded = $db->fetchOne('SELECT valeur FROM parametre WHERE cle = ? FOR UPDATE', [self::FIXTURE_KEY]);
                foreach ($recorded === false ? [] : json_decode($recorded, true, flags: JSON_THROW_ON_ERROR) as $id) {
                    $db->delete('reservation', ['trajet_id' => $id]);
                    $db->delete('trajet', ['id' => $id]);
                }
                $db->executeStatement("DELETE FROM creneau_cours WHERE uid_ical LIKE 'unishare-demo-%'");
                $db->executeStatement(
                    "DELETE FROM calendrier_ade WHERE url_ical_chiffree = '' AND NOT EXISTS (SELECT 1 FROM creneau_cours c WHERE c.calendrier_id = calendrier_ade.id)",
                );
                $db->delete('parametre', ['cle' => self::FIXTURE_KEY]);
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
            if ($toggleAccounts) {
                self::setTeacherAccountsActive($db, true);
            }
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
                [self::FIXTURE_KEY],
            );
            $recorded = $db->fetchOne('SELECT valeur FROM parametre WHERE cle = ? FOR UPDATE', [self::FIXTURE_KEY]);
            $ids = json_decode($recorded, true, flags: JSON_THROW_ON_ERROR);
            if ($ids && !$reset) {
                foreach ($ids as $index => $id) {
                    $occupied = (int) $db->fetchOne(
                        "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut = 'active'",
                        [$id],
                    );
                    $db->update('trajet', ['capacite' => max([3, 2, 4, 1][$index % 4], $occupied)], ['id' => $id]);
                }
                return;
            }

            foreach ($ids as $id) {
                $db->delete('reservation', ['trajet_id' => $id]);
                $db->delete('trajet', ['id' => $id]);
            }

            foreach (
                [(int) $driver => [8, 16], (int) $passenger => [9, 17], (int) $admin => [8, 17]]
                as $userId => [$first, $last]
            ) {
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
                    continue;
                }
                $calendarId = $calendar['id'];
                $db->executeStatement(
                    "DELETE FROM creneau_cours WHERE calendrier_id = ? AND uid_ical LIKE 'unishare-demo-%'",
                    [$calendarId],
                );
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

            $ids = [];
            foreach (
                [
                    [0, 'retour', '19:30:00', 3],
                    [1, 'aller', '07:30:00', 2],
                    [1, 'retour', '17:15:00', 4],
                    [3, 'aller', '08:30:00', 1],
                ]
                as [$days, $direction, $time, $capacity]
            ) {
                $db->insert('trajet', [
                    'conducteur_id' => $driver,
                    'date_locale' => $today->modify('+' . $days . ' days')->format('Y-m-d'),
                    'sens' => $direction,
                    'heure_depart' => $time,
                    'capacite' => $capacity,
                    'statut' => 'ouvert',
                ]);
                $ids[] = (int) $db->lastInsertId();
            }
            $db->insert('reservation', [
                'trajet_id' => $ids[0],
                'passager_id' => $passenger,
                'statut' => 'active',
                'reserve_le' => gmdate('Y-m-d H:i:s'),
            ]);
            $db->update(
                'parametre',
                ['valeur' => json_encode($ids, JSON_THROW_ON_ERROR)],
                ['cle' => self::FIXTURE_KEY],
            );
        });

        $output->writeln('Les trajets de présentation sont prêts.');

        return Command::SUCCESS;
    }

    private static function setTeacherAccountsActive(Connection $db, bool $active): void
    {
        // Le compte admin reste accessible pour réactiver les exemples.
        $db->executeStatement(
            'UPDATE utilisateur SET suspendu_le = ' .
                ($active ? 'NULL' : 'COALESCE(suspendu_le, UTC_TIMESTAMP())') .
                " WHERE email IN (?, ?) AND role = 'ROLE_ENSEIGNANT' AND anonymise_le IS NULL",
            self::TEACHER_EMAILS,
        );
    }
}
