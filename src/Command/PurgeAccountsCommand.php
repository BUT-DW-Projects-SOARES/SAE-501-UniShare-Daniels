<?php

namespace App\Command;

use App\Security\User;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Conserve tout compte ambigu ou associé à une activité métier. */
#[AsCommand(name: 'app:purge-comptes-non-valides', description: 'Purger les inscriptions abandonnées expirées')]
final class PurgeAccountsCommand extends Command
{
    public function __construct(private readonly OrmStore $orm)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compter sans supprimer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $db = $this->orm->connection();
        if (!$input->getOption('dry-run')) {
            $db->executeStatement('DELETE FROM changement_email_envoi WHERE expire_le <= UTC_TIMESTAMP()');
            // Une demande confirmée par SMTP sur un compte non vérifié reste un lien ambigu.
            $db->executeStatement(
                'DELETE c FROM changement_email c JOIN utilisateur u ON u.id = c.utilisateur_id
                 WHERE c.expire_le <= UTC_TIMESTAMP() AND u.email_verifie_le IS NOT NULL',
            );
            // Une tâche de finalisation conserve son jeton jusqu'au passage du worker.
            $this->orm->transactionalWithRetry(
                static fn(Connection $db): int|string => $db->executeStatement(
                    "DELETE j FROM jeton_compte j JOIN utilisateur u ON u.id = j.utilisateur_id
                 LEFT JOIN jeton_finalisation f ON f.jeton_id = j.id
                 WHERE j.type = 'reinitialisation' AND j.expire_le <= UTC_TIMESTAMP()
                   AND u.email_verifie_le IS NOT NULL AND f.jeton_id IS NULL",
                ),
            );
        }
        $candidates = $db->fetchFirstColumn(
            "SELECT id FROM utilisateur WHERE email_verifie_le IS NULL AND approuve_le IS NULL
             AND suspendu_le IS NULL AND anonymise_le IS NULL AND role = 'ROLE_ENSEIGNANT' ORDER BY id",
        );
        $count = 0;
        foreach ($candidates as $id) {
            $count += (int) $this->orm->transactional(function (Connection $db) use ($id, $input): bool {
                $user = $db->fetchAssociative('SELECT * FROM utilisateur WHERE id = ? FOR UPDATE', [$id]);
                if (
                    !$user ||
                    User::isDemoAddress($user['email']) ||
                    $user['role'] !== 'ROLE_ENSEIGNANT' ||
                    $user['email_verifie_le'] !== null ||
                    $user['approuve_le'] !== null ||
                    $user['suspendu_le'] !== null ||
                    $user['anonymise_le'] !== null
                ) {
                    return false;
                }
                // Le renvoi et la validation verrouillent aussi le compte avant ses jetons.
                $tokens = $db->fetchAllAssociative(
                    'SELECT type, expire_le <= UTC_TIMESTAMP() AS expire, utilise_le FROM jeton_compte WHERE utilisateur_id = ? ORDER BY id FOR UPDATE',
                    [$id],
                );
                if ($tokens === []) {
                    return false;
                }
                foreach ($tokens as $token) {
                    if ($token['type'] !== 'validation_email' || !$token['expire']) {
                        return false;
                    }
                }
                $linked = $db->fetchOne(
                    'SELECT EXISTS(SELECT 1 FROM calendrier_ade WHERE utilisateur_id = :id)
                     OR EXISTS(SELECT 1 FROM trajet WHERE conducteur_id = :id)
                     OR EXISTS(SELECT 1 FROM reservation WHERE passager_id = :id)
                     OR EXISTS(SELECT 1 FROM notification WHERE utilisateur_id = :id OR acteur_id = :id)
                     OR EXISTS(SELECT 1 FROM changement_email WHERE utilisateur_id = :id)
                     OR EXISTS(SELECT 1 FROM changement_email_envoi WHERE utilisateur_id = :id AND expire_le > UTC_TIMESTAMP())',
                    ['id' => $id],
                );
                if ($linked) {
                    return false;
                }
                if (!$input->getOption('dry-run')) {
                    $this->orm->delete('jeton_compte', ['utilisateur_id' => $id]);
                    $this->orm->delete('utilisateur', ['id' => $id]);
                }

                return true;
            });
        }
        $output->writeln(
            sprintf(
                '%d inscription(s) %s.',
                $count,
                $input->getOption('dry-run') ? 'supprimable(s), simulation sans modification' : 'supprimée(s)',
            ),
        );

        return Command::SUCCESS;
    }
}
