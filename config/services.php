<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('App\\Controller\\', '../src/Controller/')->tag('controller.service_arguments');
    $services->load('App\\Service\\', '../src/Service/');
    $services->load('App\\Repository\\', '../src/Repository/');
    $services->set(App\Command\PurgeAccountsCommand::class);
    $services->set(App\Command\PurgePresenceCommand::class);
    $services
        ->set(App\Service\Notification\ConfigurableMailerTransport::class)
        ->decorate('mailer.transports')
        ->arg('$defaultTransport', service(App\Service\Notification\ConfigurableMailerTransport::class . '.inner'))
        ->arg('$factory', service('mailer.transport_factory'));
};
