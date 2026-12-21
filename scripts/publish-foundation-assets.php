<?php

declare(strict_types=1);

/**
 * Copy the Foundation theme's scripts and fonts into public/vendor/capell-theme-foundation during the build.
 *
 * The theme registers its `capell-theme-foundation-assets` publish tag only once it is installed, so a plain
 * `vendor:publish` at build time finds nothing, and a publish inside the deploy's `capell:install` happens in a pod
 * the serving pods never see. Copying from the package directly puts the files in the built image, before install.
 * The destinations match the theme's own publish tag, so a later `vendor:publish` overwrites with the same files.
 *
 *   php scripts/publish-foundation-assets.php [project-root]
 *
 * Exit 0 published (or the theme is not installed), 1 a copy failed.
 */
$root = $argv[1] ?? dirname(__DIR__);
$package = $root.'/vendor/capell-app/theme-foundation';

if (! is_dir($package)) {
    echo "Theme Foundation is not installed; nothing to publish.\n";

    exit(0);
}

$copy = static function (string $from, string $to) use (&$copy): int {
    if (! is_dir($from)) {
        return 0;
    }

    if (! is_dir($to) && ! mkdir($to, 0755, true) && ! is_dir($to)) {
        throw new RuntimeException("Cannot create {$to}");
    }

    $count = 0;

    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        if (is_dir($from.'/'.$entry)) {
            $count += $copy($from.'/'.$entry, $to.'/'.$entry);
        } elseif (copy($from.'/'.$entry, $to.'/'.$entry)) {
            $count++;
        } else {
            throw new RuntimeException("Cannot copy {$from}/{$entry}");
        }
    }

    return $count;
};

$target = $root.'/public/vendor/capell-theme-foundation';

try {
    $count = $copy($package.'/publishes/build', $target) + $copy($package.'/resources/fonts', $target.'/fonts');
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");

    exit(1);
}

echo "Published {$count} Theme Foundation files to public/vendor/capell-theme-foundation.\n";
