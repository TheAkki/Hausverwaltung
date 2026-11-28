<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Abbuchungen einer einmaligen Rechnung über die API sind Teilzahlungen – dieselbe
 * Logik wie "Buchung-*" im Seeder (PartialPayments): jede mit eigenem Datum und Konto,
 * ein Rest bleibt offen, mehr als der Rechnungsbetrag wird abgelehnt.
 */
class InvoicePartialPaymentsApiTest extends TestCase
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
     * Einmalige Rechnung über 3329,99 € mit Buchungsdatum 17.6.2021.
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
            'allocations' => [['cost_category_id' => $this->category->id, 'amount' => 3329.99]],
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
     * @return list<array{0: float, 1: ?string, 2: list<string>}>
     */
    private function rows(Invoice $invoice): array
    {
        return Cost::where('invoice_id', $invoice->id)->with('accounts')->get()
            ->sortBy(fn (Cost $cost) => $cost->booking_date?->toDateString() ?? '9999')
            ->map(fn (Cost $cost) => [round((float) $cost->amount, 2), $cost->booking_date?->toDateString(), $cost->accounts->pluck('name')->all()])
            ->values()->all();
    }

    // KI-generiert
    public function test_two_payments_from_two_accounts_replace_the_automatic_booking(): void
    {
        $invoice = $this->invoice();
        $this->assertSame([[3329.99, '2021-06-17', ['Geschäftskonto']]], $this->rows($invoice), 'Voraussetzung: automatische Buchung');

        $this->book($invoice, [['2021-05-18', 1000.0]], $this->partner)->assertOk()->assertJsonCount(1, 'costs');
        $this->assertSame([[1000.0, '2021-05-18', ['Gesellschafter']], [2329.99, null, []]], $this->rows($invoice));
        $this->assertFalse($invoice->fresh()->isSettled());

        $this->book($invoice, [['2021-06-17', 2329.99]], $this->business)->assertOk();
        $this->assertSame([[1000.0, '2021-05-18', ['Gesellschafter']], [2329.99, '2021-06-17', ['Geschäftskonto']]], $this->rows($invoice));
        $this->assertTrue($invoice->fresh()->isSettled());
        $this->assertSame('2021-06-17', $invoice->fresh()->booking_date->toDateString());
    }

    // KI-generiert
    public function test_sending_the_same_payments_again_changes_nothing(): void
    {
        $invoice = $this->invoice();
        $this->book($invoice, [['2021-05-18', 1000.0], ['2021-06-17', 2329.99]])->assertOk();
        $before = $this->rows($invoice);

        $this->book($invoice, [['2021-05-18', 1000.0], ['2021-06-17', 2329.99]])->assertOk();

        $this->assertSame($before, $this->rows($invoice));
    }

    // KI-generiert
    public function test_a_single_payment_of_the_full_amount_on_the_booking_date_keeps_the_booking(): void
    {
        $invoice = $this->invoice();
        $cost = Cost::where('invoice_id', $invoice->id)->sole();

        $this->book($invoice, [['2021-06-17', 3329.99]])->assertOk();

        $this->assertSame([[3329.99, '2021-06-17', ['Geschäftskonto']]], $this->rows($invoice));
        $this->assertSame($cost->id, Cost::where('invoice_id', $invoice->id)->sole()->id);
    }

    // KI-generiert
    public function test_payments_above_the_invoice_amount_are_rejected_and_nothing_changes(): void
    {
        $invoice = $this->invoice();

        $this->book($invoice, [['2021-05-18', 3000.0], ['2021-06-17', 2329.99]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('bookings');

        $this->assertSame([[3329.99, '2021-06-17', ['Geschäftskonto']]], $this->rows($invoice));
    }

    // KI-generiert
    public function test_without_amount_cap_higher_payments_are_accepted(): void
    {
        $invoice = $this->invoice(['disable_amount_cap' => true]);

        $this->book($invoice, [['2021-05-18', 3000.0], ['2021-06-17', 2329.99]])->assertOk();

        $this->assertSame([[3000.0, '2021-05-18', ['Geschäftskonto']], [2329.99, '2021-06-17', ['Geschäftskonto']]], $this->rows($invoice));
    }

    // KI-generiert
    public function test_a_payment_for_another_category_is_rejected(): void
    {
        $invoice = $this->invoice();
        $other = CostCategory::where('name', 'Hauswart')->firstOrFail();

        $this->postJson(route('api.invoices.bookings.store', $invoice), [
            'bookings' => [['booking_date' => '2021-05-18', 'allocations' => [['cost_category_id' => $other->id, 'amount' => 10]]]],
        ])->assertUnprocessable()->assertJsonValidationErrors('bookings');
    }

    // KI-generiert
    public function test_an_open_invoice_without_booking_date_is_paid_in_parts(): void
    {
        $invoice = $this->invoice(['booking_date' => null]);
        $this->assertSame([[3329.99, null, []]], $this->rows($invoice));

        $this->book($invoice, [['2021-05-18', 1000.0]], $this->partner)->assertOk();

        $this->assertSame([[1000.0, '2021-05-18', ['Gesellschafter']], [2329.99, null, []]], $this->rows($invoice));
        $this->assertNull($invoice->fresh()->booking_date);
    }
}
