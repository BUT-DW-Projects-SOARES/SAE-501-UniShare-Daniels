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
#[AsCommand(name: 'app:seed-demo', description: 'Créer les trajets de présentation sur la base de développement')]
final class SeedDemoCommand extends Command
{
    private const FIXTURE_KEY = 'demo_trajets';

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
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
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $database = (string) $this->connection->fetchOne('SELECT DATABASE()');
        if ($database === 'soares_sae501_covoia') {
            $output->writeln('<error>Cette commande utilise une base de développement.</error>');

            return Command::FAILURE;
        }

        if ($input->getOption('clear')) {
            $this->connection->transactional(static function (Connection $db): void {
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
        if ($driver === false || $passenger === false) {
            $output->writeln('<error>Lancez php bin/console app:seed-users avant de créer les trajets.</error>');

            return Command::FAILURE;
        }

        $admin = $this->connection->fetchOne('SELECT id FROM utilisateur WHERE email = ?', ['admin@sae501.fr']);
        $reset = $input->getOption('reset');
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $this->connection->transactional(static function (Connection $db) use (
            $driver,
            $passenger,
            $admin,
            $reset,
            $today,
        ): void {
            if ($reset) {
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
                $calendarId = $db->fetchOne('SELECT id FROM calendrier_ade WHERE utilisateur_id = ?', [$userId]);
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
}
