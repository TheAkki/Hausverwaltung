<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Konto der Zahlungen beim Anlegen einer Rechnung (automatische Zahlung aus dem
 * Buchungsdatum) und beim Buchen von Abbuchungen über die API ("account_id"; ohne
 * Angabe das Defaultkonto) – dieselbe Logik wie der Seeder (PaymentAccounts).
 */
class InvoiceCostAccountsApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const START = '2026-01-01';

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $category;

    private Account $giro;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
        $this->managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
        $this->giro = $this->account('Giro', isDefault: true);
        $this->cash = $this->account('Kasse');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function account(string $name, bool $isDefault = false, ?ManagementGroup $managementGroup = null): Account
    {
        return ($managementGroup ?? $this->managementGroup)->accounts()->create([
            'name' => $name, 'start_date' => self::START, 'is_default' => $isDefault,
        ]);
    }

    /**
     * Einmalige, gebuchte Rechnung mit Aufteilung.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookedOnce(array $overrides = []): array
    {
        return [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'invoice_date' => '2026-02-01',
            'booking_date' => '2026-02-03',
            'periodicity' => 'once',
            'amount' => 40,
            'costable' => "management_group:{$this->managementGroup->id}",
            'allocations' => [['cost_category_id' => $this->category->id, 'amount' => 40]],
            ...$overrides,
        ];
    }

    /**
     * KI-generiert: Konten der Zahlungen der Rechnung.
     *
     * @return list<?string>
     */
    private function accountNames(Invoice $invoice): array
    {
        return $invoice->payments()->with('account')->get()->map(fn (InvoicePayment $payment) => $payment->account?->name)->all();
    }

    // KI-generiert
    public function test_a_booked_invoice_without_account_goes_to_the_default_account(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce())->assertCreated()->json('id');

        $this->assertSame(['Giro'], $this->accountNames(Invoice::findOrFail($id)));
    }

    // KI-generiert
    public function test_a_booked_invoice_goes_to_the_given_account_with_its_amount(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce(['account_id' => $this->cash->id]))->assertCreated()->json('id');

        $invoice = Invoice::findOrFail($id);
        $this->assertSame(['Kasse'], $this->accountNames($invoice));
        $this->assertEqualsWithDelta(40.0, (float) $invoice->payments()->sole()->amount, 0.001);
    }

    // KI-generiert
    public function test_the_simple_store_path_also_assigns_the_given_account(): void
    {
        $interval = $this->managementGroup->billingIntervals()->create(['start_date' => self::START, 'end_date' => '2026-12-31']);
        $payload = collect($this->bookedOnce([
            'account_id' => $this->cash->id, 'cost_category_id' => $this->category->id, 'billing_interval_id' => $interval->id,
        ]))->except('allocations')->all();

        $id = $this->postJson(route('api.invoices.store'), $payload)->assertCreated()->json('id');

        $this->assertSame(['Kasse'], $this->accountNames(Invoice::findOrFail($id)));
    }

    // KI-generiert
    public function test_an_open_invoice_gets_no_account(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce(['booking_date' => null]))->assertCreated()->json('id');

        $this->assertSame([], $this->accountNames(Invoice::findOrFail($id)));
    }

    // KI-generiert
    public function test_an_account_of_another_management_group_is_rejected_before_anything_is_created(): void
    {
        $other = $this->account('Fremd', managementGroup: $this->makeManagementGroup($this->user, kontosystem: true));

        $this->postJson(route('api.invoices.store'), $this->bookedOnce(['account_id' => $other->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->assertSame(0, Invoice::count());
    }

    // KI-generiert
    public function test_an_account_is_rejected_without_kontosystem(): void
    {
        $plain = $this->makeManagementGroup($this->user);
        $plainAccount = $this->account('Ohne', managementGroup: $plain);
        $this->postJson(route('api.invoices.store'), $this->bookedOnce([
            'account_id' => $plainAccount->id, 'costable' => "management_group:{$plain->id}",
        ]))->assertUnprocessable()->assertJsonValidationErrors(['account_id' => 'nicht aktiv']);

        $this->assertSame(0, Invoice::count());
    }

    // KI-generiert: Bezahlt wird vom Konto, angerechnet dem Mieter (Konzept.md "### Kostenzuweisung").
    public function test_a_booked_lease_invoice_goes_to_the_given_account(): void
    {
        $lease = $this->makeLease($this->user, $this->makeRentalUnit($this->user, managementUnit: $this->makeManagementUnit($this->user, $this->managementGroup)));

        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce([
            'account_id' => $this->cash->id, 'costable' => "lease:{$lease->id}",
        ]))->assertCreated()->json('id');

        $this->assertSame(['Kasse'], $this->accountNames(Invoice::findOrFail($id)));
    }

    // KI-generiert: ohne Angabe wie bei jeder anderen Zuordnung das Defaultkonto.
    public function test_a_booked_lease_invoice_without_account_goes_to_the_default_account(): void
    {
        $lease = $this->makeLease($this->user, $this->makeRentalUnit($this->user, managementUnit: $this->makeManagementUnit($this->user, $this->managementGroup)));

        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce(['costable' => "lease:{$lease->id}"]))->assertCreated()->json('id');

        $this->assertSame(['Giro'], $this->accountNames(Invoice::findOrFail($id)));
    }

    // KI-generiert: Ein Konto einer fremden Verwaltungsgruppe bleibt auch beim Mietvertrag verboten.
    public function test_a_lease_invoice_rejects_an_account_of_another_management_group(): void
    {
        $lease = $this->makeLease($this->user, $this->makeRentalUnit($this->user, managementUnit: $this->makeManagementUnit($this->user, $this->managementGroup)));
        $other = $this->account('Fremd', managementGroup: $this->makeManagementGroup($this->user, kontosystem: true));

        $this->postJson(route('api.invoices.store'), $this->bookedOnce([
            'account_id' => $other->id, 'costable' => "lease:{$lease->id}",
        ]))->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->assertSame(0, Invoice::count());
    }

    // KI-generiert
    public function test_a_kontosystem_without_accounts_rejects_a_booked_invoice(): void
    {
        $empty = $this->makeManagementGroup($this->user, kontosystem: true);

        $this->postJson(route('api.invoices.store'), $this->bookedOnce(['costable' => "management_group:{$empty->id}"]))
            ->assertUnprocessable()->assertJsonValidationErrors(['account_id' => 'kein Konto']);
    }

    // KI-generiert
    public function test_each_booking_call_assigns_its_own_account_and_keeps_earlier_ones(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce([
            'periodicity' => 'monthly', 'booking_date' => null, 'amount' => 40,
            'recurrence_start' => self::START, 'recurrence_end' => '2026-03-01',
        ]))->assertCreated()->json('id');
        $invoice = Invoice::findOrFail($id);
        $book = fn (string $date, array $extra = []) => $this->postJson(route('api.invoices.bookings.store', $invoice), [
            'bookings' => [['booking_date' => $date, 'amount' => 40]], ...$extra,
        ])->assertOk();

        $book('2026-01-02', ['account_id' => $this->cash->id]);
        $book('2026-02-02');
        // Erneut ohne Konto: die frühere Zahlung behält ihr Konto.
        $book('2026-01-02');

        $this->assertSame(['Kasse', 'Giro'], $this->accountNames($invoice));
    }

    // KI-generiert
    public function test_a_booking_with_a_foreign_account_is_rejected(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->bookedOnce([
            'periodicity' => 'monthly', 'booking_date' => null, 'recurrence_start' => self::START, 'recurrence_end' => '2026-03-01',
        ]))->assertCreated()->json('id');
        $other = $this->account('Fremd', managementGroup: $this->makeManagementGroup($this->user, kontosystem: true));

        $this->postJson(route('api.invoices.bookings.store', $id), [
            'bookings' => [['booking_date' => '2026-01-02', 'amount' => 40]], 'account_id' => $other->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
    }

    // KI-generiert
    public function test_a_booking_before_the_start_of_the_account_is_rejected(): void
    {
        $late = $this->managementGroup->accounts()->create(['name' => 'Spät', 'start_date' => '2026-05-01']);

        $this->postJson(route('api.invoices.store'), $this->bookedOnce(['account_id' => $late->id]))
            ->assertUnprocessable()->assertJsonValidationErrors(InvoicePayment::FIELD_PAYMENT_DATE);
    }
}
