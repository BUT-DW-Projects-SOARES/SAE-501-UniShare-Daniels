<?php

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';

require dirname(__DIR__, 2) . '/app-sae501-unishare/public/index.php';
