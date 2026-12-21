<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Foundation theme only registers its publish tag once installed, so a plain Cloud build has to copy its scripts
 * and fonts itself, or /vendor/capell-theme-foundation/* answers 404 until a deploy-time install no serving pod sees.
 */
final class PublishFoundationAssetsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/capell-publish-test-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/vendor/capell-app/theme-foundation/publishes/build/assets', 0755, true);
        mkdir($this->root.'/vendor/capell-app/theme-foundation/resources/fonts', 0755, true);
        file_put_contents($this->root.'/vendor/capell-app/theme-foundation/publishes/build/manifest.json', '{}');
        file_put_contents($this->root.'/vendor/capell-app/theme-foundation/publishes/build/assets/app.js', '//');
        file_put_contents($this->root.'/vendor/capell-app/theme-foundation/resources/fonts/Archivo-Variable.woff2', 'font');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    #[Test]
    public function it_copies_the_theme_scripts_and_fonts_into_public_vendor(): void
    {
        [$status, $output] = $this->publish();

        self::assertSame(0, $status, $output);
        $target = $this->root.'/public/vendor/capell-theme-foundation';
        self::assertFileExists($target.'/manifest.json');
        self::assertFileExists($target.'/assets/app.js');
        self::assertFileExists($target.'/fonts/Archivo-Variable.woff2');
    }

    #[Test]
    public function it_does_nothing_when_the_theme_is_not_installed(): void
    {
        exec('rm -rf '.escapeshellarg($this->root.'/vendor'));

        [$status] = $this->publish();

        self::assertSame(0, $status);
        self::assertDirectoryDoesNotExist($this->root.'/public');
    }

    #[Test]
    public function it_runs_after_every_autoload_dump_so_a_plain_composer_install_publishes_it(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertContains('@php scripts/publish-foundation-assets.php', $composer['scripts']['post-autoload-dump']);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function publish(): array
    {
        exec(sprintf('%s %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg(dirname(__DIR__, 2).'/scripts/publish-foundation-assets.php'), escapeshellarg($this->root)), $lines, $status);

        return [$status, implode("\n", $lines)];
    }
}
