<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A starter dependency that conflicts with the newest Core holds some Foundation packages back, so capell:doctor's
 * Critical "Foundation package version alignment" check fails and the installer stops at its health summary.
 */
final class FoundationAlignmentTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/capell-alignment-test-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    #[Test]
    public function it_passes_a_lock_whose_foundation_packages_share_a_release(): void
    {
        [$status, $output] = $this->check('--lock='.$this->lock(['core' => 'v1.0.95', 'admin' => 'v1.0.95', 'frontend' => 'v1.0.95', 'marketplace' => 'v1.0.95']));

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('aligned at 1.0.95', $output);
    }

    #[Test]
    public function it_fails_the_lock_the_installer_dependency_produced(): void
    {
        [$status, $output] = $this->check('--lock='.$this->lock(['core' => 'v1.0.91', 'admin' => 'v1.0.91', 'frontend' => 'v1.0.92', 'marketplace' => 'v1.0.91']));

        self::assertSame(1, $status);
        self::assertStringContainsString('resolve to different releases', $output);
        self::assertStringContainsString('composer why-not capell-app/core', $output);
    }

    #[Test]
    public function it_fails_a_resolution_that_leaves_out_a_foundation_package(): void
    {
        [$status, $output] = $this->check('--lock='.$this->lock(['core' => 'v1.0.95', 'admin' => 'v1.0.95', 'frontend' => 'v1.0.95']));

        self::assertSame(1, $status);
        self::assertStringContainsString('does not include capell-app/marketplace', $output);
    }

    #[Test]
    public function it_fails_a_fresh_resolution_where_the_installer_dependency_holds_core_back(): void
    {
        $this->requireComposer();

        [$status, $output] = $this->check('--composer-json='.$this->manifest(withInstaller: true));

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('resolve to different releases', $output);
    }

    #[Test]
    public function it_passes_a_fresh_resolution_without_the_conflicting_dependency(): void
    {
        $this->requireComposer();

        [$status, $output] = $this->check('--composer-json='.$this->manifest(withInstaller: false));

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('aligned at 1.0.92', $output);
    }

    #[Test]
    public function it_reports_an_unresolvable_manifest_instead_of_passing(): void
    {
        $this->requireComposer();
        $path = $this->directory.'/impossible.json';
        file_put_contents($path, json_encode([
            'name' => 'example/impossible',
            'repositories' => [['packagist.org' => false]],
            'require' => ['capell-app/core' => '^1.0'],
        ], JSON_THROW_ON_ERROR));

        [$status, $output] = $this->check('--composer-json='.$path);

        self::assertSame(1, $status);
        self::assertStringContainsString('could not resolve', $output);
    }

    #[Test]
    public function it_removes_the_temporary_directory_of_a_fresh_resolution(): void
    {
        $this->requireComposer();
        $before = glob(sys_get_temp_dir().'/capell-alignment-*') ?: [];

        $this->check('--composer-json='.$this->manifest(withInstaller: false));

        self::assertSame([], array_values(array_diff(glob(sys_get_temp_dir().'/capell-alignment-*') ?: [], $before)));
    }

    /** @return array{0: int, 1: string} */
    private function check(string $argument): array
    {
        $script = dirname(__DIR__, 2).'/scripts/check-foundation-alignment.php';
        $process = proc_open([PHP_BINARY, $script, $argument], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    /** @param array<string, string> $versions */
    private function lock(array $versions): string
    {
        $path = $this->directory.'/composer.lock';
        file_put_contents($path, json_encode([
            'packages' => array_map(static fn (string $name, string $version): array => ['name' => 'capell-app/'.$name, 'version' => $version], array_keys($versions), $versions),
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    /**
     * Package repositories that reproduce 2026-12-15 without the network: Core 1.0.92 conflicts with the installer,
     * which stays on 1.0.91; admin 1.0.92 needs Core 1.0.92; frontend 1.0.92 still accepts Core 1.0.91.
     */
    private function manifest(bool $withInstaller): string
    {
        $groups = [
            'core' => [['1.0.91', []], ['1.0.92', ['conflict' => ['capell-app/installer' => '*']]]],
            'installer' => [['1.0.91', ['require' => ['capell-app/core' => '^1.0.91']]]],
            'admin' => [['1.0.91', ['require' => ['capell-app/core' => '^1.0.91']]], ['1.0.92', ['require' => ['capell-app/core' => '^1.0.92']]]],
            'frontend' => [['1.0.91', ['require' => ['capell-app/core' => '^1.0.91']]], ['1.0.92', ['require' => ['capell-app/core' => '^1.0.91']]]],
            'marketplace' => [['1.0.91', ['require' => ['capell-app/core' => '^1.0.91']]], ['1.0.92', ['require' => ['capell-app/core' => '^1.0.92']]]],
        ];

        // Composer reads a package name from the first repository that lists it, so every release of one name goes in one entry.
        $repositories = [['packagist.org' => false]];
        foreach ($groups as $name => $releases) {
            $repositories[] = [
                'type' => 'package',
                'package' => array_map(static fn (array $release): array => array_merge([
                    'name' => 'capell-app/'.$name,
                    'version' => $release[0],
                    'dist' => ['type' => 'zip', 'url' => 'https://example.test/'.$name.'-'.$release[0].'.zip'],
                ], $release[1]), $releases),
            ];
        }

        $require = [
            'capell-app/core' => '^1.0',
            'capell-app/admin' => '^1.0',
            'capell-app/frontend' => '^1.0',
            'capell-app/marketplace' => '^1.0',
        ];
        if ($withInstaller) {
            $require['capell-app/installer'] = '^1.0';
        }

        $path = $this->directory.'/composer.json';
        file_put_contents($path, json_encode(['name' => 'example/starter', 'repositories' => $repositories, 'require' => $require], JSON_THROW_ON_ERROR));

        return $path;
    }

    private function requireComposer(): void
    {
        exec('composer --version 2>&1', $ignored, $status);
        if ($status !== 0) {
            // CI must prove the fresh resolution; a missing Composer there is a broken runner, not a reason to skip.
            getenv('CI') === false ? self::markTestSkipped('Composer is not on PATH.') : self::fail('Composer is not on PATH in CI, so the fresh-resolution tests cannot run.');
        }
    }
}
