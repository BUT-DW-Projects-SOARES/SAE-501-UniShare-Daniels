<?php

namespace App\Command;

use App\Service\Notification\RideMailQueue;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:ride-mails:send', description: 'Livrer la file des courriels de covoiturage')]
final class SendRideMailsCommand extends Command
{
    public function __construct(private readonly RideMailQueue $queue)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Limiter l'attente SMTP pour qu'un serveur lent ne monopolise pas le traitement du lot.
        $socketTimeout = ini_set('default_socket_timeout', '5');
        try {
            $stats = $this->queue->run();
        } catch (Exception | RetryableException) {
            $output->writeln('Échec SQL pendant le traitement des courriels de covoiturage.');

            return Command::FAILURE;
        } finally {
            if ($socketTimeout !== false) {
                ini_set('default_socket_timeout', $socketTimeout);
            }
        }
        $output->writeln(
            sprintf(
                'Courriels de covoiturage : envoyés=%d relances=%d refusés=%d incertains=%d expirés=%d ignorés=%d.',
                $stats['sent'],
                $stats['retry'],
                $stats['rejected'],
                $stats['uncertain'],
                $stats['expired'],
                $stats['skipped'],
            ),
        );

        return Command::SUCCESS;
    }
}
