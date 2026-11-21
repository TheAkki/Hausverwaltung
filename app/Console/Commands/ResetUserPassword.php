<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StartPassword;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Gibt einem Konto ein neues zufälliges Startpasswort, z. B. einem Konto, das ein
 * Gesamt-Backup ohne passenden Passwort-Hash gesperrt wiederhergestellt hat, oder
 * wenn jemand sein Passwort vergessen hat und kein Mailversand eingerichtet ist.
 * Alle bisherigen Zugänge des Kontos werden beendet.
 */
#[Signature('hv:password {email : E-Mail-Adresse des Kontos}')]
#[Description('Setzt ein neues Startpasswort für ein Benutzerkonto und beendet seine Zugänge')]
class ResetUserPassword extends Command
{
    public function handle(StartPassword $startPassword): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("Keine gültige E-Mail-Adresse: {$email}");

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if ($user === null) {
            $this->error("Es gibt kein Konto mit der Adresse {$email}.");

            return self::FAILURE;
        }

        $password = $startPassword->reset($user);

        $this->info("Neues Startpasswort für {$user->email} gesetzt.");
        $this->line('API-Tokens und Anmeldungen dieses Kontos wurden beendet.');
        $this->newLine();
        $this->line("  Startpasswort: {$password}");
        $this->newLine();
        $this->line('Es wird nur jetzt angezeigt und muss beim ersten Login geändert werden.');
        $this->line('Anmelden unter: '.route('login'));

        return self::SUCCESS;
    }
}
