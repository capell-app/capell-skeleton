<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FreshMigrateTest extends TestCase
{
    public function test_the_first_migrate_creates_the_settings_table_before_capell_install_runs(): void
    {
        // Laravel Cloud runs `php artisan migrate --force` before capell:install. Capell's own
        // settings migrations write to this table, so it has to exist after the first migrate.
        $exit = Artisan::call('migrate:fresh', ['--force' => true]);
        self::assertSame(0, $exit, Artisan::output());

        self::assertTrue(Schema::hasTable('settings'));
        self::assertTrue(DB::table('migrations')->where('migration', '2026_05_10_190823_create_settings_table')->exists());
    }
}
