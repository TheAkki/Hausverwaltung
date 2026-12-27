<?php

// KI-generiert

namespace Tests\Feature\Viewer;

use Database\Seeders\BillingTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BackupJson;
use Tests\Concerns\ViewerFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Was ein Viewer darf (Konzept.md "### Benutzergruppen"): alles lesen, exportieren und
 * Dokumente (Betriebskostenabrechnung) erstellen. Die Oberfläche zeigt ihm keine
 * Bearbeiten-, Löschen- oder Neu-Aktionen an Datensätzen seiner Viewer-Gruppe, aber den
 * Hinweis "Nur Lesezugriff".
 */
class ViewerReadAccessTest extends TestCase
{
    use RefreshDatabase;
    use ViewerFixtures;

    private const NOTICE = 'data-read-only-notice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createViewerFixtures();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> Seite => [Route, Datensatz, Bearbeiten-Route]
     */
    public static function detailPages(): array
    {
        return [
            'Verwaltungsgruppe' => ['management-groups.show', 'managementGroup', 'management-groups.edit'],
            'Verwaltungseinheit' => ['management-units.show', 'managementUnit', 'management-units.edit'],
            'Mieteinheit' => ['rental-units.show', 'rentalUnit', 'rental-units.edit'],
            'Mietvertrag' => ['leases.show', 'lease', 'leases.edit'],
            'Rechnung' => ['invoices.show', 'invoice', 'invoices.edit'],
            'Mieter' => ['tenants.show', 'tenant', 'tenants.edit'],
            'Rechnungssteller' => ['invoice-issuers.show', 'invoiceIssuer', 'invoice-issuers.edit'],
            'Serie' => ['invoice-series.show', 'invoiceSeries', 'invoice-series.edit'],
            'Konto' => ['accounts.show', 'account', 'accounts.edit'],
        ];
    }

    #[DataProvider('detailPages')]
    public function test_a_viewer_sees_the_detail_page_without_edit_link(string $route, string $record, string $editRoute): void
    {
        $model = $this->records[$record];

        $this->actingAs($this->viewer)->get(route($route, $model))
            ->assertOk()
            ->assertDontSee('="'.route($editRoute, $model), false);
    }

    #[DataProvider('detailPages')]
    public function test_the_owner_still_sees_the_edit_link(string $route, string $record, string $editRoute): void
    {
        $model = $this->records[$record];

        $this->actingAs($this->owner)->get(route($route, $model))
            ->assertOk()
            ->assertSee(route($editRoute, $model), false)
            ->assertDontSee(self::NOTICE, false);
    }

    public function test_the_main_pages_show_the_read_only_notice_to_a_viewer(): void
    {
        foreach (['management-groups.show' => 'managementGroup', 'management-units.show' => 'managementUnit', 'leases.show' => 'lease', 'invoices.show' => 'invoice'] as $route => $record) {
            $this->actingAs($this->viewer)->get(route($route, $this->records[$record]))->assertOk()->assertSee(self::NOTICE, false);
        }
    }

    public function test_the_management_group_page_hides_all_create_and_change_actions_from_a_viewer(): void
    {
        $managementGroup = $this->records['managementGroup'];

        $this->actingAs($this->viewer)->get(route('management-groups.show', $managementGroup))
            ->assertOk()
            ->assertDontSee('="'.route('management-units.create', ['management_group_id' => $managementGroup->id]), false)
            ->assertDontSee('="'.route('billing-intervals.create', ['management_group_id' => $managementGroup->id]), false)
            ->assertDontSee('="'.route('maintenance-contracts.create', ['management_group_id' => $managementGroup->id]), false)
            ->assertDontSee('="'.route('maintenance-contracts.edit', $this->records['maintenanceContract']), false)
            ->assertDontSee('="'.route('accounts.create', ['management_group_id' => $managementGroup->id]), false)
            ->assertDontSee(__('Konto wirklich löschen?'), false)
            ->assertDontSee('="'.route('account-transfers.store'), false)
            ->assertDontSee('="'.route('account-transfers.edit', $this->records['accountTransfer']), false)
            ->assertDontSee('="'.route('management-groups.cost-categories.update', [$managementGroup, $this->records['costCategory']]), false)
            ->assertDontSee('="'.route('management-groups.landlord.edit', $managementGroup), false)
            ->assertSee('data-allocation-key', false)
            ->assertSee(route('management-groups.tax-overview', $managementGroup), false);
    }

    public function test_the_lease_page_shows_bookings_and_documents_read_only_to_a_viewer(): void
    {
        $lease = $this->records['lease'];

        $this->actingAs($this->viewer)->get(route('leases.show', $lease))
            ->assertOk()
            ->assertDontSee('="'.route('lease-intervals.create', ['lease_id' => $lease->id]), false)
            ->assertDontSee('="'.route('lease-intervals.edit', $this->records['leaseInterval']), false)
            ->assertDontSee('="'.route('rent-payments.update', $this->records['rentPayment']), false)
            ->assertDontSee('="'.route('settlement-claims.update', $this->records['settlementClaim']), false)
            ->assertDontSee('="'.route('settlement-claims.destroy', $this->records['settlementClaim']), false)
            ->assertDontSee('="'.route('leases.documents.store', $lease), false)
            ->assertDontSee('="'.route('leases.document-checks.update', $lease), false)
            ->assertDontSee('="'.route('lease-documents.destroy', $this->records['leaseDocument']), false)
            ->assertSee(route('files.lease-document', $this->records['leaseDocument']), false);
    }

