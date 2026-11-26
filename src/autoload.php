<?php

declare(strict_types=1);

// Loads the Composer autoloader. Filevora needs Composer because it depends on
// guzzlehttp/psr7 and the PSR interfaces. Run `composer install` first.
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('Filevora dependencies are missing. Run `composer install` in the package root.');
}

require $autoload;
