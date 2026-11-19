<?php

use App\Command\SeedDemoCommand;
use App\Command\SeedUsersCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\env;

return static function (ContainerConfigurator $container): void {
    $container
        ->services()
        ->set(SeedUsersCommand::class)
        ->autowire()
        ->autoconfigure()
        ->arg('$environment', '%kernel.environment%')
        ->arg('$productionPassword', env('DEMO_ACCOUNT_PASSWORD'))
        ->arg('$productionAdminPassword', env('DEMO_ADMIN_PASSWORD'))
        ->arg('$useLocalPassword', env('DEMO_USE_LOCAL_PASSWORD')->bool());

    $container
        ->services()
        ->set(SeedDemoCommand::class)
        ->autowire()
        ->autoconfigure()
        ->arg('$environment', '%kernel.environment%')
        ->arg('$allowProduction', env('DEMO_EXAMPLES_ENABLED')->bool());
};
