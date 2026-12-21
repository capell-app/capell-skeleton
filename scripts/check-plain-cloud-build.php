<?php

declare(strict_types=1);

/**
 * Check what a plain Laravel Cloud build leaves behind.
 *
 * Cloud's default build command is `composer install`, `npm ci` and `npm run build`. The site only starts and
 * renders styled when that alone produces:
 *
 *   - the Capell package manifest cache: without it production answers every request, /up included, with HTTP 500
 *     ("The Capell package manifest cache is missing"), so the deployment fails its startup probe;
 *   - the Capell frontend stylesheet in the Vite build: without it the home page is unstyled.
 *
 *   - the Foundation theme's scripts and fonts under public/vendor/capell-theme-foundation: the theme only registers
 *     its publish tag once installed, so without a build-time copy /vendor/capell-theme-foundation/* answers 404.
 *
 * Run it from the project root after those three commands, under the production environment and with an empty,
 * reachable database (DB_DATABASE=:memory:), as Cloud builds:
 *
 *   php scripts/check-plain-cloud-build.php
 *
 * Exit 0 all present, 1 something missing.
 */
$root = dirname(__DIR__);
$problems = [];

if (! is_file($root.'/bootstrap/cache/capell-package-manifests.php')) {
    $problems[] = 'bootstrap/cache/capell-package-manifests.php is missing: composer install must run capell:package-cache.';
}

$manifestPath = $root.'/public/build/manifest.json';
$manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
$frontend = is_array($manifest) ? ($manifest['resources/css/capell/frontend.css']['file'] ?? null) : null;

if (! is_string($frontend)) {
    $problems[] = 'public/build/manifest.json has no resources/css/capell/frontend.css entry: npm run build must generate the Capell frontend stylesheet first.';
} elseif (! is_file($root.'/public/build/'.$frontend)) {
    $problems[] = 'public/build/'.$frontend.' is listed in the Vite manifest but was not written.';
}

foreach (['manifest.json', 'fonts/Archivo-Variable.woff2'] as $asset) {
    if (is_dir($root.'/vendor/capell-app/theme-foundation') && ! is_file($root.'/public/vendor/capell-theme-foundation/'.$asset)) {
        $problems[] = 'public/vendor/capell-theme-foundation/'.$asset.' is missing: composer install must run scripts/publish-foundation-assets.php.';
    }
}

// Serve /up the way production does: as a web request, so a missing cache is an error and not discovered on demand.
$probe = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create('/up'));
echo $response->getStatusCode();
PHP;

$command = sprintf(
    'cd %s && APP_ENV=production APP_DEBUG=false APP_RUNNING_IN_CONSOLE=false %s -d display_errors=0 -r %s 2>/dev/null',
    escapeshellarg($root),
    escapeshellarg(PHP_BINARY),
    escapeshellarg($probe),
);
$status = trim((string) shell_exec($command));

if ($status !== '200') {
    $problems[] = sprintf('GET /up under production answered %s, not 200.', $status === '' ? 'nothing' : $status);
}

if ($problems !== []) {
    fwrite(STDERR, "A plain Cloud build is not enough:\n- ".implode("\n- ", $problems)."\n");

    exit(1);
}

echo "A plain Cloud build leaves the package cache and the frontend stylesheet, and /up answers 200.\n";
