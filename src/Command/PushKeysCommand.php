<?php

namespace App\Command;

use Minishlink\WebPush\VAPID;
use App\Service\Notification\PushConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:push:keys', description: 'Installer les clés VAPID privées une seule fois')]
final class PushKeysCommand extends Command
{
    public function __construct(#[Autowire('%kernel.project_dir%')] private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $directory = $this->projectDir . '/var/push';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            return Command::FAILURE;
        }
        $lock = fopen($directory . '/install.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return Command::FAILURE;
        }
        try {
            $path = $directory . '/vapid.json';
            // Les abonnements existants dépendent de cette paire VAPID. La remplacer les rendrait inutilisables.
            if (is_file($path)) {
                try {
                    $keys = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($keys)) {
                        throw new \RuntimeException();
                    }
                    VAPID::validate(['subject' => 'mailto:unishare@soares.etu.mmi-unistra.fr'] + $keys);
                    if (!PushConfiguration::validKeyPair($keys)) {
                        throw new \RuntimeException();
                    }
                } catch (\Throwable) {
                    $output->writeln(
                        '<error>Clés VAPID illisibles. Restaurez le stockage privé avant de déployer.</error>',
                    );
                    return Command::FAILURE;
                }
                $output->writeln('Clés VAPID existantes conservées.');
                return Command::SUCCESS;
            }
            $temporary = tempnam($directory, '.vapid-');
            if ($temporary === false) {
                return Command::FAILURE;
            }
            try {
                chmod($temporary, 0600);
                $contents = json_encode(VAPID::createVapidKeys(), JSON_THROW_ON_ERROR);
                if (file_put_contents($temporary, $contents) !== strlen($contents)) {
                    return Command::FAILURE;
                }
                if (!rename($temporary, $path)) {
                    return Command::FAILURE;
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
            $output->writeln('Clés VAPID installées dans le stockage privé.');
            return Command::SUCCESS;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
