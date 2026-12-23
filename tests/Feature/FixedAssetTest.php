<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\User;
use App\Services\Depreciation\FixedAssets;
use App\Support\PageSection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\TestCase;

/**
 * Anlageverzeichnis in der Weboberfläche (Konzept.md "#### Abschreibungen (AfA)"):
 * Liste, Abschreibungsplan, Anlegen, Bearbeiten, Löschen, Prüfregeln, Berechtigungen,
 * Verknüpfung mit der Rechnung und der Abschnitt in der Steuerübersicht.
 */
class FixedAssetTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private ManagementUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->makeKontosystem(false);
        $this->unit = $this->managementGroup->managementUnits()->create(['street' => 'Musterweg 1', 'postal_code' => '12345', 'city' => 'Musterstadt']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'management_group_id' => $this->managementGroup->id,
            'type' => FixedAsset::TYPE_MOVABLE,
            'description' => 'Einbauküche',
            'acquisition_date' => '2026-03-10',
            'acquisition_cost' => '6.000,00',
            'useful_life_years' => '10',
            'depreciation_rate' => '',
            'management_unit_id' => $this->unit->id,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function asset(array $overrides = [], ?ManagementGroup $managementGroup = null): FixedAsset
    {
        return FixedAsset::create([
            'management_group_id' => ($managementGroup ?? $this->managementGroup)->id,
            'type' => FixedAsset::TYPE_MOVABLE,
            'description' => 'Einbauküche',
            'acquisition_date' => '2026-03-10',
            'acquisition_cost' => 6000,
            'useful_life_years' => 10,
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(?ManagementGroup $managementGroup = null, bool $taxRelevant = false, ?Model $costable = null, array $attributes = []): Invoice
    {
        $managementGroup ??= $this->managementGroup;
        $costable ??= $managementGroup;
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::create([
                'user_group_id' => $managementGroup->user_group_id, 'name' => 'Möbelhaus', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
            ])->id,
            'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->id,
            'invoice_date' => '2026-03-01', 'amount' => 6000, 'periodicity' => Invoice::PERIODICITY_ONCE, 'invoice_number' => 'R-1',
            ...$attributes,
        ]);
        $invoice->costs()->create([
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'billing_interval_id' => $managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => CostCategory::create([
                'name' => $taxRelevant ? 'Reparaturen' : 'Anschaffungen', 'is_relevant_for_billing' => false, 'is_tax_relevant' => $taxRelevant,
            ])->id,
            'amount' => 6000, 'period_date' => '2026-03-01',
        ]);

        return $invoice;
    }

    /** Wert des Betragsfelds "Anschaffungskosten" im gerenderten Formular. */
    private function acquisitionCostField(string $html): ?string
    {
        return preg_match('/<input[^>]*value="([^"]*)"[^>]*id="acquisition_cost"/s', $html, $match) === 1 ? $match[1] : null;
    }

    private function leaseIn(ManagementUnit $unit): Lease
    {
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'is_relevant_for_billing' => true]);

        return Lease::create(['rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500]);
    }

    // KI-generiert
    public function test_the_register_lists_the_assets_with_the_current_years_values(): void
    {
        $this->asset();

        $this->actingAs($this->owner)->get(route('fixed-assets.index', $this->managementGroup))
            ->assertOk()
            ->assertSee('Anlageverzeichnis')
            ->assertSee('Einbauküche')
            ->assertSee('10 Jahre')
            ->assertSee('500,00 €', false)      // AfA 2026: März bis Dezember = 10/12 von 600 €
            ->assertSee('5.500,00 €', false)    // Restbuchwert 31.12.2026
            ->assertSee(route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id]), false);
    }

    // KI-generiert
    public function test_the_management_group_page_links_to_the_register(): void
    {
        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()->assertSee(route('fixed-assets.index', $this->managementGroup), false);
    }

    // KI-generiert
    public function test_the_asset_page_shows_the_full_schedule(): void
    {
        $asset = $this->asset();

        $response = $this->actingAs($this->owner)->get(route('fixed-assets.show', $asset))->assertOk();

        $this->assertSame(11, substr_count($response->getContent(), 'data-plan-row'));
        $response->assertSee('Abschreibungsplan')->assertSee('2036')->assertSee('100,00 €', false);
    }

    // KI-generiert
    public function test_an_asset_is_created_from_german_formatted_input(): void
    {
        $this->actingAs($this->owner)->post(route('fixed-assets.store'), $this->input())
            ->assertRedirect()->assertSessionHasNoErrors();

        $asset = FixedAsset::sole();
        $this->assertSame('6000.00', $asset->acquisition_cost);
        $this->assertSame(10, $asset->useful_life_years);
        $this->assertNull($asset->depreciation_rate);
        $this->assertSame($this->unit->id, $asset->management_unit_id);
    }

    // KI-generiert
    public function test_a_building_is_created_with_a_rate(): void
    {
        $this->actingAs($this->owner)->post(route('fixed-assets.store'), $this->input([
            'type' => FixedAsset::TYPE_BUILDING, 'description' => 'Wohngebäude', 'acquisition_cost' => '250.000,00',
            'useful_life_years' => '', 'depreciation_rate' => '2,5',
        ]))->assertSessionHasNoErrors();

        $asset = FixedAsset::sole();
        $this->assertSame('2.50', $asset->depreciation_rate);
        $this->assertNull($asset->useful_life_years);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'weder Nutzungsdauer noch Satz' => [['useful_life_years' => '', 'depreciation_rate' => ''], 'useful_life_years'],
            'Nutzungsdauer und Satz' => [['useful_life_years' => '10', 'depreciation_rate' => '2'], 'useful_life_years'],
            'Nutzungsdauer 0' => [['useful_life_years' => '0'], 'useful_life_years'],
            'Nutzungsdauer zu lang' => [['useful_life_years' => '101'], 'useful_life_years'],
            'Satz über 100 %' => [['useful_life_years' => '', 'depreciation_rate' => '101'], 'depreciation_rate'],
            'Satz zu klein' => [['useful_life_years' => '', 'depreciation_rate' => '0,5'], 'depreciation_rate'],
            'unbekannte Art' => [['type' => 'vehicle'], 'type'],
            'ohne Bezeichnung' => [['description' => ''], 'description'],
            'Bezeichnung zu lang' => [['description' => str_repeat('x', 256)], 'description'],
            'ohne Betrag' => [['acquisition_cost' => ''], 'acquisition_cost'],
            'Betrag 0' => [['acquisition_cost' => '0'], 'acquisition_cost'],
            'negativer Betrag' => [['acquisition_cost' => '-5'], 'acquisition_cost'],
            'ungültiges Datum' => [['acquisition_date' => 'kein Datum'], 'acquisition_date'],
            'Abgang vor Anschaffung' => [['disposal_date' => '2026-01-01', 'disposal_type' => 'sale'], 'disposal_date'],
            'Abgang ohne Art' => [['disposal_date' => '2027-01-01'], 'disposal_type'],
            'unbekannte Abgangsart' => [['disposal_date' => '2027-01-01', 'disposal_type' => 'gift'], 'disposal_type'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected(array $overrides, string $field): void
    {
        $this->actingAs($this->owner)->post(route('fixed-assets.store'), $this->input($overrides))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, FixedAsset::count());
    }

    // KI-generiert
    public function test_a_management_unit_or_invoice_of_another_group_is_rejected(): void
    {
        $foreign = $this->foreignManagementGroup();
        $foreignUnit = $foreign->managementUnits()->create(['street' => 'Fremdweg 1', 'postal_code' => '1', 'city' => 'X']);
        $foreignInvoice = $this->invoice($foreign);

        $this->actingAs($this->owner)->post(route('fixed-assets.store'), $this->input([
            'management_unit_id' => $foreignUnit->id, 'invoice_id' => $foreignInvoice->id,
        ]))->assertSessionHasErrors(['management_unit_id', 'invoice_id']);

        $this->actingAs($this->owner)->post(route('fixed-assets.store'), $this->input(['invoice_id' => 999999]))
            ->assertSessionHasErrors('invoice_id');
    }

    // KI-generiert
    public function test_an_outsider_can_neither_see_nor_create_nor_change_assets(): void
    {
        $asset = $this->asset();
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get(route('fixed-assets.index', $this->managementGroup))->assertForbidden();
        $this->actingAs($outsider)->get(route('fixed-assets.show', $asset))->assertForbidden();
        $this->actingAs($outsider)->get(route('fixed-assets.edit', $asset))->assertForbidden();
        $this->actingAs($outsider)->get(route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id]))->assertNotFound();
        $this->actingAs($outsider)->post(route('fixed-assets.store'), $this->input())->assertNotFound();
        $this->actingAs($outsider)->put(route('fixed-assets.update', $asset), $this->input(['description' => 'Geändert']))->assertForbidden();
        $this->actingAs($outsider)->delete(route('fixed-assets.destroy', $asset))->assertForbidden();

        $this->assertSame('Einbauküche', $asset->fresh()->description);
    }

    // KI-generiert
    public function test_store_needs_a_management_group(): void
    {
        $this->actingAs($this->owner)->post(route('fixed-assets.store'), $this->input(['management_group_id' => '']))
            ->assertSessionHasErrors('management_group_id');
    }

    // KI-generiert
    public function test_an_asset_is_updated_and_switching_to_a_rate_clears_the_useful_life(): void
    {
        $asset = $this->asset();

        $this->actingAs($this->owner)->get(route('fixed-assets.edit', $asset))->assertOk()->assertSee('Anlagegut bearbeiten');
        $this->actingAs($this->owner)->put(route('fixed-assets.update', $asset), $this->input([
            'useful_life_years' => '', 'depreciation_rate' => '20', 'disposal_date' => '2028-05-01', 'disposal_type' => 'scrapping', 'notes' => 'defekt',
        ]))->assertRedirect(route('fixed-assets.show', $asset));

        $asset->refresh();
        $this->assertNull($asset->useful_life_years);
        $this->assertSame('20.00', $asset->depreciation_rate);
        $this->assertSame(FixedAsset::DISPOSAL_SCRAPPING, $asset->disposal_type);
        $this->assertSame('defekt', $asset->notes);
    }

    // KI-generiert
    public function test_removing_the_disposal_date_clears_the_disposal_type(): void
    {
        $asset = $this->asset(['disposal_date' => '2028-05-01', 'disposal_type' => FixedAsset::DISPOSAL_SALE]);

        $this->actingAs($this->owner)->put(route('fixed-assets.update', $asset), $this->input(['disposal_date' => '', 'disposal_type' => 'sale']))
            ->assertSessionHasNoErrors();

        $this->assertNull($asset->fresh()->disposal_type);
    }

    // KI-generiert
    public function test_an_asset_is_deleted(): void
    {
        $asset = $this->asset();

        $this->actingAs($this->owner)->delete(route('fixed-assets.destroy', $asset))
            ->assertRedirect(route('fixed-assets.index', $this->managementGroup).'#'.PageSection::FIXED_ASSETS);

        $this->assertModelMissing($asset);
    }

    // KI-generiert
    public function test_the_invoice_page_offers_to_create_an_asset_prefilled_with_the_invoice(): void
    {
        $invoice = $this->invoice();
        $createUrl = route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id, 'invoice_id' => $invoice->id]);

        $this->actingAs($this->owner)->get(route('invoices.show', $invoice))->assertOk()->assertSee($createUrl);

        $this->actingAs($this->owner)->get($createUrl)
            ->assertOk()
            ->assertSee('Neues Anlagegut')
            ->assertSee('value="2026-03-01"', false)
            ->assertSee('<option value="'.$invoice->id.'" selected', false);
    }

    // KI-generiert
    public function test_an_asset_from_an_invoice_is_prefilled_with_amount_unit_and_description(): void
    {
        $invoice = $this->invoice(costable: $this->unit, attributes: ['amount' => 1500, 'description' => '  Einbauküche Erdgeschoss  ']);

        $this->actingAs($this->owner)
            ->get(route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id, 'invoice_id' => $invoice->id]))
            ->assertOk()
            ->assertSee('value="1.500,00"', false)
            ->assertSee('value="Einbauküche Erdgeschoss"', false)
            ->assertSee('<option value="'.$this->unit->id.'" selected', false);
    }

    // KI-generiert
    public function test_the_prefilled_amount_is_what_the_invoices_other_assets_leave(): void
    {
        $invoice = $this->invoice(attributes: ['amount' => 1000.10]);
        $this->asset(['invoice_id' => $invoice->id, 'acquisition_cost' => 400.05]);
        $url = route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id, 'invoice_id' => $invoice->id]);

        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('value="600,05"', false);

        $this->asset(['invoice_id' => $invoice->id, 'acquisition_cost' => 600.05, 'description' => 'Herd']);

        $this->assertSame('', $this->acquisitionCostField($this->actingAs($this->owner)->get($url)->assertOk()->getContent()));
    }

    // KI-generiert
    public function test_the_unit_follows_the_invoices_assignment_and_a_long_description_is_cut(): void
    {
        $lease = $this->leaseIn($this->unit);
        $assets = app(FixedAssets::class);
        $maxLength = FixedAssets::MAX_DESCRIPTION;

        $fromLease = $assets->defaultsFromInvoice($this->invoice(costable: $lease, attributes: ['description' => str_repeat('ä', $maxLength + 1)]));
        $fromRentalUnit = $assets->defaultsFromInvoice($this->invoice(costable: $lease->rentalUnit));
        $fromGroup = $assets->defaultsFromInvoice($this->invoice(attributes: ['description' => '   ']));

        $this->assertSame($this->unit->id, $fromLease['management_unit_id']);
        $this->assertSame(str_repeat('ä', $maxLength), $fromLease['description']);
        $this->assertSame($this->unit->id, $fromRentalUnit['management_unit_id']);
        $this->assertNull($fromRentalUnit['description']);
        $this->assertNull($fromGroup['management_unit_id']);
        $this->assertNull($fromGroup['description']);
        $this->assertSame('6000.00', $fromGroup['acquisition_cost']);
        $this->assertSame(FixedAsset::TYPE_MOVABLE, $fromGroup['type']);
    }

    // KI-generiert
    public function test_an_asset_without_an_invoice_starts_empty(): void
    {
        $response = $this->actingAs($this->owner)
            ->get(route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id]))
            ->assertOk()
            ->assertDontSee('name="invoice_id"', false);

        $this->assertSame('', $this->acquisitionCostField($response->getContent()));
    }

    // KI-generiert
    public function test_an_invoice_of_another_group_is_not_prefilled(): void
    {
        $foreignInvoice = $this->invoice($this->foreignManagementGroup());

        $this->actingAs($this->owner)
            ->get(route('fixed-assets.create', ['management_group_id' => $this->managementGroup->id, 'invoice_id' => $foreignInvoice->id]))
            ->assertOk()
            ->assertDontSee('name="invoice_id"', false);
    }

    // KI-generiert
    public function test_the_invoice_page_lists_its_assets(): void
    {
        $invoice = $this->invoice();
        $asset = $this->asset(['invoice_id' => $invoice->id]);

        $this->actingAs($this->owner)->get(route('invoices.show', $invoice))
            ->assertOk()->assertSee(route('fixed-assets.show', $asset), false);
    }

    // KI-generiert
    public function test_deleting_the_invoice_keeps_the_asset_without_it(): void
    {
        $invoice = $this->invoice();
        $asset = $this->asset(['invoice_id' => $invoice->id]);

        $invoice->delete();

        $this->assertNull($asset->fresh()->invoice_id);
    }

    // KI-generiert
    public function test_the_tax_overview_shows_the_depreciation_with_hints_and_the_total(): void
    {
        $invoice = $this->invoice(taxRelevant: true);
        $this->asset(['invoice_id' => $invoice->id]);
        $this->asset(['description' => 'Rasenmäher', 'acquisition_cost' => 600, 'useful_life_years' => 5, 'acquisition_date' => '2026-01-05']);
        $this->asset(['description' => 'Verkauft 2025', 'acquisition_date' => '2020-01-01', 'disposal_date' => '2025-06-01', 'disposal_type' => FixedAsset::DISPOSAL_SALE]);

        $response = $this->actingAs($this->owner)->get(route('management-groups.tax-overview', ['managementGroup' => $this->managementGroup, 'year' => 2026]))
            ->assertOk()
            ->assertSee('Absetzung für Abnutzung')
            ->assertSee('Einbauküche')
            ->assertSee('Rasenmäher')
            ->assertDontSee('Verkauft 2025')
            ->assertSee('620,00 €', false); // 500 € + 120 €

        $this->assertSame(2, substr_count($response->getContent(), 'data-depreciation-row'));
        $this->assertSame(1, substr_count($response->getContent(), 'data-low-value-hint'));
        $this->assertSame(1, substr_count($response->getContent(), 'data-double-count-hint'));
        $response->assertSee('Werbungskosten einschließlich AfA');
    }

    // KI-generiert
    public function test_the_tax_overview_rejects_an_invalid_year(): void
    {
        $this->actingAs($this->owner)->get(route('management-groups.tax-overview', ['managementGroup' => $this->managementGroup, 'year' => 99999]))
            ->assertSessionHasErrors('year');
    }

    // KI-generiert
    public function test_the_breadcrumbs_lead_through_the_register(): void
    {
        $asset = $this->asset();

        $this->actingAs($this->owner)->get(route('fixed-assets.show', $asset))
            ->assertSee(route('fixed-assets.index', $this->managementGroup), false)
            ->assertSee(route('management-groups.show', $this->managementGroup), false);
    }
}
