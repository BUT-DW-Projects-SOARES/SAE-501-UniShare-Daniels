<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $container->parameters()->set('push_vapid_subject', 'mailto:unishare@soares.etu.mmi-unistra.fr');
    $container
        ->parameters()
        ->set('account_token_receipt_directory', '%kernel.project_dir%/var/token-outcomes/%kernel.environment%');
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->load('App\\Controller\\', '../src/Controller/')->tag('controller.service_arguments');
    $services->load('App\\Service\\', '../src/Service/');
    $services->load('App\\Repository\\', '../src/Repository/');
    $services->set(App\Command\PurgeAccountsCommand::class);
    $services->set(App\Command\PurgePresenceCommand::class);
    $services->set(App\Command\PushKeysCommand::class);
    $services->set(App\Command\PushSendCommand::class);
    $services->set(App\Command\SendRideMailsCommand::class);
    $services->set(App\Command\SyncCalendarsCommand::class);
    $services->set(App\Command\FinalizeAccountTokensCommand::class);
    $services
        ->set(App\Service\Notification\UniShareSmtpTransportFactory::class)
        ->tag('mailer.transport_factory', ['priority' => 100]);
    $services
        ->set(App\Service\Notification\ConfigurableMailerTransport::class)
        ->decorate('mailer.transports')
        ->arg('$defaultTransport', service(App\Service\Notification\ConfigurableMailerTransport::class . '.inner'))
        ->arg('$factory', service('mailer.transport_factory'));
};
