<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php54\Rector\Array_\LongArrayToShortArrayRector;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPhpVersion(PhpVersion::PHP_84)
    ->withRules([LongArrayToShortArrayRector::class])
    ->withCache(cacheDirectory: getcwd().'/cache', containerCacheDirectory: getcwd().'/container-cache')
    ->withoutParallel();
