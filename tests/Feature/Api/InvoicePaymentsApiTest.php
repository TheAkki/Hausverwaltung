<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\ForecastRefresher;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Zahlungen über die API (Konzept.md "#### Zahlungen"): Abbuchungen einer einmaligen
 * Rechnung sind Zahlungen ohne Kategorie – dieselbe Logik wie "Buchung-*" im Seeder –
 * und /invoices/{id}/payments bzw. /invoice-payments/{id} erfassen, ändern und löschen
 * einzelne Zahlungen.
 */
class InvoicePaymentsApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const START = '2021-01-01';

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $category;

    private Account $business;

    private Account $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
        $this->business = $this->managementGroup->accounts()->create(['name' => 'Geschäftskonto', 'start_date' => self::START, 'is_default' => true]);
        $this->partner = $this->managementGroup->accounts()->create(['name' => 'Gesellschafter', 'start_date' => self::START]);
    }

    /**
     * Einmalige Rechnung über 3329,99 € (zwei Kategorien) mit Buchungsdatum 17.6.2021.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(array $overrides = []): Invoice
    {
        $id = $this->postJson(route('api.invoices.store'), [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'invoice_date' => '2021-05-06',
            'booking_date' => '2021-06-17',
            'periodicity' => 'once',
            'amount' => 3329.99,
            'costable' => "management_group:{$this->managementGroup->id}",
            'allocations' => [
                ['cost_category_id' => $this->category->id, 'amount' => 3000],
                ['cost_category_id' => CostCategory::where('name', 'Tilgung')->value('id'), 'amount' => 329.99],
            ],
            ...$overrides,
        ])->assertCreated()->json('id');

        return Invoice::findOrFail($id);
    }

    /**
     * @param  list<array{0: string, 1: float}>  $bookings
     */
    private function book(Invoice $invoice, array $bookings, ?Account $account = null): TestResponse
    {
        return $this->postJson(route('api.invoices.bookings.store', $invoice), [
            'bookings' => array_map(fn ($booking) => ['booking_date' => $booking[0], 'amount' => $booking[1]], $bookings),
            ...($account ? ['account_id' => $account->id] : []),
        ]);
    }

    /**
     * @return list<array{0: float, 1: string, 2: ?string}>
     */
    private function payments(Invoice $invoice): array
    {
        return $invoice->payments()->with('account')->get()
            ->map(fn (InvoicePayment $payment) => [round((float) $payment->amount, 2), $payment->payment_date->toDateString(), $payment->account?->name])
            ->all();
    }

    // KI-generiert
    public function test_two_payments_from_two_accounts_replace_the_automatic_payment(): void
    {
        $invoice = $this->invoice();
        $this->assertSame([[3329.99, '2021-06-17', 'Geschäftskonto']], $this->payments($invoice), 'Voraussetzung: automatische Zahlung');

        $this->book($invoice, [['2021-05-18', 1000.0]], $this->partner)->assertOk()->assertJsonCount(1, 'payments')->assertJsonCount(2, 'costs');
        $this->assertSame([[1000.0, '2021-05-18', 'Gesellschafter']], $this->payments($invoice));
        $this->assertFalse($invoice->fresh()->isSettled());

        $this->book($invoice, [['2021-06-17', 2329.99]], $this->business)->assertOk();
        $this->assertSame([[1000.0, '2021-05-18', 'Gesellschafter'], [2329.99, '2021-06-17', 'Geschäftskonto']], $this->payments($invoice));
        $this->assertTrue($invoice->fresh()->isSettled());
        $this->assertSame('2021-06-17', $invoice->fresh()->booking_date->toDateString());
        $this->assertSame([3000.0, 329.99], $invoice->costs()->orderBy('id')->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
    }

    // KI-generiert
    public function test_sending_the_same_payments_again_changes_nothing(): void
    {
        $invoice = $this->invoice();
        $this->book($invoice, [['2021-05-18', 1000.0], ['2021-06-17', 2329.99]])->assertOk();
        $before = $this->payments($invoice);

        $this->book($invoice, [['2021-05-18', 1000.0], ['2021-06-17', 2329.99]])->assertOk();

        $this->assertSame($before, $this->payments($invoice));
    }

    // KI-generiert
    public function test_a_single_payment_of_the_full_amount_on_the_booking_date_keeps_the_automatic_one(): void
    {
        $invoice = $this->invoice();
        $payment = $invoice->payments()->sole();

        $this->book($invoice, [['2021-06-17', 3329.99]])->assertOk();

        $this->assertSame($payment->id, $invoice->payments()->sole()->id);
    }

    // KI-generiert
    public function test_payments_above_the_invoice_amount_are_rejected_and_nothing_changes(): void
    {
        $invoice = $this->invoice();

        $this->book($invoice, [['2021-05-18', 3000.0], ['2021-06-17', 2329.99]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('bookings');

        $this->assertSame([[3329.99, '2021-06-17', 'Geschäftskonto']], $this->payments($invoice));
    }

    // KI-generiert
    public function test_without_amount_cap_higher_payments_are_accepted(): void
    {
        $invoice = $this->invoice(['disable_amount_cap' => true]);

        $this->book($invoice, [['2021-05-18', 3000.0], ['2021-06-17', 2329.99]])->assertOk();

        $this->assertSame([[3000.0, '2021-05-18', 'Geschäftskonto'], [2329.99, '2021-06-17', 'Geschäftskonto']], $this->payments($invoice));
    }

    // KI-generiert
    public function test_a_payment_of_a_once_invoice_has_no_categories(): void
    {
        $invoice = $this->invoice();

        $this->postJson(route('api.invoices.bookings.store', $invoice), [
            'bookings' => [['booking_date' => '2021-05-18', 'allocations' => [['cost_category_id' => $this->category->id, 'amount' => 10]]]],
        ])->assertUnprocessable()->assertJsonValidationErrors('bookings.0.allocations');
    }

    // KI-generiert
    public function test_an_open_invoice_without_booking_date_is_paid_in_parts(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);
        $this->assertSame([], $this->payments($invoice));

        $this->book($invoice, [['2021-05-18', 1000.0]], $this->partner)->assertOk();

        $this->assertSame([[1000.0, '2021-05-18', 'Gesellschafter']], $this->payments($invoice));
        $this->assertNull($invoice->fresh()->booking_date);
    }

    // KI-generiert
    public function test_payments_can_be_listed_created_changed_and_deleted(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);

        $id = $this->postJson(route('api.invoices.payments.store', $invoice), [
            'payment_date' => '2021-05-18', 'amount' => 1000, 'account_id' => $this->partner->id,
        ])->assertCreated()->assertJsonPath('account_id', $this->partner->id)->json('id');

        $this->getJson(route('api.invoices.payments.index', $invoice))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id);

        $this->putJson(route('api.invoice-payments.update', $id), ['payment_date' => '2021-05-19', 'amount' => 1200])
            ->assertOk()->assertJsonPath('account_id', $this->business->id);
        $this->assertSame([[1200.0, '2021-05-19', 'Geschäftskonto']], $this->payments($invoice));

        $this->putJson(route('api.invoice-payments.update', $id), ['payment_date' => '2021-05-19', 'amount' => 9999])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->deleteJson(route('api.invoice-payments.destroy', $id))->assertNoContent();
        $this->assertSame([], $this->payments($invoice));
    }

    // KI-generiert: Ein Import eines Stands (export:python) bucht die Zahlungen genau so,
    // wie sie waren – ohne Betragsprüfung und ohne die Prognose neu zu rechnen.
    public function test_an_import_may_exceed_the_amount_and_skips_the_forecast(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);
        $this->mock(ForecastRefresher::class, fn (MockInterface $mock) => $mock->shouldNotReceive('refreshInvoice'));
        $flags = ['refresh_forecast' => false, 'check_amount' => false];

        $id = $this->postJson(route('api.invoices.payments.store', $invoice), [
            'payment_date' => '2021-05-18', 'amount' => 9999, ...$flags,
        ])->assertCreated()->json('id');
        $this->putJson(route('api.invoice-payments.update', $id), ['payment_date' => '2021-05-19', 'amount' => 8888, ...$flags])
            ->assertOk();
        $this->deleteJson(route('api.invoice-payments.destroy', $id).'?refresh_forecast=0')->assertNoContent();

        $this->assertSame([], $this->payments($invoice));
    }

    // KI-generiert
    public function test_without_flags_a_payment_refreshes_the_forecast_and_checks_the_amount(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);
        $this->mock(ForecastRefresher::class, fn (MockInterface $mock) => $mock->shouldReceive('refreshInvoice')->twice());

        $id = $this->postJson(route('api.invoices.payments.store', $invoice), ['payment_date' => '2021-05-18', 'amount' => 10])
            ->assertCreated()->json('id');
        $this->postJson(route('api.invoices.payments.store', $invoice), ['payment_date' => '2021-05-18', 'amount' => 9999])
            ->assertUnprocessable();
        $this->deleteJson(route('api.invoice-payments.destroy', $id))->assertNoContent();
    }

    // KI-generiert
    public function test_payments_of_a_foreign_invoice_are_forbidden(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);
        $payment = $invoice->payments()->create(['period_date' => '2021-05-06', 'payment_date' => '2021-05-18', 'amount' => 10]);

        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson(route('api.invoices.payments.index', $invoice))->assertForbidden();
        $this->postJson(route('api.invoices.payments.store', $invoice), ['payment_date' => '2021-05-18', 'amount' => 10])->assertForbidden();
        $this->putJson(route('api.invoice-payments.update', $payment), ['payment_date' => '2021-05-18', 'amount' => 10])->assertForbidden();
        $this->deleteJson(route('api.invoice-payments.destroy', $payment))->assertForbidden();
    }

    // KI-generiert
    public function test_invalid_payment_input_is_rejected(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);

        $this->postJson(route('api.invoices.payments.store', $invoice), ['payment_date' => '18.05.2021', 'amount' => 'viel'])
            ->assertUnprocessable()->assertJsonValidationErrors(['payment_date', 'amount']);
        $foreign = $this->makeManagementGroup(User::factory()->create(), kontosystem: true)->accounts()->create(['name' => 'Fremd', 'start_date' => self::START]);
        $this->postJson(route('api.invoices.payments.store', $invoice), ['payment_date' => '2021-05-18', 'amount' => 1, 'account_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
    }

    // KI-generiert: wiederkehrende Rechnung, Abbuchungen über den Jahreswechsel mit
    // wechselnder Aufteilung; die Zahlung zählt im Jahr ihres Datums.
    public function test_recurring_bookings_across_new_year_set_their_terms_and_pay_them(): void
    {
        $id = $this->postJson(route('api.invoices.store'), [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'invoice_date' => '2021-11-28', 'periodicity' => 'monthly',
            'amount' => 500, 'recurrence_start' => '2021-11-30', 'recurrence_end' => '2022-01-30',
            'costable' => "management_group:{$this->managementGroup->id}",
            'allocations' => [['cost_category_id' => $this->category->id, 'amount' => 300], ['cost_category_id' => CostCategory::where('name', 'Tilgung')->value('id'), 'amount' => 200]],
        ])->assertCreated()->json('id');
        $invoice = Invoice::findOrFail($id);
        $tilgung = CostCategory::where('name', 'Tilgung')->value('id');
        $booking = fn (string $date, float $interest) => ['booking_date' => $date, 'allocations' => [
            ['cost_category_id' => $this->category->id, 'amount' => $interest], ['cost_category_id' => $tilgung, 'amount' => 500 - $interest],
        ]];

        $this->postJson(route('api.invoices.bookings.store', $invoice), ['bookings' => [
            $booking('2021-11-30', 300), $booking('2022-01-02', 299), $booking('2022-01-31', 298),
        ], 'account_id' => $this->partner->id])->assertOk()->assertJsonCount(3, 'payments');

        $this->assertSame(
            [['2021-11-30', '2021-11-30'], ['2021-12-30', '2022-01-02'], ['2022-01-30', '2022-01-31']],
            $invoice->payments()->get()->map(fn (InvoicePayment $payment) => [$payment->period_date->toDateString(), $payment->payment_date->toDateString()])->all(),
        );
        $this->assertSame([300.0, 299.0, 298.0], $invoice->costs()->where('cost_category_id', $this->category->id)->orderBy('period_date')->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
        $this->assertTrue($invoice->fresh()->isSettled());
        $this->assertSame(['Gesellschafter'], $invoice->payments()->with('account')->get()->pluck('account.name')->unique()->values()->all());
    }
}
