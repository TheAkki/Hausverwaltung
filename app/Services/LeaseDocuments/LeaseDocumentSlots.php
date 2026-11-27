<?php

namespace App\Services\LeaseDocuments;

use App\Enums\LeaseDocumentSlot;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Services\AttachedDocuments;
use App\Support\FileStorage;
use Illuminate\Http\File;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Dokumente eines Mietvertrags mit Platzhalter (Konzept.md "#### Dokumente"): ein
 * Platzhalter hat höchstens eine Datei, ein neuer Upload ersetzt die alte. Ohne
 * Platzhalter ist es ein weiteres Dokument mit optionaler Beschreibung. Dazu je
 * Platzhalter die Checkbox, ob er bei diesem Mietvertrag geprüft wird. Eine Logik für
 * Web, REST-API und Seeder.
 */
final class LeaseDocumentSlots
{
    /** Formularfeld des Platzhalters. */
    public const FIELD_SLOT = 'slot';

    /** Formularfeld der Beschreibung eines weiteren Dokuments. */
    public const FIELD_DESCRIPTION = 'description';

    /** Formularfeld der Checkboxen (Platzhalter => geprüft). */
    public const FIELD_CHECKS = 'checks';

    /** Bezeichnung eines Dokuments in Fehlermeldungen. */
    private const FILE_LABEL = 'Das Dokument';

    public function __construct(private readonly AttachedDocuments $documents) {}

    /**
     * Regeln für das Hochladen: Datei, optional Platzhalter oder Beschreibung.
     *
     * @return array<string, list<mixed>>
     */
    public static function uploadRules(): array
    {
        return [
            ...AttachedDocuments::rules(),
            self::FIELD_SLOT => ['nullable', Rule::enum(LeaseDocumentSlot::class)],
            self::FIELD_DESCRIPTION => ['nullable', 'string', 'max:'.LeaseDocument::DESCRIPTION_MAX_LENGTH],
        ];
    }

    /**
     * Regeln für die Checkboxen: nur bekannte Platzhalter, je ein Wahrheitswert.
     *
     * @return array<string, list<string>>
     */
    public static function checkRules(): array
    {
        return [
            self::FIELD_CHECKS => ['required', 'array', 'array:'.implode(',', LeaseDocumentSlot::values())],
            self::FIELD_CHECKS.'.*' => ['required', 'boolean'],
        ];
    }

    /**
     * Speichert ein hochgeladenes Dokument (Web und API) nach Prüfung der Eingaben.
     */
    public function storeFromRequest(Request $request, Lease $lease): LeaseDocument
    {
        $input = $request->validate(self::uploadRules());
        $file = $input[AttachedDocuments::FIELD_FILE];
        $slot = isset($input[self::FIELD_SLOT]) ? LeaseDocumentSlot::from($input[self::FIELD_SLOT]) : null;

        return $this->store($lease, $file, $file->getClientOriginalName(), $slot, $input[self::FIELD_DESCRIPTION] ?? null);
    }

    /**
     * Speichert ein Dokument; mit Platzhalter ersetzt es dessen bisherige Datei. Die
     * Beschreibung gilt nur für weitere Dokumente.
     */
    public function store(Lease $lease, UploadedFile|File $file, string $originalName, ?LeaseDocumentSlot $slot, ?string $description = null): LeaseDocument
    {
        if ($slot !== null) {
            $this->clear($lease, $slot);
        }

        /** @var LeaseDocument */
        return $this->documents->attach($lease, $file, $originalName, [
            'slot' => $slot,
            'description' => $slot === null ? $this->cleanDescription($description) : null,
        ]);
    }

    /**
     * Seeder: legt die Datei in den Platzhalter, außer er hat schon eine Datei dieses
     * Namens – ein erneuter Lauf ersetzt nichts.
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp oder zu großer Datei
     */
    public function storePathInSlot(Lease $lease, LeaseDocumentSlot $slot, string $path): LeaseDocument
    {
        $current = $lease->documents()->where('slot', $slot)->first();

        if ($current !== null && $current->original_name === basename($path)) {
            return $current;
        }

        FileStorage::assertAcceptablePath($path, self::FILE_LABEL);

        return $this->store($lease, new File($path), basename($path), $slot);
    }

    /**
     * Seeder: weiteres Dokument; gibt es schon eins mit diesem Dateinamen, wird nur
     * die Beschreibung übernommen.
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp oder zu großer Datei
     */
    public function storePathAsOther(Lease $lease, string $path, ?string $description): LeaseDocument
    {
        $existing = $lease->documents()->whereNull('slot')->where('original_name', basename($path))->first();

        if ($existing === null) {
            FileStorage::assertAcceptablePath($path, self::FILE_LABEL);

            return $this->store($lease, new File($path), basename($path), null, $description);
        }

        $existing->update(['description' => $this->cleanDescription($description)]);

        return $existing;
    }

    /**
     * Ob der Platzhalter bei diesem Mietvertrag geprüft wird (Standard: ja).
     *
     * @return array<string, bool> Platzhalter-Wert => geprüft
     */
    public function checks(Lease $lease): array
    {
        $stored = $lease->relationLoaded('documentChecks') ? $lease->documentChecks : $lease->documentChecks()->get();
        $checks = array_fill_keys(LeaseDocumentSlot::values(), true);

        foreach ($stored as $check) {
            $checks[$check->slot->value] = $check->active;
        }

        return $checks;
    }

    /**
     * Setzt die Checkboxen der angegebenen Platzhalter; die übrigen bleiben.
     *
     * @param  array<string, mixed>  $checks  Platzhalter-Wert => geprüft (bereits validiert)
     */
    public function updateChecks(Lease $lease, array $checks): void
    {
        foreach ($checks as $slot => $active) {
            $lease->documentChecks()->updateOrCreate(
                ['slot' => LeaseDocumentSlot::from((string) $slot)],
                ['active' => filter_var($active, FILTER_VALIDATE_BOOLEAN)],
            );
        }

        $lease->unsetRelation('documentChecks');
    }

    private function clear(Lease $lease, LeaseDocumentSlot $slot): void
    {
        foreach ($lease->documents()->where('slot', $slot)->get() as $document) {
            $this->documents->remove($document);
        }
    }

    private function cleanDescription(?string $description): ?string
    {
        $description = trim((string) $description);

        return $description === '' ? null : mb_substr($description, 0, LeaseDocument::DESCRIPTION_MAX_LENGTH);
    }
}
