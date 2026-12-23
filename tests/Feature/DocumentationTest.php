<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentationTest extends TestCase
{
    use RefreshDatabase;

    // KI-generiert: Die Bedienungsanleitung ist auch ohne Anmeldung erreichbar.
    public function test_guests_can_view_the_help_page_and_its_screenshots(): void
    {
        $this->assertGuest();

        $this->get('/help')
            ->assertOk()
            ->assertSee('Bedienungsanleitung Hausverwaltung', false)
            ->assertSee('src="'.route('help.screenshot', ['file' => 'dashboard.png']).'"', false);
        $this->get(route('help.screenshot', ['file' => 'dashboard.png']))->assertOk();
    }

    // KI-generiert: Auch ohne Anmeldung liefert die Screenshot-Route nur Screenshots aus.
    public function test_guests_get_no_other_files_through_the_screenshot_route(): void
    {
        $this->get(route('help.screenshot', ['file' => 'fehlt.png']))->assertNotFound();
        $this->get(route('help.screenshot', ['file' => 'anleitung.md']))->assertNotFound();
        $this->get('/help/screenshots/..%2Fanleitung.md')->assertNotFound();
        $this->get('/help/screenshots/..%2F..%2F..%2F.env')->assertNotFound();
    }

    // KI-generiert: Startseite und Anmeldeseite verlinken die Hilfe für Gäste.
    public function test_the_welcome_and_login_pages_link_to_the_help_for_guests(): void
    {
        $this->get('/')->assertOk()->assertSee('href="'.route('help').'"', false);
        $this->get(route('login'))->assertOk()->assertSee('href="'.route('help').'"', false);
    }

    public function test_authenticated_users_can_view_the_generated_help_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/help');

        $response->assertOk();
        $response->assertSee('Bedienungsanleitung Hausverwaltung', false);
        $response->assertSee('Mietvertrag', false);
        $response->assertSee('seeddata.yaml', false);
        $response->assertSee('Ein eigenes Theme erstellen', false);
        $response->assertSee('Bilder hochladen und anzeigen', false);
        $response->assertSee('$headerImage', false);
        // KI-generiert: Fuß-Bild und weitere Bilder (Konzept "#### Template").
        $response->assertSee('$footerImage', false);
        $response->assertSee("\$images['name']", false);
        $response->assertSee('Templates und Benutzergruppen', false);
        $response->assertSee('Template überprüfen', false);
        $response->assertSee('Kostenzuweisung', false);
    }

    public function test_docs_generate_command_writes_the_static_html_file(): void
    {
        $path = public_path('docs/anleitung.html');

        if (is_file($path)) {
            unlink($path);
        }

        $this->artisan('docs:generate')->assertExitCode(0);

        $this->assertFileExists($path);
        $this->assertStringContainsString('Bedienungsanleitung Hausverwaltung', file_get_contents($path));
    }
}
