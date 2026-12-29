<?php

declare(strict_types=1);

// Servidor de desarrollo local. Conserva la lectura de cambios del código y del .env.
require dirname(__DIR__).'/vendor/autoload.php';
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
$port = filter_var($argv[1] ?? '8000', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
if ($port === false) {
    fwrite(STDERR, "Uso: php tools/serve-local.php [puerto entre 1024 y 65535]\n");
    exit(2);
}
$command = [PHP_BINARY];
$opcache = PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY).'/ext/php_opcache.dll' : rtrim((string) ini_get('extension_dir'), '/').'/opcache.so';
if (! extension_loaded('Zend OPcache') && is_file($opcache)) {
    array_push($command, '-d', 'zend_extension='.$opcache);
}
array_push($command, '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=1', '-d', 'opcache.revalidate_freq=0', '-S', '127.0.0.1:'.$port, '-t', $root.'/public', $root.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
$server = new Process($command, $root.'/public');
$server->setTimeout(null);
echo "SIGMOV: servidor local http://127.0.0.1:$port (Ctrl+C para detener).\n";
exit($server->run(static function (string $type, string $output): void {
    echo $output;
}));
