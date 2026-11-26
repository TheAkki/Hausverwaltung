<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ApiTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * REST-API für API-Tokens (Konzept.md "## API" → API-Token, "### Berechtigungen"):
 * Ein Benutzer listet, erstellt und löscht seine Tokens – nicht den gerade benutzten –
 * und setzt ihre Berechtigungen (Lesen, Schreiben, Export), aber nie mehr, als der
 * aufrufende Token selbst hat. Neue Tokens haben keine Berechtigung. Der Administrator
 * kann zusätzlich für jeden Benutzer Tokens erstellen und ihre Berechtigungen setzen.
 * Der Klartext steht nur in der Antwort auf das Erstellen.
 */
class ApiTokenController extends Controller
{
    public function __construct(private readonly ApiTokens $tokens) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->tokens->list($request->user(), $this->currentTokenId($request)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->created($this->tokens->create($request->user(), $this->validatedName($request)));
    }

    /**
     * Name und/oder Berechtigungen eines eigenen Tokens ändern – nie mehr Rechte, als der
     * aufrufende Token hat.
     */
    public function update(Request $request, int $tokenId): JsonResponse
    {
        return $this->updated($request, $request->user(), $tokenId);
    }

    /**
     * Name und/oder Berechtigungen eines Tokens eines anderen Benutzers ändern – nur der
     * Administrator, etwa direkt nach storeForUser().
     */
    public function updateForUser(Request $request, User $user, int $tokenId): JsonResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);

        return $this->updated($request, $user, $tokenId);
    }

    public function destroy(Request $request, int $tokenId): JsonResponse
    {
        $this->tokens->revoke($request->user(), $tokenId, $this->currentTokenId($request));

        return response()->json(status: 204);
    }

    /**
     * Token für einen anderen Benutzer – nur für den Administrator.
     */
    public function storeForUser(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);

        return $this->created($this->tokens->create($user, $this->validatedName($request)));
    }

    private function updated(Request $request, User $owner, int $tokenId): JsonResponse
    {
        $changes = $request->validate(ApiTokens::updateRules());
        $acting = $request->user()->currentAccessToken();

        return response()->json($this->tokens->update(
            $owner, $tokenId, $changes, $acting instanceof PersonalAccessToken ? $acting : null,
        ));
    }

    private function validatedName(Request $request): string
    {
        return $request->validate(['name' => ApiTokens::nameRules()])['name'];
    }

    private function created(NewAccessToken $token): JsonResponse
    {
        return response()->json([
            'token' => $token->plainTextToken,
            'id' => $token->accessToken->getKey(),
            'name' => $token->accessToken->name,
            'user_id' => $token->accessToken->tokenable_id,
            ApiTokens::ABILITIES_FIELD => ApiTokens::abilitiesOf($token->accessToken),
        ], 201);
    }

    /** Id des Tokens der Anfrage; null bei Anmeldung ohne gespeicherten Token. */
    private function currentTokenId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token->getKey() : null;
    }
}
