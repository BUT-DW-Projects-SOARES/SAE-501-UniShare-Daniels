<?php

use App\Twig\NotificationBadgeExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()->set(NotificationBadgeExtension::class)->autowire()->tag('twig.extension');
};
