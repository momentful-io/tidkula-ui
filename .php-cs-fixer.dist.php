<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS3.0' => true,
        'declare_strict_types' => true,
        'method_argument_space' => ['after_heredoc' => false, 'on_multiline' => 'ensure_fully_multiline'],
        'new_expression_parentheses' => ['use_parentheses' => true],
        'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
        'fully_qualified_strict_types' => ['import_symbols' => true],
        'no_unused_imports' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const'], 'sort_algorithm' => 'alpha'],
    ])
    ->setFinder(Finder::create()
        ->in([__DIR__ . '/src', __DIR__ . '/dev', __DIR__ . '/tests', __DIR__ . '/config', __DIR__ . '/public'])
        ->notName('reference.php')
        ->append([__FILE__, __DIR__ . '/bin/console']));
