<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'asset_mapper' => [
            'paths' => ['%kernel.project_dir%/assets/'],
            'importmap_polyfill' => false,
            'missing_import_mode' => 'strict',
        ],
    ]);
};
