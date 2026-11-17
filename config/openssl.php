<?php

// OpenSSL lit ce chemin au démarrage de PHP, avant tout appel à putenv.
if (PHP_OS_FAMILY === 'Windows' && PHP_SAPI === 'cli' && !getenv('OPENSSL_CONF')) {
    $unishareOpenSslConfig = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (is_file($unishareOpenSslConfig)) {
        putenv('OPENSSL_CONF=' . $unishareOpenSslConfig);
        $unishareOpenSslProcess = proc_open(
            [PHP_BINARY, ...$_SERVER['argv']],
            [STDIN, STDOUT, STDERR],
            $unishareOpenSslPipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($unishareOpenSslProcess)) {
            throw new RuntimeException('Impossible de relancer PHP avec la configuration OpenSSL de XAMPP.');
        }
        exit(proc_close($unishareOpenSslProcess));
    }
    unset($unishareOpenSslConfig);
}
