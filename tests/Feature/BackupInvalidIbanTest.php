<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\InvoiceIssuer;
use App\Models\Landlord;
use App\Models\ManagementGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Ein Backup stellt den gesicherten Zustand wieder her: Mieter, Rechnungssteller und
 * Vermieter mit ungültiger IBAN (Format oder Prüfsumme) werden unverändert übernommen,
 * der Import bricht nicht ab – die Zusammenfassung warnt aber und nennt die Kontakte.
 */
class BackupInvalidIbanTest extends TestCase
{
    use RefreshDatabase;

    /** Gültige Beispiel-IBAN (Prüfsumme stimmt). */
    private const VALID_IBAN = 'DE89 3704 0044 0532 0130 00';

    /** Gleiche IBAN mit falscher Prüfsumme. */
    private const WRONG_CHECKSUM = 'DE89 3704 0044 0532 0130 01';

    /** Kein IBAN-Format. */
    private const WRONG_FORMAT = 'DE00123';

    private User $user;

    private int $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
        $this->groupId = $this->user->groups()->first()->id;
    }

    private function tenant(string $lastName, ?string $iban): void
    {
        Tenant::create([
            'user_group_id' => $this->groupId, 'first_name' => 'Max', 'last_name' => $lastName,
            'street' => 'A', 'postal_code' => '1', 'city' => 'B', 'iban' => $iban,
        ]);
    }

    private function issuer(string $name, ?string $iban): void
    {
        InvoiceIssuer::create([
            'user_group_id' => $this->groupId, 'name' => $name, 'street' => 'A', 'postal_code' => '1', 'city' => 'B', 'iban' => $iban,
        ]);
    }

    private function overrideLandlord(string $name, ?string $iban): void
    {
        $managementGroup = ManagementGroup::create(['description' => 'MG', 'user_group_id' => $this->groupId]);
        Landlord::create(['management_group_id' => $managementGroup->id, 'name' => $name, 'iban' => $iban]);
    }

    private function exportAndImport(): string
    {
        $path = app(BackupService::class)->export($this->user->fresh());

        return app(BackupService::class)->import($this->user->fresh(), $path);
    }

    public function test_invalid_ibans_are_imported_unchanged_and_reported_as_a_warning(): void
    {
        $this->tenant('Mustermann', self::WRONG_CHECKSUM);
        $this->issuer('Stadtwerke', self::WRONG_FORMAT);
        $this->overrideLandlord('Sonder-GbR', self::WRONG_CHECKSUM);
        Landlord::create(['user_group_id' => $this->groupId, 'name' => 'Gruppenvermieter', 'iban' => self::VALID_IBAN]);

        $summary = $this->exportAndImport();

        $this->assertStringContainsString('Warnung: 3 ungültige IBAN(s) unverändert übernommen, bitte prüfen:', $summary);
        $this->assertStringContainsString('Mieter „Max Mustermann“', $summary);
        $this->assertStringContainsString('Rechnungssteller „Stadtwerke“', $summary);
        $this->assertStringContainsString('Vermieter „Sonder-GbR“', $summary);
        $this->assertStringNotContainsString('Gruppenvermieter', $summary);

        // Originale und importierte Kopien behalten die ungültigen Werte.
        $this->assertSame(2, Tenant::where('iban', self::WRONG_CHECKSUM)->count());
        $this->assertSame(2, InvoiceIssuer::where('iban', self::WRONG_FORMAT)->count());
        $this->assertSame(2, Landlord::where('iban', self::WRONG_CHECKSUM)->count());
    }

    public function test_valid_empty_and_missing_ibans_produce_no_warning(): void
    {
        $this->tenant('Gueltig', self::VALID_IBAN);
        $this->tenant('Leer', '');
        $this->tenant('Ohne', null);
        $this->issuer('Stadtwerke', null);

        $this->assertStringNotContainsString('Warnung', $this->exportAndImport());
    }

    public function test_the_warning_lists_at_most_five_contacts_and_counts_the_rest(): void
    {
        foreach (range(1, 7) as $number) {
            $this->tenant("Mieter{$number}", self::WRONG_CHECKSUM);
        }

        $summary = $this->exportAndImport();

        $this->assertStringContainsString('Warnung: 7 ungültige IBAN(s)', $summary);
        $this->assertStringContainsString('und 2 weitere', $summary);
        $this->assertSame(5, substr_count($summary, 'Mieter „'));
    }

    public function test_the_warning_is_reset_between_two_imports(): void
    {
        $this->tenant('Mustermann', self::WRONG_CHECKSUM);
        $this->exportAndImport();

        Tenant::query()->update(['iban' => self::VALID_IBAN]);

        $this->assertStringNotContainsString('Warnung', $this->exportAndImport());
    }
}