    public function test_the_invoice_page_shows_costs_and_payments_read_only_to_a_viewer(): void
    {
        $invoice = $this->records['invoice'];

        $this->actingAs($this->viewer)->get(route('invoices.show', $invoice))
            ->assertOk()
            ->assertDontSee('="'.route('costs.update', $this->records['cost']), false)
            ->assertDontSee('="'.route('costs.destroy', $this->records['cost']), false)
            ->assertDontSee('="'.route('costs.store'), false)
            ->assertDontSee('="'.route('invoice-payments.update', $this->records['invoicePayment']), false)
            ->assertDontSee('="'.route('invoices.payments.store', $invoice), false)
            ->assertSee('data-payment-readonly', false)
            ->assertSee('Leser-Kategorie');
    }

    public function test_the_owner_sees_the_change_actions_on_the_invoice_and_lease_page(): void
    {
        $this->actingAs($this->owner)->get(route('invoices.show', $this->records['invoice']))
            ->assertOk()
            ->assertSee(route('costs.update', $this->records['cost']), false)
            ->assertSee(route('invoices.payments.store', $this->records['invoice']), false);

        $this->actingAs($this->owner)->get(route('leases.show', $this->records['lease']))
            ->assertOk()
            ->assertSee(route('rent-payments.update', $this->records['rentPayment']), false)
            ->assertSee(route('leases.documents.store', $this->records['lease']), false);
    }

    public function test_master_data_pages_hide_document_and_account_actions_from_a_viewer(): void
    {
        $this->actingAs($this->viewer)->get(route('tenants.show', $this->records['tenant']))
            ->assertOk()
            ->assertDontSee('="'.route('tenants.documents.store', $this->records['tenant']), false)
            ->assertDontSee('="'.route('tenant-documents.destroy', $this->records['tenantDocument']), false);

        $this->actingAs($this->viewer)->get(route('invoice-issuers.show', $this->records['invoiceIssuer']))
            ->assertOk()
            ->assertDontSee('="'.route('invoice-issuer-accounts.edit', $this->records['invoiceIssuerAccount']), false)
            ->assertDontSee('="'.route('invoice-issuer-accounts.create', ['invoice_issuer_id' => $this->records['invoiceIssuer']->id]), false);
    }

    public function test_a_viewer_may_read_the_balance_bookings_but_not_add_one(): void
    {
        $managementGroup = $this->records['managementGroup'];

        $this->actingAs($this->viewer)->get(route('balance-bookings.index', $managementGroup))
            ->assertOk()
            // KI-generiert: nur das Formular prüfen – die Sortierlinks der Spaltenköpfe zeigen auf dieselbe Adresse wie "store".
            ->assertDontSee('action="'.route('balance-bookings.store', $managementGroup).'"', false)
            ->assertDontSee('="'.route('balance-bookings.edit', $this->records['balanceBooking']), false);

        $this->actingAs($this->owner)->get(route('balance-bookings.index', $managementGroup))
            ->assertOk()
            ->assertSee(route('balance-bookings.store', $managementGroup), false);
    }

    public function test_the_vacancy_overview_hides_claim_actions_from_a_viewer(): void
    {
        $this->actingAs($this->viewer)->get(route('management-units.show', $this->records['managementUnit']))
            ->assertOk()
            ->assertDontSee('="'.route('settlement-claims.create', ['rental_unit_id' => $this->records['vacantUnit']->id]), false)
            ->assertDontSee('="'.route('rental-units.create', ['management_unit_id' => $this->records['managementUnit']->id]), false);
    }

    public function test_a_viewer_may_create_the_billing_statement_as_preview_pdf_and_zip(): void
    {
        $this->seed(BillingTemplateSeeder::class);
        $parameters = [$this->records['managementUnit'], $this->records['billingInterval']];

        $this->actingAs($this->viewer)->get(route('billing-statements.show', $parameters))->assertOk();
        $this->actingAs($this->viewer)->get(route('billing-statements.pdf', $parameters))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->viewer)->get(route('billing-statements.zip', $parameters))->assertOk();
    }

    public function test_a_viewer_may_export_a_backup_containing_the_viewer_group(): void
    {
        $response = $this->actingAs($this->viewer)->get(route('backup.export'))->assertOk();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $data = BackupJson::decode($zip);
        $zip->close();

        $this->assertContains('Gemeinsam', array_column($data['groups'], 'name'));
    }

    public function test_a_viewer_token_may_read_and_export_through_the_api(): void
    {
        Sanctum::actingAs($this->viewer, ['read', 'export']);

        $this->getJson(route('api.management-groups.show', $this->records['managementGroup']))->assertOk();
        $this->getJson(route('api.tenants.show', $this->records['tenant']))->assertOk();
        $this->getJson(route('api.reports.tax-overview', $this->records['managementGroup']))->assertOk();
        $this->get(route('api.backup.export'))->assertOk();
    }

    public function test_the_group_page_shows_the_roles_and_a_viewer_cannot_manage_members(): void
    {
        $this->actingAs($this->viewer)->get(route('groups.show', $this->sharedGroup))
            ->assertOk()
            ->assertSee('data-member-role="viewer"', false)
            ->assertSee(__('Nur Lesen'))
            ->assertDontSee('data-member-role-form', false);

        $this->actingAs($this->owner)->get(route('groups.show', $this->sharedGroup))
            ->assertOk()
            ->assertSee('data-member-role-form', false);
    }
}
