<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPhpVersion(PhpVersion::PHP_85)
    ->withPhpSets(php85: true)
    ->withCache(cacheDirectory: getcwd().'/cache', containerCacheDirectory: getcwd().'/container-cache')
    ->withoutParallel();
