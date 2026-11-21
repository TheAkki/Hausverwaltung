<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Zufällige Startpasswörter für Konten, die der Betreiber von der Kommandozeile
 * einrichtet oder entsperrt (hv:admin, hv:password, AdminUserSeeder). Das Konto
 * muss das Startpasswort beim ersten Login ändern (ForcePasswordChange).
 */
final class StartPassword
{
    /**
     * Länge des Startpassworts. Es besteht nur aus Buchstaben und Ziffern, damit es
     * sich problemlos abtippen und in der Shell kopieren lässt.
     */
    public const LENGTH = 20;

    /** Länge des neuen remember_token ("Angemeldet bleiben" ungültig machen). */
    private const REMEMBER_TOKEN_LENGTH = 60;

    public function generate(): string
    {
        return Str::password(self::LENGTH, symbols: false);
    }

    /**
     * Setzt ein neues Startpasswort und beendet alle bestehenden Zugänge des Kontos
     * (API-Tokens, Sitzungen, "Angemeldet bleiben").
     *
     * @return string das neue Startpasswort im Klartext
     */
    public function reset(User $user): string
    {
        $password = $this->generate();

        $user->forceFill([
            'password' => Hash::make($password),
            'must_change_password' => true,
            'remember_token' => Str::random(self::REMEMBER_TOKEN_LENGTH),
        ])->save();

        $this->revokeAccess($user);

        return $password;
    }

    private function revokeAccess(User $user): void
    {
        $user->tokens()->delete();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table'))
                ->where('user_id', $user->id)
                ->delete();
        }
    }
}
