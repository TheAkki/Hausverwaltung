<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnsureRegistrationEnabled;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        // Unabhängig von ADMIN_EMAIL in der .env (in der CI leer)
        config(['app.admin_email' => self::ADMIN_EMAIL]);
    }

    private const PASSWORD = 'Sicheres-Passwort-1';

    /**
     * @return array<string, string>
     */
    private function registrationData(string $email = 'test@example.com'): array
    {
        return [
            'name' => 'Test User',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];
    }

    // KI-generiert
    private function disableRegistration(): void
    {
        config([EnsureRegistrationEnabled::CONFIG_KEY => false]);
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', $this->registrationData());

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    // KI-generiert
    public function test_registration_is_enabled_by_default(): void
    {
        $this->assertTrue(config(EnsureRegistrationEnabled::CONFIG_KEY));
        $this->assertTrue(EnsureRegistrationEnabled::enabled());
    }

    // KI-generiert
    public function test_the_welcome_page_links_to_registration_when_enabled(): void
    {
        $this->get('/')->assertOk()->assertSee(route('register'), false);
    }

    // KI-generiert
    public function test_the_registration_screen_is_not_found_when_disabled(): void
    {
        $this->disableRegistration();

        $this->get('/register')->assertNotFound();
    }

    // KI-generiert
    public function test_nobody_can_register_when_disabled(): void
    {
        $this->disableRegistration();

        $this->post('/register', $this->registrationData())->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    // KI-generiert
    public function test_a_json_registration_attempt_is_not_found_when_disabled(): void
    {
        $this->disableRegistration();

        $this->postJson('/register', $this->registrationData())->assertNotFound();

        $this->assertSame(0, User::count());
    }

    // KI-generiert
    public function test_the_welcome_page_hides_the_registration_link_when_disabled(): void
    {
        $this->disableRegistration();

        $this->get('/')
            ->assertOk()
            ->assertSee(route('login'), false)
            ->assertDontSee(route('register'), false);
    }

    // KI-generiert
    public function test_a_signed_in_user_is_still_sent_to_the_dashboard_when_disabled(): void
    {
        $this->disableRegistration();
        $user = User::factory()->create();

        $this->actingAs($user)->get('/register')->assertRedirect(route('dashboard', absolute: false));
    }

    // KI-generiert
    public function test_login_still_works_when_registration_is_disabled(): void
    {
        $this->disableRegistration();
        $user = User::factory()->create();

        $this->get('/login')->assertOk();
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
    }

    // KI-generiert
    public function test_the_administrator_can_still_create_users_on_the_web_when_disabled(): void
    {
        $this->disableRegistration();
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $this->actingAs($admin)
            ->post(route('users.store'), $this->registrationData('neu@example.com'))
            ->assertRedirect();

        $this->assertDatabaseHas('users', ['email' => 'neu@example.com']);
    }

    // KI-generiert
    public function test_the_administrator_can_still_create_users_via_the_api_when_disabled(): void
    {
        $this->disableRegistration();
        Sanctum::actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]), ['*']);

        $this->postJson(route('api.users.store'), $this->registrationData('api@example.com'))->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'api@example.com']);
    }

    // KI-generiert
    public function test_a_regular_user_cannot_create_users_on_the_web_when_disabled(): void
    {
        $this->disableRegistration();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('users.create'))->assertForbidden();
        $this->actingAs($user)
            ->post(route('users.store'), $this->registrationData('fremd@example.com'))
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'fremd@example.com']);
    }

    // KI-generiert
    public function test_a_regular_user_cannot_create_users_via_the_api_when_disabled(): void
    {
        $this->disableRegistration();
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson(route('api.users.store'), $this->registrationData('fremd@example.com'))->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'fremd@example.com']);
    }
}
