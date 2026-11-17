<?php

// XAMPP ne fournit pas toujours le chemin de configuration à OpenSSL sous Windows.
if (PHP_OS_FAMILY === 'Windows' && !getenv('OPENSSL_CONF')) {
    $unishareOpenSslConfig = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (is_file($unishareOpenSslConfig)) {
        putenv('OPENSSL_CONF=' . $unishareOpenSslConfig);
    }
    unset($unishareOpenSslConfig);
}
