<?php

// KI-generiert

namespace Tests\Feature\Payments;

use App\Exceptions\AccountBookingException;
use App\Exceptions\GroupMismatchException;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\Payments\InvalidPaymentException;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\InvoiceTerms;
use App\Services\Payments\PaymentInput;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * InvoicePayments und InvoiceTerms (Konzept.md "#### Zahlungen"): Zahlungen ohne
 * Kategorie je Termin, Überzahlung, automatische Zahlung aus dem Buchungsdatum.
 */
class InvoicePaymentsServiceTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $insurance;

    private CostCategory $donation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->insurance = CostCategory::where('name', 'Sach- und Haftpflichtversicherung')->firstOrFail();
        $this->donation = CostCategory::where('name', 'Zinsen')->firstOrFail();
    }

    /**
     * Rechnung über 36 € (12 € + 24 € in zwei Kategorien).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function splitInvoice(array $attributes = [], ?string $end = null): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 36, 'invoice_date' => '2020-09-01',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
            ...$attributes,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2020-09-01', $end, [
            new CostAllocation(12, $this->insurance), new CostAllocation(24, $this->donation),
        ]);

        return $invoice->fresh();
    }

    private function service(): InvoicePayments
    {
        return app(InvoicePayments::class);
    }

    // KI-generiert
    public function test_payments_need_no_category_even_when_the_invoice_is_split(): void
    {
        $invoice = $this->splitInvoice();

        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 18), new PaymentInput('2020-09-14', 18)]);

        $invoice->load('costs', 'payments');
        $this->assertTrue($invoice->isFullyPaid());
        $this->assertSame(['2020-09-01', '2020-09-01'], $invoice->payments->map(fn ($payment) => $payment->period_date->toDateString())->all());
        $this->assertSame([12.0, 24.0], $invoice->costs->map(fn ($cost) => (float) $cost->amount)->all());
    }

    // KI-generiert
    public function test_a_remainder_stays_open_and_sending_the_same_payment_again_changes_nothing(): void
    {
        $invoice = $this->splitInvoice();

        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 20)]);
        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 20)]);

        $invoice->load('costs', 'payments');
        $this->assertSame(1, $invoice->payments->count());
        $this->assertSame([InvoiceTerms::SINGLE_TERM => 16.0], InvoiceTerms::openByTerm($invoice));
        $this->assertFalse($invoice->isSettled());
    }

    // KI-generiert
    public function test_paying_more_than_due_is_rejected_unless_the_cap_is_off_and_nothing_changes(): void
    {
        $invoice = $this->splitInvoice();

        try {
            $this->service()->record($invoice, [new PaymentInput('2020-09-13', 30), new PaymentInput('2020-09-14', 10)]);
            $this->fail('Die Überzahlung hätte abgelehnt werden müssen.');
        } catch (InvalidPaymentException $exception) {
            $this->assertStringContainsString('übersteigen den fälligen Betrag', $exception->getMessage());
        }

        $this->assertSame(0, $invoice->payments()->count());

        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 30), new PaymentInput('2020-09-14', 10)], checkAmount: false);
        $this->assertSame(2, $invoice->payments()->count());
    }

    // KI-generiert
    public function test_a_credit_note_is_paid_back_in_parts_with_a_negative_remainder(): void
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => -300, 'invoice_date' => '2021-05-06',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2021-05-06', null, [new CostAllocation(-300, $this->insurance)]);

        $this->service()->record($invoice, [new PaymentInput('2021-05-18', -100)]);
        $this->assertSame([InvoiceTerms::SINGLE_TERM => -200.0], InvoiceTerms::openByTerm($invoice->fresh()->load('costs', 'payments')));

        $this->expectException(InvalidPaymentException::class);
        $this->service()->record($invoice, [new PaymentInput('2021-05-19', -250)]);
    }

    // KI-generiert
    public function test_the_booking_date_of_a_once_invoice_is_an_automatic_payment_replaced_by_explicit_ones(): void
    {
        $invoice = $this->splitInvoice(['booking_date' => '2020-09-15']);
        $this->assertSame([['2020-09-15', 36.0]], $this->payments($invoice));

        // Genau diese Zahlung erneut: bleibt.
        $this->service()->record($invoice, [new PaymentInput('2020-09-15', 36)]);
        $this->assertSame([['2020-09-15', 36.0]], $this->payments($invoice));

        // Teilzahlungen ersetzen die automatische Zahlung.
        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 18), new PaymentInput('2020-09-14', 18)]);
        $this->assertSame([['2020-09-13', 18.0], ['2020-09-14', 18.0]], $this->payments($invoice));
        $this->assertSame('2020-09-15', $invoice->fresh()->booking_date->toDateString());

        // Mit vorhandenen Zahlungen entsteht keine automatische mehr.
        $this->assertNull($this->service()->recordAutomatic($invoice->fresh()));
    }

    // KI-generiert
    public function test_a_once_invoice_without_cost_rows_or_booking_date_gets_no_automatic_payment(): void
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 10, 'invoice_date' => '2020-09-01', 'booking_date' => '2020-09-02',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);

        $this->assertNull($this->service()->recordAutomatic($invoice));
        $this->assertFalse($invoice->fresh()->isFullyPaid());

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('noch keine Kostenzeile');
        $this->service()->record($invoice, [new PaymentInput('2020-09-02', 10)]);
    }

    // KI-generiert
    public function test_recurring_payments_go_to_the_nearest_open_term_or_an_explicit_one(): void
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 28, 'invoice_date' => '2026-01-25',
            'periodicity' => 'monthly', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2026-01-25', '2026-04-25', [new CostAllocation(28, $this->insurance)]);

        $this->service()->record($invoice, [new PaymentInput('2026-03-16', 28), new PaymentInput('2026-04-02', 28)]);
        $this->assertSame(['2026-03-25', '2026-04-25'], $invoice->payments()->get()->map(fn ($payment) => $payment->period_date->toDateString())->all());

        $this->service()->record($invoice, [new PaymentInput('2026-04-02', 28, periodDate: '2026-01-25')]);
        $this->assertSame(['2026-02-25'], array_keys(InvoiceTerms::openByTerm($invoice->fresh()->load('costs', 'payments'))));
        $this->assertSame('2026-02-25', InvoiceTerms::oldestOpenTermDate($invoice->fresh()->load('costs', 'payments')));

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage('keinen Termin am 01.07.2026');
        $this->service()->record($invoice, [new PaymentInput('2026-07-01', 28, periodDate: '2026-07-01')]);
    }

    // KI-generiert
    public function test_update_changes_a_payment_and_checks_the_due_amount(): void
    {
        $invoice = $this->splitInvoice();
        $payment = $this->service()->record($invoice, [new PaymentInput('2020-09-13', 10)])->first();

        $updated = $this->service()->update($payment, new PaymentInput('2020-09-20', 36));
        $this->assertSame(['2020-09-20', 36.0], [$updated->payment_date->toDateString(), (float) $updated->amount]);

        $this->expectException(InvalidPaymentException::class);
        $this->service()->update($payment, new PaymentInput('2020-09-20', 40));
    }

    // KI-generiert
    public function test_accounts_default_to_the_default_account_and_must_belong_to_the_group(): void
    {
        $this->managementGroup->update(['kontosystem_enabled' => true]);
        $giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2020-01-01', 'is_default' => true]);
        $partner = $this->managementGroup->accounts()->create(['name' => 'Gesellschafter', 'start_date' => '2020-01-01']);
        $invoice = $this->splitInvoice();

        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 18), new PaymentInput('2020-09-14', 18, $partner)]);

        $this->assertSame([$giro->id, $partner->id], $invoice->payments()->pluck('account_id')->all());

        $foreign = $this->makeManagementGroup(User::factory()->create(), kontosystem: true)->accounts()->create(['name' => 'Fremd', 'start_date' => '2020-01-01']);
        $this->expectException(GroupMismatchException::class);
        $this->service()->record($invoice, [new PaymentInput('2020-09-15', 1, $foreign)], checkAmount: false);
    }

    // KI-generiert
    public function test_a_payment_before_the_start_of_its_account_is_rejected(): void
    {
        $this->managementGroup->update(['kontosystem_enabled' => true]);
        $late = $this->managementGroup->accounts()->create(['name' => 'Neu', 'start_date' => '2021-01-01', 'is_default' => true]);
        $invoice = $this->splitInvoice();

        $this->expectException(AccountBookingException::class);
        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 18, $late)]);
    }

    // KI-generiert
    public function test_an_invoice_without_costable_uses_the_costable_of_its_cost_rows(): void
    {
        $this->managementGroup->update(['kontosystem_enabled' => true]);
        $giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2020-01-01', 'is_default' => true]);
        $invoice = $this->splitInvoice();
        $invoice->update(['costable_type' => null, 'costable_id' => null]);

        $this->service()->record($invoice->fresh(), [new PaymentInput('2020-09-13', 10)]);

        $this->assertSame($giro->id, $invoice->payments()->sole()->account_id);
    }

    // KI-generiert
    public function test_terms_helpers_cover_edge_cases(): void
    {
        $this->assertSame(0.0, InvoiceTerms::openAmount(100, 100.004));
        $this->assertSame(0.0, InvoiceTerms::openAmount(100, 150));
        $this->assertSame(0.0, InvoiceTerms::openAmount(-100, -150));
        $this->assertSame(40.0, InvoiceTerms::openAmount(100, 60));
        $this->assertFalse(InvoiceTerms::exceeds(-100, -100));
        $this->assertTrue(InvoiceTerms::exceeds(-100, -101));
        $this->assertSame(InvoiceTerms::SINGLE_TERM, InvoiceTerms::key(new Invoice(['periodicity' => 'monthly']), null));

        $invoice = $this->splitInvoice();
        $invoice->load('costs', 'payments');
        $cost = $invoice->costs->first();
        $this->assertSame(0.0, InvoiceTerms::paidShare($invoice, $cost));
        $this->assertFalse(InvoiceTerms::isCostPaid($invoice, $cost));

        $this->service()->record($invoice, [new PaymentInput('2020-09-13', 9)]);
        $invoice->load('payments');
        $this->assertEqualsWithDelta(0.25, InvoiceTerms::paidShare($invoice, $cost), 0.0001);

        $zero = $this->splitInvoice();
        $zero->costs()->update(['amount' => 0]);
        $zero->load('costs', 'payments');
        $this->assertSame(1.0, InvoiceTerms::paidShare($zero, $zero->costs->first()));
        $this->assertTrue($zero->isFullyPaid());
    }

    // KI-generiert
    public function test_the_sql_scope_matches_the_php_status(): void
    {
        $paid = $this->splitInvoice();
        $this->service()->record($paid, [new PaymentInput('2020-09-13', 36)]);
        $partly = $this->splitInvoice();
        $this->service()->record($partly, [new PaymentInput('2020-09-13', 6)]);
        $open = $this->splitInvoice();
        $credit = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => -50, 'invoice_date' => '2020-09-01',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($credit, $this->managementGroup, '2020-09-01', null, [new CostAllocation(-50, $this->insurance)]);
        $empty = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 5, 'invoice_date' => '2020-09-01',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);

        $unsettled = Invoice::unsettled()->orderBy('id')->pluck('id')->all();

        $this->assertSame([$partly->id, $open->id, $credit->id, $empty->id], $unsettled);
        foreach ([$paid, $partly, $open, $credit, $empty] as $invoice) {
            $this->assertSame(! in_array($invoice->id, $unsettled, true), $invoice->fresh()->isSettled(), (string) $invoice->id);
        }
    }

    /**
     * @return list<array{0: string, 1: float}>
     */
    private function payments(Invoice $invoice): array
    {
        return $invoice->payments()->get()->map(fn ($payment) => [$payment->payment_date->toDateString(), (float) $payment->amount])->all();
    }
}
