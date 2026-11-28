<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvalidPaymentException;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\InvoiceSeries\PartialPayment;
use App\Services\InvoiceSeries\PartialPayments;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * PartialPayments: Teilzahlungen einer einmaligen Rechnung – Randfälle des gemeinsamen
 * Dienstes von Seeder und API.
 */
class PartialPaymentsServiceTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
    }

    private function invoice(float $amount, string $periodicity = 'once', ?string $bookingDate = '2021-06-17'): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => $amount, 'invoice_date' => '2021-05-06',
            'booking_date' => $bookingDate, 'periodicity' => $periodicity,
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations(
            $invoice, $this->managementGroup, $bookingDate ?? '2021-05-06', $periodicity === 'once' ? null : '2021-12-31',
            [new CostAllocation($amount, $this->category)],
        );

        return $invoice;
    }

    private function payment(string $date, float $amount): PartialPayment
    {
        return new PartialPayment($date, [new CostAllocation($amount, $this->category)]);
    }

    /**
     * @return list<array{0: float, 1: ?string}>
     */
    private function rows(Invoice $invoice): array
    {
        return Cost::where('invoice_id', $invoice->id)->get()
            ->sortBy(fn (Cost $cost) => $cost->booking_date?->toDateString() ?? '9999')
            ->map(fn (Cost $cost) => [round((float) $cost->amount, 2), $cost->booking_date?->toDateString()])
            ->values()->all();
    }

    // KI-generiert
    public function test_a_credit_note_is_paid_back_in_parts_with_a_negative_remainder(): void
    {
        $invoice = $this->invoice(-300.0);

        app(PartialPayments::class)->record($invoice, [$this->payment('2021-05-18', -100.0)]);

        $this->assertSame([[-100.0, '2021-05-18'], [-200.0, null]], $this->rows($invoice));
    }

    // KI-generiert
    public function test_a_credit_note_paid_back_beyond_its_amount_is_rejected(): void
    {
        $invoice = $this->invoice(-300.0);

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('übersteigen den Rechnungsbetrag');

        app(PartialPayments::class)->record($invoice, [$this->payment('2021-05-18', -400.0)]);
    }

    // KI-generiert
    public function test_a_rejected_payment_leaves_the_invoice_unchanged(): void
    {
        $invoice = $this->invoice(300.0);

        try {
            app(PartialPayments::class)->record($invoice, [$this->payment('2021-05-18', 100.0), $this->payment('2021-06-01', 250.0)]);
            $this->fail('Die Zahlungen hätten abgelehnt werden müssen.');
        } catch (InvalidPaymentException) {
            $this->assertSame([[300.0, '2021-06-17']], $this->rows($invoice));
        }
    }

    // KI-generiert
    public function test_recurring_invoices_have_no_partial_payments(): void
    {
        $invoice = $this->invoice(30.0, 'monthly');

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('nur bei einer einmaligen Rechnung');

        app(PartialPayments::class)->record($invoice, [$this->payment('2021-05-18', 30.0)]);
    }

    // KI-generiert
    public function test_paying_the_rest_later_books_the_open_remainder(): void
    {
        $invoice = $this->invoice(300.0, bookingDate: null);
        $service = app(PartialPayments::class);

        $service->record($invoice, [$this->payment('2021-05-18', 100.0)]);
        $service->record($invoice, [$this->payment('2021-06-18', 150.0)]);

        $this->assertSame([[100.0, '2021-05-18'], [150.0, '2021-06-18'], [50.0, null]], $this->rows($invoice));
        $this->assertSame(3, Cost::where('invoice_id', $invoice->id)->count());
    }
}
