<?php

namespace App\Services;

use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Support\FileStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Beleg (Datei) einer Forderung, Sondervorauszahlung, Umbuchung oder externen Sondertilgung speichern, ersetzen und entfernen – eine
 * Logik für Web und API (Rechnungen: InvoiceReceipt). Der Datensatz hat die Spalten
 * file_path und file_original_name.
 */
final class RecordReceipt
{
    /** Formularfeld für die Datei. */
    public const FIELD_FILE = 'file';

    /** Formularfeld: vorhandenen Beleg entfernen. */
    public const FIELD_REMOVE = 'remove_file';

    /** Bezeichnung des Belegs in Fehlermeldungen. */
    private const FILE_LABEL = 'Der Beleg';

    /** Dateiart (FileStorage) je Modell. */
    private const KINDS = [
        SettlementClaim::class => FileStorage::SETTLEMENT_CLAIMS,
        SpecialAdvancePayment::class => FileStorage::SPECIAL_ADVANCE_PAYMENTS,
        AccountTransfer::class => FileStorage::ACCOUNT_TRANSFERS,
        AccountExternalRepayment::class => FileStorage::EXTERNAL_REPAYMENTS,
    ];

    /**
     * Validierungsregeln für ein optionales Belegfeld und das Entfernen.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::FIELD_FILE => ['nullable', ...FileStorage::uploadRules()],
            self::FIELD_REMOVE => ['boolean'],
        ];
    }

    /**
     * Speichert die Datei als Beleg; ein vorhandener wird ersetzt.
     */
    public function attach(SettlementClaim|SpecialAdvancePayment|AccountTransfer|AccountExternalRepayment $record, UploadedFile|File $file, string $originalName): void
    {
        $this->remove($record);

        $record->update([
            'file_path' => FileStorage::store($file, self::KINDS[$record::class]),
            'file_original_name' => $originalName,
        ]);
    }

    /**
     * Hängt erzeugten Inhalt (z. B. die PDF einer Betriebskostenabrechnung) als Beleg an
     * und ersetzt einen vorhandenen. Sicher innerhalb einer Transaktion: Der alte Beleg
     * wird erst nach dem Festschreiben gelöscht, der neue bei einem Zurücknehmen – es
     * bleibt also nie ein Datensatz mit fehlender Datei zurück.
     */
    public function attachContents(SettlementClaim $record, string $contents, string $originalName): void
    {
        $previous = $record->file_path;
        $path = FileStorage::storeContents($contents, self::KINDS[$record::class], pathinfo($originalName, PATHINFO_EXTENSION));

        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(fn () => FileStorage::delete($path));
        }

        $record->update(['file_path' => $path, 'file_original_name' => $originalName]);

        if ($previous !== null && $previous !== $path) {
            DB::afterCommit(fn () => FileStorage::delete($previous));
        }
    }

    /**
     * Wie forget(), aber erst nach dem Festschreiben – wird das Löschen des Datensatzes
     * zurückgenommen, bleibt seine Datei.
     */
    public function forgetAfterCommit(Model $record): void
    {
        $path = $record->getAttribute('file_path');

        if ($path !== null) {
            DB::afterCommit(fn () => FileStorage::delete($path));
        }
    }

    /**
     * Hängt eine Datei aus dem Dateisystem an (Seeder, Feld "Forderung" einer Forderung).
     * Hat der Datensatz schon einen Beleg mit demselben Dateinamen, bleibt er – ein
     * erneuter Lauf legt keine Kopie an; ein anderer Dateiname ersetzt ihn.
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp oder zu großer Datei
     */
    public function attachPath(SettlementClaim|SpecialAdvancePayment|AccountTransfer|AccountExternalRepayment $record, string $path): void
    {
        $name = basename($path);

        if ($record->file_path !== null && $record->file_original_name === $name) {
            return;
        }

        FileStorage::assertAcceptablePath($path, self::FILE_LABEL);
        $this->attach($record, new File($path), $name);
    }

    /**
     * Entfernt Datei und Angaben am Datensatz.
     */
    public function remove(SettlementClaim|SpecialAdvancePayment|AccountTransfer|AccountExternalRepayment $record): void
    {
        if ($record->file_path === null) {
            return;
        }

        FileStorage::delete($record->file_path);
        $record->update(['file_path' => null, 'file_original_name' => null]);
    }

    /**
     * Übernimmt Hochladen bzw. Entfernen aus einer validierten Anfrage.
     */
    public function applyUpload(SettlementClaim|SpecialAdvancePayment|AccountTransfer|AccountExternalRepayment $record, ?UploadedFile $file, bool $remove): void
    {
        if ($file !== null) {
            $this->attach($record, $file, $file->getClientOriginalName());
        } elseif ($remove) {
            $this->remove($record);
        }
    }

    /**
     * Löscht die Datei, bevor der Datensatz gelöscht wird.
     */
    public function forget(Model $record): void
    {
        FileStorage::delete($record->getAttribute('file_path'));
    }
}
