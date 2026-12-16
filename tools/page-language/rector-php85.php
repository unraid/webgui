<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

// Load only the 8.5 set. withPhpSets() includes the rules for earlier releases too.
$rectorRoot = dirname((new ReflectionClass(RectorConfig::class))->getFileName(), 3);
$php85Set = $rectorRoot.'/config/set/php85.php';
if (!is_file($php85Set)) {
    throw new RuntimeException('This profile expects the PHP 8.5 set bundled with Rector 2.9.6.');
}

return RectorConfig::configure()
    ->withPhpVersion(PhpVersion::PHP_85)
    ->withSets([$php85Set])
    ->withCache(cacheDirectory: getcwd().'/cache', containerCacheDirectory: getcwd().'/container-cache')
    ->withoutParallel();
