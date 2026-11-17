<?php

$root = dirname(__DIR__);
$pattern = <<<'REGEX'
~\benv\(['"]?([A-Z0-9_]+)['"]?\)|\benv:\s*['"]([A-Z0-9_]+)['"]~
REGEX;
$required = [];
foreach (['config', 'src'] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));
    foreach ($files as $file) {
        if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'yaml', 'yml', 'xml'], true)) {
            continue;
        }
        preg_match_all($pattern, file_get_contents($file->getPathname()), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $required[$match[1] ?: $match[2]] = true;
        }
    }
}
$declared = [];
foreach (['.env', '.env.test', '.env.dev'] as $name) {
    if (is_file($root . '/' . $name)) {
        preg_match_all('/^\s*(?:export\s+)?([A-Z0-9_]+)=/m', file_get_contents($root . '/' . $name), $matches);
        $declared += array_fill_keys($matches[1], true);
    }
}
$missing = array_keys(array_diff_key($required, $declared));
if ($missing) {
    fwrite(STDERR, 'Variables absentes des fichiers d’environnement versionnés : ' . implode(', ', $missing) . "\n");
    exit(1);
}
echo "Les variables des configurations et des attributs d’injection sont déclarées.\n";
