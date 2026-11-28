<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceReceipt;
use App\Support\FileStorage;
use Illuminate\Http\File;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Belege (Dateien) einer Rechnung speichern und entfernen – eine Rechnung kann
 * beliebig viele haben (z. B. Rechnung und Korrektur bzw. Gutschrift). Dieselbe Logik
 * für Web, REST-API und Seeder (Feld "Rechnung" der Seed-Daten: ein Pfad oder eine
 * Liste). Erlaubt sind die Dateitypen aus FileStorage bis FileStorage::MAX_KILOBYTES.
 */
final class InvoiceReceipts
{
    /** Formular- bzw. API-Feld mit neuen Belegen (Liste von Dateien). */
    public const FIELD_FILES = 'files';

    /** Formularfeld mit den IDs der Belege, die entfernt werden sollen. */
    public const FIELD_REMOVE = 'remove_receipts';

    /** Feld eines einzelnen Belegs (eigener Upload-Endpunkt der API). */
    public const FIELD_FILE = 'file';

    /** Höchstzahl Dateien je Upload (PHP nimmt standardmäßig höchstens 20 an). */
    public const MAX_FILES_PER_UPLOAD = 10;

    /** Bezeichnung eines Belegs in Fehlermeldungen. */
    private const FILE_LABEL = 'Der Beleg';

    /**
     * Validierungsregeln für neue Belege (FIELD_FILES) und – mit $withRemoval – für das
     * Entfernen vorhandener (FIELD_REMOVE).
     *
     * @return array<string, list<string>>
     */
    public static function rules(bool $withRemoval = false): array
    {
        $rules = [
            self::FIELD_FILES => ['nullable', 'array', 'max:'.self::MAX_FILES_PER_UPLOAD],
            self::FIELD_FILES.'.*' => ['required', ...FileStorage::uploadRules()],
        ];

        if ($withRemoval) {
            $rules[self::FIELD_REMOVE] = ['nullable', 'array'];
            $rules[self::FIELD_REMOVE.'.*'] = ['integer'];
        }

        return $rules;
    }

    /**
     * Validierungsregeln für genau einen Beleg (FIELD_FILE).
     *
     * @return array<string, list<string>>
     */
    public static function singleRules(): array
    {
        return [self::FIELD_FILE => ['required', ...FileStorage::uploadRules()]];
    }

    /**
     * Speichert die Datei als weiteren Beleg der Rechnung.
     */
    public function attach(Invoice $invoice, UploadedFile|File $file, string $originalName): InvoiceReceipt
    {
        return $invoice->receipts()->create([
            'file_path' => FileStorage::store($file, FileStorage::INVOICES),
            'original_name' => $originalName,
        ]);
    }

    /**
     * Hängt die hochgeladenen Belege (FIELD_FILES) an und entfernt die unter
     * FIELD_REMOVE angekreuzten – nur Belege dieser Rechnung, fremde IDs werden
     * ignoriert.
     */
    public function applyRequest(Request $request, Invoice $invoice): void
    {
        $remove = array_map('intval', (array) $request->input(self::FIELD_REMOVE, []));

        if ($remove !== []) {
            $invoice->receipts()->whereKey($remove)->get()->each(fn (InvoiceReceipt $receipt) => $this->remove($receipt));
        }

        foreach ((array) $request->file(self::FIELD_FILES, []) as $file) {
            if ($file instanceof UploadedFile) {
                $this->attach($invoice, $file, $file->getClientOriginalName());
            }
        }
    }

    /**
     * Hängt eine Datei aus dem Dateisystem an (Seeder). Hat die Rechnung schon einen
     * Beleg mit demselben Dateinamen, bleibt er – ein erneuter Lauf legt keine Kopie an.
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp oder zu großer Datei
     */
    public function attachPath(Invoice $invoice, string $path): InvoiceReceipt
    {
        $name = basename($path);
        $existing = $invoice->receipts()->where('original_name', $name)->first();

        if ($existing !== null) {
            return $existing;
        }

        FileStorage::assertAcceptablePath($path, self::FILE_LABEL);

        return $this->attach($invoice, new File($path), $name);
    }

    /**
     * Löscht Datei und Datensatz eines Belegs.
     */
    public function remove(InvoiceReceipt $receipt): void
    {
        FileStorage::delete($receipt->file_path);
        $receipt->delete();
    }

    /**
     * Löscht alle Belege einer Rechnung (vor dem Löschen der Rechnung).
     */
    public function removeAll(Invoice $invoice): void
    {
        $invoice->receipts()->get()->each(fn (InvoiceReceipt $receipt) => $this->remove($receipt));
    }
}
