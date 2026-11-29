<?php

namespace App\Services\InvoiceSeries;

use App\Models\BillingInterval;
use App\Models\CostCategory;

/**
 * Ein Anteil einer Rechnung bzw. einer Buchung: Betrag je Kostenkategorie (Konzept.md
 * "### Rechnung": "Der Rechnungsbetrag kann unterschiedlichen Schlüsseln zugeteilt
 * werden", z. B. Zins und Tilgung). Ein optionales Abrechnungsintervall pinnt nur
 * diesen Anteil auf ein bestimmtes Intervall ("Das Splitten muss auch auf
 * unterschiedliche Abrechnungsintervalle sein").
 */
final class CostAllocation
{
    public function __construct(
        public readonly float $amount,
        public readonly CostCategory $category,
        public readonly ?BillingInterval $billingInterval = null,
    ) {}

    /**
     * Jede Kategorie höchstens einmal je Aufteilung: Je Termin gibt es eine Kostenzeile
     * je Kategorie, ein zweiter Anteil derselben Kategorie ginge sonst still verloren.
     * Gemeinsame Regel für REST-API (SeriesInputResolver), Seeder und die Schreiber.
     *
     * Eine Abbuchung ($perInterval) darf eine Kategorie auf mehrere Abrechnungsintervalle
     * aufteilen ("Das Splitten muss auch auf unterschiedliche Abrechnungsintervalle
     * sein"): dann braucht jeder ihrer Anteile ein eigenes, ausdrücklich angegebenes
     * Intervall – InvoiceBookingRecorder legt je Intervall eine Zeile an.
     *
     * @param  list<self>  $allocations
     *
     * @throws DuplicateCategoryException mit dem Index des zweiten Anteils
     */
    public static function assertDistinctCategories(array $allocations, bool $perInterval = false): void
    {
        /** @var array<int, list<int|null>> $intervalsByCategory */
        $intervalsByCategory = [];

        foreach (array_values($allocations) as $index => $allocation) {
            $categoryId = $allocation->category->id;
            $intervalId = $allocation->billingInterval?->id;
            $seen = $intervalsByCategory[$categoryId] ?? null;

            if ($seen !== null && (! $perInterval || $intervalId === null || in_array(null, $seen, true) || in_array($intervalId, $seen, true))) {
                throw new DuplicateCategoryException($index, $allocation->category->name);
            }

            $intervalsByCategory[$categoryId][] = $intervalId;
        }
    }
}
