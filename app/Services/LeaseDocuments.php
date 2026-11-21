<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Support\FileStorage;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;

/**
 * Dokumente eines Mietvertrags (z. B. unterschriebener Vertrag, Übergabeprotokoll)
 * speichern und entfernen – eine Logik für Web, REST-API und Seeder (Feld "Dateien"
 * eines Mietvertrags in den Seed-Daten). Ein Mietvertrag hat beliebig viele Dokumente.
 */
final class LeaseDocuments
{
    /** Formularfeld für die Datei. */
    public const FIELD_FILE = 'file';

    /** Bezeichnung eines Dokuments in Fehlermeldungen. */
    private const FILE_LABEL = 'Das Dokument';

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
     * Speichert die Datei als weiteres Dokument des Mietvertrags.
     */
    public function attach(Lease $lease, UploadedFile|File $file, string $originalName): LeaseDocument
    {
        return $lease->documents()->create([
            'file_path' => FileStorage::store($file, FileStorage::LEASE_DOCUMENTS),
            'original_name' => $originalName,
        ]);
    }

    /**
     * Hängt eine Datei aus dem Dateisystem an (Seeder). Hat der Mietvertrag schon ein
     * Dokument mit demselben Dateinamen, bleibt es – ein erneuter Lauf legt keine Kopie an.
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp oder zu großer Datei
     */
    public function attachPath(Lease $lease, string $path): LeaseDocument
    {
        $name = basename($path);
        $existing = $lease->documents()->where('original_name', $name)->first();

        if ($existing !== null) {
            return $existing;
        }

        FileStorage::assertAcceptablePath($path, self::FILE_LABEL);

        return $this->attach($lease, new File($path), $name);
    }

    /**
     * Löscht Datei und Datensatz eines Dokuments.
     */
    public function remove(LeaseDocument $document): void
    {
        FileStorage::delete($document->file_path);
        $document->delete();
    }
}
