<?php
/**
 * Test bootstrap. The suite runs without an ownCloud installation: the few
 * OCP classes the app touches are replaced by minimal stubs (tests/stubs),
 * and the app's own classes are autoloaded from lib/.
 */

require __DIR__ . '/vendor/autoload.php';   // PHPUnit (tests/composer.json)
require __DIR__ . '/../vendor/autoload.php'; // App runtime deps (Duo SDK, php-jwt)
require __DIR__ . '/stubs/ocp.php';
require __DIR__ . '/stubs/template_functions.php';

spl_autoload_register(function ($class) {
    $prefix = 'OCA\\Duo\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/../lib/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/Fakes.php';
