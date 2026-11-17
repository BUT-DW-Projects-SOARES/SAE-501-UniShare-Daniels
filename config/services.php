<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire();
    $services->load('App\\Controller\\', '../src/Controller/')->tag('controller.service_arguments');
    $services->load('App\\Service\\', '../src/Service/');
};
