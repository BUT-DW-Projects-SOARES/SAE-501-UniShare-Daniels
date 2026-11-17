<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $dbal = [
        'url' => '%env(DATABASE_URL)%',
        'types' => ['utc_datetime_immutable' => App\Doctrine\UtcDateTimeImmutableType::class],
    ];
    if ($container->env() === 'test') {
        $dbal['dbname_suffix'] = '_test';
    }

    $container->extension('doctrine', [
        'dbal' => $dbal,
        'orm' => [
            'auto_mapping' => false,
            'mappings' => [
                'App' => [
                    'type' => 'attribute',
                    'dir' => '%kernel.project_dir%/src/Entity',
                    'prefix' => 'App\\Entity',
                    'is_bundle' => false,
                ],
            ],
        ],
    ]);
};
