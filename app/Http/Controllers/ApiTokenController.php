<?php

namespace App\Http\Controllers;

use App\Services\ApiTokens;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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

    public function __construct(private readonly ApiTokens $tokens) {}

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('apiToken', [
            'token_name' => ApiTokens::nameRules(),
        ]);

        $token = $this->tokens->create($request->user(), $validated['token_name']);

        return redirect()->route('profile.edit')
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
        $changes = $request->validateWithBag('apiToken', [
            ...ApiTokens::updateRules(),
            ApiTokens::NAME_FIELD => ApiTokens::nameRules(),
        ]);

        $this->tokens->update($request->user(), $tokenId, $changes);

        return redirect()->route('profile.edit')->with('status', self::STATUS_UPDATED);
    }

    public function destroy(Request $request, int $tokenId): RedirectResponse
    {
        $this->tokens->revoke($request->user(), $tokenId);

        return redirect()->route('profile.edit')->with('status', self::STATUS_REVOKED);
    }
}
