<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('stimulus', [
        'controller_paths' => ['%kernel.project_dir%/assets/js/controllers'],
        'controllers_json' => '%kernel.project_dir%/assets/js/controllers.json',
    ]);
};
