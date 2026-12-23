<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\Tenant;
use App\Models\TenantDocument;
use App\Support\FileStorage;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;

/**
 * Dokumente eines Mietvertrags (z. B. unterschriebener Vertrag, Übergabeprotokoll) oder
 * eines Mieters (z. B. Ausweiskopie, Schufa-Auskunft) speichern und entfernen – eine
 * Logik für Web, REST-API und Seeder (Feld "Dateien" in den Seed-Daten). Beide haben
 * beliebig viele Dokumente (Relation documents()).
 */
final class AttachedDocuments
{
    /** Formularfeld für die Datei. */
    public const FIELD_FILE = 'file';

    /** Bezeichnung eines Dokuments in Fehlermeldungen. */
    private const FILE_LABEL = 'Das Dokument';

    /** Dateiart (FileStorage) je Modell, an dem Dokumente hängen. */
    private const KINDS = [
        Lease::class => FileStorage::LEASE_DOCUMENTS,
        Tenant::class => FileStorage::TENANT_DOCUMENTS,
    ];

    /**
     * Validierungsregeln für das Hochladen eines Dokuments.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD_FILE => ['required', ...FileStorage::uploadRules()]];
    }

    /**
     * Speichert die Datei als weiteres Dokument.
     *
     * @param  array<string, mixed>  $attributes  weitere Felder, z. B. Platzhalter und Beschreibung eines Mietvertragsdokuments
     */
    public function attach(Lease|Tenant $owner, UploadedFile|File $file, string $originalName, array $attributes = []): LeaseDocument|TenantDocument
    {
        return $owner->documents()->create([
            ...$attributes,
            'file_path' => FileStorage::store($file, self::KINDS[$owner::class]),
            'original_name' => $originalName,
        ]);
    }

    /**
     * Hängt eine Datei aus dem Dateisystem an (Seeder). Gibt es schon ein Dokument mit
     * demselben Dateinamen, bleibt es – ein erneuter Lauf legt keine Kopie an.
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp oder zu großer Datei
     */
    public function attachPath(Lease|Tenant $owner, string $path): LeaseDocument|TenantDocument
    {
        $name = basename($path);
        $existing = $owner->documents()->where('original_name', $name)->first();

        if ($existing !== null) {
            return $existing;
        }

        FileStorage::assertAcceptablePath($path, self::FILE_LABEL);

        return $this->attach($owner, new File($path), $name);
    }

    /**
     * Kopiert die Dokumente von $from zu $to, jedes mit einer eigenen Datei – das Löschen
     * des einen Eintrags darf die Dateien des anderen nicht entfernen. Ein Dokument mit
     * einem Dateinamen, den $to schon hat, bleibt aus (wie bei attachPath()); ebenso
     * eines, dessen Datei fehlt.
     *
     * @return int Anzahl der kopierten Dokumente
     */
    public function copyAll(Tenant $from, Tenant $to): int
    {
        if ($from->is($to)) {
            return 0;
        }

        $existingNames = $to->documents()->pluck('original_name')->all();
        $copied = 0;

        foreach ($from->documents()->orderBy('id')->get() as $document) {
            if (in_array($document->original_name, $existingNames, true)) {
                continue;
            }

            $path = FileStorage::duplicate($document->file_path);
            if ($path === null) {
                continue;
            }

            $to->documents()->create(['file_path' => $path, 'original_name' => $document->original_name]);
            $existingNames[] = $document->original_name;
            $copied++;
        }

        return $copied;
    }

    /**
     * Löscht Datei und Datensatz eines Dokuments.
     */
    public function remove(LeaseDocument|TenantDocument $document): void
    {
        FileStorage::delete($document->file_path);
        $document->delete();
    }
}
