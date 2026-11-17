<?php

use App\Command\SeedUsersCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()->set(SeedUsersCommand::class)->autowire()->autoconfigure();
};
