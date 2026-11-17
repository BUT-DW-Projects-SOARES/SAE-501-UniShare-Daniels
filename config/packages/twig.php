<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('twig', [
        'default_path' => '%kernel.project_dir%/templates',
    ]);
    if ($container->env() === 'test') {
        // Les tests locaux doivent voir les templates modifiés sans conserver un faux succès.
        $container->extension('twig', ['auto_reload' => true]);
    }
};
