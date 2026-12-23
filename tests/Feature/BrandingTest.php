<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\User;
use App\Services\DocumentationGenerator;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Logo und Favicon: das App-Icon dient als Favicon und als Logo der Navigation,
 * die helle Wortmarke steht auf den Seiten für Gäste.
 */
class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private const VARIANTS = [Branding::APP_ICON, Branding::LOGO_LIGHT, Branding::LOGO_DARK];

    public function test_every_logo_variant_points_to_an_existing_svg_file(): void
    {
        foreach (self::VARIANTS as $variant) {
            $path = public_path(Branding::path($variant));

            $this->assertFileExists($path, $variant);
            $content = file_get_contents($path);
            $this->assertStringStartsWith('<svg', $content, $variant);
            // KI-generiert: keine eingebetteten Metadaten (z. B. C2PA-Herkunftsangaben).
            $this->assertStringNotContainsString('<metadata', $content, $variant);
            $this->assertSame(asset(Branding::path($variant)), Branding::url($variant));
        }
    }

    public function test_the_path_tolerates_slashes_in_the_configuration(): void
    {
        config(['branding.directory' => '/bilder/', 'branding.app_icon' => '/icon.svg']);

        $this->assertSame('bilder', Branding::directory());
        $this->assertSame('bilder/icon.svg', Branding::path(Branding::APP_ICON));
    }

    public function test_an_unknown_variant_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Branding::path('directory');
    }

    public function test_the_app_layout_uses_the_app_icon_as_favicon_and_logo(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('<link rel="icon" type="image/svg+xml" href="'.Branding::url(Branding::APP_ICON).'">', false);
        $response->assertSee('<img src="'.Branding::url(Branding::APP_ICON).'" alt="'.config('app.name').'"', false);
    }

    public function test_the_guest_pages_show_the_light_logo_and_the_favicon(): void
    {
        $login = $this->get(route('login'));
        $login->assertOk();
        $login->assertSee('<link rel="icon" type="image/svg+xml" href="'.Branding::url(Branding::APP_ICON).'">', false);
        $login->assertSee('<img src="'.Branding::url(Branding::LOGO_LIGHT).'"', false);

        $welcome = $this->get('/');
        $welcome->assertOk();
        $welcome->assertSee('<link rel="icon" type="image/svg+xml" href="'.Branding::url(Branding::APP_ICON).'">', false);
        $welcome->assertSee('<img src="'.Branding::url(Branding::APP_ICON).'"', false);
    }

    public function test_the_api_documentation_has_the_favicon(): void
    {
        $response = $this->get(route('api-docs'));

        $response->assertOk();
        $response->assertSee('<link rel="icon" type="image/svg+xml" href="'.Branding::url(Branding::APP_ICON).'">', false);
    }

    public function test_the_manual_links_the_favicon_relative_to_its_static_file(): void
    {
        $html = (new DocumentationGenerator)->renderHtml();

        $this->assertStringContainsString('<link rel="icon" type="image/svg+xml" href="../'.Branding::path(Branding::APP_ICON).'">', $html);
        $this->assertFileExists(public_path('docs/../'.Branding::path(Branding::APP_ICON)));
    }
}
