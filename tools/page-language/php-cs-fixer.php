<?php

declare(strict_types=1);

return (new PhpCsFixer\Config())
    ->setUsingCache(false)
    ->setRules([
        'binary_operator_spaces' => true,
        'spaces_inside_parentheses' => true,
        'whitespace_after_comma_in_array' => true,
    ]);
