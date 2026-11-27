<?php

namespace App\Http\Controllers;

use App\Services\ApiTokens;
use App\Support\PageSection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Persönliche API-Tokens im Profil: Ein Script (z. B. scripts/api-client) meldet sich
 * damit an, ohne das Passwort zu kennen. Der Token wird nur direkt nach dem Erzeugen
 * einmal angezeigt; danach ist nur noch sein Name sichtbar und er kann widerrufen
 * werden. Ein neuer Token hat keine Berechtigung; Lesen, Schreiben und Export werden
 * danach je Token gesetzt. Dieselbe Logik nutzt die API (ApiTokens).
 */
class ApiTokenController extends Controller
{
    /**
     * Session-Schlüssel, unter dem der neue Klartext-Token einmalig angezeigt wird.
     */
    public const SESSION_PLAIN_TOKEN = 'api-token-plain';

    public const STATUS_CREATED = 'api-token-created';

    public const STATUS_REVOKED = 'api-token-revoked';

    public const STATUS_UPDATED = 'api-token-updated';

    /** Anker des Rahmens "API-Zugang" im Profil – nach jeder Aktion bleibt die Seite dort. */
    public const FRAGMENT = PageSection::PROFILE_API_ACCESS;

    /** Fehler-Bag der Token-Formulare. */
    private const ERROR_BAG = 'apiToken';

    public function __construct(private readonly ApiTokens $tokens) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request, [
            'token_name' => ApiTokens::nameRules(),
        ]);

        $token = $this->tokens->create($request->user(), $validated['token_name']);

        return $this->backToApiAccess()
            ->with('status', self::STATUS_CREATED)
            ->with(self::SESSION_PLAIN_TOKEN, $token->plainTextToken);
    }

    /**
     * Name und Berechtigungen eines Tokens speichern (Checkboxen; keine angehakt = keine
     * Berechtigung). Der Name ist hier Pflicht, das Formular schickt ihn immer mit.
     */
    public function update(Request $request, int $tokenId): RedirectResponse
    {
        $request->merge([ApiTokens::ABILITIES_FIELD => $request->input(ApiTokens::ABILITIES_FIELD, [])]);
        $changes = $this->validated($request, [
            ...ApiTokens::updateRules(),
            ApiTokens::NAME_FIELD => ApiTokens::nameRules(),
        ]);

        $this->tokens->update($request->user(), $tokenId, $changes);

        return $this->backToApiAccess()->with('status', self::STATUS_UPDATED);
    }

    public function destroy(Request $request, int $tokenId): RedirectResponse
    {
        $this->tokens->revoke($request->user(), $tokenId);

        return $this->backToApiAccess()->with('status', self::STATUS_REVOKED);
    }

    /**
     * Prüft die Eingaben; bei einem Fehler geht es ebenfalls zurück zum Rahmen "API-Zugang".
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        try {
            return $request->validateWithBag(self::ERROR_BAG, $rules);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('profile.edit').'#'.self::FRAGMENT);
        }
    }

    private function backToApiAccess(): RedirectResponse
    {
        return redirect()->route('profile.edit')->withFragment(self::FRAGMENT);
    }
}
