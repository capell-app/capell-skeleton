<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$failures = [];

$composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
$licence = is_array($composer) ? ($composer['license'] ?? null) : null;

if (! is_string($licence) || $licence === '' || strtolower($licence) === 'proprietary') {
    $failures[] = 'composer.json must declare an open licence, not "proprietary".';
}

if (! is_file($root . '/LICENSE') || trim((string) file_get_contents($root . '/LICENSE')) === '') {
    $failures[] = 'LICENSE must exist and contain the licence text.';
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'Licence check passed: ' . $licence . PHP_EOL;
