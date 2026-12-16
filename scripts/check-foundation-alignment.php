<?php

declare(strict_types=1);

/**
 * Resolve this starter's dependencies afresh and fail when the Foundation packages do not land on one release.
 *
 * capell:doctor's "Foundation package version alignment" check is Critical and requires capell-app/core, admin,
 * frontend and marketplace to be installed at the same X.Y.Z. A starter dependency that conflicts with the newest
 * Core makes Composer hold some of them back (2026-12-15: capell-app/installer ^1.0 against Core v1.0.92 and later
 * left core, admin and marketplace on v1.0.91 and frontend on v1.0.92), the installer's own doctor step then failed,
 * and a new project ended half installed. Run this before shipping a change to composer.json.
 *
 *   php scripts/check-foundation-alignment.php                   resolve this starter's composer.json against Packagist
 *   php scripts/check-foundation-alignment.php --composer-json=F resolve another composer.json (the tests use fixtures)
 *   php scripts/check-foundation-alignment.php --lock=F          check an existing composer.lock without resolving
 *
 * Exit 0 aligned, 1 not aligned or unresolvable, 2 usage.
 */
const FOUNDATION_PACKAGES = ['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'];

/** @param array<string, mixed> $lock */
function foundationVersions(array $lock): array
{
    $versions = [];
    foreach ($lock['packages'] ?? [] as $package) {
        if (is_array($package) && in_array($package['name'] ?? null, FOUNDATION_PACKAGES, true)) {
            $versions[(string) $package['name']] = (string) ($package['version'] ?? '');
        }
    }
    ksort($versions);

    return $versions;
}

/** @param array<string, string> $versions */
function alignmentProblem(array $versions): ?string
{
    $missing = array_diff(FOUNDATION_PACKAGES, array_keys($versions));
    if ($missing !== []) {
        return 'The resolution does not include '.implode(', ', $missing).'.';
    }

    $comparable = array_filter($versions, static fn (string $version): bool => preg_match('/^v?\d+\.\d+\.\d+$/', $version) === 1);
    if (count($comparable) !== count($versions)) {
        return 'Alignment cannot be established: '.json_encode(array_diff_key($versions, $comparable), JSON_UNESCAPED_SLASHES).' is not a plain release.';
    }

    if (count(array_unique(array_map(static fn (string $version): string => ltrim($version, 'v'), $versions))) > 1) {
        return 'The Foundation packages resolve to different releases: '.json_encode($versions, JSON_UNESCAPED_SLASHES)
            .'. A dependency of this starter probably conflicts with the newest Core; find it with composer why-not capell-app/core <newest>.';
    }

    return null;
}

/** @return array{0: int, 1: string} exit code and output */
function run(string $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    if (! is_resource($process)) {
        return [1, 'Could not start '.$command];
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

$options = getopt('', ['composer-json::', 'lock::']);
$lockPath = is_string($options['lock'] ?? null) ? $options['lock'] : null;

if ($lockPath === null) {
    $manifest = is_string($options['composer-json'] ?? null) ? $options['composer-json'] : dirname(__DIR__).'/composer.json';
    if (! is_file($manifest)) {
        fwrite(STDERR, "No composer.json at {$manifest}\n");
        exit(2);
    }

    $directory = sys_get_temp_dir().'/capell-alignment-'.bin2hex(random_bytes(6));
    mkdir($directory);
    register_shutdown_function(static function () use ($directory): void {
        array_map('unlink', glob($directory.'/*') ?: []);
        @rmdir($directory);
    });
    copy($manifest, $directory.'/composer.json');
    // Resolution only: no download, no scripts, no plugins. Extensions of the runner are ignored, the starter's own PHP pin
    // (config.platform.php) is not, so a Foundation package that raises its PHP floor is held back here as it would be in an install.
    // A fresh resolution ignores any committed lock.
    [$status, $output] = run('composer update --no-install --no-scripts --no-plugins --no-interaction --ignore-platform-req="ext-*" --no-audit', $directory);
    $lockPath = $directory.'/composer.lock';
    if ($status !== 0 || ! is_file($lockPath)) {
        fwrite(STDERR, "Composer could not resolve the starter's dependencies (exit {$status}):\n{$output}\n");
        exit(1);
    }
}

$lock = json_decode((string) file_get_contents($lockPath), true);
if (! is_array($lock)) {
    fwrite(STDERR, "{$lockPath} is not a composer.lock\n");
    exit(2);
}

$versions = foundationVersions($lock);
$problem = alignmentProblem($versions);
if ($problem !== null) {
    fwrite(STDERR, $problem."\n");
    exit(1);
}

echo 'Foundation packages aligned at '.ltrim((string) reset($versions), 'v').PHP_EOL;
