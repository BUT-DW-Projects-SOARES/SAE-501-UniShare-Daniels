<?php

namespace App\Command;

use App\Service\Notification\PushWorker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:push:send', description: 'Livrer la file Push après commit')]
final class PushSendCommand extends Command
{
    public function __construct(private readonly PushWorker $worker)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('watch', null, InputOption::VALUE_NONE, 'Surveiller la file locale toutes les deux secondes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $watch = (bool) $input->getOption('watch');
        do {
            $processed = $this->worker->run();
            $stats = $this->worker->statistics();
            if ($processed > 0 || array_sum($stats) > 0 || !$watch) {
                $output->writeln(
                    sprintf(
                        '%d livraison(s) Push traitée(s), envoyés=%d reprises=%d rejets=%d expirés=%d.',
                        $processed,
                        $stats['sent'],
                        $stats['retried'],
                        $stats['rejected'],
                        $stats['expired'],
                    ),
                );
            }
            if ($watch) {
                sleep(2);
            }
        } while ($watch);
        return Command::SUCCESS;
    }
}
