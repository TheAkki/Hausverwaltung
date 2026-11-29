<?php

// KI-generiert

namespace Tests\Feature\Payments;

use App\Http\Controllers\InvoicePaymentController;
use App\Models\Account;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\Accounts\AccountLedger;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\InvoiceTerms;
use App\Services\Payments\PaymentInput;
use App\Services\Payments\PaymentShares;
use App\Services\Reports\TaxOverview;
use App\Services\UnassignedPaymentFinder;
use App\Support\PageSection;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Zahlungen ohne Kategorie (Konzept.md "#### Zahlungen", "### Detailbild nicht
 * zugeordnete Buchungen"): Wird die letzte Kostenzeile eines Termins gelöscht, bleibt
 * seine Zahlung erhalten, steht weiter im Kontenbuch, fehlt in den Auswertungen nach
 * Kategorie und erscheint auf "Nicht zugeordnete Buchungen" – bis der Termin wieder
 * Kostenzeilen hat. Die Rechnungen liegen bewusst über dem Jahreswechsel 2026/2027.
 */
class UnassignedPaymentsTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private Account $giro;

    private Account $partner;

    private CostCategory $insurance;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-15');
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->giro = $this->managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01', 'is_default' => true]);
        $this->partner = $this->managementGroup->accounts()->create(['name' => 'Partner', 'start_date' => '2026-01-01']);
        $this->insurance = CostCategory::where('name', 'Sach- und Haftpflichtversicherung')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<float>  $allocations  Beträge der Kostenzeilen (alle Versicherung)
     */
    private function invoice(string $periodicity = 'once', float $amount = 120, ?string $end = null, string $date = '2026-12-10', ?array $allocations = null, string $description = 'Versicherung'): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'amount' => $amount, 'invoice_date' => $date, 'description' => $description,
            'periodicity' => $periodicity, 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
        $this->allocate($invoice, $date, $end, $allocations ?? [$amount]);

        return $invoice->fresh();
    }

    /**
     * Einmalige Rechnung, deren zwei Kostenzeilen (+50 €, −50 €) sich aufheben.
     */
    private function zeroSumInvoice(string $description): Invoice
    {
        $invoice = $this->invoice(amount: 50, allocations: [50], description: $description);
        $invoice->costs()->sole()->replicate()->fill(['amount' => -50])->save();

        return $invoice->fresh();
    }

    /**
     * @param  list<float>  $amounts
     */
    private function allocate(Invoice $invoice, string $date, ?string $end, array $amounts): void
    {
        app(InvoiceForecastWriter::class)->writeAllocations(
            $invoice, $this->managementGroup, $date, $end,
            array_map(fn (float $amount) => new CostAllocation($amount, $this->insurance), $amounts),
        );
    }

    /**
     * @param  list<PaymentInput>  $payments
     */
    private function pay(Invoice $invoice, array $payments, bool $checkAmount = true): void
    {
        app(InvoicePayments::class)->record($invoice->fresh(), $payments, $checkAmount);
    }

    /**
     * Löscht die Kostenzeilen (eines Termins) über die Weboberfläche.
     */
    private function deleteCosts(Invoice $invoice, ?string $periodDate = null): void
    {
        $invoice->costs()
            ->when($periodDate !== null, fn ($query) => $query->whereDate('period_date', $periodDate))
            ->get()
            ->each(fn (Cost $cost) => $this->actingAs($this->user)->delete(route('costs.destroy', $cost))->assertRedirect());
    }

    /**
     * @return list<int>
     */
    private function unassignedIds(?User $user = null): array
    {
        return app(UnassignedPaymentFinder::class)->find($user ?? $this->user)->map(fn (array $row) => $row['payment']->id)->all();
    }

    /**
     * Werbungskosten "Versicherung" der Steuerübersicht im Jahr (0, wenn keine).
     */
    private function taxedInsurance(int $year): float
    {
        $categories = app(TaxOverview::class)->for($this->managementGroup->fresh(), $year)['expenses']['categories'];
        $category = collect($categories)->firstWhere('name', $this->insurance->name);

        return round((float) ($category['total'] ?? 0.0), 2);
    }

    /**
     * Kontenbuch des Giros: [Datum, Typ, Betrag] je Eintrag.
     *
     * @return list<array{0: string, 1: string, 2: float}>
     */
    private function giroLedger(): array
    {
        $ledger = (new AccountLedger)->forAccounts(collect([$this->giro->fresh()]))[$this->giro->id];

        return array_map(fn (array $entry) => [$entry['date'], $entry['type'], $entry['amount']], $ledger['entries']);
    }

    // KI-generiert
    public function test_deleting_the_last_cost_row_keeps_the_payment_in_the_ledger_but_not_in_the_reports(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120, $this->giro)]);
        $this->assertSame(120.0, $this->taxedInsurance(2027));

        $this->deleteCosts($invoice);

        $payment = $invoice->payments()->sole();
        $this->assertSame([$payment->id], $this->unassignedIds());
        $this->assertSame(0.0, $this->taxedInsurance(2027));
        $this->assertSame(0.0, $this->taxedInsurance(2026));
        $this->assertContains(['2027-01-05', AccountLedger::TYPE_INVOICE_PAYMENT, -120.0], $this->giroLedger());
    }

    // KI-generiert
    public function test_the_overview_lists_payments_without_category_in_their_own_section(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120, $this->partner)]);
        $this->deleteCosts($invoice);

        $html = $this->actingAs($this->user)->get(route('unassigned-bookings.index'))->assertOk()
            ->assertSee('id="'.PageSection::UNASSIGNED_PAYMENTS.'"', false)
            ->assertSee('Zahlungen ohne Kategorie')
            ->getContent();

        $section = substr($html, strpos($html, 'data-unassigned-payments'));
        $this->assertStringContainsString('05.01.2027', $section);
        $this->assertStringContainsString('10.12.2026', $section);
        $this->assertStringContainsString('Versicherung', $section);
        $this->assertStringContainsString('Partner', $section);
        $this->assertStringContainsString('120,00 €', $section);
        $this->assertStringContainsString(route('invoices.show', $invoice).'#'.PageSection::INVOICE_PAYMENTS, $section);
    }

    // KI-generiert
    public function test_the_overview_says_so_when_every_payment_has_a_category(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120)]);

        $this->assertSame([], $this->unassignedIds());
        $this->actingAs($this->user)->get(route('unassigned-bookings.index'))->assertOk()
            ->assertSee('Alle Zahlungen sind einer Kategorie zugeordnet.');
    }

    // KI-generiert
    public function test_the_invoice_page_hints_at_payments_without_category(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120)]);

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertOk()
            ->assertDontSee('data-unassigned-payments-hint', false);

        $this->deleteCosts($invoice);

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertOk()
            ->assertSee('data-unassigned-payments-hint', false)
            ->assertSee('Zahlungen ohne Kategorie: 120,00 €')
            ->assertSee(route('unassigned-bookings.index').'#'.PageSection::UNASSIGNED_PAYMENTS, false)
            ->assertSee('value="120,00"', false);
    }

    // KI-generiert
    public function test_a_waiting_payment_can_still_be_changed_and_keeps_its_term(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120, $this->giro)]);
        $this->deleteCosts($invoice);
        $payment = $invoice->payments()->sole();

        // Ohne fälligen Betrag gibt es nichts, das ein höherer Betrag übersteigen könnte.
        $this->actingAs($this->user)->put(route('invoice-payments.update', $payment), [
            'payment_date' => '2027-01-07', 'amount' => '150,00', 'account_id' => $this->partner->id,
        ])->assertSessionHasNoErrors();

        $payment->refresh();
        $this->assertSame(['2026-12-10', '2027-01-07', 150.0, $this->partner->id], [
            $payment->period_date->toDateString(), $payment->payment_date->toDateString(), (float) $payment->amount, $payment->account_id,
        ]);
        $this->assertSame([$payment->id], $this->unassignedIds());
    }

    // KI-generiert
    public function test_new_cost_rows_assign_the_waiting_payment_again_in_the_year_it_was_paid(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120)]);
        $this->deleteCosts($invoice);

        $this->allocate($invoice->fresh(), '2026-12-15', null, [120]);

        $this->assertSame([], $this->unassignedIds());
        $this->assertSame(120.0, $this->taxedInsurance(2027));
        $this->assertSame(0.0, $this->taxedInsurance(2026));
        $this->assertTrue($invoice->fresh()->isFullyPaid());
    }

    // KI-generiert
    public function test_a_recurring_term_without_cost_rows_only_affects_its_own_payments(): void
    {
        $invoice = $this->invoice('monthly', 30, '2027-01-10', '2026-11-10');
        $this->pay($invoice, [new PaymentInput('2026-11-10', 30), new PaymentInput('2026-12-10', 30, $this->partner)]);
        $december = $invoice->payments()->whereDate('period_date', '2026-12-10')->sole();

        $this->deleteCosts($invoice, '2026-12-10');

        $this->assertSame([$december->id], $this->unassignedIds());

        // Der Januar lässt sich trotz der wartenden Dezember-Zahlung bezahlen …
        $this->actingAs($this->user)->post(route('invoices.payments.store', $invoice), [
            'period_date' => '2027-01-10', 'payment_date' => '2027-01-10', 'amount' => '30',
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, $invoice->payments()->count());

        // … und die Rechnungsseite bietet den Dezember weiter als Termin der Zahlung an.
        $this->actingAs($this->user)->get(route('invoices.show', $invoice))->assertOk()
            ->assertSee('10.12.2026 (ohne Kostenzeile)')
            ->assertSee('Zahlungen ohne Kategorie: 30,00 €');
    }

    // KI-generiert
    public function test_a_waiting_payment_moves_only_to_an_existing_term_with_room(): void
    {
        $invoice = $this->invoice('monthly', 30, '2027-01-10', '2026-11-10');
        $this->pay($invoice, [new PaymentInput('2026-12-10', 30), new PaymentInput('2027-01-10', 30)]);
        $december = $invoice->payments()->whereDate('period_date', '2026-12-10')->sole();
        $january = $invoice->payments()->whereDate('period_date', '2027-01-10')->sole();
        $this->deleteCosts($invoice, '2026-12-10');

        $this->actingAs($this->user)->put(route('invoice-payments.update', $december), [
            'period_date' => '2026-12-20', 'payment_date' => '2026-12-10', 'amount' => '30',
        ])->assertSessionHasErrorsIn(InvoicePaymentController::ERROR_BAG, 'amount');
        $this->actingAs($this->user)->put(route('invoice-payments.update', $december), [
            'period_date' => '2027-01-10', 'payment_date' => '2026-12-10', 'amount' => '30',
        ])->assertSessionHasErrorsIn(InvoicePaymentController::ERROR_BAG, 'amount');
        $this->assertSame('2026-12-10', $december->fresh()->period_date->toDateString());

        $january->delete();
        $this->actingAs($this->user)->put(route('invoice-payments.update', $december), [
            'period_date' => '2027-01-10', 'payment_date' => '2026-12-10', 'amount' => '30',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2027-01-10', $december->fresh()->period_date->toDateString());
        $this->assertSame([], $this->unassignedIds());
    }

    // KI-generiert
    public function test_payment_shares_skip_payments_without_category_and_keep_the_others(): void
    {
        $invoice = $this->invoice('monthly', 30, '2027-01-10', '2026-11-10');
        $this->pay($invoice, [new PaymentInput('2026-11-12', 30), new PaymentInput('2026-12-12', 30), new PaymentInput('2027-01-12', 30)]);
        $this->deleteCosts($invoice, '2026-12-10');

        $rows = app(PaymentShares::class)->paidRows($invoice->fresh()->costs);

        $this->assertSame(
            [['2026-11-10', '2026-11-12', 30.0], ['2027-01-10', '2027-01-12', 30.0]],
            $rows->map(fn (Cost $row) => [$row->period_date->toDateString(), $row->{PaymentShares::PAID_ON}->toDateString(), (float) $row->amount])->sortBy(0)->values()->all(),
        );
        $this->assertSame(30.0, $this->taxedInsurance(2027));
        $this->assertSame(30.0, $this->taxedInsurance(2026));
    }

    // KI-generiert
    public function test_cost_rows_adding_up_to_zero_count_as_without_category(): void
    {
        $invoice = $this->zeroSumInvoice('null');
        $this->pay($invoice, [new PaymentInput('2027-01-05', 20)], checkAmount: false);

        $this->assertFalse(InvoiceTerms::hasAllocation(InvoiceTerms::dueByTerm($invoice->fresh()->load('costs')), InvoiceTerms::SINGLE_TERM));
        $this->assertSame($invoice->payments()->pluck('id')->all(), $this->unassignedIds());
        $this->assertSame([], app(PaymentShares::class)->paidRows($invoice->fresh()->costs)->all());
    }

    // KI-generiert
    public function test_the_sql_prefilter_selects_exactly_the_invoices_of_the_php_rule(): void
    {
        $assigned = $this->invoice(description: 'zugeordnet');
        $this->pay($assigned, [new PaymentInput('2027-01-05', 120)]);
        $deleted = $this->invoice(description: 'gelöscht');
        $this->pay($deleted, [new PaymentInput('2027-01-05', 120)]);
        $this->deleteCosts($deleted);
        $recurring = $this->invoice('monthly', 30, '2027-01-10', '2026-11-10', description: 'monatlich');
        $this->pay($recurring, [new PaymentInput('2026-11-10', 30), new PaymentInput('2026-12-10', 30)]);
        $this->deleteCosts($recurring, '2026-12-10');
        $recurringAssigned = $this->invoice('monthly', 30, '2027-01-10', '2026-11-10', description: 'monatlich bezahlt');
        $this->pay($recurringAssigned, [new PaymentInput('2026-11-10', 30)]);
        $zero = $this->zeroSumInvoice('null');
        $this->pay($zero, [new PaymentInput('2027-01-05', 20)], checkAmount: false);
        $this->invoice(description: 'unbezahlt');

        $bySql = InvoiceTerms::whereHasUnassignedPayment(Invoice::query())->orderBy('id')->pluck('id')->all();
        $byPhp = Invoice::with('costs', 'payments')->orderBy('id')->get()
            ->filter(fn (Invoice $invoice) => InvoiceTerms::unassignedPayments($invoice)->isNotEmpty())
            ->pluck('id')->values()->all();

        $this->assertSame([$deleted->id, $recurring->id, $zero->id], $bySql);
        $this->assertSame($byPhp, $bySql);
    }

    // KI-generiert
    public function test_the_list_is_sorted_by_payment_date_across_invoices(): void
    {
        $later = $this->invoice(description: 'später');
        $this->pay($later, [new PaymentInput('2027-02-01', 120)]);
        $earlier = $this->invoice(description: 'früher');
        $this->pay($earlier, [new PaymentInput('2026-12-20', 60), new PaymentInput('2027-01-03', 60)]);
        $this->deleteCosts($later);
        $this->deleteCosts($earlier);

        $rows = app(UnassignedPaymentFinder::class)->find($this->user);

        $this->assertSame(
            [['früher', '2026-12-20'], ['früher', '2027-01-03'], ['später', '2027-02-01']],
            $rows->map(fn (array $row) => [$row['invoice']->description, $row['payment']->payment_date->toDateString()])->all(),
        );
    }

    // KI-generiert
    public function test_nobody_sees_payments_without_category_of_another_group(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120)]);
        $this->deleteCosts($invoice);
        $stranger = User::factory()->create();

        $this->assertSame([], $this->unassignedIds($stranger));
        $this->actingAs($stranger)->get(route('unassigned-bookings.index'))->assertOk()
            ->assertSee('Alle Zahlungen sind einer Kategorie zugeordnet.')
            ->assertDontSee('120,00 €');
    }

    // KI-generiert
    public function test_the_api_lists_payments_without_category(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, [new PaymentInput('2027-01-05', 120, $this->partner)]);
        $this->deleteCosts($invoice);
        $payment = InvoicePayment::sole();

        $this->getJson(route('api.reports.unassigned-payments'))->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson(route('api.reports.unassigned-payments'))->assertOk()->assertExactJson([]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson(route('api.reports.unassigned-payments'))->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.invoice.id', $invoice->id)
            ->assertJsonPath('0.invoice.costable', 'management_group:'.$this->managementGroup->id)
            ->assertJsonPath('0.payment.id', $payment->id)
            ->assertJsonPath('0.payment.period_date', '2026-12-10')
            ->assertJsonPath('0.payment.payment_date', '2027-01-05')
            ->assertJsonPath('0.payment.account_id', $this->partner->id)
            ->assertJsonPath('0.payment.account', 'Partner');

        $this->assertEquals(120, $response->json('0.payment.amount'));
        $this->assertArrayNotHasKey('costs', $response->json('0.invoice'));
    }

    // KI-generiert
    public function test_the_api_keeps_the_term_of_a_waiting_payment_without_period_date(): void
    {
        $invoice = $this->invoice('monthly', 30, '2027-01-10', '2026-11-10');
        $this->pay($invoice, [new PaymentInput('2026-12-10', 30)]);
        $this->deleteCosts($invoice, '2026-12-10');
        $payment = InvoicePayment::sole();

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson(route('api.invoice-payments.update', $payment), ['payment_date' => '2027-01-09', 'amount' => 30])->assertOk();

        $this->assertSame(['2026-12-10', '2027-01-09'], [$payment->fresh()->period_date->toDateString(), $payment->fresh()->payment_date->toDateString()]);
        $this->assertSame([$payment->id], $this->unassignedIds());
    }
}
