<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Group;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Support\Facades\DB;

/**
 * Löscht die Dateien von Zeilen, die die Datenbank beim Löschen selbst mitnimmt
 * (cascadeOnDelete) – z. B. Dokumente und Belege einer gelöschten Gruppe oder eines
 * Mietvertrags. Diese Zeilen lösen kein Modell-Ereignis aus.
 *
 * Vor dem Löschen eines der OWNERS werden die verwendeten Dateipfade gemerkt;
 * nach dem Festschreiben werden genau die gemerkten gelöscht, auf die jetzt keine
 * Zeile mehr verweist. Dateien, die die Datenbank nie kannte (z. B. aus einer
 * anderen Datenbank oder ein Upload, der gerade läuft), bleiben unberührt; wird
 * das Löschen zurückgenommen, bleibt alles.
 */
final class OrphanedFiles
{
    /** Spalten, die auf eine Datei der Disk (FileStorage) verweisen. */
    private const REFERENCES = [
        'invoice_receipts' => ['file_path'],
        'lease_documents' => ['file_path'],
        'tenant_documents' => ['file_path'],
        'settlement_claims' => ['file_path'],
        'special_advance_payments' => ['file_path'],
        'account_transfers' => ['file_path'],
        'account_external_repayments' => ['file_path'],
        'billing_templates' => ['header_image_path', 'footer_image_path'],
        'billing_template_images' => ['file_path'],
    ];

    /** Modelle, deren Löschen Zeilen mit Dateien mitnehmen kann. */
    public const OWNERS = [
        Group::class, User::class, ManagementGroup::class, ManagementUnit::class,
        RentalUnit::class, Lease::class, Account::class, InvoiceIssuer::class,
    ];

    /** Versteckte Dateien (z. B. .gitignore) gehören nie zu einem Datensatz. */
    private const HIDDEN_PREFIX = '.';

    /** Container-Kennung der vor dem Löschen gemerkten Pfade. */
    private const SNAPSHOT = 'hv.orphaned-files.snapshot';

    /**
     * Vor dem Löschen: verwendete Pfade merken (einmal bis zum nächsten Aufräumen).
     */
    public static function remember(): void
    {
        if (! app()->bound(self::SNAPSHOT)) {
            app()->instance(self::SNAPSHOT, self::referencedPaths());
        }
    }

    /**
     * Die gemerkten Pfade verwerfen, z. B. nachdem eine Transaktion mit Löschungen
     * zurückgenommen wurde – sonst gälte der alte Stand im selben Prozess (Queue-Worker)
     * beim nächsten Aufräumen weiter.
     */
    public static function forget(): void
    {
        app()->forgetInstance(self::SNAPSHOT);
    }

    /**
     * Nach dem Löschen: Aufräumen nach dem Festschreiben vormerken (ohne offene
     * Transaktion sofort). Mehrere Löschungen in einer Transaktion räumen einmal auf –
     * das erste Aufräumen verbraucht die gemerkten Pfade.
     */
    public static function pruneAfterCommit(): void
    {
        DB::afterCommit(fn () => self::prune());
    }

    /**
     * Löscht die gemerkten Dateien, auf die keine Zeile mehr verweist; liefert ihre
     * Anzahl.
     */
    public static function prune(): int
    {
        if (! app()->bound(self::SNAPSHOT)) {
            return 0;
        }

        $remembered = app(self::SNAPSHOT);
        app()->forgetInstance(self::SNAPSHOT);
        $orphaned = array_keys(array_diff_key($remembered, self::referencedPaths()));

        foreach ($orphaned as $path) {
            FileStorage::delete($path);
        }

        return count($orphaned);
    }

    /**
     * Alle Dateien der Disk, auf die keine Zeile verweist und die zuletzt vor
     * $olderThan geändert wurden (files:prune) – jüngere bleiben, damit ein Upload,
     * dessen Zeile gerade erst gespeichert wird, nicht verloren geht. Versteckte
     * Dateien (z. B. .gitignore) zählen nicht.
     *
     * @return list<string>
     */
    public static function unreferencedFiles(\DateTimeInterface $olderThan): array
    {
        $referenced = self::referencedPaths();
        $disk = FileStorage::disk();
        $limit = $olderThan->getTimestamp();

        return array_values(array_filter(
            $disk->allFiles(),
            fn (string $path) => ! isset($referenced[$path])
                && ! str_starts_with(basename($path), self::HIDDEN_PREFIX)
                && $disk->lastModified($path) < $limit,
        ));
    }

    /**
     * @return array<string, true>
     */
    private static function referencedPaths(): array
    {
        $paths = [];

        foreach (self::REFERENCES as $table => $columns) {
            foreach ($columns as $column) {
                foreach (DB::table($table)->whereNotNull($column)->pluck($column) as $path) {
                    $paths[(string) $path] = true;
                }
            }
        }

        return $paths;
    }
}
