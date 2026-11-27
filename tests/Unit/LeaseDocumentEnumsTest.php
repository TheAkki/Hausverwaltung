<?php

// KI-generiert

namespace Tests\Unit;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Platzhalter und Zeitpunkte "Warnung ab" (Konzept.md "#### Dokumente"): Standardwerte
 * laut Konzept-Tabelle und die Schreibweisen der Seed-Daten.
 */
class LeaseDocumentEnumsTest extends TestCase
{
    /**
     * @return array<string, array{LeaseDocumentSlot, DocumentWarningStart, bool, string}>
     */
    public static function konzeptTable(): array
    {
        return [
            'DSGVO' => [LeaseDocumentSlot::Privacy, DocumentWarningStart::Created, false, 'DSGVO'],
            'Mietvertrag' => [LeaseDocumentSlot::Contract, DocumentWarningStart::LeaseStart, true, 'Mietvertrag'],
            'Übergabeprotokoll Einzug' => [LeaseDocumentSlot::HandoverMoveIn, DocumentWarningStart::LeaseStart, true, 'Protokoll-Einzug'],
            'Übergabeprotokoll Auszug' => [LeaseDocumentSlot::HandoverMoveOut, DocumentWarningStart::LeaseEnd, true, 'Protokoll-Auszug'],
            'Kautionsbestätigung' => [LeaseDocumentSlot::DepositReceipt, DocumentWarningStart::ContractStored, true, 'Kaution-Einzug'],
            'Kautionsauszahlung' => [LeaseDocumentSlot::DepositPayout, DocumentWarningStart::LeaseEnd, false, 'Kaution-Auszug'],
        ];
    }

    #[DataProvider('konzeptTable')]
    public function test_every_slot_has_the_defaults_of_the_konzept_table(LeaseDocumentSlot $slot, DocumentWarningStart $start, bool $checked, string $seedKey): void
    {
        $this->assertSame($start, $slot->defaultWarningStart());
        $this->assertSame($checked, $slot->checkedByDefault());
        $this->assertSame($seedKey, $slot->seedKey());
        $this->assertSame($slot, LeaseDocumentSlot::fromSeedKey($seedKey));
        $this->assertNotSame('', $slot->label());
    }

    public function test_unknown_seed_keys_and_lists(): void
    {
        $this->assertNull(LeaseDocumentSlot::fromSeedKey('dsgvo'));
        $this->assertCount(6, LeaseDocumentSlot::seedKeys());
        $this->assertSame(['privacy', 'contract', 'handover_move_in', 'handover_move_out', 'deposit_receipt', 'deposit_payout'], LeaseDocumentSlot::values());
    }

    /**
     * @return array<string, array{string, ?DocumentWarningStart}>
     */
    public static function startNames(): array
    {
        return [
            'Erstellen' => ['Erstellen', DocumentWarningStart::Created],
            'hinterlegt' => ['Mietvertrag hinterlegt', DocumentWarningStart::ContractStored],
            'existiert' => ['Mietvertrag existiert', DocumentWarningStart::ContractStored],
            'Tippfehler aus dem Konzept' => ['Mietvertrag exisitier', DocumentWarningStart::ContractStored],
            'Beginn' => ['  beginn   Mietvertrag ', DocumentWarningStart::LeaseStart],
            'Begin' => ['Begin Mietvertrag', DocumentWarningStart::LeaseStart],
            'Ende' => ['ENDE MIETVERTRAG', DocumentWarningStart::LeaseEnd],
            'API-Wert' => ['lease_end', DocumentWarningStart::LeaseEnd],
            'unbekannt' => ['Auszug', null],
        ];
    }

    #[DataProvider('startNames')]
    public function test_warning_starts_are_read_from_their_seed_names(string $name, ?DocumentWarningStart $expected): void
    {
        $this->assertSame($expected, DocumentWarningStart::fromName($name));
    }

    public function test_warning_start_labels_and_values(): void
    {
        $this->assertSame(['Erstellen', 'Mietvertrag hinterlegt', 'Beginn Mietvertrag', 'Ende Mietvertrag'], DocumentWarningStart::labels());
        $this->assertSame(['created', 'contract_stored', 'lease_start', 'lease_end'], DocumentWarningStart::values());
    }
}
