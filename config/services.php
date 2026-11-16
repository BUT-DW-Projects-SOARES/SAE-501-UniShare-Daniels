<?php

use App\Controller\CalendarController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()->set(CalendarController::class)->autowire()->tag('controller.service_arguments');
};
