<?php

// KI-generiert

namespace Tests\Feature\Payments;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\Payments\InvoiceTerms;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Die SQL-Gegenstücke von InvoiceTerms (whereHasOpenTerm(), whereHasUnassignedPayment())
 * summieren je Rechnung und Termin einmal gruppiert. Sie müssen dieselben Rechnungen
 * finden wie die PHP-Regeln (openByTerm(), unassignedPayments()) – auch bei Gutschriften,
 * Überzahlung und Zahlungen mit abweichendem Termin.
 */
class InvoiceTermsSqlTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    /** @var list<CostCategory> eine Kategorie je Kostenzeile einer Rechnung */
    private array $categories;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->categories = CostCategory::whereIn('name', ['Zinsen', 'Hauswart'])->orderBy('name')->get()->all();
    }

    /**
     * @param  list<float>  $amounts  Kostenzeilen je Termin (höchstens zwei)
     */
    private function invoice(array $amounts, string $periodicity = 'once', ?string $end = null, string $date = '2020-09-01'): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => array_sum($amounts),
            'invoice_date' => $date, 'periodicity' => $periodicity,
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, $date, $end, array_map(
            fn (float $amount, int $index) => new CostAllocation($amount, $this->categories[$index]),
            $amounts,
            array_keys($amounts),
        ));

        return $invoice->fresh();
    }

    private function pay(Invoice $invoice, string $term, float $amount): void
    {
        InvoicePayment::create(['invoice_id' => $invoice->id, 'period_date' => $term, 'payment_date' => $term, 'amount' => $amount]);
    }

    /**
     * @return list<int>
     */
    private function openBySql(): array
    {
        return InvoiceTerms::whereHasOpenTerm(Invoice::query())->orderBy('id')->pluck('id')->all();
    }

    /**
     * @return list<int>
     */
    private function openByPhp(): array
    {
        return Invoice::with('costs', 'payments')->orderBy('id')->get()
            ->filter(fn (Invoice $invoice) => InvoiceTerms::openByTerm($invoice) !== [])
            ->pluck('id')->values()->all();
    }

    // KI-generiert
    public function test_a_recurring_invoice_is_open_until_every_term_is_paid(): void
    {
        $invoice = $this->invoice([30], 'monthly', '2020-10-01');
        $this->pay($invoice, '2020-09-01', 30);

        $this->assertSame([$invoice->id], $this->openBySql());

        $this->pay($invoice, '2020-10-01', 30);

        $this->assertSame([], $this->openBySql());
        $this->assertSame($this->openByPhp(), $this->openBySql());
    }

    // KI-generiert
    public function test_all_rows_and_payments_of_a_one_time_invoice_form_one_term(): void
    {
        $invoice = $this->invoice([20, 10]);
        $invoice->costs()->orderByDesc('id')->first()->update(['period_date' => '2020-11-15']);
        // Termin der Zahlungen weicht von den Periodendaten ab – bei "einmalig" egal.
        $this->pay($invoice, '2020-12-24', 10);

        $this->assertSame([$invoice->id], $this->openBySql());

        $this->pay($invoice, '2021-01-02', 20);

        $this->assertSame([], $this->openBySql());
        $this->assertSame($this->openByPhp(), $this->openBySql());
    }

    // KI-generiert
    public function test_credits_overpayments_and_untouched_invoices(): void
    {
        $credit = $this->invoice([-40]);
        $this->pay($credit, '2020-09-01', -10);
        $creditDone = $this->invoice([-40]);
        $this->pay($creditDone, '2020-09-01', -40);
        $overpaid = $this->invoice([25]);
        $this->pay($overpaid, '2020-09-01', 30);
        $unpaid = $this->invoice([12]);

        $this->assertSame([$credit->id, $unpaid->id], $this->openBySql());
        $this->assertSame($this->openByPhp(), $this->openBySql());
        $this->assertSame([$credit->id, $unpaid->id], Invoice::unsettled()->orderBy('id')->pluck('id')->all());
    }

    // KI-generiert
    public function test_a_row_without_period_date_of_a_recurring_invoice_belongs_to_no_term(): void
    {
        $invoice = $this->invoice([30], 'monthly', '2020-09-01');
        $this->pay($invoice, '2020-09-01', 30);
        $row = $invoice->costs()->sole()->replicate();
        $row->period_date = null;
        $row->saveQuietly();

        // Wie bisher in SQL: Die Zeile ohne Datum macht die Rechnung nicht offen …
        $this->assertSame([], $this->openBySql());

        // … und ein Termin, der nur aus solchen Zeilen besteht, hat nichts zum Umlegen.
        $invoice->costs()->whereNotNull('period_date')->delete();
        $this->assertSame([$invoice->id], InvoiceTerms::whereHasUnassignedPayment(Invoice::query())->pluck('id')->all());
    }

    // KI-generiert
    public function test_the_scopes_can_be_combined_with_other_conditions(): void
    {
        $open = $this->invoice([10]);
        $other = $this->invoice([10]);

        $this->assertSame([$open->id], InvoiceTerms::whereHasOpenTerm(Invoice::whereKey($open->id))->pluck('id')->all());
        $this->assertSame([$other->id], InvoiceTerms::whereHasOpenTerm(Invoice::query())->whereKey($other->id)->pluck('id')->all());
    }

    // KI-generiert
    public function test_key_of_reads_the_stored_period_date(): void
    {
        $once = $this->invoice([10]);
        $monthly = $this->invoice([10], 'monthly', '2020-10-01');
        $cost = $monthly->costs()->orderBy('id')->first();
        $payment = new InvoicePayment(['period_date' => '2020-10-01']);

        $this->assertSame(InvoiceTerms::SINGLE_TERM, InvoiceTerms::keyOf($once, $once->costs()->first()));
        $this->assertSame('2020-09-01', InvoiceTerms::keyOf($monthly, $cost));
        $this->assertSame(InvoiceTerms::key($monthly, $cost->period_date), InvoiceTerms::keyOf($monthly, $cost));
        $this->assertSame('2020-10-01', InvoiceTerms::keyOf($monthly, $payment));
        $this->assertSame(InvoiceTerms::SINGLE_TERM, InvoiceTerms::keyOf($monthly, new Cost));

        // Ein im Speicher gesetztes Datum (Carbon) wird wie ein gespeichertes behandelt.
        $unsaved = new Cost;
        $unsaved->period_date = Carbon::parse('2020-12-01 15:30:00');
        $this->assertSame('2020-12-01', InvoiceTerms::keyOf($monthly, $unsaved));
    }
}
