<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Persönliche API-Tokens (Konzept.md "## API" → API-Token, "### Berechtigungen"),
 * gemeinsam für das Profil im Web und die REST-API: anlegen, auflisten, umbenennen,
 * Berechtigungen setzen, widerrufen. Ein Benutzer hat beliebig viele Tokens, jeder mit
 * eigenem Namen (seiner Beschreibung) und eigenen Berechtigungen. Den Klartext eines Tokens gibt es nur beim Anlegen; gespeichert
 * ist nur sein Hash.
 *
 * Berechtigungen je Token: Lesen, Schreiben (ändern, löschen, importieren) und Export
 * (Backup herunterladen). Ein neuer Token hat keine; der Token einer Anmeldung mit
 * Passwort hat alle. Tokens von vor dieser Funktion tragen Sanctums "*" und dürfen alles.
 */
class ApiTokens
{
    public const NAME_MAX_LENGTH = 255;

    public const ABILITY_READ = 'read';

    public const ABILITY_WRITE = 'write';

    public const ABILITY_EXPORT = 'export';

    public const ABILITIES = [self::ABILITY_READ, self::ABILITY_WRITE, self::ABILITY_EXPORT];

    /** Sanctums Platzhalter für "alle Berechtigungen" (Tokens von vor dieser Funktion). */
    public const ALL_ABILITIES = '*';

    /** Feld der Fehlermeldung, wenn der gerade benutzte Token widerrufen werden soll. */
    public const FIELD = 'token';

    /** Feld der Berechtigungen in Anfragen und Antworten. */
    public const ABILITIES_FIELD = 'abilities';

    /** Feld des Namens – er beschreibt den Token, z. B. "Import-Script Laptop". */
    public const NAME_FIELD = 'name';

    /** Felder eines Tokens in der Liste – nie der Hash. */
    private const LISTED_FIELDS = ['id', 'name', 'abilities', 'last_used_at', 'expires_at', 'created_at'];

    /**
     * @return list<string>
     */
    public static function nameRules(): array
    {
        return ['required', 'string', 'max:'.self::NAME_MAX_LENGTH];
    }

    /**
     * Regeln für das Bearbeiten eines Tokens: neuer Name (seine Beschreibung) und/oder
     * Berechtigungen – mindestens eins von beiden.
     *
     * @return array<string, list<mixed>>
     */
    public static function updateRules(): array
    {
        return [
            // "sometimes" statt "required_without": eine leere Liste entzieht alle Rechte und
            // zählt als Änderung; dass mindestens eins von beiden kommt, prüft update().
            self::NAME_FIELD => ['sometimes', 'required', 'string', 'max:'.self::NAME_MAX_LENGTH],
            self::ABILITIES_FIELD => ['sometimes', 'present', 'array'],
            self::ABILITIES_FIELD.'.*' => ['string', 'distinct', Rule::in(self::ABILITIES)],
        ];
    }

    /** Anzeigename einer Berechtigung (für Meldungen und das Profil). */
    public static function label(string $ability): string
    {
        return match ($ability) {
            self::ABILITY_READ => __('Lesen'),
            self::ABILITY_WRITE => __('Schreiben'),
            self::ABILITY_EXPORT => __('Export'),
            default => $ability,
        };
    }

    /**
     * Die Berechtigungen eines Tokens als Liste aus ABILITIES ("*" wird ausgeschrieben).
     *
     * @return list<string>
     */
    public static function abilitiesOf(HasAbilities $token): array
    {
        return array_values(array_filter(self::ABILITIES, fn (string $ability) => $token->can($ability)));
    }

    /** Neuer Token ohne Berechtigungen (Profil, API, Administrator). */
    public function create(User $user, string $name): NewAccessToken
    {
        return $user->createToken($name, []);
    }

    /** Token einer Anmeldung mit Passwort: alle Berechtigungen. */
    public function createForLogin(User $user, string $name): NewAccessToken
    {
        return $user->createToken($name, self::ABILITIES);
    }

    /**
     * Die Tokens des Benutzers, neueste zuerst; ``current`` markiert den Token der Anfrage.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $user, ?int $currentTokenId = null): array
    {
        return $user->tokens()->latest('id')->get(self::LISTED_FIELDS)
            ->map(fn (PersonalAccessToken $token) => [
                ...$token->toArray(),
                self::ABILITIES_FIELD => self::abilitiesOf($token),
                'current' => $token->getKey() === $currentTokenId,
            ])
            ->values()
            ->all();
    }

    /**
     * Ändert Name und/oder Berechtigungen eines Tokens von ``$owner``. Kommt die Änderung
     * über die API, darf sie nur vergeben, was der aufrufende Token selbst hat – sonst
     * könnte sich ein Token mehr Rechte geben.
     *
     * @param  array{name?: string, abilities?: list<string>}  $changes  bereits validiert (updateRules)
     * @return array{id: int, name: string, abilities: list<string>}
     *
     * @throws ValidationException wenn mehr vergeben werden soll, als der Aufrufer hat
     */
    public function update(User $owner, int $tokenId, array $changes, ?HasAbilities $actingToken = null): array
    {
        if (! array_key_exists(self::NAME_FIELD, $changes) && ! array_key_exists(self::ABILITIES_FIELD, $changes)) {
            throw ValidationException::withMessages([
                self::NAME_FIELD => __('Gib einen neuen Namen oder die Berechtigungen des Tokens an.'),
            ]);
        }

        $token = $this->tokenOf($owner, $tokenId);

        if (array_key_exists(self::ABILITIES_FIELD, $changes)) {
            $token->abilities = $this->grantable($changes[self::ABILITIES_FIELD], $actingToken);
        }
        if (array_key_exists(self::NAME_FIELD, $changes)) {
            $token->name = trim($changes[self::NAME_FIELD]);
        }
        $token->save();

        return ['id' => $token->getKey(), self::NAME_FIELD => $token->name, self::ABILITIES_FIELD => self::abilitiesOf($token)];
    }

    /**
     * @param  list<string>  $abilities
     * @return list<string> in der Reihenfolge von ABILITIES
     *
     * @throws ValidationException
     */
    private function grantable(array $abilities, ?HasAbilities $actingToken): array
    {
        $abilities = array_values(array_intersect(self::ABILITIES, $abilities));
        $beyond = $actingToken === null ? [] : array_diff($abilities, self::abilitiesOf($actingToken));

        if ($beyond !== []) {
            throw ValidationException::withMessages([
                self::ABILITIES_FIELD => __('Ein Token kann nur Berechtigungen vergeben, die er selbst hat; es fehlt: :abilities.', [
                    'abilities' => implode(', ', array_map(self::label(...), $beyond)),
                ]),
            ]);
        }

        return $abilities;
    }

    /**
     * Widerruft einen eigenen Token – nicht den, mit dem die Anfrage gerade läuft
     * (dafür gibt es das Abmelden).
     *
     * @throws ValidationException beim gerade benutzten Token
     */
    public function revoke(User $user, int $tokenId, ?int $currentTokenId = null): void
    {
        $token = $this->tokenOf($user, $tokenId);

        if ($token->getKey() === $currentTokenId) {
            throw ValidationException::withMessages([
                self::FIELD => __('Der gerade benutzte Token kann nicht gelöscht werden – melde dich dafür ab.'),
            ]);
        }

        $token->delete();
    }

    private function tokenOf(User $user, int $tokenId): PersonalAccessToken
    {
        /** @var PersonalAccessToken */
        return $user->tokens()->whereKey($tokenId)->firstOrFail();
    }
}
