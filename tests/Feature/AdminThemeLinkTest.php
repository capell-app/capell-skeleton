<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The build writes Capell's admin theme to public/build/filament, but the
 * admin only gets it when the panel declares that theme. Without the link
 * every Capell admin screen renders with Filament's stock styles alone.
 */
class AdminThemeLinkTest extends TestCase
{
    use RefreshDatabase;

    private string $manifest;

    private ?string $originalManifest = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manifest = public_path('build/filament/manifest.json');
        $this->originalManifest = File::exists($this->manifest) ? File::get($this->manifest) : null;

        File::ensureDirectoryExists(dirname($this->manifest));
        File::put($this->manifest, json_encode([
            'resources/css/filament/admin/theme.css' => [
                'file' => 'assets/theme-skeletontest.css',
                'src' => 'resources/css/filament/admin/theme.css',
                'isEntry' => true,
            ],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $this->originalManifest === null
            ? File::delete($this->manifest)
            : File::put($this->manifest, $this->originalManifest);

        parent::tearDown();
    }

    public function test_the_admin_sign_in_page_links_the_built_capell_admin_theme(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSee('/build/filament/assets/theme-skeletontest.css', false);
    }
}
