<?php

// KI-generiert

namespace Tests\Unit\InvoiceSeries;

use App\Models\BillingInterval;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceBookingRecorder;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\PaymentInput;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Database\Eloquent\Model;

/**
 * Gemeinsame Testdaten: eine Verwaltungsgruppe ohne automatisch angelegte Intervalle,
 * zwei Kategorien und ein Rechnungssteller.
 */
trait BuildsInvoiceFixtures
{
    private ManagementGroup $managementGroup;

    private CostCategory $interest;

    private CostCategory $repayment;

    private InvoiceIssuer $issuer;

    private function buildFixtures(): void
    {
        $this->seed(CostCategorySeeder::class);
        $user = User::factory()->create();
        $this->managementGroup = ManagementGroup::create(['description' => 'VG', 'user_group_id' => $user->groups()->first()->id]);
        $this->managementGroup->billingIntervals()->delete();
        $this->interest = CostCategory::where('name', 'Zinsen')->firstOrFail();
        $this->repayment = CostCategory::where('name', 'Tilgung')->firstOrFail();
        $this->issuer = InvoiceIssuer::create(['name' => 'Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::create([
            'invoice_issuer_id' => $this->issuer->id,
            'amount' => 100,
            'invoice_date' => '2026-01-01',
            'periodicity' => Invoice::PERIODICITY_MONTHLY,
            'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id,
            ...$attributes,
        ]);
    }

    /**
     * KI-generiert: Eine Abbuchung wie Seeder und API – Aufteilung des Termins setzen
     * (InvoiceBookingRecorder) und ihn mit der Summe bezahlen (InvoicePayments).
     *
     * @param  list<CostAllocation>  $allocations
     */
    private function book(Invoice $invoice, Model $costable, string $anchor, string $date, array $allocations): string
    {
        [$term] = app(InvoiceBookingRecorder::class)->record($invoice, $costable, $anchor, $date, $allocations);
        $amount = array_sum(array_map(fn (CostAllocation $allocation) => $allocation->amount, $allocations));
        app(InvoicePayments::class)->record($invoice, [new PaymentInput($date, $amount, periodDate: $term)], checkAmount: false);

        return $term;
    }

    private function interval(string $start, string $end): BillingInterval
    {
        return $this->managementGroup->billingIntervals()->create(['start_date' => $start, 'end_date' => $end]);
    }
}
