<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Efface les expirations échues sans conserver d'historique. */
#[AsCommand(name: 'app:purge-presences', description: 'Effacer les signalements de présence expirés')]
final class PurgePresenceCommand extends Command
{
    public function __construct(private readonly Connection $database)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compter sans effacer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $condition =
            '(presence_iut_jusqua IS NOT NULL AND presence_iut_jusqua <= UTC_TIMESTAMP()) OR (presence_iut_jusqua IS NULL AND presence_lieu IS NOT NULL)';
        $count = $input->getOption('dry-run')
            ? $this->database->fetchOne('SELECT COUNT(*) FROM utilisateur WHERE ' . $condition)
            : $this->database->executeStatement(
                'UPDATE utilisateur SET presence_iut_jusqua = NULL, presence_lieu = NULL WHERE ' . $condition,
            );
        $output->writeln(
            sprintf(
                '%d présence(s) %s.',
                $count,
                $input->getOption('dry-run') ? 'expirée(s), simulation sans modification' : 'effacée(s)',
            ),
        );
        return Command::SUCCESS;
    }
}
