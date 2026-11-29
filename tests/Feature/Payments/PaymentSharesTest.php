<?php

// KI-generiert

namespace Tests\Feature\Payments;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\PaymentInput;
use App\Services\Payments\PaymentShares;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * PaymentShares: Zahlungen im Verhältnis der Kostenzeilen ihres Termins auf die
 * Kategorien umlegen – für Steuerübersicht, gebuchte Ausgaben und Buchungsübersicht.
 */
class PaymentSharesTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
    }

    /**
     * @param  list<array{0: string, 1: float}>  $allocations  Kategorie, Betrag
     */
    private function invoice(array $allocations, string $periodicity = 'once', ?string $end = null): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => array_sum(array_column($allocations, 1)),
            'invoice_date' => '2020-09-01', 'periodicity' => $periodicity,
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2020-09-01', $end, array_map(
            fn (array $allocation) => new CostAllocation($allocation[1], CostCategory::where('name', $allocation[0])->firstOrFail()),
            $allocations,
        ));

        return $invoice;
    }

    /**
     * @return list<array{0: string, 1: float, 2: string}>
     */
    private function shares(Invoice $invoice): array
    {
        return app(PaymentShares::class)->paidRows($invoice->costs()->with('costCategory')->get())
            ->map(fn (Cost $row) => [$row->costCategory->name, (float) $row->amount, $row->getAttribute(PaymentShares::PAID_ON)->toDateString()])
            ->all();
    }

    // KI-generiert
    public function test_each_payment_is_split_in_the_ratio_of_the_cost_rows_of_its_term(): void
    {
        $invoice = $this->invoice([['Sach- und Haftpflichtversicherung', 12], ['Zinsen', 24]]);
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2020-09-13', 18), new PaymentInput('2020-09-14', 18)]);

        $this->assertSame([
            ['Sach- und Haftpflichtversicherung', 6.0, '2020-09-13'],
            ['Zinsen', 12.0, '2020-09-13'],
            ['Sach- und Haftpflichtversicherung', 6.0, '2020-09-14'],
            ['Zinsen', 12.0, '2020-09-14'],
        ], $this->shares($invoice));
    }

    // KI-generiert
    public function test_rounding_remainders_go_to_the_last_row_and_shares_add_up(): void
    {
        $invoice = $this->invoice([['Sach- und Haftpflichtversicherung', 10], ['Zinsen', 10], ['Hauswart', 10]]);
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2020-09-13', 10)]);

        $shares = $this->shares($invoice);
        $this->assertSame([3.33, 3.33, 3.34], array_column($shares, 1));
        $this->assertEqualsWithDelta(10.0, array_sum(array_column($shares, 1)), 0.0001);
    }

    // KI-generiert
    public function test_only_requested_rows_and_paid_terms_are_returned(): void
    {
        $invoice = $this->invoice([['Zinsen', 50]], 'monthly', '2020-11-01');
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2020-10-02', 50)]);

        $october = $invoice->costs()->whereDate('period_date', '2020-10-01')->get();
        $this->assertCount(1, app(PaymentShares::class)->paidRows($october));
        $this->assertSame([['Zinsen', 50.0, '2020-10-02']], $this->shares($invoice));
        $this->assertCount(0, app(PaymentShares::class)->paidRows($invoice->costs()->whereDate('period_date', '2020-09-01')->get()));
    }

    // KI-generiert
    public function test_rows_without_invoice_or_a_term_of_zero_have_no_shares(): void
    {
        $this->assertCount(0, app(PaymentShares::class)->paidRows(collect()));

        $invoice = $this->invoice([['Zinsen', 50]]);
        $invoice->costs()->update(['amount' => 0]);
        $invoice->payments()->create(['period_date' => '2020-09-01', 'payment_date' => '2020-09-02', 'amount' => 5]);

        $this->assertSame([], $this->shares($invoice));
    }

    // KI-generiert
    public function test_a_payment_year_keeps_only_the_shares_of_payments_in_that_year(): void
    {
        $invoice = $this->invoice([['Sach- und Haftpflichtversicherung', 12], ['Zinsen', 24]]);
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2020-12-30', 18), new PaymentInput('2021-01-04', 18)]);
        $costs = $invoice->costs()->with('costCategory')->get();

        $all = app(PaymentShares::class)->paidRows($costs);
        $only2021 = app(PaymentShares::class)->paidRows($costs, 2021);

        $this->assertCount(4, $all);
        $this->assertSame(['2021-01-04', '2021-01-04'], $only2021->map(fn (Cost $row) => $row->getAttribute(PaymentShares::PAID_ON)->toDateString())->all());
        // Dieselben Anteile wie ohne Filter – der Filter lässt nur Zahlungen weg.
        $this->assertSame(
            $all->filter(fn (Cost $row) => $row->getAttribute(PaymentShares::PAID_ON)->year === 2021)->map(fn (Cost $row) => (float) $row->amount)->values()->all(),
            $only2021->map(fn (Cost $row) => (float) $row->amount)->all(),
        );
        $this->assertCount(0, app(PaymentShares::class)->paidRows($costs, 2019));
    }

    // KI-generiert
    public function test_invoices_already_loaded_with_costs_and_payments_are_not_queried_again(): void
    {
        $invoice = $this->invoice([['Zinsen', 50]]);
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2020-09-13', 50)]);
        $costs = $invoice->costs()->with('costCategory', 'invoice.costs', 'invoice.payments')->get();

        $invoiceQueries = $this->countQueriesOn('invoices', fn () => $this->assertCount(1, app(PaymentShares::class)->paidRows($costs)));

        $this->assertSame(0, $invoiceQueries);
    }

    // KI-generiert
    public function test_invoices_loaded_without_their_payments_are_loaded_once(): void
    {
        $first = $this->invoice([['Zinsen', 50]]);
        $second = $this->invoice([['Zinsen', 30]]);
        app(InvoicePayments::class)->record($first, [new PaymentInput('2020-09-13', 50)]);
        app(InvoicePayments::class)->record($second, [new PaymentInput('2020-09-14', 30)]);
        // Nur die erste Rechnung mit Zeilen und Zahlungen, die zweite nur mit Zeilen geladen.
        $costs = Cost::with('costCategory', 'invoice.costs', 'invoice.payments')->where('invoice_id', $first->id)->get()
            ->concat(Cost::with('costCategory', 'invoice.costs')->where('invoice_id', $second->id)->get());

        $rows = null;
        $invoiceQueries = $this->countQueriesOn('invoices', function () use ($costs, &$rows) {
            $rows = app(PaymentShares::class)->paidRows($costs);
        });

        $this->assertSame(1, $invoiceQueries);
        $this->assertEqualsCanonicalizing([50.0, 30.0], $rows->map(fn (Cost $row) => (float) $row->amount)->all());
    }

    // KI-generiert
    public function test_the_shares_are_unsaved_copies_that_leave_the_cost_rows_untouched(): void
    {
        $invoice = $this->invoice([['Zinsen', 50]]);
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2020-09-13', 20)]);
        $cost = $invoice->costs()->with('costCategory')->sole();

        $share = app(PaymentShares::class)->paidRows(collect([$cost]))->sole();

        $this->assertNotSame($cost, $share);
        $this->assertFalse($share->exists);
        $this->assertSame($cost->id, $share->id);
        $this->assertSame(20.0, (float) $share->amount);
        $this->assertSame(50.0, (float) $cost->amount);
        $this->assertFalse($cost->isDirty());
        $this->assertTrue($share->relationLoaded('costCategory'));
        $this->assertNull($cost->getAttribute(PaymentShares::PAID_ON));
    }

    /**
     * Anzahl der Abfragen auf eine Tabelle während $callback.
     */
    private function countQueriesOn(string $table, callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "'.$table.'"'))->count();
        DB::disableQueryLog();

        return $count;
    }
}
