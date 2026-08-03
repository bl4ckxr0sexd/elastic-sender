<?php

declare(strict_types=1);

/**
 * Shared bootstrap for the CLI entrypoints (bin/enqueue.php, bin/dispatch.php).
 * Loads the Composer autoloader (with a fallback if `composer install` has not
 * run yet), reads .env, and returns [Config, PDO].
 *
 * @return array{0: \ElasticSender\Config, 1: \PDO}
 */

use ElasticSender\Config;
use ElasticSender\Database;

$root = __DIR__;

// Prefer Composer's autoloader (needed for the CSS-inlining dependency).
$composerAutoload = $root . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
} else {
    // Minimal PSR-4 fallback so the queue still works before `composer install`.
    // NOTE: CSS inlining silently no-ops without the Composer dependency.
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'ElasticSender\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $file = $root . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
    fwrite(STDERR, "[warn] vendor/autoload.php not found — run `composer install` to enable CSS inlining.\n");
}

$config = Config::load($root . '/.env');
$pdo    = Database::connect($config);

return [$config, $pdo];
