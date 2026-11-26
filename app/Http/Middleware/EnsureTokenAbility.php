<?php

namespace App\Http\Middleware;

use App\Services\ApiTokens;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prüft die Berechtigung des API-Tokens (Konzept.md "### Berechtigungen"): Export für
 * den Backup-Download, Lesen für alle anderen lesenden Anfragen, Schreiben für alles,
 * was ändert, löscht oder importiert. Fehlt sie, gibt es 403 mit dem Namen der
 * fehlenden Berechtigung.
 *
 * Geprüft wird nur ein gespeicherter API-Token. Eine Anmeldung ohne Token (Sitzung)
 * hat die Rechte des Benutzers wie in der Weboberfläche.
 */
class EnsureTokenAbility
{
    /** Routen, die die Berechtigung Export brauchen. */
    public const EXPORT_ROUTES = ['api.backup.export', 'api.backup.export-full'];

    /** Routen ohne Berechtigungsprüfung: Abmelden und Version. */
    public const UNCHECKED_ROUTES = ['api.logout', 'api.version'];

    /** Methoden, die nur lesen. */
    private const READING_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** Feld der Antwort mit der fehlenden Berechtigung. */
    public const REQUIRED_FIELD = 'required_ability';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        $required = self::requiredAbility($request);

        if (! $token instanceof PersonalAccessToken || $required === null || $token->can($required)) {
            return $next($request);
        }

        return response()->json([
            'message' => __('Diesem API-Token fehlt die Berechtigung „:ability“. Du kannst sie im Profil unter „API-Zugang“ vergeben.', [
                'ability' => ApiTokens::label($required),
            ]),
            self::REQUIRED_FIELD => $required,
        ], Response::HTTP_FORBIDDEN);
    }

    /** Die Berechtigung, die eine Anfrage braucht, oder null, wenn keine nötig ist. */
    public static function requiredAbility(Request $request): ?string
    {
        $route = $request->route()?->getName();

        return match (true) {
            in_array($route, self::UNCHECKED_ROUTES, true) => null,
            in_array($route, self::EXPORT_ROUTES, true) => ApiTokens::ABILITY_EXPORT,
            in_array($request->method(), self::READING_METHODS, true) => ApiTokens::ABILITY_READ,
            default => ApiTokens::ABILITY_WRITE,
        };
    }
}
