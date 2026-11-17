<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/openssl.php';

(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');
