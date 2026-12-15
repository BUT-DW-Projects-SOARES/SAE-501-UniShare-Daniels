<?php

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $framework = [
        'secret' => '%env(APP_SECRET)%',
        'session' => ['name' => 'UNISHARESESSID', 'cookie_secure' => 'auto', 'cookie_samesite' => 'lax'],
        'csrf_protection' => true,
    ];
    if ($container->env() === 'test') {
        $framework['test'] = true;
        $framework['session']['storage_factory_id'] = 'session.storage.factory.mock_file';
    }

    $container->extension('framework', $framework);
};
