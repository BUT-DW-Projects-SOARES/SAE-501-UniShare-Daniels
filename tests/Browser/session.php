<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'session' => [
            'storage_factory_id' => 'session.storage.factory.native',
            'save_path' => '%kernel.project_dir%/var/sessions',
        ],
    ]);
};
