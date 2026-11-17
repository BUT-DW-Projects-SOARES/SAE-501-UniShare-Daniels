<?php

/** Les versions épinglées sont installées localement par AssetMapper. */
return [
    '@symfony/stimulus-bundle' => ['path' => './vendor/symfony/stimulus-bundle/assets/dist/loader.js'],
    'app' => [
        'path' => './assets/js/app.js',
        'entrypoint' => true,
    ],
    '@hotwired/turbo' => [
        'version' => '8.0.23',
    ],
    '@hotwired/stimulus' => [
        'version' => '3.2.2',
    ],
    'bootstrap' => [
        'version' => '5.3.8',
    ],
    'bootstrap/dist/css/bootstrap.min.css' => [
        'version' => '5.3.8',
        'type' => 'css',
    ],
    '@popperjs/core' => [
        'version' => '2.11.8',
    ],
];
