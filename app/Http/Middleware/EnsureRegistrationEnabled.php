<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sperrt die Selbstregistrierung (/register), wenn HV_REGISTRATION_ENABLED=false ist:
 * Formular und Absenden antworten dann mit 404, als gäbe es die Seite nicht. Neue
 * Benutzer legt in diesem Fall nur der Administrator an (siehe UserPolicy).
 *
 * Die Prüfung läuft je Anfrage statt beim Registrieren der Routen, damit sie auch mit
 * "php artisan route:cache" der aktuellen Konfiguration folgt.
 */
class EnsureRegistrationEnabled
{
    public const CONFIG_KEY = 'auth.registration_enabled';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), Response::HTTP_NOT_FOUND);

        return $next($request);
    }

    /**
     * Ob die Selbstregistrierung erlaubt ist; auch für Views (Link "Registrieren").
     */
    public static function enabled(): bool
    {
        return config(self::CONFIG_KEY) === true;
    }
}
