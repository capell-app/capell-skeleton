<?php

declare(strict_types=1);

namespace Tests\Unit;

use Capell\Core\Console\Commands\InstallCommand;
use Capell\Marketplace\Jobs\AbstractMarketplaceOperationJob;
use Capell\Marketplace\Jobs\ResumeMarketplaceInstallFlowJob;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class StarterContractTest extends TestCase
{
    #[Test]
    public function it_requires_the_exact_stable_split_capell_architecture(): void
    {
        $composer = $this->composerManifest();
        $requirements = $composer['require'] ?? [];
        $capellRequirements = array_filter(
            $requirements,
            static fn (string $package): bool => str_starts_with($package, 'capell-app/'),
            ARRAY_FILTER_USE_KEY,
        );

        self::assertSame('project', $composer['type'] ?? null);
        self::assertSame([
            'capell-app/core' => '^1.0',
            'capell-app/admin' => '^1.0',
            'capell-app/frontend' => '^1.0',
            'capell-app/theme-foundation' => '^1.0.64',
            'capell-app/layout-builder' => '^1.0.65',
            'capell-app/marketplace' => '^1.0',
            'capell-app/navigation' => '^1.0',
            'capell-app/welcome-tour' => '^1.0',
        ], $capellRequirements);
        self::assertArrayNotHasKey('capell-app/capell', $requirements);
        self::assertArrayNotHasKey('capell-app/foundation-theme', $requirements);
        self::assertArrayNotHasKey('capell-app/installer', $requirements);
    }

    #[Test]
    public function it_does_not_require_a_package_that_another_requirement_replaces(): void
    {
        $required = array_keys($this->composerManifest()['require']);
        $replaced = [];

        foreach ($required as $package) {
            $manifest = dirname(__DIR__, 2).'/vendor/'.$package.'/composer.json';

            if (! is_file($manifest)) {
                continue;
            }

            $replaces = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR)['replace'] ?? [];

            foreach (array_intersect(array_keys($replaces), $required) as $obsolete) {
                $replaced[] = $obsolete.' is replaced by '.$package;
            }
        }

        self::assertSame([], $replaced);
    }

    #[Test]
    public function every_capell_view_path_in_the_admin_theme_exists(): void
    {
        $root = dirname(__DIR__, 2);
        $css = (string) file_get_contents($root.'/resources/css/filament/admin/theme.css');
        preg_match_all("#@source '\.\./\.\./\.\./\.\./(vendor/capell-app/[^*']+)/\*\*#", $css, $matches);

        self::assertNotEmpty($matches[1]);
        self::assertSame([], array_values(array_filter($matches[1], static fn (string $path): bool => ! is_dir($root.'/'.$path))));
    }

    #[Test]
    public function it_builds_the_admin_theme_where_the_capell_admin_panel_loads_it(): void
    {
        $root = dirname(__DIR__, 2);
        $provider = (string) file_get_contents($root.'/vendor/capell-app/admin/src/Providers/Filament/AdminPanelProvider.php');

        self::assertSame(1, preg_match("/->viteTheme\\('([^']+)', '([^']+)'\\)/", $provider, $theme), 'The Capell admin panel no longer declares a Vite theme.');
        [, $themeInput, $buildDirectory] = $theme;

        $package = json_decode((string) file_get_contents($root.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $buildScript = $package['scripts']['build'] ?? '';
        self::assertStringContainsString('vite build --config vite.config.filament.js', $buildScript, 'npm run build must build the admin theme, or the admin panel renders without its styles.');

        $config = (string) file_get_contents($root.'/vite.config.filament.js');
        self::assertStringContainsString("'".$themeInput."'", $config);
        self::assertStringContainsString("buildDirectory: '".$buildDirectory."'", $config);
        self::assertFileExists($root.'/'.$themeInput);
    }

    #[Test]
    public function npm_run_build_writes_the_admin_theme_manifest_the_admin_panel_reads(): void
    {
        // Laravel Cloud and Forge run `npm run build` on a new site; this runs the real build.
        $root = dirname(__DIR__, 2);
        self::assertDirectoryExists($root.'/node_modules', 'Run npm ci before this test: it runs the real npm run build.');

        $manifest = $root.'/public/build/filament/manifest.json';
        @unlink($manifest);

        exec('cd '.escapeshellarg($root).' && npm run build 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        self::assertFileExists($manifest);

        $entries = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('resources/css/filament/admin/theme.css', $entries);

        $css = (string) file_get_contents($root.'/public/build/filament/'.$entries['resources/css/filament/admin/theme.css']['file']);
        // Utilities only Capell's own admin views use: without them the dashboard and header lose their layout.
        foreach (['.sr-only', '.lg\\:hidden', '.max-lg\\:hidden'] as $utility) {
            self::assertStringContainsString($utility, $css);
        }
    }

    #[Test]
    public function a_plain_cloud_build_writes_the_package_cache_and_the_frontend_stylesheet_inputs(): void
    {
        // Laravel Cloud's default build is `composer install`, `npm ci` and `npm run build`, with nothing added.
        // Production answers every request with HTTP 500 without the package cache, and the build emits no Capell
        // stylesheet unless the frontend entry CSS is generated before Vite runs.
        $scripts = $this->composerManifest()['scripts'];
        $afterAutoload = $scripts['post-autoload-dump'];

        self::assertContains('@php artisan capell:package-cache --ansi', $afterAutoload);
        self::assertGreaterThan(
            array_search('@php artisan package:discover --ansi', $afterAutoload, true),
            array_search('@php artisan capell:package-cache --ansi', $afterAutoload, true),
            'The package cache is built from the discovered packages, so it follows package:discover.',
        );

        $package = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $build = (string) ($package['scripts']['build'] ?? '');

        self::assertStringStartsWith('php artisan capell:frontend-install', $build, 'npm run build must generate the Capell frontend entry CSS and Vite inputs before it runs Vite (.npmrc skips lifecycle scripts, so a prebuild hook would not run).');
    }

    #[Test]
    public function it_points_a_new_project_at_the_installer_after_generating_the_key(): void
    {
        $steps = $this->composerManifest()['scripts']['post-create-project-cmd'] ?? [];

        self::assertSame(
            [
                '@php artisan key:generate --ansi',
                '@php scripts/install-agent-context.php',
                '@php scripts/post-create-message.php',
            ],
            $steps,
        );

        $script = dirname(__DIR__, 2).'/scripts/post-create-message.php';
        $output = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>&1');

        self::assertIsString($output);
        self::assertStringContainsString('php artisan capell:install', $output);
        self::assertStringContainsString('about three minutes', $output);
    }

    #[Test]
    public function it_gives_a_new_project_capell_agent_context_without_a_prompt(): void
    {
        $composer = $this->composerManifest();
        $boost = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/boost.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertArrayHasKey('laravel/boost', $composer['require-dev']);
        self::assertContains(
            '@php scripts/install-agent-context.php',
            $composer['scripts']['post-create-project-cmd'],
        );
        self::assertNotEmpty($boost['agents']);
        self::assertTrue($boost['guidelines']);
        self::assertContains('capell-app/core', $boost['packages']);
        self::assertSame(
            [],
            array_diff($boost['packages'], array_keys($composer['require'])),
            'boost.json names a Capell package the skeleton does not require directly, so Boost would skip it.',
        );
    }

    #[Test]
    public function it_creates_the_project_without_boost_when_dev_dependencies_are_skipped(): void
    {
        $project = sys_get_temp_dir().'/capell-skeleton-no-dev-'.bin2hex(random_bytes(4));
        mkdir($project.'/scripts', 0777, true);
        copy(dirname(__DIR__, 2).'/scripts/install-agent-context.php', $project.'/scripts/install-agent-context.php');

        try {
            exec(
                escapeshellarg(PHP_BINARY).' '.escapeshellarg($project.'/scripts/install-agent-context.php').' 2>&1',
                $output,
                $exitCode,
            );
        } finally {
            unlink($project.'/scripts/install-agent-context.php');
            rmdir($project.'/scripts');
            rmdir($project);
        }

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Laravel Boost is not installed', implode("\n", $output));
    }

    #[Test]
    public function it_names_the_site_building_path_in_the_committed_agents_file(): void
    {
        $agents = (string) file_get_contents(dirname(__DIR__, 2).'/AGENTS.md');

        self::assertStringContainsString('php artisan capell:install --no-interaction', $agents);
        self::assertStringContainsString('capell:site-spec-import', $agents);
        self::assertStringContainsString('php artisan boost:install', $agents);
        self::assertStringContainsString('https://docs.capell.app/llms.txt', $agents);
    }

    #[Test]
    public function it_ships_an_mit_licence_file_that_matches_the_composer_licence(): void
    {
        $licence = dirname(__DIR__, 2).'/LICENSE';

        self::assertSame('MIT', $this->composerManifest()['license'] ?? null);
        self::assertFileExists($licence);
        self::assertStringContainsString('Permission is hereby granted, free of charge', (string) file_get_contents($licence));
    }

    #[Test]
    public function it_resolves_the_free_baseline_only_from_packagist(): void
    {
        self::assertArrayNotHasKey('repositories', $this->composerManifest());
    }

    #[Test]
    public function it_keeps_setup_build_migration_and_diagnostics_in_the_local_contract(): void
    {
        $composer = $this->composerManifest();
        $node = $this->nodeManifest();
        $setup = $composer['scripts']['setup'] ?? [];
        $readme = file_get_contents(dirname(__DIR__, 2).'/README.md');
        $adminTheme = dirname(__DIR__, 2).'/resources/css/filament/admin/theme.css';

        self::assertContains('@php artisan migrate --force', $setup);
        self::assertContains('npm run build', $setup);
        self::assertArrayHasKey('@tailwindcss/typography', $node['devDependencies']);
        self::assertArrayHasKey('swiper', $node['devDependencies']);
        self::assertFileExists($adminTheme);
        self::assertStringContainsString(
            'vendor/capell-app/welcome-tour/resources/views/**/*.blade.php',
            (string) file_get_contents($adminTheme),
        );
        self::assertIsString($readme);
        self::assertStringContainsString('composer create-project capell-app/capell-skeleton', $readme);
        self::assertStringContainsString('php artisan capell:install', $readme);
        self::assertStringContainsString('php artisan capell:doctor', $readme);
        self::assertStringContainsString('http://localhost:8000/admin', $readme);
        self::assertStringContainsString('is MIT. It is yours to change and keep private.', $readme);
        self::assertStringContainsString('Marketplace) are MIT.', $readme);
        self::assertStringContainsString('Paid Marketplace packages need a Pro licence', $readme);
        self::assertStringContainsString('authenticated Composer', $readme);
    }

    #[Test]
    public function it_names_only_install_options_that_the_command_has(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2).'/README.md');
        $start = (int) strpos($readme, '`capell:install` asks');
        $section = substr($readme, $start, (int) strpos($readme, 'capell:doctor', $start) - $start);
        preg_match_all('/`--([a-z-]+)/', $section, $named);

        $signature = (string) (new ReflectionClass(InstallCommand::class))->getDefaultProperties()['signature'];
        preg_match_all('/\{--([a-z-]+)/', $signature, $offered);

        self::assertNotEmpty($named[1]);
        self::assertSame([], array_values(array_diff($named[1], $offered[1])));
    }

    #[Test]
    public function it_keeps_async_queue_retries_above_the_marketplace_job_timeout(): void
    {
        /** @var array<string, array<string, mixed>> $connections */
        $connections = (require dirname(__DIR__, 2).'/config/queue.php')['connections'];
        // The install and update jobs set their timeout at runtime from the Composer timeout plus
        // its buffer, so read those defaults rather than a property the class does not declare.
        $jobTimeouts = [
            'resume install flow' => (new ReflectionClass(ResumeMarketplaceInstallFlowJob::class))->getDefaultProperties()['timeout'] ?? null,
            'install, update or uninstall attempt' => AbstractMarketplaceOperationJob::DEFAULT_COMPOSER_TIMEOUT_SECONDS
                + AbstractMarketplaceOperationJob::DEFAULT_JOB_TIMEOUT_BUFFER_SECONDS,
        ];

        foreach ($jobTimeouts as $job => $timeout) {
            self::assertIsInt($timeout, sprintf('Could not read the %s job timeout, so the retry_after check would compare against nothing.', $job));
        }

        $marketplaceJobTimeout = max($jobTimeouts);

        self::assertGreaterThan($marketplaceJobTimeout, $connections['database']['retry_after']);
        self::assertGreaterThan($marketplaceJobTimeout, $connections['beanstalkd']['retry_after']);
        self::assertGreaterThan($marketplaceJobTimeout, $connections['redis']['retry_after']);
    }

    /**
     * @return array<string, mixed>
     */
    private function composerManifest(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function nodeManifest(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/package.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}
