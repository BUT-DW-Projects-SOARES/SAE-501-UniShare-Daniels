<?php

use App\Command\SeedDemoCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()->set(SeedDemoCommand::class)->autowire()->autoconfigure();
};
