<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\RelativeUrlGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Die App erzeugt nur relative Links und Weiterleitungen (RelativeUrlGenerator): Sie
 * funktioniert so unter jeder Adresse – Hostname mit Port, IP-Adresse, HTTPS-Proxy –
 * ohne dass APP_URL dazu passen muss.
 */
class RelativeLinksTest extends TestCase
{
    use RefreshDatabase;

    /** Adressen, unter denen dieselbe Installation erreichbar ist. */
    private const HOSTS = ['http://hostname:9090', 'http://192.0.2.20:9090', 'https://hv.example.test'];

    private const PER_PAGE = 20;

    private function tenants(User $user, int $count): void
    {
        foreach (range(1, $count) as $number) {
            Tenant::create([
                'user_group_id' => $user->personalGroup()->id, 'last_name' => "Mieter {$number}",
                'street' => 'Musterweg 1', 'postal_code' => '12345', 'city' => 'Musterstadt',
            ]);
        }
    }

    // KI-generiert
    public function test_the_framework_uses_the_relative_generator(): void
    {
        $this->assertInstanceOf(RelativeUrlGenerator::class, app('url'));
        $this->assertSame(app('url'), app(UrlGenerator::class));
    }

    // KI-generiert
    public function test_route_url_and_asset_are_relative(): void
    {
        $this->assertSame('/login', route('login'));
        $this->assertSame('/login', route('login', [], false));
        $this->assertSame('/tenants?page=2', route('tenants.index', ['page' => 2]));
        $this->assertSame('/up', url('/up'));
        $this->assertSame('/', url('/'));
        $this->assertSame('/images/flags/de.svg', asset('images/flags/de.svg'));
        $this->assertSame('/up', secure_url('up'));
        $this->assertSame('/tenants?page=3&search=a', URL::query('tenants', ['page' => 3, 'search' => 'a']));
    }

    // KI-generiert
    public function test_absolute_addresses_handed_in_stay_absolute(): void
    {
        $this->assertSame('https://github.com/TheAkki/Hausverwaltung', url('https://github.com/TheAkki/Hausverwaltung'));
        $this->assertSame('mailto:hv@example.test', url('mailto:hv@example.test'));
        $this->assertSame('https://cdn.example.test/app.css', asset('https://cdn.example.test/app.css'));
    }

    // KI-generiert
    public function test_a_configured_asset_url_is_kept(): void
    {
        $url = new RelativeUrlGenerator(app('router')->getRoutes(), request(), 'https://cdn.example.test');

        $this->assertSame('https://cdn.example.test/build/app.css', $url->asset('build/app.css'));
        $this->assertSame('/login', $url->route('login'));
    }

    // KI-generiert
    public function test_the_same_page_has_identical_links_under_every_address(): void
    {
        $user = User::factory()->create();
        $pages = [];

        foreach (self::HOSTS as $host) {
            $html = $this->actingAs($user)->get($host.'/dashboard')->assertOk()->getContent();

            foreach (self::HOSTS as $other) {
                $this->assertStringNotContainsString(parse_url($other, PHP_URL_HOST), $html);
            }

            $this->assertStringNotContainsString('http://localhost', $html);
            $pages[] = preg_replace('/<meta name="csrf-token"[^>]*>/', '', $html);
        }

        $this->assertCount(1, array_unique($pages));
        $this->assertStringContainsString('href="/tenants"', $pages[0]);
        $this->assertStringContainsString('action="/logout"', $pages[0]);
    }

