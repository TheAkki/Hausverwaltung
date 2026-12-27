<?php

namespace App\Services\Backup;

use App\Models\Group;
use App\Models\Theme;
use App\Models\User;
use App\Services\AdministratorAccount;
use App\Services\DataReset\DataReset;
use App\Services\OrphanedFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Ersetzen statt Hinzufügen (Konzept.md "#### Hinzufügen oder Ersetzen"). Läuft in der
 * Transaktion des Imports: Scheitert er, bleibt der alte Stand vollständig erhalten. Die
 * Dateien gelöschter Datensätze entfernt OrphanedFiles erst nach dem Festschreiben.
 *
 * - Benutzer-Backup: Eine eigene Gruppe wird geleert und mit derselben ID, Kennung und
 *   demselben Besitzer neu angelegt – die persönliche Gruppe bleibt so die persönliche.
 * - Gesamt-Backup: Alle Fachdaten und gemeinsamen Gruppen werden geleert (DataReset),
 *   Konten, die nicht im Backup stehen, gelöscht – außer dem Administrator. Die übrigen
 *   Konten werden aktualisiert und behalten ihre API-Tokens.
 */
class BackupReplacement
{
    private const SESSIONS_TABLE = 'sessions';

    public function __construct(
        private readonly DataReset $dataReset = new DataReset,
        private readonly AdministratorAccount $administratorAccount = new AdministratorAccount,
    ) {}

    /**
     * Leert eine Gruppe samt allem darunter (Mitgliedschaften, Mieter, Verwaltungsgruppen
     * …) und legt sie mit derselben ID, Kennung und demselben Besitzer neu an; Name und
     * Beschreibung kommen aus dem Backup.
     *
     * @param  array<string, mixed>  $groupData
     */
    public function recreate(Group $group, array $groupData): Group
    {
        $kept = $group->only(['id', 'uuid', 'owner_id', 'created_at']);
        $name = is_string($groupData['name'] ?? null) && trim($groupData['name']) !== '' ? $groupData['name'] : $group->name;
        $description = is_string($groupData['description'] ?? null) ? $groupData['description'] : null;

        $group->delete();

        $recreated = new Group;
        $recreated->forceFill([...$kept, 'name' => $name, 'description' => $description])->save();

        return $recreated;
    }

    /**
     * Übernimmt die Kennung aus dem Backup, wenn sie gültig ist und keine andere Gruppe
     * sie trägt; sonst bleibt die eigene.
     */
    public function adoptUuid(Group $group, ?string $uuid): void
    {
        if ($uuid === null || ! Str::isUuid($uuid) || $group->uuid === $uuid
            || Group::where('uuid', $uuid)->whereKeyNot($group->id)->exists()) {
            return;
        }

        $group->forceFill(['uuid' => $uuid])->save();
    }

    /**
     * Gesamt-Backup ersetzen, Teil 1: Fachdaten und gemeinsame Gruppen leeren, Konten
     * löschen, die nicht im Backup stehen. Erhalten bleiben der ausführende Benutzer und
     * das Konto des Administrators.
     *
     * @param  array<string, mixed>  $data  Inhalt von backup.json
     */
    public function prepareFullRestore(?User $executing, array $data): void
    {
        OrphanedFiles::remember();
        $this->dataReset->reset();

        $kept = $this->keptEmails($executing, $data);

        User::query()->get()
            ->reject(fn (User $user) => in_array(strtolower($user->email), $kept, true))
            ->each(fn (User $user) => $this->deleteUser($user));

        OrphanedFiles::pruneAfterCommit();
    }

    /**
     * Aktualisiert ein vorhandenes Konto aus dem Gesamt-Backup: Name, Theme und – außer
     * beim ausführenden Benutzer – das Passwort, wenn das Backup einen passenden Hash hat.
     *
     * @param  array<string, mixed>  $userData  Eintrag aus "users"
     */
    public function updateUser(User $user, array $userData, ?string $hash, ?User $executing): void
    {
        if (is_string($userData['name'] ?? null) && trim($userData['name']) !== '') {
            $user->name = $userData['name'];
        }

        if (array_key_exists('theme_slug', $userData)) {
            $slug = is_string($userData['theme_slug']) ? $userData['theme_slug'] : null;
            $user->theme_id = $slug === null ? null : Theme::where('slug', $slug)->value('id');
        }

        if ($hash !== null && $executing?->id !== $user->id) {
            $user->password = $hash;
            $user->must_change_password = (bool) ($userData['must_change_password'] ?? false);
        }

        $user->save();
    }

    /** Das Konto des Administrators, falls es schon existiert. */
    public function administrator(): ?User
    {
        $email = $this->administratorAccount->email();

        return $email === '' ? null : User::where('email', $email)->first();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function keptEmails(?User $executing, array $data): array
    {
        $emails = collect(is_array($data['users'] ?? null) ? $data['users'] : [])
            ->map(fn ($entry) => is_array($entry) && is_string($entry['email'] ?? null) ? $entry['email'] : null)
            ->push($executing?->email, $this->administratorAccount->email());

        return $emails->filter(fn ($email) => is_string($email) && trim($email) !== '')
            ->map(fn (string $email) => strtolower(trim($email)))
            ->unique()->values()->all();
    }

    /**
     * Ein Konto samt API-Tokens und Anmeldungen löschen; seine Gruppen gehen per
     * Fremdschlüssel mit.
     */
    private function deleteUser(User $user): void
    {
        $user->tokens()->delete();

        if (Schema::hasTable(self::SESSIONS_TABLE)) {
            DB::table(self::SESSIONS_TABLE)->where('user_id', $user->id)->delete();
        }

        $user->delete();
    }
}
