<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\User;
use App\Services\DocumentationGenerator;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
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
        $this->assertFaviconLinks($response);
        $response->assertSee('<img src="'.Branding::url(Branding::APP_ICON).'" alt="'.config('app.name').'"', false);
    }

    public function test_the_guest_pages_show_the_light_logo_and_the_favicon(): void
    {
        $login = $this->get(route('login'));
        $login->assertOk();
        $this->assertFaviconLinks($login);
        $login->assertSee('<img src="'.Branding::url(Branding::LOGO_LIGHT).'"', false);

        $welcome = $this->get('/');
        $welcome->assertOk();
        $this->assertFaviconLinks($welcome);
        $welcome->assertSee('<img src="'.Branding::url(Branding::APP_ICON).'"', false);
    }

    public function test_the_api_documentation_has_the_favicon(): void
    {
        $response = $this->get(route('api-docs'));

        $response->assertOk();
        $this->assertFaviconLinks($response);
    }

    public function test_the_manual_links_the_favicon_relative_to_its_static_file(): void
    {
        $html = (new DocumentationGenerator)->renderHtml();

        $this->assertStringContainsString('<link rel="icon" type="image/svg+xml" href="../'.Branding::path(Branding::APP_ICON).'">', $html);
        $this->assertFileExists(public_path('docs/../'.Branding::path(Branding::APP_ICON)));
        // KI-generiert: auch ICO und Apple-Icon relativ zur statischen Datei.
        $this->assertStringContainsString('<link rel="icon" href="../'.Branding::FAVICON_ICO.'" sizes="32x32">', $html);
        $this->assertStringContainsString('<link rel="apple-touch-icon" href="../'.Branding::TOUCH_ICON.'">', $html);
    }

    // KI-generiert: /favicon.ico ist eine echte ICO-Datei mit den konfigurierten Größen.
    public function test_the_favicon_ico_contains_every_configured_size(): void
    {
        $ico = file_get_contents(public_path(Branding::FAVICON_ICO));

        $this->assertNotFalse($ico);
        // Kopf: reserviert (0), Typ 1 = Icon, Anzahl der Bilder.
        $header = unpack('vreserved/vtype/vcount', $ico);
        $this->assertSame(['reserved' => 0, 'type' => 1, 'count' => count(config('branding.favicon_sizes'))], $header);

        $sizes = [];
        for ($index = 0; $index < $header['count']; $index++) {
            // Verzeichniseintrag je 16 Byte ab Byte 6; Breite 0 steht für 256.
            $sizes[] = ord($ico[6 + 16 * $index]) ?: 256;
        }
        $this->assertSame(config('branding.favicon_sizes'), $sizes);
    }

    // KI-generiert: das Apple-Icon ist quadratisch und ohne transparente Ecken.
    public function test_the_touch_icon_is_an_opaque_square_png(): void
    {
        $path = public_path(Branding::TOUCH_ICON);
        $size = config('branding.touch_icon_size');

        $this->assertSame([$size, $size, IMAGETYPE_PNG], array_slice(getimagesize($path), 0, 3));

        $image = imagecreatefrompng($path);
        $last = $size - 1;
        foreach ([[0, 0], [$last, 0], [0, $last], [$last, $last]] as [$x, $y]) {
            $alpha = imagecolorsforindex($image, imagecolorat($image, $x, $y))['alpha'];
            $this->assertSame(0, $alpha, "Ecke {$x},{$y} ist transparent");
        }
        // Keine Textblöcke (Zeitstempel, Software) in der Datei.
        $this->assertStringNotContainsString('tEXt', file_get_contents($path));
    }

    /** KI-generiert: ICO, SVG und Apple-Icon stehen im Kopf der Seite. */
    private function assertFaviconLinks(TestResponse $response): void
    {
        $response->assertSee('<link rel="icon" href="'.asset(Branding::FAVICON_ICO).'" sizes="32x32">', false);
        $response->assertSee('<link rel="icon" type="image/svg+xml" href="'.Branding::url(Branding::APP_ICON).'">', false);
        $response->assertSee('<link rel="apple-touch-icon" href="'.asset(Branding::TOUCH_ICON).'">', false);
    }
}
