<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PythonExport\ExportScope;
use App\Services\PythonExport\PythonExporter;
use App\Support\ArchiveDelivery;
use App\Support\ConsoleStreams;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Daten eines Benutzers als Datendatei für den API-Client exportieren – ein ZIP mit
 * "daten.py" (importieren(hv), wie scripts/api-client/meine_daten) und den Belegen,
 * Dokumenten und Vorlagenbildern:
 *
 *   php artisan export:python anna@example.org --output=anna.zip
 *   php artisan export:python anna@example.org --scope=personal > anna.zip
 *
 * Die Datei hängt nicht am exportierten Konto: Ein anderer Benutzer kann sie mit seinem
 * Token einspielen (daten_importieren.py). Meldungen gehen auf die Fehlerausgabe, damit
 * auf der Standardausgabe nur das ZIP steht.
 */
#[Signature('export:python
    {email : E-Mail-Adresse des Kontos, dessen Daten exportiert werden}
    {--scope='.ExportScope::ALL.' : Umfang: all (alle Gruppen des Kontos), admin (persönliche und Admin-Gruppen), personal (nur die persönliche Gruppe)}
    {--output='.ArchiveDelivery::STDOUT.' : Zieldatei; "-" schreibt das ZIP auf die Standardausgabe}')]
#[Description('Exportiert die Daten eines Kontos als Python-Datendatei samt Belegen und Dokumenten (ZIP)')]
class ExportPythonData extends Command
{
    private const TEMP_PREFIX = 'hv-python-export-';

    public function handle(PythonExporter $exporter, ArchiveDelivery $delivery, ConsoleStreams $streams): int
    {
        $output = (string) $this->option('output');

        if ($delivery->refusesTerminal($output)) {
            return $this->failWith($streams, __('Die Standardausgabe ist ein Terminal. Leite sie in eine Datei um oder nutze --output.'));
        }

        $temp = tempnam(sys_get_temp_dir(), self::TEMP_PREFIX);

        if ($temp === false) {
            return $this->failWith($streams, __('Keine temporäre Datei für das Archiv.'));
        }

        try {
            $scope = (string) $this->option('scope');
            ExportScope::assertValid($scope);
            $result = $exporter->export($this->user(), $scope, $temp);
            $delivery->deliver($temp, $output);
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            return $this->failWith($streams, $exception->getMessage());
        } finally {
            @unlink($temp);
        }

        foreach ($result->warnings as $warning) {
            $this->say($streams, __('Hinweis: :message', ['message' => $warning]));
        }

        $this->say($streams, __('Exportiert: :groups Gruppe(n), :files Datei(en).', ['groups' => $result->groups, 'files' => $result->files]));

        return self::SUCCESS;
    }

    private function user(): User
    {
        $email = strtolower(trim((string) $this->argument('email')));

        return ($email === '' ? null : User::where('email', $email)->first())
            ?? throw new \RuntimeException(__('Kein Konto mit der E-Mail-Adresse :email.', ['email' => $email]));
    }

    private function say(ConsoleStreams $streams, string $message): void
    {
        fwrite($streams->errors(), $message.PHP_EOL);
    }

    private function failWith(ConsoleStreams $streams, string $message): int
    {
        $this->say($streams, __('Fehler: :message', ['message' => $message]));

        return self::FAILURE;
    }
}
