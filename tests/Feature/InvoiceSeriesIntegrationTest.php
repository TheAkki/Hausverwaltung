<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupService;
use App\Services\FinancialOverviewService;
use App\Services\GroupAdministration\UnusedIssuerAccounts;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ManagementGroupTransfer;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\InvoiceSeries\SeriesRecorder;
use App\Services\OpenPaymentFinder;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Serien in Backup, Gruppenwechsel, leeren Kundenaccounts, offenen Zahlungen und den
 * Ausgabenübersichten (Konzept.md "#### Serie").
 */
class InvoiceSeriesIntegrationTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private InvoiceIssuer $issuer;

    private InvoiceIssuerAccount $account;

    private CostCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->issuer = $this->makeIssuer($this->user);
        $this->account = InvoiceIssuerAccount::create(['invoice_issuer_id' => $this->issuer->id, 'customer_number' => 'K-1', 'description' => 'Karte']);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function series(): InvoiceSeries
    {
        return app(SeriesRecorder::class)->create($this->managementGroup, [
            'invoice_issuer_id' => $this->issuer->id, 'invoice_issuer_account_id' => $this->account->id,
            'periodicity' => Invoice::PERIODICITY_YEARLY, 'recurrence_start' => '2025-02-01',
            'recurrence_end' => '2026-12-31', 'description' => 'Kartengebühr',
        ], [['cost_category_id' => $this->category->id, 'amount' => 6]]);
    }

    private function linkedInvoice(InvoiceSeries $series, string $date, float $amount): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->issuer->id, 'amount' => $amount, 'invoice_date' => $date, 'booking_date' => $date,
            'periodicity' => Invoice::PERIODICITY_ONCE, 'costable_type' => 'management_group',
            'costable_id' => $this->managementGroup->id, InvoiceSeries::FIELD_SERIES => $series->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, $date, null, [new CostAllocation($amount, $this->category)]);

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    private function exported(): array
    {
        $zip = new ZipArchive;
        $zip->open(app(BackupService::class)->export($this->user->fresh()));
        $data = json_decode((string) $zip->getFromName('backup.json'), true);
        $zip->close();

        return $data;
    }

    // KI-generiert
    public function test_the_backup_contains_the_series_without_its_forecast(): void
    {
        $series = $this->series();
        $this->linkedInvoice($series, '2026-02-06', 7);

        $groupData = collect($this->exported()['groups'])->firstWhere('management_groups');
        $managementGroupData = $groupData['management_groups'][0];

        $this->assertCount(1, $managementGroupData['invoice_series']);
        $this->assertSame('Kartengebühr', $managementGroupData['invoice_series'][0]['description']);
        $this->assertSame([['category' => 'Zinsen', 'amount' => '6.00']], $managementGroupData['invoice_series'][0]['allocations']);
        $this->assertSame($series->id, $managementGroupData['invoices'][0]['series_ref']);
        $this->assertCount(1, $managementGroupData['costs'], 'Nur die Kostenzeile der Rechnung, keine Prognose.');
    }

    // KI-generiert
    public function test_importing_restores_series_link_and_forecast(): void
    {
        $series = $this->series();
        $this->linkedInvoice($series, '2026-02-06', 7);
        $data = $this->exported();
        $path = tempnam(sys_get_temp_dir(), 'hv-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('backup.json', json_encode($data));
        $zip->close();
        $before = InvoiceSeries::pluck('id');

        app(BackupService::class)->import($this->user->fresh(), $path);

        $restored = InvoiceSeries::whereNotIn('id', $before)->sole();
        $this->assertSame('Kartengebühr', $restored->description);
        $this->assertNotNull($restored->invoice_issuer_account_id);
        $this->assertNotSame($this->account->id, $restored->invoice_issuer_account_id);
        $this->assertSame(1, $restored->invoices()->count());
        $this->assertSame(['2025-02-01'], $restored->forecastCosts()->pluck('period_date')->map->toDateString()->all());
        $this->assertSame(7.0, (float) $restored->forecastCosts()->value('amount'));
    }

    // KI-generiert
    public function test_an_account_used_only_by_a_series_is_not_empty(): void
    {
        $this->series();

        $this->assertFalse(app(UnusedIssuerAccounts::class)->list($this->groupOf($this->user))->contains('id', $this->account->id));
    }

    // KI-generiert
    public function test_the_forecast_of_a_series_is_no_open_payment(): void
    {
        $this->series();

        $this->assertSame(0, app(OpenPaymentFinder::class)->costs($this->user)->count());
    }

    // KI-generiert
    public function test_overviews_label_the_forecast_with_issuer_and_account_and_mark_it(): void
    {
        // Die Übersicht aller Buchungen zeigt nur abrechnungsrelevante Kategorien.
        $relevant = CostCategory::whereNull('user_group_id')->where('is_relevant_for_billing', true)->firstOrFail();
        $series = app(SeriesRecorder::class)->update($this->series(), [], [['cost_category_id' => $relevant->id, 'amount' => 6]]);
        $costs = $series->forecastCosts()->with('costCategory', 'billingInterval', 'invoiceSeries.invoiceIssuer', 'invoiceSeries.invoiceIssuerAccount')->get();

        $expenses = app(FinancialOverviewService::class)->expensesByCategory($costs, 2026);
        $this->assertSame('Stadtwerke – Karte', $expenses['categories'][0]['invoices'][0]['label']);
        $this->assertSame(6.0, $expenses['grandTotal']);

        $bookings = app(FinancialOverviewService::class)->bookingsByCategory($costs, $costs->first()->billing_interval_id);
        $row = $bookings['categories'][0]['rows'][0];
        $this->assertTrue($row['forecast']);
        $this->assertFalse($row['open']);
        $this->assertSame('Kartengebühr', $row['description']);
    }

    // KI-generiert
    public function test_the_management_group_page_shows_the_forecast(): void
    {
        $this->series();

        $this->actingAs($this->user)->get(route('management-groups.show', [$this->managementGroup, 'year' => 2026]))
            ->assertOk()->assertSee('Stadtwerke – Karte');
    }

    // KI-generiert
    public function test_moving_the_management_group_takes_the_series_issuer_and_category_along(): void
    {
        $series = $this->series();
        $shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->user->id]);
        $shared->users()->attach($this->user->id, ['role' => 'admin']);
        $ownCategory = CostCategory::create(['name' => 'Eigene', 'user_group_id' => $this->groupOf($this->user)->id]);
        $series = app(SeriesRecorder::class)->update($series, [], [['cost_category_id' => $ownCategory->id, 'amount' => 6]]);

        // Rechnungssteller und Kategorie kennt die Verwaltungsgruppe nur über die Serie.
        $this->assertSame(['Rechnungssteller „Stadtwerke“', 'Kategorie „Eigene“'], GroupOwnership::violations($this->managementGroup, $shared->id));

        app(ManagementGroupTransfer::class)->move($this->managementGroup, $shared->id);

        $series->refresh();
        $this->assertSame($shared->id, $series->invoiceIssuer->user_group_id);
        $this->assertSame($shared->id, $series->allocations->first()->costCategory->user_group_id);
        $this->assertSame([], GroupOwnership::violations($this->managementGroup->fresh(), $shared->id));
    }

    // KI-generiert
    public function test_an_issuer_used_elsewhere_is_copied_and_the_series_follows_the_copy(): void
    {
        $series = $this->series();
        $otherGroup = $this->makeManagementGroup($this->user);
        Invoice::create([
            'invoice_issuer_id' => $this->issuer->id, 'amount' => 1, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => 'management_group', 'costable_id' => $otherGroup->id,
        ]);
        $shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->user->id]);
        $shared->users()->attach($this->user->id, ['role' => 'admin']);

        app(ManagementGroupTransfer::class)->move($this->managementGroup, $shared->id);

        $series->refresh();
        $this->assertNotSame($this->issuer->id, $series->invoice_issuer_id);
        $this->assertSame($shared->id, $series->invoiceIssuer->user_group_id);
        $this->assertSame($series->invoice_issuer_id, $series->invoiceIssuerAccount->invoice_issuer_id);
        $this->assertSame($this->groupOf($this->user)->id, $this->issuer->fresh()->user_group_id);
    }
}
