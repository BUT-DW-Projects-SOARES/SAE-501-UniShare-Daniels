<?php

// UniShare utilise un verrou d’activité partagé.
$vhost = dirname(__DIR__, 2);
$activityLockPath = $vhost . '/.unishare-activity.lock';
$activityLock = is_link($activityLockPath) ? false : @fopen($activityLockPath, 'rb');
$maintenance = $vhost . '/.unishare-maintenance';
$underMaintenance = file_exists($maintenance) || is_link($maintenance);
if (
    $activityLock === false ||
    ($underMaintenance ? !defined('UNISHARE_PUBLICATION_PROBE') : !flock($activityLock, LOCK_SH | LOCK_NB))
) {
    http_response_code(503);
    header('Cache-Control: no-store');
    exit('UniShare est momentanément indisponible.');
}

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';

require $vhost . '/app-sae501-unishare/public/index.php';
