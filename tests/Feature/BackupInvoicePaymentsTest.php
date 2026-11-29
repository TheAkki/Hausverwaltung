<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupService;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup ab Version 4: Zahlungen stehen an der Rechnung ("payments") und kommen samt
 * Konto zurück; ältere Backups mit gebuchten Kostenzeilen ("booking_date", "accounts")
 * werden beim Import zu Zahlungen (Konzept.md "#### Zahlungen").
 */
class BackupInvoicePaymentsTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const DESCRIPTION = 'Rechnung mit Zahlungen';

    private User $user;

    private ManagementGroup $managementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01', 'is_default' => true]);
        $partner = $this->managementGroup->accounts()->create(['name' => 'Partner', 'start_date' => '2026-01-01']);

        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 36, 'invoice_date' => '2026-02-01',
            'periodicity' => 'once', 'description' => self::DESCRIPTION,
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2026-02-01', null, [
            new CostAllocation(12, CostCategory::where('name', 'Zinsen')->firstOrFail()),
            new CostAllocation(24, CostCategory::where('name', 'Tilgung')->firstOrFail()),
        ]);
        $invoice->payments()->create(['period_date' => '2026-02-01', 'payment_date' => '2026-02-13', 'amount' => 18, 'account_id' => $giro->id]);
        $invoice->payments()->create(['period_date' => '2026-02-01', 'payment_date' => '2026-02-14', 'amount' => 18, 'account_id' => $partner->id]);
    }

    /**
     * Exportiert, ändert die Verwaltungsgruppe in backup.json mit $change und importiert.
     */
    private function exportChangeAndImport(?callable $change = null): Invoice
    {
        $path = app(BackupService::class)->export($this->user->fresh());

        if ($change !== null) {
            $zip = new ZipArchive;
            $zip->open($path);
            $data = json_decode((string) $zip->getFromName('backup.json'), true);
            $data['groups'][0]['management_groups'][0] = $change($data['groups'][0]['management_groups'][0]);
            $zip->addFromString('backup.json', (string) json_encode($data));
            $zip->close();
        }

        try {
            app(BackupService::class)->import($this->user->fresh(), $path);
        } finally {
            unlink($path);
        }

        return Invoice::where('description', self::DESCRIPTION)->whereKeyNot(Invoice::min('id'))->sole();
    }

    /**
     * @return list<array{0: string, 1: float, 2: ?string}>
     */
    private function payments(Invoice $invoice): array
    {
        return $invoice->payments()->with('account')->get()
            ->map(fn ($payment) => [$payment->payment_date->toDateString(), (float) $payment->amount, $payment->account?->name])
            ->all();
    }

    // KI-generiert
    public function test_payments_survive_export_and_import_with_their_accounts(): void
    {
        $copy = $this->exportChangeAndImport();

        $this->assertSame([['2026-02-13', 18.0, 'Giro'], ['2026-02-14', 18.0, 'Partner']], $this->payments($copy));
        $this->assertNotSame($this->managementGroup->id, $copy->payments()->first()->account->management_group_id);
        $this->assertTrue($copy->fresh()->isFullyPaid());
    }

    // KI-generiert
    public function test_booked_cost_rows_of_an_older_backup_become_payments(): void
    {
        $copy = $this->exportChangeAndImport(function (array $managementGroup) {
            $accountRef = $managementGroup['accounts'][0]['ref'];
            foreach ($managementGroup['invoices'] as &$invoice) {
                unset($invoice['payments']);
            }
            // Wie Version 3: Zinsen gebucht vom Giro (Teilbetrag), Tilgung ohne Konto gebucht.
            $managementGroup['costs'][0] += ['booking_date' => '2026-02-20', 'accounts' => [['ref' => $accountRef, 'amount' => 10]]];
            $managementGroup['costs'][1] += ['booking_date' => '2026-02-21'];

            return $managementGroup;
        });

        $this->assertSame([['2026-02-20', 10.0, 'Giro'], ['2026-02-20', 2.0, null], ['2026-02-21', 24.0, null]], $this->payments($copy));
        $this->assertTrue($copy->fresh()->isFullyPaid());
    }

    // KI-generiert
    public function test_an_older_unbooked_cost_row_or_one_without_invoice_creates_no_payment(): void
    {
        $copy = $this->exportChangeAndImport(function (array $managementGroup) {
            foreach ($managementGroup['invoices'] as &$invoice) {
                unset($invoice['payments']);
            }
            $managementGroup['costs'][1]['invoice_ref'] = null;
            $managementGroup['costs'][1]['booking_date'] = '2026-02-21';

            return $managementGroup;
        });

        $this->assertSame([], $this->payments($copy));
    }
}
