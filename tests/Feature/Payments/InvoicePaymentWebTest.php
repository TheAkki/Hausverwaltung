<?php

// KI-generiert

namespace Tests\Feature\Payments;

use App\Http\Controllers\InvoicePaymentController;
use App\Models\Account;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\OpenPaymentFinder;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\PaymentInput;
use App\Support\PageSection;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Abschnitt "Zahlungen" der Rechnungsseite (Konzept.md "#### Zahlungen"): Zahlungen
 * erfassen, ändern und löschen; Status je Termin in der Kostentabelle.
 */
class InvoicePaymentWebTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private Account $giro;

    private Account $partner;

    private CostCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01', 'is_default' => true]);
        $this->partner = $this->managementGroup->accounts()->create(['name' => 'Partner', 'start_date' => '2026-01-01']);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function invoice(string $periodicity = 'once', float $amount = 120, ?string $end = null): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => $amount, 'invoice_date' => '2026-01-10',
            'periodicity' => $periodicity, 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2026-01-10', $end, [new CostAllocation($amount, $this->category)]);

        return $invoice->fresh();
    }

    // KI-generiert
    public function test_a_payment_is_recorded_with_german_amount_and_account(): void
    {
        $invoice = $this->invoice();

        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), [
            'payment_date' => '2026-02-01', 'amount' => '50,00 €', 'account_id' => $this->partner->id, PageSection::FIELD => PageSection::INVOICE_PAYMENTS,
        ])->assertRedirect(route('invoices.show', $invoice).'#'.PageSection::INVOICE_PAYMENTS);

        $payment = $invoice->payments()->sole();
        $this->assertSame(['2026-02-01', 50.0, $this->partner->id], [$payment->payment_date->toDateString(), (float) $payment->amount, $payment->account_id]);
    }

    // KI-generiert
    public function test_the_page_shows_payments_open_rest_and_term_status(): void
    {
        $invoice = $this->invoice();
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-02-01', 50, $this->partner)]);

        $response = $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertOk();

        $response->assertSee('id="'.PageSection::INVOICE_PAYMENTS.'"', false)
            ->assertSee('Offen: 70,00 €')
            ->assertSee('Teilweise bezahlt')
            ->assertSee('value="50,00"', false)
            ->assertSee('value="70,00"', false)
            ->assertSee('Partner')
            ->assertSee('Zahlung erfassen');

        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-02-02', 70)]);
        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertSee('Vollständig bezahlt.')->assertSee('Bezahlt');
    }

    // KI-generiert
    public function test_a_recurring_invoice_offers_its_terms_with_the_oldest_open_one_preselected(): void
    {
        $invoice = $this->invoice('monthly', 30, '2026-03-10');
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-01-10', 30)]);

        $html = $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="2026-02-10"\s+selected/', $html);
        $this->assertStringContainsString('Offen: 60,00 €', $html);

        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), [
            'period_date' => '2026-03-10', 'payment_date' => '2026-03-11', 'amount' => '30',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['2026-01-10', '2026-03-10'], $invoice->payments()->orderBy('period_date')->get()->map(fn ($payment) => $payment->period_date->toDateString())->all());
    }

    // KI-generiert
    public function test_a_payment_can_be_changed_and_deleted(): void
    {
        $invoice = $this->invoice();
        $payment = app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-02-01', 50)])->sole();

        $this->actingAs($this->user)->put(route('invoice-payments.update', $payment), [
            'payment_date' => '2026-02-03', 'amount' => '120,00', 'account_id' => $this->partner->id,
        ])->assertRedirect(route('invoices.show', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(['2026-02-03', 120.0, $this->partner->id], [$payment->fresh()->payment_date->toDateString(), (float) $payment->fresh()->amount, $payment->fresh()->account_id]);
        $this->assertTrue($invoice->fresh()->isFullyPaid());

        $this->actingAs($this->user)->delete(route('invoice-payments.destroy', $payment))->assertRedirect(route('invoices.show', $invoice));
        $this->assertSame(0, $invoice->payments()->count());
    }

    // KI-generiert
    public function test_overpaying_and_invalid_input_are_reported_in_the_payment_error_bag(): void
    {
        $invoice = $this->invoice();
        $payment = app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-02-01', 50)])->sole();

        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), ['payment_date' => '2026-02-01', 'amount' => '100'])
            ->assertSessionHasErrorsIn(InvoicePaymentController::ERROR_BAG, 'amount');
        $this->actingAs($this->user)->put(route('invoice-payments.update', $payment), ['payment_date' => '2026-02-01', 'amount' => '500'])
            ->assertSessionHasErrorsIn(InvoicePaymentController::ERROR_BAG, 'amount');
        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), ['payment_date' => 'gestern', 'amount' => 'viel'])
            ->assertSessionHasErrorsIn(InvoicePaymentController::ERROR_BAG, ['payment_date', 'amount']);
        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), ['payment_date' => '2026-02-01', 'amount' => '1', 'account_id' => 999999])
            ->assertSessionHasErrorsIn(InvoicePaymentController::ERROR_BAG, 'account_id');
        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), ['payment_date' => '2025-12-31', 'amount' => '1', 'account_id' => $this->giro->id])
            ->assertSessionHasErrors('payment_date');

        $this->assertSame(1, $invoice->payments()->count());

        $this->actingAs($this->user)->from(route('invoices.show', $invoice))
            ->post(route('invoices.payments.store', $invoice), ['payment_date' => '2026-02-01', 'amount' => '100']);
        $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertSee('übersteigen den fälligen Betrag');
    }

    // KI-generiert
    public function test_another_user_can_neither_record_nor_change_payments(): void
    {
        $invoice = $this->invoice();
        $payment = app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-02-01', 50)])->sole();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post(route('invoices.payments.store', $invoice), ['payment_date' => '2026-02-01', 'amount' => '1'])->assertForbidden();
        $this->actingAs($stranger)->put(route('invoice-payments.update', $payment), ['payment_date' => '2026-02-01', 'amount' => '1'])->assertForbidden();
        $this->actingAs($stranger)->delete(route('invoice-payments.destroy', $payment))->assertForbidden();
        $this->assertSame(50.0, (float) $payment->fresh()->amount);
    }

    // KI-generiert
    public function test_an_invoice_without_cost_rows_shows_no_payment_form(): void
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 10, 'invoice_date' => '2026-01-10',
            'periodicity' => 'once', 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertOk()
            ->assertSee('Noch keine Kostenzeile')->assertDontSee('Zahlung erfassen');
    }

    // KI-generiert
    public function test_open_payments_list_only_rows_of_open_terms_with_their_open_share(): void
    {
        $invoice = $this->invoice('monthly', 30, '2026-03-10');
        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-01-10', 30), new PaymentInput('2026-02-10', 10)]);

        $open = app(OpenPaymentFinder::class)->costs($this->user);

        $this->assertSame(
            [['2026-02-10', 20.0], ['2026-03-10', 30.0]],
            $open->map(fn ($cost) => [$cost->period_date->toDateString(), $cost->{OpenPaymentFinder::OPEN_AMOUNT}])->all(),
        );
        $this->actingAs($this->user)->get(route('open-payments.index'))->assertOk()->assertSee('20,00 €');
    }

    // KI-generiert
    public function test_a_once_invoice_ignores_an_explicit_term(): void
    {
        $invoice = $this->invoice();

        app(InvoicePayments::class)->record($invoice, [new PaymentInput('2026-02-01', 20, periodDate: '2030-01-01')]);

        $this->assertSame('2026-01-10', $invoice->payments()->sole()->period_date->toDateString());
    }
}
