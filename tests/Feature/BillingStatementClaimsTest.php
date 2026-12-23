<?php

// KI-generiert

namespace Tests\Feature;

use App\Enums\GroupRole;
use App\Enums\StatementClaimAction;
use App\Http\Controllers\BillingStatementClaimController;
use App\Models\BillingInterval;
use App\Models\BillingTemplate;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillingStatementClaims\BillingStatementClaims;
use App\Services\InvoiceSeries\InvoiceSeriesService;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use App\Support\PageSection;
use Database\Seeders\BillingTemplateSeeder;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Forderungen aus der Betriebskostenabrechnung (BillingStatementClaims,
 * BillingStatementClaimController): Vorschau und Anlegen für eine Verwaltungseinheit,
 * eine ganze Verwaltungsgruppe und einen einzelnen Mieter, die Fälle „bezahlte Forderung vorhanden“, „keine
 * Forderung“ und „offene Forderung ersetzen“, Leerstände, Rechte und Dateien – auch für
 * einen einzelnen Mieter.
 *
 * Testdaten: eine Verwaltungseinheit mit einer vermieteten (60 m²) und einer leeren
 * (40 m²) abrechnungsrelevanten Mieteinheit und 100 € Kosten nach Fläche – der Mieter
 * trägt 60 €, ohne Vorauszahlungen ist das auch der offene Betrag.
 */
class BillingStatementClaimsTest extends TestCase
{
    use RefreshDatabase;

    /** Anteil des Mieters an den Kosten, zugleich sein offener Saldo. */
    private const EXPECTED_BALANCE = 60.0;

    /** Kosten der Verwaltungseinheit im Abrechnungsintervall. */
    private const UNIT_COSTS = 100;

    /** Fester Tag der Erstellung in den Tests. */
    private const TODAY = '2027-02-15';

    private User $user;

    private ManagementGroup $managementGroup;

    private BillingInterval $billingInterval;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->travelTo(self::TODAY);
        $this->seed(CostCategorySeeder::class);
        $this->seed(BillingTemplateSeeder::class);

