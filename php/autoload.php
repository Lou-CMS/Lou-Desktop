<?php

declare(strict_types=1);

/*
 * Loads Lou Desktop's own PHP classes (LouDesktop\…) and Lou core (Lou\…).
 * Lou core is found through LOU_DESKTOP_CORE (set by the app) or the lou/ submodule next to this folder.
 */

$core = getenv('LOU_DESKTOP_CORE') ?: dirname(__DIR__) . '/lou';
if (!is_file($core . '/src/autoload.php')) {
    fwrite(STDERR, "Lou core not found at $core\n");
    exit(1);
}
define('LOU_DESKTOP_CORE', $core);
require $core . '/src/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'LouDesktop\\')) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
