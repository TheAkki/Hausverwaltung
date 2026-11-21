<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Tenant;
use App\Models\User;
use App\Services\CanonicalUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Tests\TestCase;

/**
 * Mit config('app.force_url') entstehen alle Links und Weiterleitungen aus APP_URL
 * (Docker: nginx reicht den Port nicht an PHP weiter).
 */
class CanonicalUrlTest extends TestCase
{
    use RefreshDatabase;

    private function apply(bool $force, string $url): void
    {
        config(['app.force_url' => $force, 'app.url' => $url]);
        (new CanonicalUrl)->apply();
    }

    // KI-generiert
    public function test_links_keep_the_port_from_app_url(): void
    {
        $this->apply(true, 'http://localhost:8080');

        $this->assertSame('http://localhost:8080/login', route('login'));
        $this->assertSame('http://localhost:8080/up', url('/up'));
    }

    // KI-generiert
    public function test_page_links_keep_the_port_from_app_url(): void
    {
        $this->apply(true, 'http://localhost:8080');
        // Wie hinter nginx im Container: die Anfrage kennt den Port nicht.
        $this->app->instance('request', Request::create('http://localhost/invoices?search=1'));

        $paginator = new LengthAwarePaginator([], 50, 20, 1, ['path' => Paginator::resolveCurrentPath()]);

        $this->assertSame('http://localhost:8080/invoices?page=2', $paginator->url(2));
    }

    // KI-generiert
    public function test_page_links_of_a_listing_keep_the_port(): void
    {
        $this->apply(true, 'http://localhost:8080');
        $user = User::factory()->create();
        foreach (range(1, 21) as $number) {
            Tenant::create([
                'user_group_id' => $user->personalGroup()->id, 'last_name' => "Mieter {$number}",
                'street' => 'A', 'postal_code' => '1', 'city' => 'B',
            ]);
        }

        $this->actingAs($user)->get('http://localhost/tenants')
            ->assertOk()
            ->assertSee('http://localhost:8080/tenants?page=2', false)
            ->assertDontSee('http://localhost/tenants?page=2', false);
    }

    // KI-generiert
    public function test_an_https_app_url_forces_https_links(): void
    {
        $this->apply(true, 'HTTPS://hv.example.test/');

        $this->assertSame('https://hv.example.test/login', route('login'));
    }

    // KI-generiert
    public function test_redirects_use_app_url(): void
    {
        $this->apply(true, 'http://localhost:8080');

        $this->get('/dashboard')->assertRedirect('http://localhost:8080/login');
    }

    // KI-generiert
    public function test_without_the_setting_nothing_is_forced(): void
    {
        $before = route('login');

        $this->apply(false, 'http://localhost:8080');

        $this->assertSame($before, route('login'));
        $this->get('/dashboard')->assertRedirect($before);
    }

    // KI-generiert
    public function test_an_empty_app_url_changes_nothing(): void
    {
        $before = route('login');

        $this->apply(true, '  ');

        $this->assertSame($before, route('login'));
    }
}
