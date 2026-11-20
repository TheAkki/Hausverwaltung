<?php

// KI-generiert

namespace Tests\Feature;

use App\Http\Middleware\SetLocale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sprachauswahl in der Menüleiste: Auswahlfeld mit Flaggen statt Einträgen im
 * Benutzermenü, auch im mobilen Menü.
 */
class LanguageSwitcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_supported_language_has_a_name_and_an_existing_flag(): void
    {
        foreach (SetLocale::SUPPORTED_LOCALES as $code) {
            $language = config("locales.languages.{$code}");

            $this->assertNotEmpty($language['name'] ?? null, $code);
            $this->assertFileExists(public_path($language['flag']), $code);
            $this->assertStringContainsString('<svg', file_get_contents(public_path($language['flag'])));
        }
        $this->assertSame(SetLocale::SUPPORTED_LOCALES, array_keys(config('locales.languages')));
    }

    public function test_the_menu_bar_shows_the_current_language_with_its_flag_and_all_choices(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('dashboard'));

        $response->assertOk();
        $html = $response->getContent();
        // Desktop und mobiles Menü.
        $this->assertSame(2, substr_count($html, 'data-language-switcher'));
        $this->assertSame(2, substr_count($html, 'aria-controls="language-list-'));
        foreach (SetLocale::SUPPORTED_LOCALES as $code) {
            $this->assertStringContainsString('href="'.route('locale.switch', $code).'"', $html);
            $this->assertStringContainsString(asset(config("locales.languages.{$code}.flag")), $html);
        }
        $this->assertSame(2, substr_count($html, 'aria-current="true"'));
        $this->assertMatchesRegularExpression('/hreflang="'.app()->getLocale().'"\s+@keydown[^>]*aria-current="true"/', $html);
    }

    public function test_the_current_language_follows_the_switch(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('locale.switch', 'en'));
        $html = $this->actingAs($user)->get(route('dashboard'))->getContent();

        $this->assertMatchesRegularExpression('/hreflang="en"\s+@keydown[^>]*aria-current="true"/', $html);
        $this->assertStringContainsString('Choose language', $html);
        $this->assertStringContainsString('<span>English</span>', $html);
        $this->assertStringContainsString('<span aria-hidden="true">EN</span>', $html);
    }

    public function test_the_user_menu_no_longer_lists_the_languages(): void
    {
        $html = $this->actingAs(User::factory()->create())->get(route('dashboard'))->getContent();

        // Je Sprache nur noch die beiden Links der Auswahlfelder.
        foreach (SetLocale::SUPPORTED_LOCALES as $code) {
            $this->assertSame(2, substr_count($html, 'href="'.route('locale.switch', $code).'"'), $code);
        }
    }
}
