<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\AdministratorAccount;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * KI-generiert: AdminUserSeeder legt das Konto für ADMIN_EMAIL wie "hv:admin" mit
 * zufälligem Startpasswort an und bricht ab, wenn es schon existiert. Kein Konto hat
 * ein leeres oder bekanntes Passwort; der Login lehnt ein leeres Passwort ab.
 */
class AdminBootstrapTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'chefin@hausverwaltung.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
    }

    private function admin(): User
    {
        return User::where('email', self::ADMIN_EMAIL)->sole();
    }

    // KI-generiert
    public function test_the_seeder_creates_the_admin_with_a_random_start_password(): void
    {
        $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
            ->expectsOutputToContain('Administrator angelegt: '.self::ADMIN_EMAIL)
            ->expectsOutputToContain('Startpasswort:')
            ->assertSuccessful();

        $admin = $this->admin();
        $this->assertTrue($admin->must_change_password);
        $this->assertFalse(Hash::check('', $admin->password));
        $this->assertNotNull($admin->personalGroup());
    }

    // KI-generiert
    public function test_the_seeder_aborts_if_the_admin_exists_and_changes_nothing(): void
    {
        $this->seed(AdminUserSeeder::class);
        $hash = $this->admin()->password;

        try {
            $this->seed(AdminUserSeeder::class);
            $this->fail('Der Seeder hätte abbrechen müssen.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('existiert bereits', $e->getMessage());
        }

        $this->assertSame($hash, $this->admin()->password);
        $this->assertSame(1, User::count());
    }

    // KI-generiert
    public function test_an_existing_admin_stops_db_seed_before_the_test_data(): void
    {
        $this->seed(AdminUserSeeder::class);
        config(['seeding.data_file' => base_path('tests/gibt-es-nicht.yaml')]);

        $this->expectException(\RuntimeException::class);
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableAddresses(): array
    {
        return ['leer' => [''], 'Platzhalter' => ['admin@example.com'], 'ungültig' => ['kein-at']];
    }

    // KI-generiert
    #[DataProvider('unusableAddresses')]
    public function test_the_seeder_refuses_an_unusable_admin_email(string $email): void
    {
        config(['app.admin_email' => $email]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Administrator-Konto: ');

        $this->seed(AdminUserSeeder::class);
    }

    // KI-generiert
    public function test_db_seed_creates_no_account_with_a_known_password(): void
    {
        config(['seeding.data_file' => base_path('tests/gibt-es-nicht.yaml')]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame([self::ADMIN_EMAIL], User::pluck('email')->all());
        $this->assertNull(User::where('email', 'test@example.com')->first());
    }

    // KI-generiert
    public function test_an_empty_password_is_rejected_at_login(): void
    {
        User::factory()->create(['email' => 'leer@hausverwaltung.test', 'password' => '']);

        $this->post('/login', ['email' => 'leer@hausverwaltung.test', 'password' => ''])->assertSessionHasErrors('password');
        $this->postJson(route('api.login'), ['email' => 'leer@hausverwaltung.test', 'password' => ''])->assertUnprocessable();

        $this->assertGuest();
    }

    // KI-generiert
    public function test_the_admin_must_change_the_start_password_and_needs_the_current_one(): void
    {
        [$admin, $password] = app(AdministratorAccount::class)->create();

        $this->actingAs($admin)->get('/dashboard')->assertRedirect(route('profile.edit'));

        $this->actingAs($admin)->put('/password', [
            'current_password' => '',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertSessionHasErrorsIn('updatePassword', 'current_password');
        $this->assertTrue($admin->refresh()->must_change_password);

        $this->actingAs($admin)->put('/password', [
            'current_password' => $password,
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($admin->refresh()->must_change_password);
        $this->actingAs($admin)->get('/dashboard')->assertOk();
    }
}
