<?php

// KI-generiert

namespace Tests\Feature\Payments;

use App\Models\Account;
use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\FinancialOverviewService;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceBookingRecorder;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\OpenPaymentFinder;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\InvoiceTerms;
use App\Services\Payments\PaymentInput;
use App\Services\Payments\PaymentShares;
use App\Services\Reports\TaxOverview;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Zahlungen über Jahresgrenzen (Konzept.md "#### Zahlungen"): Die Zuordnung (Termin,
 * Abrechnungsintervall, Kategorie) bleibt im Jahr der Leistung, die Zahlung zählt im
 * Jahr ihres Zahlungsdatums – in Steuerübersicht, gebuchten Ausgaben und Kontenbuch.
 */
class PaymentsAcrossYearsTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private Account $giro;

    private Account $partner;

    private BillingInterval $interval2021;

    private BillingInterval $interval2022;

    private CostCategory $insurance;

    private CostCategory $caretaker;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2022-06-30');
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->managementGroup->billingIntervals()->delete();
        $this->interval2021 = $this->managementGroup->billingIntervals()->create(['start_date' => '2021-01-01', 'end_date' => '2021-12-31']);
        $this->interval2022 = $this->managementGroup->billingIntervals()->create(['start_date' => '2022-01-01', 'end_date' => '2022-12-31']);
        $this->giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2021-01-01', 'is_default' => true]);
        $this->partner = $this->managementGroup->accounts()->create(['name' => 'Partner', 'start_date' => '2021-01-01']);
        $this->insurance = CostCategory::where('name', 'Sach- und Haftpflichtversicherung')->firstOrFail();
        $this->caretaker = CostCategory::where('name', 'Hauswart')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Rechnung vom $date, aufgeteilt 100 € Versicherung + 200 € Hauswart (300 €).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(string $date, string $periodicity = 'once', ?string $end = null, array $attributes = []): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 300, 'invoice_date' => $date,
            'periodicity' => $periodicity, 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
            ...$attributes,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, $date, $end, [
            new CostAllocation(100, $this->insurance), new CostAllocation(200, $this->caretaker),
        ]);

        return $invoice->fresh();
    }

    /**
     * @param  list<PaymentInput>  $payments
     */
    private function pay(Invoice $invoice, array $payments): void
    {
        app(InvoicePayments::class)->record($invoice, $payments);
    }

    /**
     * Steuerübersicht: Werbungskosten je Kategorie im Jahr.
     *
     * @return array<string, float>
     */
    private function taxExpenses(int $year): array
    {
        $expenses = app(TaxOverview::class)->for($this->managementGroup->fresh(), $year)['expenses'];

        return collect($expenses['categories'])->mapWithKeys(fn (array $category) => [$category['name'] => round($category['total'], 2)])->all();
    }

    /**
     * Gebuchte Ausgaben (Zahlungsmonat) und Prognose (Periode) je Monat eines Jahres.
     *
     * @return array{booked: array<int, float>, forecast: array<int, float>}
     */
    private function monthly(int $year): array
    {
        $costs = $this->managementGroup->costs()->with('costCategory', 'billingInterval', 'invoice.invoiceIssuer', 'invoice.invoiceIssuerAccount')->get();
        $overview = new FinancialOverviewService;

        return [
            'booked' => array_filter($overview->expensesByCategory(app(PaymentShares::class)->paidRows($costs), $year, PaymentShares::PAID_ON)['totals']),
            'forecast' => array_filter($overview->expensesByCategory($costs, $year)['totals']),
        ];
    }

    /**
     * Kontobewegungen je Monat eines Jahres.
     *
     * @return array<string, array<int, float>>
     */
    private function accountMonths(int $year): array
    {
        $rows = (new FinancialOverviewService)->accountBalances($this->managementGroup->fresh(), $year)['rows'];

        return collect($rows)->mapWithKeys(fn (array $row) => [$row['account']->name => array_filter($row['months'])])->all();
    }

    // KI-generiert
    public function test_a_december_invoice_paid_in_january_counts_in_the_year_of_payment(): void
    {
        $invoice = $this->invoice('2021-12-15');
        $this->pay($invoice, [new PaymentInput('2022-01-10', 300)]);

        // Zuordnung bleibt im Dezember 2021 bzw. im Abrechnungsintervall 2021 ...
        $this->assertSame([$this->interval2021->id], Cost::distinct()->pluck('billing_interval_id')->all());
        $this->assertSame(['forecast' => [12 => 300.0], 'booked' => []], [...array_reverse($this->monthly(2021))]);

        // ... gezahlt und steuerlich abgeflossen ist im Januar 2022.
        $this->assertSame([], $this->taxExpenses(2021));
        $this->assertSame(['Hauswart' => 200.0, 'Sach- und Haftpflichtversicherung' => 100.0], $this->taxExpenses(2022));
        $this->assertSame([1 => 300.0], $this->monthly(2022)['booked']);
        $this->assertSame(['Giro' => [1 => -300.0], 'Partner' => []], $this->accountMonths(2022));
        $this->assertSame(['Giro' => [], 'Partner' => []], $this->accountMonths(2021));
        $this->assertTrue($invoice->fresh()->isFullyPaid());
    }

    // KI-generiert
    public function test_a_payment_split_over_new_year_is_apportioned_to_both_years_and_both_accounts(): void
    {
        $invoice = $this->invoice('2021-12-01');
        $this->pay($invoice, [new PaymentInput('2021-12-28', 120, $this->partner), new PaymentInput('2022-01-04', 180)]);

        // Je Zahlung im Verhältnis 1 : 2 (Versicherung : Hauswart) umgelegt.
        $this->assertSame(['Hauswart' => 80.0, 'Sach- und Haftpflichtversicherung' => 40.0], $this->taxExpenses(2021));
        $this->assertSame(['Hauswart' => 120.0, 'Sach- und Haftpflichtversicherung' => 60.0], $this->taxExpenses(2022));
        $this->assertSame([12 => 120.0], $this->monthly(2021)['booked']);
        $this->assertSame([1 => 180.0], $this->monthly(2022)['booked']);
        $this->assertSame(['Giro' => [], 'Partner' => [12 => -120.0]], $this->accountMonths(2021));
        $this->assertSame(['Giro' => [1 => -180.0], 'Partner' => []], $this->accountMonths(2022));
    }

    // KI-generiert
    public function test_a_partly_paid_december_invoice_stays_open_into_the_new_year(): void
    {
        $invoice = $this->invoice('2021-12-01');
        $this->pay($invoice, [new PaymentInput('2021-12-20', 100)]);

        $this->assertSame([InvoiceTerms::SINGLE_TERM => 200.0], InvoiceTerms::openByTerm($invoice->load('costs', 'payments')));
        $this->assertContains($invoice->id, Invoice::unsettled()->pluck('id')->all());
        $open = app(OpenPaymentFinder::class)->costs($this->user);
        $this->assertEqualsWithDelta(200.0, $open->sum(OpenPaymentFinder::OPEN_AMOUNT), 0.001);
        $this->assertSame([66.67, 133.33], $open->map(fn (Cost $cost) => $cost->{OpenPaymentFinder::OPEN_AMOUNT})->all());

        $this->pay($invoice, [new PaymentInput('2022-02-01', 200)]);
        $this->assertNotContains($invoice->id, Invoice::unsettled()->pluck('id')->all());
        $this->assertCount(0, app(OpenPaymentFinder::class)->costs($this->user));
    }

    // KI-generiert
    public function test_a_monthly_december_term_paid_in_january_keeps_its_interval_when_named_explicitly(): void
    {
        $invoice = $this->invoice('2021-11-15', 'monthly', '2022-02-15');
        $invoice->update(['disable_amount_cap' => false]);

        // Ohne Termin: die Zahlung vom 3.1. gehört zum nächstgelegenen offenen (15.1.).
        $this->pay($invoice, [new PaymentInput('2022-01-03', 300)]);
        // Mit Termin: der Dezember-Termin, obwohl erst im neuen Jahr bezahlt.
        $this->pay($invoice, [new PaymentInput('2022-01-05', 300, periodDate: '2021-12-15')]);

        $this->assertSame(
            [['2022-01-15', '2022-01-03'], ['2021-12-15', '2022-01-05']],
            $invoice->payments()->orderBy('id')->get()->map(fn ($payment) => [$payment->period_date->toDateString(), $payment->payment_date->toDateString()])->all(),
        );
        $open = array_keys(InvoiceTerms::openByTerm($invoice->fresh()->load('costs', 'payments')));
        $this->assertSame(['2021-11-15', '2022-02-15'], $open);

        // Befristet: alle Termine im Intervall, in dem die Wiederholung begann (2021).
        $this->assertSame([$this->interval2021->id], Cost::distinct()->pluck('billing_interval_id')->all());
        // Zahlung im Januar 2022 für den Termin aus 2021: Steuer 2022, nicht 2021.
        $this->assertSame([], $this->taxExpenses(2021));
        $this->assertSame(['Hauswart' => 400.0, 'Sach- und Haftpflichtversicherung' => 200.0], $this->taxExpenses(2022));
    }

    // KI-generiert
    public function test_an_unbounded_monthly_invoice_puts_each_term_into_the_interval_of_its_own_year(): void
    {
        $invoice = $this->invoice('2021-11-01', 'monthly');
        $this->pay($invoice, [new PaymentInput('2021-12-30', 300), new PaymentInput('2022-01-31', 300)]);

        $this->assertSame(['2022-01-01', '2022-02-01'], $invoice->payments()->get()->map(fn ($payment) => $payment->period_date->toDateString())->all());
        $january = Cost::whereDate('period_date', '2022-01-01')->get();
        $this->assertSame([$this->interval2022->id], $january->pluck('billing_interval_id')->unique()->values()->all());
        $this->assertSame([12 => 300.0], $this->monthly(2021)['booked']);
        $this->assertSame([1 => 300.0], $this->monthly(2022)['booked']);
        $this->assertSame(['2021-11-01', '2021-12-01'], array_slice(array_keys(InvoiceTerms::openByTerm($invoice->fresh()->load('costs', 'payments'))), 0, 2));
    }

    // KI-generiert
    public function test_a_yearly_term_on_new_years_eve_paid_on_new_years_day(): void
    {
        $invoice = $this->invoice('2020-12-31', 'yearly', '2022-12-31');
        $anchor = InvoiceBookingRecorder::anchorOf($invoice);
        $recorder = app(InvoiceBookingRecorder::class);

        // Die Abbuchung vom 1.1.2022 liegt einen Tag nach dem Termin 31.12.2021.
        [$term] = $recorder->record($invoice, $this->managementGroup, $anchor, '2022-01-01', [
            new CostAllocation(110, $this->insurance), new CostAllocation(190, $this->caretaker),
        ]);
        $this->pay($invoice, [new PaymentInput('2022-01-01', 300, periodDate: $term)]);

        $this->assertSame('2021-12-31', $term);
        $this->assertSame(['Hauswart' => 190.0, 'Sach- und Haftpflichtversicherung' => 110.0], $this->taxExpenses(2022));
        $this->assertSame([], $this->taxExpenses(2021));
        $this->assertSame([110.0, 190.0], Cost::whereDate('period_date', '2021-12-31')->orderBy('id')->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
    }

    // KI-generiert
    public function test_a_credit_note_refunded_after_new_year_reduces_the_next_years_expenses(): void
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => -90, 'invoice_date' => '2021-12-20',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2021-12-20', null, [
            new CostAllocation(-30, $this->insurance), new CostAllocation(-60, $this->caretaker),
        ]);
        $this->pay($invoice, [new PaymentInput('2021-12-30', -30), new PaymentInput('2022-01-12', -60)]);

        $this->assertSame(['Hauswart' => -20.0, 'Sach- und Haftpflichtversicherung' => -10.0], $this->taxExpenses(2021));
        $this->assertSame(['Hauswart' => -40.0, 'Sach- und Haftpflichtversicherung' => -20.0], $this->taxExpenses(2022));
        $this->assertSame(['Giro' => [1 => 60.0], 'Partner' => []], $this->accountMonths(2022));
        $this->assertTrue($invoice->fresh()->isFullyPaid());
    }

    // KI-generiert
    public function test_moving_a_payment_into_the_next_year_moves_it_in_every_report(): void
    {
        $invoice = $this->invoice('2021-12-15');
        $payment = app(InvoicePayments::class)->record($invoice, [new PaymentInput('2021-12-31', 300)])->sole();
        $this->assertSame(['Hauswart' => 200.0, 'Sach- und Haftpflichtversicherung' => 100.0], $this->taxExpenses(2021));

        app(InvoicePayments::class)->update($payment, new PaymentInput('2022-01-01', 300));

        $this->assertSame([], $this->taxExpenses(2021));
        $this->assertSame(['Hauswart' => 200.0, 'Sach- und Haftpflichtversicherung' => 100.0], $this->taxExpenses(2022));
        $this->assertSame(['Giro' => [], 'Partner' => []], $this->accountMonths(2021));
        $this->assertSame(['Giro' => [1 => -300.0], 'Partner' => []], $this->accountMonths(2022));
    }

    // KI-generiert
    public function test_the_billing_statement_lists_a_2021_cost_paid_in_2022_under_the_2021_interval(): void
    {
        $unit = $this->managementGroup->managementUnits()->create(['street' => 'Weg 1', 'postal_code' => '1', 'city' => 'Ort']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 300, 'invoice_date' => '2021-12-15', 'description' => 'Hauswart Dezember',
            'periodicity' => 'once', 'costable_type' => $unit->getMorphClass(), 'costable_id' => $unit->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $unit, '2021-12-15', null, [new CostAllocation(300, $this->caretaker)]);
        $this->pay($invoice, [new PaymentInput('2021-12-30', 100), new PaymentInput('2022-01-15', 200)]);

        $rows = app(PaymentShares::class)->paidRows($unit->costs()->where('billing_interval_id', $this->interval2021->id)->get());

        $this->assertSame(
            [['2021-12-30', 100.0], ['2022-01-15', 200.0]],
            $rows->map(fn (Cost $row) => [$row->getAttribute(PaymentShares::PAID_ON)->toDateString(), (float) $row->amount])->all(),
        );
        $this->assertSame(0, $unit->costs()->where('billing_interval_id', $this->interval2022->id)->count());
    }

    // KI-generiert
    public function test_a_booking_next_to_paid_terms_goes_to_the_nearest_free_term_even_across_the_year(): void
    {
        $invoice = $this->invoice('2021-11-15', 'monthly', '2022-01-15', ['disable_amount_cap' => true]);
        foreach (['2021-11-15', '2021-12-15', '2022-01-15'] as $term) {
            $this->pay($invoice, [new PaymentInput($term, 300, periodDate: $term)]);
        }

        // Dezember, November und Januar sind bezahlt; frei ist der Termin davor (Oktober,
        // noch ohne Zeile) – näher als der nach dem Ende (Februar).
        $this->assertSame('2021-10-15', app(InvoiceBookingRecorder::class)->termFor($invoice->fresh(), '2021-11-15', '2021-12-14'));
        $this->assertSame('2022-02-15', app(InvoiceBookingRecorder::class)->termFor($invoice->fresh(), '2021-11-15', '2022-01-20'));
    }

    // KI-generiert
    public function test_when_every_candidate_term_is_paid_the_nearest_term_is_used(): void
    {
        $invoice = $this->invoice('2021-09-15', 'monthly', '2022-03-15', ['disable_amount_cap' => true]);
        foreach (['2021-09-15', '2021-10-15', '2021-11-15', '2021-12-15', '2022-01-15', '2022-02-15', '2022-03-15'] as $term) {
            $this->pay($invoice, [new PaymentInput($term, 300, periodDate: $term)]);
        }

        $this->assertSame('2021-12-15', app(InvoiceBookingRecorder::class)->termFor($invoice->fresh(), '2021-09-15', '2021-12-14'));
    }
}
