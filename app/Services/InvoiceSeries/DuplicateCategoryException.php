<?php

namespace App\Services\InvoiceSeries;

/**
 * Eine Aufteilung nennt dieselbe Kategorie mehrfach (CostAllocation::assertDistinctCategories()).
 * Je Termin gibt es höchstens eine Kostenzeile je Kategorie – ein zweiter Anteil ginge
 * sonst still verloren.
 */
final class DuplicateCategoryException extends \InvalidArgumentException
{
    public function __construct(public readonly int $index, string $categoryName)
    {
        parent::__construct(sprintf(
            'Die Kategorie "%s" ist mehrfach zugeordnet. Fasse ihre Beträge zu einem Anteil zusammen oder wähle eine andere Kategorie.',
            $categoryName,
        ));
    }
}
