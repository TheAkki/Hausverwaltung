<?php

namespace App\Services\PythonExport;

use App\Models\User;
use App\Services\PythonExport\Sections\GroupSection;
use App\Services\PythonExport\Sections\InvoiceSection;
use App\Services\PythonExport\Sections\LeaseSection;
use App\Services\PythonExport\Sections\LedgerSection;
use App\Services\PythonExport\Sections\MasterDataSection;
use App\Services\PythonExport\Sections\Section;
use App\Services\PythonExport\Sections\StructureSection;
use Illuminate\Support\Carbon;
use RuntimeException;
use ZipArchive;

/**
 * Export der Daten eines Benutzers als Datendatei für den API-Client
 * (scripts/api-client, wie meine_daten/*.py) samt Belegen und Dokumenten in einem ZIP
 * (php artisan export:python).
 *
 * Die Datei enthält nichts, was am exportierten Konto hängt – keine E-Mail-Adresse,
 * keine IDs: Seine persönliche Gruppe wird zur persönlichen Gruppe dessen, der
 * importiert, gemeinsame Gruppen werden über ihren Namen gefunden oder angelegt. So lässt
 * sich der Stand auch als ein anderer Benutzer oder auf einem anderen Server einspielen.
 */
final class PythonExporter
{
    /** Ordner im ZIP, in dem Datendatei und Dateien liegen. */
    public const FOLDER = 'hausverwaltung-daten';

    public const DATA_FILE = 'daten.py';

    /** Abschnitte in der Reihenfolge der Datendatei (spätere verweisen auf frühere). */
    private const SECTIONS = [
        GroupSection::class, MasterDataSection::class, StructureSection::class, LeaseSection::class,
        InvoiceSection::class, LedgerSection::class,
    ];

    private const DATE_FORMAT = 'Y-m-d';

    /**
     * Schreibt das ZIP nach $target.
     *
     * @throws RuntimeException wenn das Archiv nicht geschrieben werden kann
     */
    public function export(User $user, string $scope, string $target): ExportResult
    {
        $groups = ExportScope::groupsOf($user, $scope);
        $context = new ExportContext($groups, $user->personalGroup()?->id);

        foreach (self::SECTIONS as $section) {
            /** @var Section $writer */
            $writer = new $section($context);
            $writer->write();
        }

        $this->writeZip($target, $this->source($context, $scope), $context->files->entries());

        return new ExportResult($groups->count(), count($context->files->entries()), $context->warnings());
    }

    private function source(ExportContext $context, string $scope): string
    {
        $date = Carbon::now()->format(self::DATE_FORMAT);
        $body = $context->script->isEmpty() ? PythonLiteral::INDENT.'pass' : $context->script->body();

        return <<<PY
"""Daten aus der Hausverwaltung, exportiert am {$date} (Umfang: {$scope}).

Einspielen mit dem API-Client (scripts/api-client), zuerst als Trockenlauf:

    HV_API_TOKEN=<Token> python3 daten_importieren.py <Ordner>/{$this->dataFileName()} --dry-run

Die persönliche Gruppe wird zur persönlichen Gruppe dessen, der importiert; gemeinsame
Gruppen werden über ihren Namen gefunden oder angelegt. Belege, Dokumente und
Vorlagenbilder liegen in den Ordnern neben dieser Datei. Rechnungen stehen mit ihren
genauen Kostenzeilen und Zahlungen da; ein erneuter Lauf setzt sie wieder auf diesen Stand.
"""


def importieren(hv):
{$body}

PY;
    }

    private function dataFileName(): string
    {
        return self::DATA_FILE;
    }

    /**
     * @param  array<string, string>  $files  Pfad im Archiv => absoluter Pfad
     */
    private function writeZip(string $target, string $source, array $files): void
    {
        $zip = new ZipArchive;

        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException(__('Das Archiv :path lässt sich nicht anlegen.', ['path' => $target]));
        }

        $zip->addFromString(self::FOLDER.'/'.self::DATA_FILE, $source);

        foreach ($files as $entry => $absolute) {
            $name = self::FOLDER.'/'.$entry;
            $zip->addFile($absolute, $name);
            // Belege (PDF, Bilder) sind meist schon komprimiert (wie beim Backup).
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }

        if (! @$zip->close()) {
            throw new RuntimeException(__('Das Archiv :path ließ sich nicht schreiben.', ['path' => $target]));
        }
    }
}
