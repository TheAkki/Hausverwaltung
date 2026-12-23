<?php

namespace App\Providers;

use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\PersonalAccessToken;
use App\Models\RentalUnit;
use App\Models\User;
use App\Services\Navigation\BreadcrumbTrail;
use App\Services\OrphanedFiles;
use App\Support\AboutInfo;
use App\Support\MailUrl;
use App\Support\RelativeUrlGenerator;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

/**
 * Registers and bootstraps application-level services, including the polymorphic
 * morph map used for costable relations (ManagementGroup, ManagementUnit, RentalUnit,
 * Lease – the latter only for "individuell" abgerechnete Kostenzuweisungen).
 */
class AppServiceProvider extends ServiceProvider
{
    /** Laravels Standard für die Gültigkeit des Bestätigungslinks (auth.verification.expire). */
    private const VERIFICATION_LINK_MINUTES = 60;

    /** Rate-Limit für den Backup-Import (Web und API), siehe config/backup.php. */
    public const BACKUP_IMPORT_LIMITER = 'backup-import';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Nur relative Links und Weiterleitungen – die App braucht kein APP_URL.
        $this->app->extend('url', fn (UrlGenerator $url) => RelativeUrlGenerator::from($url));
        // Version und Lizenz für Fußzeile und Profil; Tests setzen eine eigene Instanz.
        $this->app->bind(AboutInfo::class, fn () => AboutInfo::current());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Konzept.md "#### Template" c): absoluter Beginn des Inhalts auf der ersten
        // Seite eines Briefs, z. B. @contentStart('75mm') – siehe ContentStart.
        // Hierarchisches Zurück: der Brotkrumen-Pfad jeder Seite mit dem App-Layout.
        View::composer('layouts.app', fn ($view) => $view->with('breadcrumbs', $this->app->make(BreadcrumbTrail::class)->forRequest(request())));

        Blade::directive('contentStart', fn (string $expression) => "<?php echo \\App\\Services\\ContentStart::marker({$expression}); ?>");

        Relation::enforceMorphMap([
            'management_group' => ManagementGroup::class,
            'management_unit' => ManagementUnit::class,
            'rental_unit' => RentalUnit::class,
            'lease' => Lease::class,
            // Sanctum's personal_access_tokens.tokenable (REST-API-Login).
            'user' => User::class,
        ]);

        // Letzte Token-Nutzung nur minutengenau speichern (siehe PersonalAccessToken).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Seitenlinks ("Weiter", "2") bildet Laravel sonst aus der Anfrage
        // (request()->url()), also absolut und hinter nginx ohne Port.
        Paginator::currentPathResolver(fn () => URL::current());

        $this->buildMailLinksFromAppUrl();

        // Backup-Import: aufwendig und mit Passwort – je Benutzer begrenzt.
        RateLimiter::for(self::BACKUP_IMPORT_LIMITER, fn (Request $request) => Limit::perMinute(
            max(1, (int) config('backup.import_attempts_per_minute')),
        )->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Dateien von Zeilen, die die Datenbank beim Löschen selbst mitnimmt.
        foreach (OrphanedFiles::OWNERS as $owner) {
            $owner::deleting(fn () => OrphanedFiles::remember());
            $owner::deleted(fn () => OrphanedFiles::pruneAfterCommit());
        }
    }

    /**
     * Links in E-Mails brauchen eine absolute Adresse; sie kommt aus APP_URL, nie aus
     * dem Host-Header der Anfrage (siehe MailUrl).
     */
    private function buildMailLinksFromAppUrl(): void
    {
        ResetPassword::createUrlUsing(fn (CanResetPassword $user, string $token) => MailUrl::to(route(
            'password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]
        )));

        VerifyEmail::createUrlUsing(fn (User $user) => MailUrl::to(URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', self::VERIFICATION_LINK_MINUTES)),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        )));
    }
}
