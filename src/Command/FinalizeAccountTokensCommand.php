<?php

namespace App\Command;

use App\Service\Security\AccountTokenFinalization;
use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:finalize-account-tokens', description: 'Reprendre la finalisation des liens de compte')]
final class FinalizeAccountTokensCommand extends Command
{
    public function __construct(private readonly AccountTokenFinalization $worker)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $stats = $this->worker->run();
        } catch (Exception) {
            $output->writeln('Échec SQL pendant la finalisation des liens de compte.');
            return Command::FAILURE;
        }

        $output->writeln(
            sprintf(
                'Finalisation des liens de compte : traités=%d différés=%d.',
                $stats['processed'],
                $stats['deferred'],
            ),
        );

        return Command::SUCCESS;
    }
}