    // KI-generiert
    public function test_stylesheets_and_scripts_are_linked_relatively(): void
    {
        $html = $this->get('http://hostname:9090/login')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/build/assets/[^"]+\.css"#', $html);
        $this->assertMatchesRegularExpression('#<script type="module" src="/build/assets/[^"]+\.js"#', $html);
    }

    // KI-generiert
    public function test_redirects_have_a_relative_location(): void
    {
        $this->get('http://hostname:9090/dashboard')->assertStatus(302)->assertHeader('Location', '/login');
        $this->get('https://hv.example.test/dashboard')->assertHeader('Location', '/login');
    }

    // KI-generiert
    public function test_after_login_the_intended_page_is_relative(): void
    {
        $user = User::factory()->create();

        $this->get('http://hostname:9090/tenants?search=a')->assertHeader('Location', '/login');
        $this->assertSame('/tenants?search=a', session('url.intended'));

        $this->post('http://hostname:9090/login', ['email' => $user->email, 'password' => 'password'])
            ->assertHeader('Location', '/tenants?search=a');
    }

    // KI-generiert
    public function test_back_stays_inside_the_app(): void
    {
        Route::middleware('web')->get('/_test/back', fn () => back());

        $this->get('/_test/back', ['Referer' => 'http://hostname:9090/tenants?page=2'])
            ->assertHeader('Location', '/tenants?page=2');
        // Ein fremder Referer führt nicht aus der App hinaus.
        $this->get('/_test/back', ['Referer' => 'https://evil.example/phish'])
            ->assertHeader('Location', '/phish');
        $this->get('/_test/back', ['Referer' => '//evil.example/phish'])
            ->assertHeader('Location', '/phish');
    }

    // KI-generiert
    public function test_back_without_referer_uses_the_previous_page_or_the_fallback(): void
    {
        Route::middleware('web')->get('/_test/back-fallback', fn () => back(fallback: '/tenants'));

        $this->get('/_test/back-fallback')->assertHeader('Location', '/tenants');

        $this->withSession(['_previous' => ['url' => 'http://hostname:9090/invoices?page=4']])
            ->get('/_test/back-fallback')->assertHeader('Location', '/invoices?page=4');

        // Weder Referer noch Sitzung: Startseite.
        $this->assertSame('/', (new RelativeUrlGenerator(app('router')->getRoutes(), Request::create('http://hostname:9090/x')))->previous());
    }

    // KI-generiert
    public function test_a_validation_error_redirects_back_relatively(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from('http://hostname:9090/tenants/create')
            ->post('http://hostname:9090/tenants', [])
            ->assertHeader('Location', '/tenants/create')
            ->assertSessionHasErrors();
    }

    // KI-generiert
    public function test_current_and_full_are_relative(): void
    {
        Route::middleware('web')->get('/_test/where', fn () => ['current' => url()->current(), 'full' => url()->full()]);

        $this->getJson('http://hostname:9090/_test/where?page=2')
            ->assertExactJson(['current' => '/_test/where', 'full' => '/_test/where?page=2']);
    }

    // KI-generiert
    public function test_page_links_are_relative(): void
    {
        $user = User::factory()->create();
        $this->tenants($user, self::PER_PAGE + 1);

        $this->actingAs($user)->get('http://hostname:9090/tenants')
            ->assertOk()
            ->assertSee('href="/tenants?page=2"', false)
            ->assertDontSee('hostname', false);
    }

    // KI-generiert
    public function test_api_page_links_are_relative(): void
    {
        $user = User::factory()->create();
        $this->tenants($user, self::PER_PAGE + 1);
        Sanctum::actingAs($user, ['*']);

        $this->getJson('http://hostname:9090/api/tenants')
            ->assertOk()
            ->assertJsonPath('next_page_url', '/api/tenants?page=2')
            ->assertJsonPath('first_page_url', '/api/tenants?page=1')
            ->assertJsonPath('path', '/api/tenants');
    }

    // KI-generiert
    public function test_signed_links_are_relative_and_valid_under_every_address(): void
    {
        Route::middleware(['web', 'signed'])->get('/_test/signed/{id}', fn (string $id) => $id)->name('test.signed');
        app('router')->getRoutes()->refreshNameLookups();

        $url = URL::temporarySignedRoute('test.signed', now()->addMinutes(5), ['id' => 7]);

        $this->assertStringStartsWith('/_test/signed/7?expires=', $url);

        foreach (self::HOSTS as $host) {
            $this->get($host.$url)->assertOk()->assertSee('7');
        }

        $this->get('http://hostname:9090'.str_replace('/7?', '/8?', $url))->assertForbidden();
        $this->get('http://hostname:9090/_test/signed/7')->assertForbidden();
    }

    // KI-generiert
    public function test_the_relative_generator_keeps_the_framework_resolvers(): void
    {
        $original = new UrlGenerator(app('router')->getRoutes(), request());
        $original->setKeyResolver(fn () => 'schluessel');
        $original->setSessionResolver(fn () => app('session.store'));
        $original->resolveMissingNamedRoutesUsing(fn (string $name) => $name === 'extern' ? 'https://example.test/extern' : null);

        $relative = RelativeUrlGenerator::from($original);

        $this->assertSame('https://example.test/extern', $relative->route('extern'));
        $this->assertStringContainsString('signature='.hash_hmac('sha256', '/login', 'schluessel'), $relative->signedRoute('login'));

        app('session.store')->setPreviousUrl('http://hostname:9090/invoices');
        $this->assertSame('/invoices', $relative->previous());
    }
}
