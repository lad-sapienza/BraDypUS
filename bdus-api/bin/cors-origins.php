#!/usr/bin/env php
<?php

/**
 * CORS origins of an application: the sites whose pages may call it from a browser.
 * The same list as Configuration → App settings, for an installation where no
 * page of the interface runs on the API's own host.
 *
 *   php bin/cors-origins.php <app>                        show the list
 *   php bin/cors-origins.php <app> https://a https://b    replace it
 *   php bin/cors-origins.php <app> --clear                empty it
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__) . '/';
define('MAIN_DIR', $root);
require $root . 'vendor/autoload.php';
error_reporting(E_ALL & ~E_DEPRECATED);

$args = array_slice($argv, 1);
$app  = array_shift($args);
if (!$app || !is_dir($root . 'projects/' . $app)) {
    fwrite(STDERR, "usage: php bin/cors-origins.php <app> [origin ...|--clear]\n");
    exit(1);
}

try {
    $db = new \DB\DB($app);
    if ($args) {
        $origins = $args === ['--clear'] ? [] : \Http\Cors::normalize($args);
        if (!\Config\AppSettings::saveCorsOrigins($db, $origins)) {
            throw new \RuntimeException('not saved: upgrade the application first (php bin/upgrade-app.php --app $app)');
        }
    }
    echo implode("\n", \Config\AppSettings::getCorsOrigins($db) ?: ['(none)']), "\n";
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, "not an origin (expected http(s)://host[:port]): {$e->getMessage()}\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
