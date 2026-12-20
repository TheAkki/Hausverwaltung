<?php

namespace App\Http\Middleware;

use App\Support\MailUrl;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sperrt "Passwort vergessen" (/forgot-password, /reset-password), solange APP_URL
 * fehlt: Ohne die Adresse der App lässt sich kein Link für die E-Mail bilden (siehe
 * MailUrl). Die Seiten antworten dann mit 404; Passwörter setzt der Administrator
 * zurück ("php artisan hv:password <E-Mail>").
 *
 * Die Prüfung läuft je Anfrage statt beim Registrieren der Routen, damit sie auch mit
 * "php artisan route:cache" der aktuellen Konfiguration folgt.
 */
class EnsurePasswordResetAvailable
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), Response::HTTP_NOT_FOUND);

        return $next($request);
    }

    /**
     * Ob "Passwort vergessen" angeboten wird; auch für die Anmeldeseite.
     */
    public static function enabled(): bool
    {
        return MailUrl::available();
    }
}
