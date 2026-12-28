<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\OnceInvoiceSync;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * PUT /invoices/{id}: Ändert sich Betrag oder Termin einer einmaligen Rechnung, ziehen
 * ihre einzige Kostenzeile und die automatische Zahlung mit (OnceInvoiceSync). Bei
 * Aufteilung oder eigenen Zahlungen bleibt alles unverändert und die Antwort meldet
 * "manual".
 */
class InvoiceCostSyncApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const START = '2024-01-01';

    private const INVOICE_DATE = '2025-03-01';

    private const BOOKING_DATE = '2025-03-10';

    private const AMOUNT = 100.0;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $category;

    private Account $giro;

    private Account $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
        $this->giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => self::START, 'is_default' => true]);
        $this->partner = $this->managementGroup->accounts()->create(['name' => 'Partner', 'start_date' => self::START]);
    }

    /**
     * Einmalige Rechnung über 100 € mit einer Kategorie, gebucht am 10.3.2025.
     *
     * @param  array<string, mixed>  $overrides
     * @param  list<array<string, mixed>>|null  $allocations
     */
    private function invoice(array $overrides = [], ?array $allocations = null): Invoice
    {
        $id = $this->postJson(route('api.invoices.store'), [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'invoice_number' => 'R-1',
            'invoice_date' => self::INVOICE_DATE,
            'booking_date' => self::BOOKING_DATE,
            'periodicity' => 'once',
            'amount' => self::AMOUNT,
            'costable' => "management_group:{$this->managementGroup->id}",
            'allocations' => $allocations ?? [['cost_category_id' => $this->category->id, 'amount' => null]],
            ...$overrides,
        ])->assertCreated()->json('id');

        return Invoice::findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function change(Invoice $invoice, array $changes): TestResponse
    {
        return $this->putJson(route('api.invoices.update', $invoice), [
            'invoice_issuer_id' => $invoice->invoice_issuer_id,
            'amount' => (float) $invoice->amount,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            ...$changes,
        ])->assertOk();
    }

    /**
     * @return list<array{0: float, 1: string}>
     */
    private function costs(Invoice $invoice): array
    {
        return $invoice->costs()->orderBy('id')->get()
            ->map(fn ($cost) => [round((float) $cost->amount, 2), $cost->period_date->toDateString()])->all();
    }

    /**
     * @return list<array{0: float, 1: string, 2: string, 3: ?string}>
     */
    private function payments(Invoice $invoice): array
    {
        return $invoice->payments()->with('account')->orderBy('id')->get()
            ->map(fn (InvoicePayment $payment) => [
                round((float) $payment->amount, 2), $payment->payment_date->toDateString(),
                $payment->period_date->toDateString(), $payment->account?->name,
            ])->all();
    }

    public function test_amount_and_booking_date_carry_over_to_the_cost_row_and_the_automatic_payment(): void
    {
        $invoice = $this->invoice();

        $this->change($invoice, ['amount' => 110, 'booking_date' => '2025-03-12'])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::SYNCED);

        $this->assertSame([[110.0, '2025-03-12']], $this->costs($invoice));
        $this->assertSame([[110.0, '2025-03-12', '2025-03-12', 'Giro']], $this->payments($invoice));
        $this->assertTrue($invoice->fresh()->isSettled());
    }

    public function test_the_payment_keeps_its_account(): void
    {
        $invoice = $this->invoice(['account_id' => $this->partner->id]);

        $this->change($invoice, ['amount' => 120]);

        $this->assertSame([[120.0, self::BOOKING_DATE, self::BOOKING_DATE, 'Partner']], $this->payments($invoice));
    }

    public function test_only_a_new_invoice_date_leaves_cost_and_payment_untouched_when_there_is_a_booking_date(): void
    {
        $invoice = $this->invoice();

        $this->change($invoice, ['invoice_date' => '2024-11-30', 'booking_date' => self::BOOKING_DATE])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::UNCHANGED);

        $this->assertSame('2024-11-30', $invoice->fresh()->invoice_date->toDateString());
        $this->assertSame([[self::AMOUNT, self::BOOKING_DATE]], $this->costs($invoice));
        $this->assertSame([[self::AMOUNT, self::BOOKING_DATE, self::BOOKING_DATE, 'Giro']], $this->payments($invoice));
    }

    public function test_without_booking_date_the_invoice_date_is_the_term(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);
        $this->assertSame([], $this->payments($invoice), 'Voraussetzung: ohne Buchungsdatum keine Zahlung');

        $this->change($invoice, ['invoice_date' => '2025-04-02'])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::SYNCED);

        $this->assertSame([[self::AMOUNT, '2025-04-02']], $this->costs($invoice));
        $this->assertSame([], $this->payments($invoice));
    }

    public function test_a_booking_date_set_for_the_first_time_creates_the_automatic_payment_on_the_default_account(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);

        $this->change($invoice, ['booking_date' => '2025-03-20'])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::SYNCED);

        $this->assertSame([[self::AMOUNT, '2025-03-20']], $this->costs($invoice));
        $this->assertSame([[self::AMOUNT, '2025-03-20', '2025-03-20', 'Giro']], $this->payments($invoice));
    }

    public function test_a_removed_booking_date_removes_the_automatic_payment(): void
    {
        $invoice = $this->invoice();

        $this->change($invoice, ['booking_date' => null])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::SYNCED);

        $this->assertSame([[self::AMOUNT, self::INVOICE_DATE]], $this->costs($invoice));
        $this->assertSame([], $this->payments($invoice));
    }

    public function test_the_billing_interval_follows_the_term_into_another_year(): void
    {
        $invoice = $this->invoice();
        $old = $invoice->costs()->sole()->billing_interval_id;

        $this->change($invoice, ['booking_date' => '2026-01-05']);

        $cost = $invoice->costs()->sole();
        $this->assertNotSame($old, $cost->billing_interval_id);
        $this->assertSame('2026-01-01', $cost->billingInterval->start_date->toDateString());
    }

    public function test_a_pinned_billing_interval_stays(): void
    {
        $pinned = $this->managementGroup->billingIntervals()->create(['start_date' => '2023-01-01', 'end_date' => '2023-12-31']);
        $invoice = $this->invoice(['billing_interval_id' => $pinned->id]);
        $this->assertSame($pinned->id, $invoice->costs()->sole()->billing_interval_id, 'Voraussetzung: angeheftet');

        $this->change($invoice, ['booking_date' => '2026-01-05']);

        $this->assertSame($pinned->id, $invoice->costs()->sole()->billing_interval_id);
        $this->assertSame([[self::AMOUNT, '2026-01-05']], $this->costs($invoice));
    }

    public function test_several_cost_rows_are_left_alone_and_reported(): void
    {
        $invoice = $this->invoice(allocations: [
            ['cost_category_id' => $this->category->id, 'amount' => 60],
            ['cost_category_id' => CostCategory::where('name', 'Tilgung')->value('id'), 'amount' => 40],
        ]);

        $this->change($invoice, ['amount' => 110, 'disable_amount_cap' => true])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::MANUAL);

        $this->assertSame([[60.0, self::BOOKING_DATE], [40.0, self::BOOKING_DATE]], $this->costs($invoice));
        $this->assertSame([[self::AMOUNT, self::BOOKING_DATE, self::BOOKING_DATE, 'Giro']], $this->payments($invoice));
    }

    public function test_own_payments_are_left_alone_and_reported(): void
    {
        $invoice = $this->invoice();
        $this->postJson(route('api.invoices.bookings.store', $invoice), ['bookings' => [
            ['booking_date' => '2025-03-10', 'amount' => 50], ['booking_date' => '2025-04-10', 'amount' => 50],
        ]])->assertOk();

        $this->change($invoice, ['amount' => 110, 'disable_amount_cap' => true])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::MANUAL);

        $this->assertSame([[self::AMOUNT, self::BOOKING_DATE]], $this->costs($invoice));
        $this->assertCount(2, $this->payments($invoice));
    }

    public function test_a_cost_row_changed_by_hand_is_left_alone(): void
    {
        $invoice = $this->invoice();
        $invoice->costs()->sole()->update(['amount' => 90]);

        $this->change($invoice, ['amount' => 110])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::MANUAL);

        $this->assertSame([[90.0, self::BOOKING_DATE]], $this->costs($invoice));
    }

    public function test_a_recurring_invoice_is_not_touched(): void
    {
        $invoice = $this->invoice(['periodicity' => 'monthly', 'booking_date' => null,
            'recurrence_start' => '2025-01-01', 'recurrence_end' => '2025-03-31']);
        $before = $this->costs($invoice);

        $this->change($invoice, ['amount' => 110, 'disable_amount_cap' => true])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::UNCHANGED);

        $this->assertSame($before, $this->costs($invoice));
    }

    public function test_an_unchanged_update_reports_unchanged(): void
    {
        $invoice = $this->invoice();

        $this->change($invoice, ['description' => 'Neu', 'booking_date' => self::BOOKING_DATE])
            ->assertJsonPath(OnceInvoiceSync::RESPONSE_FIELD, OnceInvoiceSync::UNCHANGED)
            ->assertJsonPath('description', 'Neu')
            ->assertJsonCount(1, 'costs');
    }
}
