<?php

namespace App\Command;

use App\Service\Notification\PushWorker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:push:send', description: 'Livrer la file Push après commit')]
final class PushSendCommand extends Command
{
    public function __construct(private readonly PushWorker $worker)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('%d livraison(s) Push traitée(s).', $this->worker->run()));
        return Command::SUCCESS;
    }
}
