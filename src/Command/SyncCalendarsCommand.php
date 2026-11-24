<?php

namespace App\Command;

use App\Service\Ade\ScheduledCalendarSync;
use Doctrine\DBAL\Exception\ConnectionLost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:sync-calendriers-ade', description: 'Synchroniser les calendriers ADE des comptes actifs')]
final class SyncCalendarsCommand extends Command
{
    public function __construct(private readonly ScheduledCalendarSync $sync)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compter sans HTTP ni écriture');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de calendriers (1 à 100)', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = $input->getOption('limit');
        if (!is_string($limit) || !preg_match('/^[0-9]+$/D', $limit) || (int) $limit < 1 || (int) $limit > 100) {
            $output->writeln('<error>La limite doit être comprise entre 1 et 100.</error>');
            return Command::INVALID;
        }
        try {
            $result = $this->sync->run((int) $limit, (bool) $input->getOption('dry-run'));
        } catch (ConnectionLost) {
            $output->writeln('<error>Connexion SQL perdue pendant la synchronisation ADE.</error>');
            return Command::FAILURE;
        }
        $output->writeln(
            sprintf(
                '%s : %d calendrier(s) sélectionné(s), %d réussi(s), %d échec(s), %d ignoré(s).',
                $input->getOption('dry-run')
                    ? 'Simulation sans HTTP ni écriture'
                    : ($result['verrouille']
                        ? 'Lot déjà verrouillé'
                        : 'Synchronisation ADE'),
                $result['selectionnes'],
                $result['reussi'],
                $result['echec'],
                $result['ignore'],
            ),
        );
        if ($result['projet_actualise'] === false) {
            $output->writeln('Projet annuel ADE indisponible. Les imports continuent avec le dernier réglage connu.');
        }
        return $result['echec'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
