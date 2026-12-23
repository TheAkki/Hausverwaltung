<?php

// KI-generiert

namespace Tests\Concerns;

use App\Enums\GroupRole;
use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BillingTemplate;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\FixedAsset;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceipt;
use App\Models\Landlord;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\TenantDocument;
use App\Models\User;
use App\Services\InvoiceSeries\SeriesRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * Testdaten für die Rolle "viewer" (Konzept.md "### Benutzergruppen"): eine gemeinsame
 * Benutzergruppe mit Besitzer und Viewer und je einem Datensatz jeder Art – von der
 * Verwaltungsgruppe bis zur Vorlage. records() liefert sie nach dem Namen ihres
 * Routenparameters, damit ein Test jede Route mit Daten dieser Gruppe aufrufen kann.
 */
trait ViewerFixtures
{
    protected User $owner;

    protected User $viewer;

    protected Group $sharedGroup;

    /** @var array<string, Model> */
    protected array $records = [];

    protected function createViewerFixtures(): void
    {
        $this->owner = User::factory()->create(['name' => 'Besitzerin']);
        $this->viewer = User::factory()->create(['name' => 'Leser']);
        $this->sharedGroup = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->owner->id]);
        $this->sharedGroup->users()->attach($this->owner->id, ['role' => GroupRole::Admin->value]);
        $this->sharedGroup->users()->attach($this->viewer->id, ['role' => GroupRole::Viewer->value]);

        $managementGroup = ManagementGroup::create([
            'description' => 'Gemeinsame Verwaltung', 'user_group_id' => $this->sharedGroup->id, 'kontosystem_enabled' => true,
        ]);
        $billingInterval = $managementGroup->billingIntervals()->orderBy('start_date')->firstOrFail();
        $managementUnit = $managementGroup->managementUnits()->create(['street' => 'Leseweg 1', 'postal_code' => '12345', 'city' => 'Lesestadt']);
        $rentalUnit = $managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 60, 'is_relevant_for_billing' => true]);
        $vacantUnit = $managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 40, 'is_relevant_for_billing' => true]);

        $tenant = Tenant::create([
            'user_group_id' => $this->sharedGroup->id, 'first_name' => 'Erika', 'last_name' => 'Beispiel',
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
        $lease = Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => $billingInterval->start_date->toDateString(),
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 500,
        ]);
        $lease->tenants()->attach($tenant->id);
        $leaseInterval = $lease->leaseIntervals()->firstOrFail();
        $rentPayment = RentPayment::where('lease_interval_id', $leaseInterval->id)->first()
            ?? RentPayment::create([
                'lease_interval_id' => $leaseInterval->id, 'period_date' => $billingInterval->start_date->toDateString(),
                'amount' => 500, 'rent_amount' => 500, 'utility_amount' => 0,
            ]);

        $account = Account::create([
            'management_group_id' => $managementGroup->id, 'name' => 'Giro', 'initial_balance' => 100,
            'start_date' => $billingInterval->start_date->toDateString(), 'is_default' => true,
        ]);
        $secondAccount = Account::create([
            'management_group_id' => $managementGroup->id, 'name' => 'Rücklage', 'initial_balance' => 0,
            'start_date' => $billingInterval->start_date->toDateString(), 'is_default' => false,
        ]);
        $transfer = AccountTransfer::create([
            'from_account_id' => $account->id, 'to_account_id' => $secondAccount->id, 'amount' => 10,
            'transfer_date' => $billingInterval->start_date->copy()->addDays(5)->toDateString(),
            'file_path' => 'viewer/transfer.pdf', 'file_original_name' => 'transfer.pdf',
        ]);
        // KI-generiert: Kredit mit externer Sondertilgung (samt Beleg) für deren Routen.
        $loanAccount = Account::create([
            'management_group_id' => $managementGroup->id, 'name' => 'Darlehen', 'type' => Account::TYPE_LOAN,
            'initial_balance' => -1000, 'start_date' => $billingInterval->start_date->toDateString(), 'is_default' => false,
        ]);
        $externalRepayment = AccountExternalRepayment::create([
            'account_id' => $loanAccount->id, 'repayment_date' => $billingInterval->start_date->copy()->addDays(7)->toDateString(),
            'amount' => 100, 'file_path' => 'viewer/repayment.pdf', 'file_original_name' => 'repayment.pdf',
        ]);
        $balanceBooking = AccountBalanceBooking::create([
            'account_id' => $account->id, 'booking_date' => $billingInterval->start_date->copy()->addDays(10)->toDateString(),
            'position' => AccountBalanceBooking::POSITIONS[0], 'balance' => 50,
        ]);

        $category = CostCategory::create([
            'user_group_id' => $this->sharedGroup->id, 'name' => 'Leser-Kategorie', 'is_relevant_for_billing' => true, 'is_tax_relevant' => true,
        ]);
        $managementGroup->costCategories()->syncWithoutDetaching([$category->id => ['allocation_key' => 'area']]);

        $issuer = InvoiceIssuer::create([
            'user_group_id' => $this->sharedGroup->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
        $issuerAccount = InvoiceIssuerAccount::create(['invoice_issuer_id' => $issuer->id, 'customer_number' => 'K-1']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'invoice_issuer_account_id' => $issuerAccount->id, 'amount' => 100,
            'invoice_date' => $billingInterval->start_date->toDateString(), 'periodicity' => Invoice::PERIODICITY_ONCE,
            'description' => 'Wasser', 'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        $cost = Cost::create([
            'invoice_id' => $invoice->id, 'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'billing_interval_id' => $billingInterval->id, 'cost_category_id' => $category->id, 'amount' => 100,
            'period_date' => $billingInterval->start_date->toDateString(),
        ]);
        $payment = InvoicePayment::create([
            'invoice_id' => $invoice->id, 'period_date' => $billingInterval->start_date->toDateString(),
            'payment_date' => $billingInterval->start_date->copy()->addDays(2)->toDateString(), 'amount' => 40, 'account_id' => $account->id,
        ]);
        $receipt = InvoiceReceipt::create(['invoice_id' => $invoice->id, 'file_path' => 'viewer/receipt.pdf', 'original_name' => 'receipt.pdf']);

        $series = app(SeriesRecorder::class)->create($managementGroup, [
            'invoice_issuer_id' => $issuer->id, 'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => $billingInterval->start_date->toDateString(),
        ], [['cost_category_id' => $category->id, 'amount' => 6]]);

        $claim = SettlementClaim::create([
            'lease_id' => $lease->id, 'billing_interval_id' => $billingInterval->id,
            'date' => $billingInterval->end_date->toDateString(), 'amount' => 25,
            'file_path' => 'viewer/claim.pdf', 'file_original_name' => 'claim.pdf',
        ]);
        // KI-generiert: Sondervorauszahlung auf derselben Ebene wie die Forderung.
        $specialAdvance = SpecialAdvancePayment::create([
            'lease_id' => $lease->id, 'billing_interval_id' => $billingInterval->id,
            'date' => $billingInterval->start_date->toDateString(), 'amount' => 40,
            'file_path' => 'viewer/special-advance.pdf', 'file_original_name' => 'special-advance.pdf',
        ]);
        $tag = Tag::create(['group_id' => $this->sharedGroup->id, 'name' => 'Heizung', 'name_key' => 'heizung']);
        $invoice->tags()->attach($tag->id);

        // KI-generiert: Anlagegut mit der Rechnung als Beleg (Anlageverzeichnis).
        $fixedAsset = FixedAsset::create([
            'management_group_id' => $managementGroup->id, 'invoice_id' => $invoice->id, 'type' => FixedAsset::TYPE_MOVABLE,
            'description' => 'Einbauküche', 'acquisition_date' => $billingInterval->start_date->toDateString(),
            'acquisition_cost' => 5000, 'useful_life_years' => 10,
        ]);

        $maintenanceContract = MaintenanceContract::create([
            'management_group_id' => $managementGroup->id, 'name' => 'RWA', 'type' => 'Wartung', 'provider' => 'Firma',
            'start_date' => $billingInterval->start_date->toDateString(),
        ]);
        Landlord::create(['user_group_id' => $this->sharedGroup->id, 'name' => 'Vermieterin', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        $template = BillingTemplate::create([
            'user_group_id' => $this->sharedGroup->id, 'name' => 'Gemeinsame Vorlage', 'content' => '<p>{{ $tenantName ?? "" }}</p>',
        ]);
        $templateImage = $template->images()->create(['name' => 'logo', 'file_path' => 'viewer/logo.png', 'original_name' => 'logo.png']);

        $tenantDocument = TenantDocument::create(['tenant_id' => $tenant->id, 'file_path' => 'viewer/tenant.pdf', 'original_name' => 'tenant.pdf']);
        $leaseDocument = LeaseDocument::create(['lease_id' => $lease->id, 'file_path' => 'viewer/lease.pdf', 'original_name' => 'lease.pdf']);

        $this->records = [
            'group' => $this->sharedGroup,
            'user' => $this->owner,
            'managementGroup' => $managementGroup,
            'billingInterval' => $billingInterval,
            'managementUnit' => $managementUnit,
            'rentalUnit' => $rentalUnit,
            'vacantUnit' => $vacantUnit,
            'tenant' => $tenant,
            'lease' => $lease,
            'leaseInterval' => $leaseInterval,
            'rentPayment' => $rentPayment,
            'account' => $account,
            'secondAccount' => $secondAccount,
            'accountTransfer' => $transfer,
            'balanceBooking' => $balanceBooking,
            'loanAccount' => $loanAccount,
            'externalRepayment' => $externalRepayment,
            'costCategory' => $category,
            'invoiceIssuer' => $issuer,
            'invoiceIssuerAccount' => $issuerAccount,
            'invoice' => $invoice,
            'cost' => $cost,
            'invoicePayment' => $payment,
            'invoiceReceipt' => $receipt,
            'invoiceSeries' => $series,
            'settlementClaim' => $claim,
            'specialAdvancePayment' => $specialAdvance,
            'tag' => $tag,
            'maintenanceContract' => $maintenanceContract,
            'fixedAsset' => $fixedAsset,
            'billingTemplate' => $template,
            'image' => $templateImage,
            'tenantDocument' => $tenantDocument,
            'leaseDocument' => $leaseDocument,
        ];
    }

    /** Fingerabdruck aller Tabellen – ändert sich, sobald irgendeine Zeile anders ist. */
    protected function databaseFingerprint(): string
    {
        $tables = collect(\DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"))
            ->pluck('name')
            ->reject(fn (string $table) => in_array($table, ['personal_access_tokens', 'sessions', 'cache', 'cache_locks', 'jobs'], true));

        return md5($tables->map(fn (string $table) => $table.':'.json_encode(\DB::table($table)->get()))->join('|'));
    }
}
