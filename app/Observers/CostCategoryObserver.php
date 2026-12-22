<?php

namespace App\Observers;

use App\Models\CostCategory;

/**
 * Enforces Konzept.md "### Kosten": "Ob eine Unterkategorie abrechnungsrelevant bzw.
 * steuerrelevant ist bestimmt die Hauptkategorie." A subcategory (name containing
 * CostCategory::SEPARATOR) never stores an independent is_relevant_for_billing/
 * is_tax_relevant/is_loan_repayment (CostCategory::INHERITED_FLAGS) – it always mirrors its Hauptkategorie's (the outermost/root
 * segment's), regardless of what a caller tries to set on the subcategory itself. When
 * the Hauptkategorie's own flags change, every subcategory nested under it (at any
 * depth) is updated to match.
 */
class CostCategoryObserver
{
    /**
     * Before a subcategory is created/updated, overwrite its own flags with its
     * Hauptkategorie's. If the Hauptkategorie doesn't exist (yet) – shouldn't happen via
     * the UI, which only offers existing categories as Überkategorie – the submitted
     * values are left as-is rather than silently discarded.
     */
    public function saving(CostCategory $costCategory): void
    {
        if (! $costCategory->isSubcategory()) {
            return;
        }

        $main = $costCategory->mainCategory();

        if ($main === null) {
            return;
        }

        foreach (CostCategory::INHERITED_FLAGS as $flag) {
            $costCategory->setAttribute($flag, $main->getAttribute($flag));
        }
    }

    /**
     * After a Hauptkategorie's own flags change, cascade the new values to every
     * subcategory nested under it (any depth) in one query – a plain query builder
     * update(), so it deliberately bypasses saving() above (nothing left to derive,
     * the values already come straight from the Hauptkategorie that defines them).
     */
    public function updated(CostCategory $costCategory): void
    {
        if ($costCategory->wasChanged(CostCategory::INHERITED_FLAGS)) {
            $this->cascadeToSubcategories($costCategory);
        }
    }

    /**
     * Eine Hauptkategorie, die erst nach ihren Unterkategorien angelegt wird (z. B. im
     * Seeder oder über die API), gibt ihre Werte ebenfalls an sie weiter – sonst behielten
     * die Unterkategorien die beim Anlegen übergebenen Werte.
     */
    public function created(CostCategory $costCategory): void
    {
        $this->cascadeToSubcategories($costCategory);
    }

    private function cascadeToSubcategories(CostCategory $costCategory): void
    {
        $flags = $this->flagsOf($costCategory);

        if ($costCategory->isSubcategory() || $flags === []) {
            return;
        }

        // Nur Unterkategorien derselben Gruppe; die einer Systemkategorie in allen Gruppen.
        CostCategory::where('name', 'like', $costCategory->name.CostCategory::SEPARATOR.'%')
            ->when($costCategory->user_group_id !== null, fn ($q) => $q->where('user_group_id', $costCategory->user_group_id))
            ->update($flags);
    }

    /**
     * Die Merkmale der Hauptkategorie; ein beim Anlegen nicht gesetztes Merkmal (es gilt
     * der Standardwert der Spalte) bleibt an den Unterkategorien unverändert.
     *
     * @return array<string, bool>
     */
    private function flagsOf(CostCategory $costCategory): array
    {
        $flags = [];

        foreach (CostCategory::INHERITED_FLAGS as $flag) {
            if ($costCategory->getAttribute($flag) !== null) {
                $flags[$flag] = (bool) $costCategory->getAttribute($flag);
            }
        }

        return $flags;
    }
}
