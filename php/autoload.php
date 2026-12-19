<?php

declare(strict_types=1);

/*
 * Loads Lou Desktop's own PHP classes (LouDesktop\…) and Lou core (Lou\…).
 * The bundled Lou core is LOU_DESKTOP_CORE (set by the app) or the lou/ submodule next to this folder. A newer Lou
 * downloaded into LOU_DESKTOP_UPDATES (the app's data folder, see CoreUpdates) wins over it.
 */

require_once __DIR__ . '/src/CoreUpdates.php';
$bundled = getenv('LOU_DESKTOP_CORE') ?: dirname(__DIR__) . '/lou';
$updates = (string) getenv('LOU_DESKTOP_UPDATES');
$core = $updates !== '' ? \LouDesktop\CoreUpdates::pick($bundled, $updates)['path'] : $bundled;
if (!is_file($core . '/src/autoload.php')) {
    fwrite(STDERR, "Lou core not found at $core\n");
    exit(1);
}
define('LOU_DESKTOP_BUNDLED', $bundled);
define('LOU_DESKTOP_CORE', $core);
require $core . '/src/autoload.php';

// bundled libraries (vendor/README.md): phpseclib for SFTP and what it needs
spl_autoload_register(static function (string $class): void {
    foreach (['phpseclib3\\' => '/vendor/phpseclib/phpseclib/', 'ParagonIE\\ConstantTime\\' => '/vendor/constant_time_encoding/src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'LouDesktop\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
