<?php

declare(strict_types=1);

// Entry point for the public runner's single-platform --extra-suite option.
$argv[] = '--lab-only';
$argv[0] = __DIR__ . '/acceptance.php';
$_SERVER['argv'][] = '--lab-only';
require $argv[0];
