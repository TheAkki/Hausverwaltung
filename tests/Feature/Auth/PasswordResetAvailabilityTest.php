<?php

// KI-generiert

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\MailUrl;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * "Passwort vergessen" gibt es nur mit APP_URL: Der Link in der E-Mail braucht eine
 * absolute Adresse, und die darf nie aus dem Host-Header der Anfrage stammen.
 */
class PasswordResetAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://hv.example.test';

    private function withoutAppUrl(): void
    {
        config([MailUrl::CONFIG_KEY => null]);
    }

    // KI-generiert
    public function test_without_app_url_all_password_reset_pages_are_gone(): void
    {
        Notification::fake();
        $this->withoutAppUrl();
        $user = User::factory()->create();

        $this->get('/forgot-password')->assertNotFound();
        $this->post('/forgot-password', ['email' => $user->email])->assertNotFound();
        $this->get('/reset-password/token')->assertNotFound();
        $this->post('/reset-password', [
            'token' => 'token', 'email' => $user->email, 'password' => 'neu-und-lang', 'password_confirmation' => 'neu-und-lang',
        ])->assertNotFound();

        Notification::assertNothingSent();
    }

    // KI-generiert
    public function test_without_app_url_the_login_page_offers_no_password_reset(): void
    {
        $this->withoutAppUrl();

        $this->get('/login')->assertOk()
            ->assertDontSee('/forgot-password', false)
            ->assertDontSee(__('Forgot your password?'));
    }

    // KI-generiert
    public function test_with_app_url_the_login_page_links_to_password_reset(): void
    {
        config([MailUrl::CONFIG_KEY => self::APP_URL]);

        $this->get('http://hostname:9090/login')->assertOk()
            ->assertSee('href="/forgot-password"', false);
    }

    // KI-generiert
    public function test_the_reset_link_in_the_mail_comes_from_app_url_not_from_the_host_header(): void
    {
        Notification::fake();
        config([MailUrl::CONFIG_KEY => self::APP_URL]);
        $user = User::factory()->create();

        $this->post('http://evil.example/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $link = $notification->toMail($user)->actionUrl;

            $this->assertStringStartsWith(self::APP_URL.'/reset-password/'.$notification->token.'?email=', $link);
            $this->assertStringNotContainsString('evil.example', $link);

            return true;
        });
    }

    // KI-generiert
    public function test_the_verification_link_in_the_mail_comes_from_app_url_and_works_under_any_address(): void
    {
        config([MailUrl::CONFIG_KEY => self::APP_URL]);
        $user = User::factory()->unverified()->create();

        $link = (new VerifyEmail)->toMail($user)->actionUrl;

        $this->assertStringStartsWith(self::APP_URL.'/verify-email/'.$user->id.'/', $link);

        $this->actingAs($user)->get('http://192.0.2.20:9090'.substr($link, strlen(self::APP_URL)))
            ->assertRedirect('/dashboard?verified=1');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }
}
