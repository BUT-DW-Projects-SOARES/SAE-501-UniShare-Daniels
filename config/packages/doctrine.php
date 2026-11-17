<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $dbal = ['url' => '%env(DATABASE_URL)%'];
    if ($container->env() === 'test') {
        $dbal['dbname_suffix'] = '_test';
    }

    $container->extension('doctrine', [
        'dbal' => $dbal,
        'orm' => ['auto_mapping' => false],
    ]);
};
