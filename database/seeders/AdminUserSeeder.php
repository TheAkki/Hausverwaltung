<?php

namespace Database\Seeders;

use App\Services\AdministratorAccount;
use Illuminate\Database\Seeder;

/**
 * Legt das Konto des Administrators (ADMIN_EMAIL) wie "php artisan hv:admin" mit
 * einem zufälligen Startpasswort an, das nur jetzt angezeigt wird und beim ersten
 * Login geändert werden muss. Gibt es das Konto schon, bricht der Seeder (und damit
 * "php artisan db:seed") ab – ein vorhandener Administrator wird nie verändert;
 * ein neues Passwort setzt "php artisan hv:admin --reset-password".
 */
class AdminUserSeeder extends Seeder
{
    public function run(AdministratorAccount $account): void
    {
        $problem = $account->configurationProblem();

        if ($problem !== null) {
            throw new \RuntimeException("Administrator-Konto: {$problem}");
        }

        $existing = $account->find();

        if ($existing !== null) {
            throw new \RuntimeException(
                "Das Administrator-Konto ({$existing->email}) existiert bereits – db:seed bricht ab. "
                .'Testdaten nachziehen: php artisan db:seed --class=TestDataSeeder; '
                .'neues Passwort: php artisan hv:admin --reset-password.'
            );
        }

        [$user, $password] = $account->create();

        $this->command?->info("Administrator angelegt: {$user->email}");
        $this->command?->line("  Startpasswort: {$password}");
        $this->command?->line('Es wird nur jetzt angezeigt und muss beim ersten Login geändert werden.');
    }
}
