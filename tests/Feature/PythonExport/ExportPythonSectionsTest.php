<?php

// KI-generiert

namespace Tests\Feature\PythonExport;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BillingInterval;
use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Models\CostCategory;
use App\Models\FixedAsset;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceOccurrence;
use App\Models\InvoiceSeries;
use App\Models\InvoiceSeriesAllocation;
use App\Models\Landlord;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\LeaseDocumentCheck;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PythonExport\ExportScope;
use App\Services\PythonExport\PythonExporter;
use App\Support\FileStorage;
use Database\Seeders\DocumentationDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Jeder Abschnitt der Datendatei mit den anonymen Daten der Dokumentation, ergänzt um
 * alles, was diese nicht enthalten (Vorlagen, Serien, Anlagegüter, Konten-Buchungen …).
 */
class ExportPythonSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = '2025';

    private string $source;

    /** @var array<string, string> */
    private array $entries;

    private ManagementGroup $managementGroup;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(DocumentationDemoSeeder::class);
        $this->managementGroup = ManagementGroup::where('description', DocumentationDemoSeeder::MANAGEMENT_GROUP)->sole();
        $this->group = Group::where('name', DocumentationDemoSeeder::SHARED_GROUP)->sole();
        $this->enrich();
        $this->export();
    }

    private function file(string $path, string $content = 'Inhalt'): string
    {
        FileStorage::disk()->put($path, $content);

        return $path;
    }

    private function export(): void
    {
        $target = tempnam(sys_get_temp_dir(), 'hv-python-sections-');
        $user = User::where('email', DocumentationDemoSeeder::EMAIL)->sole();
        app(PythonExporter::class)->export($user, ExportScope::ALL, $target);

        $zip = new ZipArchive;
        $zip->open($target);
        $this->entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($target);
        $this->source = $this->entries[PythonExporter::FOLDER.'/'.PythonExporter::DATA_FILE];
    }

    private function enrich(): void
    {
        $mg = $this->managementGroup;
        $mg->forceFill([
            'variable_cost_forecast_mode' => ManagementGroup::VARIABLE_FORECAST_REGRESSION, 'billing_start' => self::YEAR.'-01-01',
            'kontosystem_enabled' => true,
        ])->save();
        $interval = BillingInterval::where('management_group_id', $mg->id)->orderBy('start_date')->firstOrFail();
        $unit = ManagementUnit::where('management_group_id', $mg->id)->firstOrFail();
        $vacant = RentalUnit::where('management_unit_id', $unit->id)->where('type', 'Stellplatz')->firstOrFail();
        $lease = Lease::whereHas('rentalUnit', fn ($query) => $query->where('management_unit_id', $unit->id))
            ->whereNull('coupled_to_lease_id')->orderBy('id')->firstOrFail();
        $issuer = InvoiceIssuer::where('user_group_id', $this->group->id)->orderBy('id')->firstOrFail();
        $giro = Account::forceCreate(['management_group_id' => $mg->id, 'name' => 'Girokonto', 'start_date' => self::YEAR.'-01-01', 'is_default' => true, 'initial_balance' => 100]);
        $savings = Account::forceCreate(['management_group_id' => $mg->id, 'name' => 'Darlehen', 'start_date' => self::YEAR.'-01-01', 'type' => Account::TYPE_LOAN, 'initial_balance' => -1000]);

        GroupDocumentWarning::forceCreate(['group_id' => $this->group->id, 'slot' => 'contract', 'active' => true, 'warning_start' => 'lease_start']);
        Landlord::forceCreate(['user_group_id' => $this->group->id, 'management_group_id' => $mg->id, 'name' => 'Beispiel', 'first_name' => 'Eva', 'street' => 'Weg 1', 'postal_code' => '01234', 'city' => 'Musterstadt']);

        $main = CostCategory::forceCreate(['user_group_id' => $this->group->id, 'name' => 'Eigene', 'is_relevant_for_billing' => false, 'is_tax_relevant' => true]);
        CostCategory::forceCreate(['user_group_id' => $this->group->id, 'name' => 'Eigene'.CostCategory::SEPARATOR.'Unter']);
        CostCategory::forceCreate(['user_group_id' => $this->group->id, 'name' => 'Kredit', 'is_loan_repayment' => true]);
        DB::table('management_group_cost_category')->insert(['management_group_id' => $mg->id, 'cost_category_id' => $main->id, 'allocation_key' => 'flaeche', 'created_at' => now(), 'updated_at' => now()]);

        $template = BillingTemplate::forceCreate(['user_group_id' => $this->group->id, 'name' => 'Vorlage', 'content' => '<p>{{ name }}</p>', 'is_default' => false,
            'header_image_path' => $this->file('templates/kopf.png')]);
        BillingTemplateImage::forceCreate(['billing_template_id' => $template->id, 'name' => 'logo', 'file_path' => $this->file('templates/logo-x.png'), 'original_name' => 'logo.png']);
        $mg->forceFill(['default_billing_template_id' => $template->id])->save();

        MaintenanceContract::forceCreate(['management_group_id' => $mg->id, 'name' => 'Heizung', 'type' => 'Wartung', 'provider' => 'Firma', 'start_date' => self::YEAR.'-01-01', 'end_date' => self::YEAR.'-12-31']);

        $category = CostCategory::whereNull('user_group_id')->orderBy('id')->firstOrFail();
        $series = InvoiceSeries::forceCreate(['invoice_issuer_id' => $issuer->id, 'costable_type' => 'management_group', 'costable_id' => $mg->id,
            'description' => 'Serie', 'periodicity' => Invoice::PERIODICITY_MONTHLY, 'recurrence_start' => self::YEAR.'-01-05']);
        InvoiceSeriesAllocation::forceCreate(['invoice_series_id' => $series->id, 'cost_category_id' => $category->id, 'amount' => 20]);

        $segmented = Invoice::forceCreate(['invoice_issuer_id' => $issuer->id, 'costable_type' => 'management_group', 'costable_id' => $mg->id,
            'invoice_date' => self::YEAR.'-01-05', 'periodicity' => Invoice::PERIODICITY_MONTHLY, 'amount' => 20,
            'recurrence_start' => self::YEAR.'-01-05', 'amount_segments' => [
                ['start_date' => self::YEAR.'-01-01', 'end_date' => self::YEAR.'-01-31', 'amount' => 25],
                ['start_date' => self::YEAR.'-02-01', 'end_date' => null, 'amount' => 20],
            ]]);
        $segmented->costs()->forceCreate(['costable_type' => 'management_group', 'costable_id' => $mg->id, 'billing_interval_id' => $interval->id,
            'cost_category_id' => $category->id, 'amount' => 20, 'period_date' => self::YEAR.'-01-05', 'note' => 'Notiz']);
        $segmented->costs()->forceCreate(['costable_type' => 'lease', 'costable_id' => $lease->id, 'billing_interval_id' => $interval->id,
            'cost_category_id' => $category->id, 'amount' => 5, 'period_date' => self::YEAR.'-01-05']);
        $segmented->payments()->forceCreate(['period_date' => self::YEAR.'-01-05', 'payment_date' => self::YEAR.'-01-06', 'amount' => 25, 'account_id' => $giro->id]);

        Invoice::forceCreate(['invoice_issuer_id' => $issuer->id, 'costable_type' => 'management_group', 'costable_id' => $mg->id,
            'invoice_date' => self::YEAR.'-01-05', 'periodicity' => Invoice::PERIODICITY_ONCE, 'amount' => 20, 'invoice_series_id' => $series->id]);

        $manual = Invoice::forceCreate(['invoice_issuer_id' => $issuer->id, 'costable_type' => 'management_group', 'costable_id' => $mg->id,
            'invoice_date' => self::YEAR.'-04-01', 'periodicity' => Invoice::PERIODICITY_MANUAL, 'amount' => 30]);
        InvoiceOccurrence::forceCreate(['invoice_id' => $manual->id, 'occurrence_date' => self::YEAR.'-04-10', 'amount' => 10]);
        InvoiceOccurrence::forceCreate(['invoice_id' => $manual->id, 'occurrence_date' => self::YEAR.'-05-10', 'amount' => 20]);

        $foreign = ManagementGroup::forceCreate(['description' => 'Fremd', 'user_group_id' => User::factory()->create()->personalGroup()->id]);
        $foreignInterval = BillingInterval::forceCreate(['management_group_id' => $foreign->id, 'start_date' => self::YEAR.'-01-01', 'end_date' => self::YEAR.'-12-31']);
        // Altdaten: ein Intervall einer anderen Verwaltungsgruppe (die Modelle lassen das nicht mehr zu)
        DB::table('costs')->insert(['invoice_id' => $segmented->id, 'costable_type' => 'management_group', 'costable_id' => $mg->id,
            'billing_interval_id' => $foreignInterval->id, 'cost_category_id' => $category->id, 'amount' => 1,
            'period_date' => self::YEAR.'-03-05', 'created_at' => now(), 'updated_at' => now()]);
        // Altdaten: Rechnungssteller und Verwaltungsgruppe in verschiedenen Gruppen
        $foreignIssuer = InvoiceIssuer::forceCreate(['user_group_id' => $foreign->user_group_id, 'name' => 'Fremdfirma', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        DB::table('invoices')->insert(['invoice_issuer_id' => $foreignIssuer->id, 'costable_type' => 'management_group', 'costable_id' => $mg->id,
            'invoice_date' => self::YEAR.'-04-01', 'periodicity' => Invoice::PERIODICITY_ONCE, 'amount' => 1, 'created_at' => now(), 'updated_at' => now()]);

        // Altdaten: ein Mieter einer fremden Gruppe am Mietvertrag
        $stranger = Tenant::forceCreate(['user_group_id' => $foreign->user_group_id, 'first_name' => 'Max', 'last_name' => 'Fremd', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        DB::table('lease_tenant')->insert(['lease_id' => $lease->id, 'tenant_id' => $stranger->id]);

        FixedAsset::forceCreate(['management_group_id' => $mg->id, 'management_unit_id' => $unit->id, 'invoice_id' => $manual->id,
            'type' => FixedAsset::TYPE_MOVABLE, 'description' => 'Rasenmäher', 'acquisition_date' => self::YEAR.'-04-01',
            'acquisition_cost' => 30, 'useful_life_years' => 5, 'depreciation_rate' => 20]);

        LeaseDocument::forceCreate(['lease_id' => $lease->id, 'slot' => 'contract', 'file_path' => $this->file('leases/v.pdf'), 'original_name' => 'vertrag.pdf']);
        LeaseDocument::forceCreate(['lease_id' => $lease->id, 'file_path' => $this->file('leases/n.pdf'), 'original_name' => 'nachtrag.pdf', 'description' => 'Nachtrag']);
        LeaseDocument::forceCreate(['lease_id' => $lease->id, 'file_path' => 'leases/fehlt.pdf', 'original_name' => 'fehlt.pdf']);
        LeaseDocumentCheck::forceCreate(['lease_id' => $lease->id, 'slot' => 'privacy', 'active' => false]);
        LeaseDocumentCheck::forceCreate(['lease_id' => $lease->id, 'slot' => 'contract', 'active' => true]);

        RentPayment::forceCreate(['lease_interval_id' => $lease->leaseIntervals()->firstOrFail()->id, 'period_date' => self::YEAR.'-02-01',
            'amount' => 500, 'booking_date' => self::YEAR.'-02-03']);
        SettlementClaim::forceCreate(['rental_unit_id' => $vacant->id, 'billing_interval_id' => $interval->id, 'amount' => 12.5,
            'date' => self::YEAR.'-06-01', 'notes' => 'Leerstand', 'account_id' => $giro->id,
            'file_path' => $this->file('claims/f.pdf'), 'file_original_name' => 'forderung.pdf']);
        SpecialAdvancePayment::forceCreate(['lease_id' => $lease->id, 'billing_interval_id' => $interval->id, 'account_id' => $giro->id,
            'amount' => 50, 'date' => self::YEAR.'-07-01', 'booking_date' => self::YEAR.'-07-02', 'notes' => 'Sonder']);
        AccountTransfer::forceCreate(['from_account_id' => $giro->id, 'to_account_id' => $savings->id, 'amount' => 40, 'transfer_date' => self::YEAR.'-08-01', 'comment' => 'Rate']);
        AccountExternalRepayment::forceCreate(['account_id' => $savings->id, 'repayment_date' => self::YEAR.'-09-01', 'amount' => 10, 'comment' => 'Tilgung']);
        AccountBalanceBooking::forceCreate(['account_id' => $giro->id, 'booking_date' => self::YEAR.'-12-31', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 77.7]);
    }

    public function test_group_settings_and_master_data_are_written(): void
    {
        $this->assertStringContainsString("hv.document_warnings(gs1, {'contract': {'active': True, 'warning_start': 'lease_start'}})", $this->source);
        $this->assertStringContainsString("hv.category(gs1, 'Eigene', is_relevant_for_billing=False, is_tax_relevant=True)", $this->source);
        $this->assertMatchesRegularExpression("/hv\\.category\\(gs1, 'Kredit', .*is_loan_repayment=True\\)/", $this->source);
        $this->assertDoesNotMatchRegularExpression("/'Eigene::Unter'.*is_loan_repayment/", $this->source);
        $this->assertLessThan(strpos($this->source, "'Eigene::Unter'"), strpos($this->source, "'Eigene',"), 'Hauptkategorie zuerst');
        $this->assertLessThan(strpos($this->source, "'Eigene::Unter'"), strpos($this->source, "'Kredit',"), 'Hauptkategorien vor Unterkategorien');
        $this->assertMatchesRegularExpression("/tp1 = hv\\.billing_template\\(\\s*gs1, 'Vorlage',.*header_image='dateien\\/kopf\\.png'/s", $this->source);
        $this->assertStringContainsString("images={'logo': 'dateien/logo.png'}", $this->source);
        $this->assertArrayHasKey(PythonExporter::FOLDER.'/dateien/logo.png', $this->entries);
    }

    public function test_the_structure_is_written(): void
    {
        $this->assertStringContainsString("vg1 = hv.management_group(\n        gs1, '".DocumentationDemoSeeder::MANAGEMENT_GROUP."',\n        kontosystem_enabled=True,\n        variable_cost_forecast_mode='regression',\n        billing_start='2025-01-01',\n    )", $this->source);
        $this->assertStringContainsString("hv.management_group_landlord(\n        vg1,\n        first_name='Eva',", $this->source);
        $this->assertStringContainsString("ko1 = hv.account(vg1, 'Girokonto', '2025-01-01', initial_balance=100.0, account_type='bank', is_default=True)", $this->source);
        $this->assertStringContainsString("hv.allocation_key(vg1, 'Eigene', 'flaeche')", $this->source);
        $this->assertStringContainsString("hv.maintenance_contract(vg1, 'Heizung', 'Wartung', 'Firma', '2025-01-01', end_date='2025-12-31')", $this->source);
    }

    public function test_series_segments_occurrences_and_assets_are_written(): void
    {
        $this->assertMatchesRegularExpression("/s1 = hv\\.series\\(rs1, vg1, 'monthly', '2025-01-05', \\[\\('[^']+', 20\\.0\\)\\], description='Serie'\\)/", $this->source);
        $this->assertStringContainsString('series=s1', $this->source);
        $this->assertMatchesRegularExpression("/'start_date': '2025-01-01', 'end_date': '2025-01-31', 'amount': 25\\.0, 'allocations': \\[\\('[^']+', 20\\.0\\), \\('[^']+', 5\\.0\\)\\]/", $this->source);
        $this->assertMatchesRegularExpression("/'start_date': '2025-02-01', 'end_date': None, 'amount': 20\\.0, 'allocations': \\[\\('[^']+', None\\)\\]/", $this->source);
        $this->assertMatchesRegularExpression("/\\('2025-01-05', '[^']+', 20\\.0, bi1, 'Notiz'\\)/", $this->source);
        $this->assertMatchesRegularExpression("/\\('2025-01-05', '[^']+', 5\\.0, bi1, None, mv\\d+\\)/", $this->source);
        $this->assertStringContainsString("payments=[('2025-01-05', '2025-01-06', 25.0, ko1)]", $this->source);
        $this->assertStringContainsString("occurrences=[('2025-04-10', 10.0), ('2025-05-10', 20.0)]", $this->source);
        $this->assertMatchesRegularExpression("/hv\\.fixed_asset\\(\\s*vg1, 'Rasenmäher', '2025-04-01', 30\\.0,.*useful_life_years=5,.*depreciation_rate=20\\.0,.*management_unit=ve1,.*invoice=r\\d+/s", $this->source);
    }

    public function test_records_outside_the_export_are_reported(): void
    {
        $this->assertStringContainsString('# Hinweis: Kostenzeile vom 2025-03-05 ohne exportierbare Kategorie', $this->source);
        $this->assertStringContainsString('# Hinweis: Rechnung vom 2025-04-01 ohne exportierbare Zuordnung', $this->source);
        $this->assertStringContainsString('# Hinweis: Mietvertragsdokument: Datei "fehlt.pdf" fehlt', $this->source);
        $this->assertStringContainsString('verweist auf einen Datensatz außerhalb des Exports (Tenant', $this->source);
    }

    public function test_lease_documents_and_checks_are_written(): void
    {
        $this->assertMatchesRegularExpression("/hv\\.slot_document\\(mv\\d+, 'contract', 'dokumente\\/vertrag\\.pdf'\\)/", $this->source);
        $this->assertMatchesRegularExpression("/hv\\.lease_document\\(mv\\d+, 'dokumente\\/nachtrag\\.pdf', description='Nachtrag'\\)/", $this->source);
        $this->assertMatchesRegularExpression("/hv\\.document_checks\\(mv\\d+, \\{'privacy': False\\}\\)/", $this->source);
    }

    public function test_the_ledger_is_written(): void
    {
        $this->assertMatchesRegularExpression("/hv\\.rent_payments\\(mv\\d+, \\[.*\\('2025-02-03', '2025-02'\\)/", $this->source);
        $this->assertMatchesRegularExpression("/hv\\.settlement_claim\\(\\s*me3, bi1, '2025-06-01', 12\\.5,.*notes='Leerstand',.*account=ko1,.*file='belege\\/forderung\\.pdf'/s", $this->source);
        $this->assertMatchesRegularExpression("/hv\\.special_advance_payment\\(mv\\d+, bi1, '2025-07-01', 50\\.0, booking_date='2025-07-02', notes='Sonder', account=ko1\\)/", $this->source);
        $this->assertStringContainsString("hv.transfer(vg1, ko1, ko2, '2025-08-01', 40.0, comment='Rate')", $this->source);
        $this->assertStringContainsString("hv.external_repayment(vg1, ko2, '2025-09-01', 10.0, comment='Tilgung')", $this->source);
        $this->assertStringContainsString("hv.balance(vg1, ko1, '2025-12-31', 'end', 77.7)", $this->source);
        $this->assertStringContainsString('hv.move_management_group(vg1, gs1, default_billing_template=tp1)', $this->source);
    }
}