        $this->user = User::factory()->create();
        $this->managementGroup = ManagementGroup::create(['description' => 'Testgruppe', 'user_group_id' => $this->user->groups()->first()->id]);
        $this->billingInterval = $this->managementGroup->billingIntervals()->orderBy('start_date')->firstOrFail();
    }

    /**
     * @return array{0: ManagementUnit, 1: Lease}
     */
    private function unitWithTenant(string $street = 'Teststraße 1', string $lastName = 'Muster'): array
    {
        $managementUnit = $this->managementGroup->managementUnits()->create(['street' => $street, 'postal_code' => '12345', 'city' => 'Teststadt']);
        $rentalUnit = $managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 60, 'is_relevant_for_billing' => true]);
        $managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 40, 'is_relevant_for_billing' => true]);

        $lease = Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => $this->billingInterval->start_date->toDateString(),
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 500,
        ]);
        $lease->tenants()->attach($this->tenant($lastName)->id);
        $this->costsFor($managementUnit);

        return [$managementUnit, $lease];
    }

    private function tenant(string $lastName): Tenant
    {
        return Tenant::create([
            'user_group_id' => $this->managementGroup->user_group_id, 'first_name' => 'Erika', 'last_name' => $lastName,
            'street' => 'Weg 2', 'postal_code' => '54321', 'city' => 'Beispielstadt',
        ]);
    }

    private function costsFor(ManagementUnit $managementUnit): void
    {
        $issuer = InvoiceIssuer::create(['name' => 'Versorger', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => self::UNIT_COSTS, 'periodicity' => 'once',
            'invoice_date' => $this->billingInterval->start_date->copy()->addDays(10)->toDateString(),
        ]);
        app(InvoiceSeriesService::class)->write($invoice, $managementUnit, CostCategory::first());
    }

    private function claimFor(Lease $lease, float $amount, ?string $bookingDate = null, ?string $file = null): SettlementClaim
    {
        $claim = SettlementClaim::create([
            'lease_id' => $lease->id, 'billing_interval_id' => $this->billingInterval->id,
            'amount' => $amount, 'date' => '2027-01-10', 'booking_date' => $bookingDate, 'notes' => 'Handnotiz',
        ]);

        if ($file !== null) {
            $claim->update(['file_path' => $file, 'file_original_name' => 'alt.pdf']);
            Storage::disk(FileStorage::diskName())->put($file, 'alt');
        }

        return $claim;
    }

    private function storeUnit(ManagementUnit $managementUnit): TestResponse
    {
        return $this->actingAs($this->user)->post(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]));
    }

    public function test_the_preview_lists_each_tenant_with_balance_and_action_and_changes_nothing(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();

        $response = $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]));

        $response->assertOk()
            ->assertSee('data-plan-lease="'.$lease->id.'" data-plan-action="create"', false)
            ->assertSee('60,00 €')
            ->assertSee(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]), false);
        $this->assertSame(0, SettlementClaim::count());
    }

    public function test_storing_creates_an_open_claim_with_todays_date_the_balance_and_the_pdf(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();

        $this->storeUnit($managementUnit)
            ->assertRedirect(route('management-units.show', $managementUnit).'#'.PageSection::unitBillingInterval($this->billingInterval->id))
            ->assertSessionHas(BillingStatementClaimController::STATUS, [StatementClaimAction::Create->label().': 1']);

        $claim = SettlementClaim::sole();
        $this->assertSame($lease->id, $claim->lease_id);
        $this->assertNull($claim->rental_unit_id);
        $this->assertSame($this->billingInterval->id, $claim->billing_interval_id);
        $this->assertEqualsWithDelta(self::EXPECTED_BALANCE, (float) $claim->amount, 0.001);
        $this->assertSame(self::TODAY, $claim->date->toDateString());
        $this->assertNull($claim->booking_date);
        $this->assertSame(BillingStatementClaims::NOTE, $claim->notes);
        $this->assertSame($this->billingInterval->start_date->year.'__Betriebskostenabrechnung__Erika_Muster.pdf', $claim->file_original_name);
        $this->assertStringStartsWith('%PDF', (string) Storage::disk(FileStorage::diskName())->get($claim->file_path));
    }

    public function test_vacancies_get_no_claim(): void
    {
        [$managementUnit] = $this->unitWithTenant();

        $this->storeUnit($managementUnit);

        $this->assertSame(0, SettlementClaim::whereNotNull('rental_unit_id')->count());
        $this->assertSame(1, SettlementClaim::count());
    }

    public function test_a_fully_paid_claim_means_no_new_claim(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $paid = $this->claimFor($lease, self::EXPECTED_BALANCE, '2027-01-20');

        $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]))
            ->assertSee('data-plan-action="none"', false)
            ->assertDontSee(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]), false);

        $this->storeUnit($managementUnit)->assertSessionHas(BillingStatementClaimController::STATUS, [__('Keine Änderungen – alle Forderungen sind aktuell.')]);

        $this->assertSame([$paid->id], SettlementClaim::pluck('id')->all());
    }

    public function test_a_partly_paid_claim_leads_to_a_new_claim_for_the_rest_and_stays_untouched(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $paid = $this->claimFor($lease, 50.0, '2027-01-20');

        $this->storeUnit($managementUnit);

        $this->assertEqualsWithDelta(50.0, (float) $paid->fresh()->amount, 0.001);
        $new = SettlementClaim::whereKeyNot($paid->id)->sole();
        $this->assertEqualsWithDelta(self::EXPECTED_BALANCE - 50.0, (float) $new->amount, 0.001);
        $this->assertNull($new->booking_date);
    }

    public function test_an_overpaid_claim_leads_to_a_refund_claim(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $paid = $this->claimFor($lease, 80.0, '2027-01-20');

        $this->storeUnit($managementUnit);

        $this->assertEqualsWithDelta(self::EXPECTED_BALANCE - 80.0, (float) SettlementClaim::whereKeyNot($paid->id)->sole()->amount, 0.001);
    }

    public function test_an_open_claim_is_replaced_keeping_its_tags_and_notes_and_the_old_file_is_removed(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $open = $this->claimFor($lease, 30.0, file: 'settlement-claims/alt.pdf');
        $tag = Tag::create(['group_id' => $this->managementGroup->user_group_id, 'name' => 'Nebenkosten', 'name_key' => 'nebenkosten']);
        $open->tags()->attach($tag->id);

        $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]))
            ->assertSee('data-plan-action="replace"', false)
            ->assertSee('30,00 € (1)');

        $this->storeUnit($managementUnit)->assertSessionHas(BillingStatementClaimController::STATUS, [StatementClaimAction::Replace->label().': 1']);

        $claim = SettlementClaim::sole();
        $this->assertSame($open->id, $claim->id);
        $this->assertEqualsWithDelta(self::EXPECTED_BALANCE, (float) $claim->amount, 0.001);
        $this->assertSame(self::TODAY, $claim->date->toDateString());
        $this->assertSame('Handnotiz', $claim->notes);
        $this->assertSame([$tag->id], $claim->tags()->pluck('tags.id')->all());
        $this->assertNotSame('settlement-claims/alt.pdf', $claim->file_path);
        Storage::disk(FileStorage::diskName())->assertMissing('settlement-claims/alt.pdf');
        Storage::disk(FileStorage::diskName())->assertExists($claim->file_path);
    }

    public function test_with_several_open_claims_the_oldest_is_replaced_and_the_others_are_deleted(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $oldest = $this->claimFor($lease, 10.0);
        $this->claimFor($lease, 20.0, file: 'settlement-claims/zweite.pdf');

        $this->storeUnit($managementUnit);

        $this->assertSame([$oldest->id], SettlementClaim::pluck('id')->all());
        Storage::disk(FileStorage::diskName())->assertMissing('settlement-claims/zweite.pdf');
    }

    public function test_open_claims_are_deleted_when_nothing_is_outstanding_any_more(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $paid = $this->claimFor($lease, self::EXPECTED_BALANCE, '2027-01-20');
        $this->claimFor($lease, 15.0, file: 'settlement-claims/offen.pdf');

        $this->storeUnit($managementUnit)->assertSessionHas(BillingStatementClaimController::STATUS, [StatementClaimAction::Delete->label().': 1']);

        $this->assertSame([$paid->id], SettlementClaim::pluck('id')->all());
        Storage::disk(FileStorage::diskName())->assertMissing('settlement-claims/offen.pdf');
    }

    public function test_running_it_twice_keeps_a_single_claim(): void
    {
        [$managementUnit] = $this->unitWithTenant();

        $this->storeUnit($managementUnit);
        $first = SettlementClaim::sole();
        $this->storeUnit($managementUnit);

        $this->assertSame([$first->id], SettlementClaim::pluck('id')->all());
        $this->assertCount(1, Storage::disk(FileStorage::diskName())->allFiles());
    }

    public function test_an_open_claim_of_an_absorbed_pre_contract_is_moved_to_the_main_lease(): void
    {
        [$managementUnit, $mainLease] = $this->unitWithTenant();
        $start = $this->billingInterval->start_date;
        $preContract = Lease::create([
            'rental_unit_id' => $mainLease->rental_unit_id, 'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addMonths(3)->subDay()->toDateString(), 'is_pre_contract' => true,
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 400,
        ]);
        $mainLease->update(['start_date' => $start->copy()->addMonths(3)->toDateString()]);
        $open = $this->claimFor($preContract, 5.0);

        $this->storeUnit($managementUnit);

        $claim = SettlementClaim::sole();
        $this->assertSame($open->id, $claim->id);
        $this->assertSame($mainLease->id, $claim->lease_id);
    }

    public function test_the_group_variant_covers_every_management_unit(): void
    {
        [, $firstLease] = $this->unitWithTenant('Erste Straße 1', 'Erster');
        [, $secondLease] = $this->unitWithTenant('Zweite Straße 2', 'Zweiter');

        $this->actingAs($this->user)->get(route('billing-statement-claims.group.preview', [$this->managementGroup, $this->billingInterval]))
            ->assertOk()
            ->assertSee('Erste Straße 1')
            ->assertSee('Zweite Straße 2')
            ->assertSee('data-plan-lease="'.$secondLease->id.'"', false);

        $this->actingAs($this->user)->post(route('billing-statement-claims.group.store', [$this->managementGroup, $this->billingInterval]))
            ->assertRedirect(route('management-groups.show', $this->managementGroup).'#'.PageSection::BILLING_INTERVALS);

        $this->assertEqualsCanonicalizing([$firstLease->id, $secondLease->id], SettlementClaim::pluck('lease_id')->all());

        $this->actingAs($this->user)->get(route('management-groups.show', $this->managementGroup))
            ->assertSee('data-billing-statement-claims-status', false)
            ->assertSee(StatementClaimAction::Create->label().': 2');
    }

    /**
     * Zweiter Mieter in der bisher leeren Mieteinheit (40 m²) derselben Verwaltungseinheit.
     */
    private function secondTenantIn(ManagementUnit $managementUnit): Lease
    {
        $rentalUnit = $managementUnit->rentalUnits()->where('size', 40)->firstOrFail();
        $lease = Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => $this->billingInterval->start_date->toDateString(),
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 300,
        ]);
        $lease->tenants()->attach($this->tenant('Zweitmieter')->id);

        return $lease;
    }

    public function test_a_single_tenant_gets_a_claim_and_the_other_tenants_stay_untouched(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $other = $this->secondTenantIn($managementUnit);
        $otherOpen = $this->claimFor($other, 25.0);

        $this->actingAs($this->user)->get(route('billing-statement-claims.lease.preview', [$managementUnit, $this->billingInterval, $lease]))
            ->assertOk()
            ->assertSee('data-plan-lease="'.$lease->id.'" data-plan-action="create"', false)
            ->assertDontSee('data-plan-lease="'.$other->id.'"', false)
            ->assertSee(route('billing-statement-claims.lease.store', [$managementUnit, $this->billingInterval, $lease]), false);

        $this->actingAs($this->user)->post(route('billing-statement-claims.lease.store', [$managementUnit, $this->billingInterval, $lease]))
            ->assertRedirect(route('management-units.show', $managementUnit).'#'.PageSection::unitBillingLease($this->billingInterval->id, $lease->id))
            ->assertSessionHas(BillingStatementClaimController::STATUS, [StatementClaimAction::Create->label().': 1']);

        $claim = SettlementClaim::where('lease_id', $lease->id)->sole();
        $this->assertEqualsWithDelta(self::EXPECTED_BALANCE, (float) $claim->amount, 0.001);
        $this->assertNotNull($claim->file_path);
        $this->assertEqualsWithDelta(25.0, (float) $otherOpen->fresh()->amount, 0.001);
        $this->assertSame(2, SettlementClaim::count());
    }

    public function test_the_unit_page_links_each_tenant_to_its_own_preview(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();

        $this->actingAs($this->user)->get(route('management-units.show', $managementUnit))
            ->assertSee(route('billing-statement-claims.lease.preview', [$managementUnit, $this->billingInterval, $lease]), false);
    }

    /**
     * Der Rücksprung nach dem Anlegen zeigt auf Elemente, die es auf der Seite gibt – sonst
     * klappt open-details-for-hash.js nichts auf. Auch „Abbrechen“ führt dorthin zurück.
     */
    public function test_the_return_anchors_exist_on_the_unit_page_and_cancel_leads_back_to_them(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $intervalSection = PageSection::unitBillingInterval($this->billingInterval->id);
        $leaseSection = PageSection::unitBillingLease($this->billingInterval->id, $lease->id);

        $this->actingAs($this->user)->get(route('management-units.show', $managementUnit))
            ->assertSee('id="'.$intervalSection.'"', false)
            ->assertSee('id="'.$leaseSection.'"', false);
        $this->actingAs($this->user)->get(route('billing-statement-claims.lease.preview', [$managementUnit, $this->billingInterval, $lease]))
            ->assertSee(route('management-units.show', $managementUnit).'#'.$leaseSection, false);
        $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]))
            ->assertSee(route('management-units.show', $managementUnit).'#'.$intervalSection, false);
        $this->assertTrue(PageSection::isValid($leaseSection));
    }

    public function test_a_lease_of_another_unit_or_not_relevant_in_the_interval_is_not_found(): void
    {
        [$managementUnit] = $this->unitWithTenant('Erste Straße 1');
        [, $foreignLease] = $this->unitWithTenant('Zweite Straße 2', 'Anderer');

        $this->actingAs($this->user)->get(route('billing-statement-claims.lease.preview', [$managementUnit, $this->billingInterval, $foreignLease]))->assertNotFound();
        $this->actingAs($this->user)->post(route('billing-statement-claims.lease.store', [$managementUnit, $this->billingInterval, $foreignLease]))->assertNotFound();
        $this->assertSame(0, SettlementClaim::count());
    }

    public function test_a_viewer_may_not_create_a_claim_for_a_single_tenant(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $viewer = User::factory()->create();
        $this->managementGroup->userGroup->users()->attach($viewer->id, ['role' => GroupRole::Viewer->value]);

        $this->actingAs($viewer)->get(route('billing-statement-claims.lease.preview', [$managementUnit, $this->billingInterval, $lease]))->assertForbidden();
        $this->actingAs($viewer)->post(route('billing-statement-claims.lease.store', [$managementUnit, $this->billingInterval, $lease]))->assertForbidden();
        $this->assertSame(0, SettlementClaim::count());
    }

    public function test_storing_for_a_single_tenant_without_a_template_creates_nothing(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        BillingTemplate::query()->delete();

        $this->actingAs($this->user)->post(route('billing-statement-claims.lease.store', [$managementUnit, $this->billingInterval, $lease]))->assertNotFound();
        $this->assertSame(0, SettlementClaim::count());
    }

    public function test_a_unit_without_billing_relevant_tenants_shows_an_empty_preview(): void
    {
        $managementUnit = $this->managementGroup->managementUnits()->create(['street' => 'Leer 1', 'postal_code' => '1', 'city' => 'C']);

        $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]))
            ->assertOk()
            ->assertSee(__('Keine abrechnungsrelevanten Mieter in diesem Zeitraum.'))
            ->assertDontSee(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]), false);
    }

    public function test_the_overview_pages_link_to_the_preview(): void
    {
        [$managementUnit] = $this->unitWithTenant();

        $this->actingAs($this->user)->get(route('management-units.show', $managementUnit))
            ->assertSee(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]), false);
        $this->actingAs($this->user)->get(route('management-groups.show', $this->managementGroup))
            ->assertSee(route('billing-statement-claims.group.preview', [$this->managementGroup, $this->billingInterval]), false);
    }

    public function test_a_viewer_neither_sees_the_link_nor_may_open_the_preview_or_create_claims(): void
    {
        [$managementUnit] = $this->unitWithTenant();
        $viewer = User::factory()->create();
        $this->managementGroup->userGroup->users()->attach($viewer->id, ['role' => GroupRole::Viewer->value]);

        $this->actingAs($viewer)->get(route('management-units.show', $managementUnit))
            ->assertOk()
            ->assertDontSee('data-billing-statement-claims-link', false);
        $this->actingAs($viewer)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]))->assertForbidden();
        $this->actingAs($viewer)->get(route('billing-statement-claims.group.preview', [$this->managementGroup, $this->billingInterval]))->assertForbidden();
        $this->actingAs($viewer)->post(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]))->assertForbidden();
        $this->actingAs($viewer)->post(route('billing-statement-claims.group.store', [$this->managementGroup, $this->billingInterval]))->assertForbidden();

        $this->assertSame(0, SettlementClaim::count());
    }

    public function test_a_stranger_may_not_use_it_and_a_foreign_interval_is_not_found(): void
    {
        [$managementUnit] = $this->unitWithTenant();
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->post(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]))->assertForbidden();

        $foreignGroup = ManagementGroup::create(['description' => 'Fremd', 'user_group_id' => $stranger->groups()->first()->id]);
        $foreignInterval = $foreignGroup->billingIntervals()->firstOrFail();

        $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $foreignInterval]))->assertNotFound();
        $this->actingAs($this->user)->post(route('billing-statement-claims.group.store', [$this->managementGroup, $foreignInterval]))->assertNotFound();
        $this->assertSame(0, SettlementClaim::count());
    }

    public function test_without_a_template_the_preview_warns_and_storing_creates_nothing(): void
    {
        [$managementUnit, $lease] = $this->unitWithTenant();
        $open = $this->claimFor($lease, 30.0);
        BillingTemplate::query()->delete();

        $this->actingAs($this->user)->get(route('billing-statement-claims.unit.preview', [$managementUnit, $this->billingInterval]))
            ->assertOk()
            ->assertSee('data-no-template', false)
            ->assertDontSee(route('billing-statement-claims.unit.store', [$managementUnit, $this->billingInterval]), false);
        $this->storeUnit($managementUnit)->assertNotFound();
        $this->actingAs($this->user)->post(route('billing-statement-claims.group.store', [$this->managementGroup, $this->billingInterval]))->assertNotFound();

        $this->assertSame([$open->id], SettlementClaim::pluck('id')->all());
    }

    public function test_the_action_follows_balance_and_open_claims(): void
    {
        $this->assertSame(StatementClaimAction::Create, BillingStatementClaims::actionFor(12.5, false));
        $this->assertSame(StatementClaimAction::Create, BillingStatementClaims::actionFor(-12.5, false));
        $this->assertSame(StatementClaimAction::None, BillingStatementClaims::actionFor(0.0, false));
        $this->assertSame(StatementClaimAction::None, BillingStatementClaims::actionFor(-0.004, false));
        $this->assertSame(StatementClaimAction::Replace, BillingStatementClaims::actionFor(0.01, true));
        $this->assertSame(StatementClaimAction::Delete, BillingStatementClaims::actionFor(0.0, true));
    }

    public function test_the_summary_lists_only_actions_that_happened(): void
    {
        $this->assertSame(
            [StatementClaimAction::Create->label().': 2', StatementClaimAction::Delete->label().': 1'],
            BillingStatementClaimController::summary(['create' => 2, 'replace' => 0, 'delete' => 1, 'none' => 4]),
        );
        $this->assertSame([__('Keine Änderungen – alle Forderungen sind aktuell.')], BillingStatementClaimController::summary(['none' => 3]));
    }

    public function test_an_attached_pdf_is_removed_again_when_the_transaction_rolls_back(): void
    {
        [, $lease] = $this->unitWithTenant();
        $claim = $this->claimFor($lease, 10.0, file: 'settlement-claims/bestand.pdf');

        DB::beginTransaction();
        app(RecordReceipt::class)->attachContents($claim, '%PDF-neu', 'neu.pdf');
        $newPath = $claim->file_path;
        DB::rollBack();

        Storage::disk(FileStorage::diskName())->assertMissing($newPath);
        Storage::disk(FileStorage::diskName())->assertExists('settlement-claims/bestand.pdf');
        $this->assertSame('settlement-claims/bestand.pdf', $claim->fresh()->file_path);
    }

    public function test_store_contents_rejects_a_disallowed_extension(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        FileStorage::storeContents('x', FileStorage::SETTLEMENT_CLAIMS, 'php');
    }

    public function test_store_contents_reports_a_failed_write(): void
    {
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->expectException(\RuntimeException::class);

        FileStorage::storeContents('%PDF', FileStorage::SETTLEMENT_CLAIMS, 'pdf');
    }
}
