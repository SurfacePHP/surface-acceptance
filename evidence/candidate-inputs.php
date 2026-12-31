<?php
declare(strict_types=1);

// Prepare only the metadata on a disposable checkout. No refs or releases are written.
require 'scripts/cli.php';
ensure(getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && is_file('../verified.json'), 'Missing hosted verification');
$file = 'scripts/component-versions.json';
$pins = readJson($file);
$previous = $pins->sdk;
ensure($previous === '1.0.0-rc.6' && $pins->studio === $previous, 'Unexpected starting version');
$next = substr($previous, 0, -1) . ((int) substr($previous, -1) + 1);
$pins->sdk = $pins->studio = $next;
writeJson($file, $pins);
$path = 'tests/catalog-baseline.php';
$text = str_replace([$previous, 'Wrong RC.6 input'], [$next, 'Wrong candidate input'], file_get_contents($path), $n);
ensure($n === 3, 'Unexpected catalog guard');
$marker = '$baselines = [' . "\n";
$digest = 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa';
$text = str_replace($marker, $marker . "    '$previous' => '$digest',\n", $text, $n);
ensure($n === 1 && file_put_contents($path, $text) === strlen($text), 'Cannot add historical catalog');
