<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;

require_once __DIR__.'/../vendor/autoload.php';

// Upgrade tests clear these caches. Give each PHPUnit process its own files before Laravel boots.
$bootstrapDirectory = sys_get_temp_dir().'/instituta-tests-'.bin2hex(random_bytes(8));

if (! mkdir($bootstrapDirectory, 0700)) {
    throw new RuntimeException('Unable to create the test bootstrap directory.');
}

register_shutdown_function(static fn () => (new Filesystem)->deleteDirectory($bootstrapDirectory));

if (! mkdir($bootstrapDirectory.'/cache', 0700) || ! mkdir($bootstrapDirectory.'/views', 0700)) {
    throw new RuntimeException('Unable to create the test cache directories.');
}

foreach ([
    'APP_CONFIG_CACHE' => 'cache/config.php',
    'APP_EVENTS_CACHE' => 'cache/events.php',
    'APP_PACKAGES_CACHE' => 'cache/packages.php',
    'APP_ROUTES_CACHE' => 'cache/routes.php',
    'APP_SERVICES_CACHE' => 'cache/services.php',
    'VIEW_COMPILED_PATH' => 'views',
] as $name => $relativePath) {
    $cachePath = $bootstrapDirectory.'/'.$relativePath;
    $_ENV[$name] = $_SERVER[$name] = $cachePath;
    putenv($name.'='.$cachePath);
}
