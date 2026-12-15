<?php

use App\Security\User;
use App\Security\UserProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()->set(UserProvider::class)->autowire();
    $container->extension('security', [
        'password_hashers' => [User::class => 'auto'],
        'providers' => ['unishare_users' => ['id' => UserProvider::class]],
        'firewalls' => [
            'dev' => ['pattern' => '^/(?:_profiler|_wdt|assets)/', 'security' => false],
            'main' => [
                'lazy' => true,
                'provider' => 'unishare_users',
                'login_throttling' => ['max_attempts' => 5, 'interval' => '1 minute'],
                'form_login' => [
                    'login_path' => 'unishare_login',
                    'check_path' => 'unishare_login',
                    'default_target_path' => 'unishare_calendar',
                    'username_parameter' => 'email',
                    'password_parameter' => 'password',
                    'enable_csrf' => true,
                ],
                'remember_me' => [
                    'name' => 'UNISHARE_REMEMBERME',
                    'secret' => '%kernel.secret%',
                    'lifetime' => 31536000,
                    'samesite' => 'lax',
                ],
                'logout' => [
                    'path' => 'unishare_logout',
                    'target' => 'unishare_login',
                    'enable_csrf' => true,
                ],
            ],
        ],
        'access_control' => [
            ['path' => '^/admin(?:/|$)', 'roles' => 'ROLE_ADMIN'],
            [
                'path' => '^/(?:calendrier|trajets|statistiques|compte|notifications)(?:/|$)',
                'roles' => 'IS_AUTHENTICATED_REMEMBERED',
            ],
        ],
    ]);
};
