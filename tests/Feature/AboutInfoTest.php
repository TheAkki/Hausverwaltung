<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\User;
use App\Support\AboutInfo;
use App\Support\AppVersion;
use App\Support\PageSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Version des Builds in der Oberfläche: Fußzeile des App-Layouts (nur angemeldet) und
 * Profilabschnitt „Über“ mit Bauzeitpunkt, Commit, Lizenz und Quellcode
 * (AboutInfo, config/about.php).
 */
class AboutInfoTest extends TestCase
{
    use RefreshDatabase;

    private const TAGGED = '1.2.3+20261223T1030Z';

    private const UNTAGGED = '0.0.0-ga1b2c3d+20261223T1030Z';

    private const SOURCE = 'https://example.org/beispiel/hausverwaltung';

    protected function setUp(): void
    {
        parent::setUp();
        config(['about.source_url' => self::SOURCE, 'app.timezone' => 'UTC']);
    }

    private function runningVersion(?string $version): void
    {
        $this->app->instance(AboutInfo::class, AboutInfo::forVersion($version));
    }

    public function test_about_info_splits_a_tagged_build(): void
    {
        $about = AboutInfo::forVersion(self::TAGGED);

        $this->assertSame(self::TAGGED, $about->version);
        $this->assertSame('1.2.3', $about->shortVersion());
        $this->assertSame('23.12.2026 10:30 UTC', $about->formattedBuildTime());
        $this->assertNull($about->commit);
        $this->assertNull($about->commitUrl());
        $this->assertSame(self::SOURCE, $about->sourceUrl);
        $this->assertSame(config('about.license'), $about->license());
        $this->assertSame(config('about.license_url'), $about->licenseUrl());
        $this->assertSame(config('about.product'), $about->product());
    }

    public function test_about_info_links_the_commit_of_a_build_without_tag(): void
    {
        config(['about.source_url' => self::SOURCE.'/']);
        $about = AboutInfo::forVersion(self::UNTAGGED);

        $this->assertSame('a1b2c3d', $about->commit);
        $this->assertSame(self::SOURCE.'/commit/a1b2c3d', $about->commitUrl());
    }

    public function test_the_build_time_is_shown_in_the_app_timezone(): void
    {
        config(['app.timezone' => 'Europe/Berlin']);

        $this->assertSame('23.12.2026 11:30 CET', AboutInfo::forVersion(self::TAGGED)->formattedBuildTime());
    }

    public function test_an_unknown_version_has_no_details(): void
    {
        $about = AboutInfo::forVersion(null);

        $this->assertNull($about->shortVersion());
        $this->assertNull($about->formattedBuildTime());
        $this->assertNull($about->commitUrl());
    }

    public function test_only_http_addresses_are_linked(): void
    {
        foreach (['', 'javascript:alert(1)', 'ftp://example.org/x', 'kein-link', null] as $url) {
            config(['about.source_url' => $url, 'about.license_url' => $url]);
            $about = AboutInfo::forVersion(self::UNTAGGED);

            $this->assertNull($about->sourceUrl, (string) $url);
            $this->assertNull($about->licenseUrl(), (string) $url);
            $this->assertNull($about->commitUrl(), (string) $url);
        }
    }

    public function test_the_container_provides_the_version_of_the_version_file(): void
    {
        $this->assertSame(AppVersion::current(), app(AboutInfo::class)->version);
    }

    public function test_the_footer_shows_version_and_build_time_to_logged_in_users(): void
    {
        $this->runningVersion(self::TAGGED);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-app-version', false)
            ->assertSeeInOrder([config('about.product'), '1.2.3', '23.12.2026 10:30 UTC', config('about.license')])
            ->assertSee(route('profile.edit').'#'.PageSection::PROFILE_ABOUT, false)
            ->assertSee(config('about.license_url'), false);
    }

    public function test_the_footer_names_an_unknown_version(): void
    {
        $this->runningVersion(null);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Version unbekannt')
            ->assertDontSee('gebaut');
    }

    public function test_the_footer_shows_the_license_without_link_when_none_is_configured(): void
    {
        config(['about.license_url' => '']);
        $this->runningVersion(self::TAGGED);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertSee(config('about.license'))
            ->assertDontSee('gnu.org', false);
    }

    public function test_public_pages_do_not_reveal_the_version(): void
    {
        $this->runningVersion(self::TAGGED);

        foreach (['/', route('login')] as $url) {
            $this->get($url)->assertOk()->assertDontSee('data-app-version', false)->assertDontSee(self::TAGGED);
        }
    }

    public function test_the_footer_component_renders_nothing_without_login(): void
    {
        $this->runningVersion(self::TAGGED);

        $this->assertStringNotContainsString('data-app-version', $this->blade('<x-app-footer />')->__toString());
    }

    public function test_the_profile_shows_the_about_section_with_commit_and_source(): void
    {
        $this->runningVersion(self::UNTAGGED);

        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('id="'.PageSection::PROFILE_ABOUT.'"', false)
            ->assertSee(self::UNTAGGED)
            ->assertSee('23.12.2026 10:30 UTC')
            ->assertSee(self::SOURCE.'/commit/a1b2c3d', false)
            ->assertSee(self::SOURCE, false)
            ->assertSee(config('about.license'));
    }

    public function test_the_profile_shows_the_commit_without_link_when_no_source_is_configured(): void
    {
        config(['about.source_url' => '', 'about.license_url' => '']);
        $this->runningVersion(self::UNTAGGED);

        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('<code>a1b2c3d</code>', false)
            ->assertDontSee('/commit/', false)
            ->assertDontSee(__('Quellcode'));
    }

    public function test_the_profile_names_an_unknown_version(): void
    {
        $this->runningVersion(null);

        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('data-about-version', false)
            ->assertSee(__('unbekannt'))
            ->assertDontSee(__('Gebaut'))
            ->assertDontSee(__('Commit'));
    }
}
