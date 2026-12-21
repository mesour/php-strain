<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// An optional file read with its failure suppressed, as projects do with local overrides; it does not exist.
$optional = @file_get_contents(__DIR__ . '/optional-local-config.php');
