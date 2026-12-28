<?php

// KI-generiert

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\OnceInvoiceSync;
use App\Services\Payments\InvoicePayments;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bearbeiten einer Rechnung in der Oberfläche: dieselbe Logik wie PUT /api/invoices/{id}
 * (OnceInvoiceSync) – Kostenzeile und automatische Zahlung ziehen mit, sonst ein Hinweis.
 */
class InvoiceCostSyncWebTest extends TestCase
{
    use RefreshDatabase;

    private const BOOKING_DATE = '2025-03-10';

    private User $user;

    private ManagementGroup $managementGroup;

    private InvoiceIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $group = $this->user->groups()->first();
        $this->managementGroup = ManagementGroup::create(['description' => 'Haus', 'user_group_id' => $group->id]);
        $this->issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
    }

    /**
     * Einmalige Rechnung mit Kostenzeilen der gegebenen Beträge und automatischer Zahlung.
     *
     * @param  list<float>  $shares
     */
    private function invoice(array $shares): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->issuer->id, 'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id, 'invoice_date' => '2025-03-01',
            'booking_date' => self::BOOKING_DATE, 'amount' => array_sum($shares), 'periodicity' => Invoice::PERIODICITY_ONCE,
        ]);
        $categories = CostCategory::whereIn('name', ['Zinsen', 'Tilgung'])->pluck('id')->all();

        foreach ($shares as $i => $share) {
            $invoice->costs()->create([
                'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
                'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
                'cost_category_id' => $categories[$i], 'amount' => $share, 'period_date' => self::BOOKING_DATE,
            ]);
        }
        app(InvoicePayments::class)->recordAutomatic($invoice);

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function edit(Invoice $invoice, array $changes)
    {
        return $this->actingAs($this->user)->put(route('invoices.update', $invoice), [
            'invoice_issuer_id' => $this->issuer->id, 'invoice_date' => '2025-03-01',
            'booking_date' => self::BOOKING_DATE, 'amount' => (float) $invoice->amount, ...$changes,
        ]);
    }

    public function test_editing_the_amount_updates_cost_row_and_automatic_payment(): void
    {
        $invoice = $this->invoice([100.0]);

        $this->edit($invoice, ['amount' => 110, 'booking_date' => '2025-03-12'])
            ->assertRedirect(route('invoices.show', $invoice))
            ->assertSessionMissing(InvoiceController::COST_SYNC_FLASH);

        $cost = $invoice->costs()->sole();
        $payment = $invoice->payments()->sole();
        $this->assertSame([110.0, '2025-03-12'], [(float) $cost->amount, $cost->period_date->toDateString()]);
        $this->assertSame([110.0, '2025-03-12'], [(float) $payment->amount, $payment->payment_date->toDateString()]);
    }

    public function test_a_split_invoice_shows_a_hint_instead(): void
    {
        $invoice = $this->invoice([60.0, 40.0]);

        $this->edit($invoice, ['amount' => 110, 'disable_amount_cap' => 1])
            ->assertSessionHas(InvoiceController::COST_SYNC_FLASH, OnceInvoiceSync::MANUAL);

        $this->assertSame([60.0, 40.0], $invoice->costs()->orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all());
        $this->actingAs($this->user)->withSession([InvoiceController::COST_SYNC_FLASH => OnceInvoiceSync::MANUAL])
            ->get(route('invoices.show', $invoice))
            ->assertOk()->assertSee('data-cost-sync-manual', false);
    }

    public function test_the_hint_is_not_shown_without_reason(): void
    {
        $invoice = $this->invoice([100.0]);

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertOk()->assertDontSee('data-cost-sync-manual', false);
    }
}
