<?php

// KI-generiert

namespace Tests\Concerns;

use App\Enums\LeaseDocumentSlot;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\ManagementGroup;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use Illuminate\Http\UploadedFile;

/**
 * Testdaten für die Dokumentenplatzhalter: Mietverträge mit frei wählbaren Daten und
 * Dokumente in Platzhaltern. Verwaltungsgruppen und Mitglieder kommen aus TagFixtures.
 */
trait DocumentFixtures
{
    use TagFixtures;

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function leaseWith(ManagementGroup $managementGroup, array $attributes = [], string $street = 'Dokumentweg 1'): Lease
    {
        $unit = $managementGroup->managementUnits()->create(['street' => $street, 'postal_code' => '1', 'city' => 'C']);
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => true]);

        return Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500,
            ...$attributes,
        ]);
    }

    protected function slotDocument(Lease $lease, LeaseDocumentSlot $slot, string $name = 'datei.pdf'): LeaseDocument
    {
        return app(LeaseDocumentSlots::class)->store($lease, UploadedFile::fake()->create($name, 10, 'application/pdf'), $name, $slot);
    }
}
