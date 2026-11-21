<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\User;
use App\Services\StartPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * "php artisan hv:password <email>": neues Startpasswort für ein Konto, z. B. ein
 * gesperrt wiederhergestelltes; alle bisherigen Zugänge enden.
 */
class ResetUserPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'gesperrt@hausverwaltung.test';

    // KI-generiert
    public function test_a_new_start_password_is_set_shown_once_and_old_access_ends(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->createToken('alt');

        $exit = Artisan::call('hv:password', ['email' => '  GESPERRT@hausverwaltung.test ']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression('/Startpasswort: ([A-Za-z0-9]{'.StartPassword::LENGTH.'})\n/', $output);
        preg_match('/Startpasswort: (\S+)/', $output, $match);
        $user->refresh();
        $this->assertTrue(Hash::check($match[1], $user->password));
        $this->assertFalse(Hash::check('password', $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertSame(0, $user->tokens()->count());
    }

    // KI-generiert
    public function test_an_unknown_account_fails_without_changes(): void
    {
        $this->artisan('hv:password', ['email' => 'niemand@hausverwaltung.test'])
            ->expectsOutputToContain('Es gibt kein Konto')
            ->assertFailed();
    }

    // KI-generiert
    public function test_an_invalid_address_fails(): void
    {
        $this->artisan('hv:password', ['email' => 'kein-at'])
            ->expectsOutputToContain('Keine gültige E-Mail-Adresse')
            ->assertFailed();
    }

    // KI-generiert
    public function test_the_locked_account_from_a_full_backup_can_log_in_afterwards(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL]);
        $user->forceFill(['password' => Hash::make(bin2hex(random_bytes(20))), 'must_change_password' => true])->save();

        Artisan::call('hv:password', ['email' => self::EMAIL]);
        preg_match('/Startpasswort: (\S+)/', Artisan::output(), $match);

        $this->post('/login', ['email' => self::EMAIL, 'password' => $match[1]]);
        $this->assertAuthenticatedAs($user);
    }
}
