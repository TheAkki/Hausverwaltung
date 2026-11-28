<?php

// KI-generiert

namespace Tests\Unit\InvoiceSeries;

use App\Exceptions\GroupMismatchException;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\SeriesRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Fachliche Regeln beim Anlegen und Ändern einer Serie (SeriesRecorder) und beim
 * Zuordnen einer Rechnung (SeriesMembership über InvoiceObserver).
 */
class SeriesRecorderTest extends TestCase
{
    use BuildsInvoiceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->buildFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{cost_category_id: int, amount: float}>|null  $allocations
     */
    private function create(array $attributes = [], ?array $allocations = null): InvoiceSeries
    {
        return app(SeriesRecorder::class)->create($this->managementGroup, [
            'invoice_issuer_id' => $this->issuer->id,
            'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => '2025-01-01',
            'recurrence_end' => '2026-12-31',
            ...$attributes,
        ], $allocations ?? [['cost_category_id' => $this->interest->id, 'amount' => 6]]);
    }

    /**
     * @param  callable(): mixed  $action
     */
    private function assertRejected(string $field, callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());

            return;
        }

        $this->fail("Erwartet: Validierungsfehler am Feld {$field}.");
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function onceInvoice(array $attributes = []): Invoice
    {
        return $this->invoice(['periodicity' => Invoice::PERIODICITY_ONCE, ...$attributes]);
    }

    private function otherIssuer(): InvoiceIssuer
    {
        return InvoiceIssuer::create(['name' => 'Andere Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
    }

    // KI-generiert
    public function test_a_series_is_created_with_its_allocations_and_normalized_fields(): void
    {
        $series = $this->create(['description' => '  Karte  ', 'recurrence_end' => '']);

        $this->assertSame('Karte', $series->description);
        $this->assertNull($series->recurrence_end);
        $this->assertSame(6.0, $series->startAmount());
        $this->assertSame('Bank – Karte', $series->label());
        $this->assertSame('Jährlich', $series->periodicityLabel());
    }

    // KI-generiert
    public function test_the_label_falls_back_to_the_periodicity(): void
    {
        $this->assertSame('Bank – Jährlich', $this->create()->label());
    }

    // KI-generiert
    public function test_only_monthly_quarterly_and_yearly_are_allowed(): void
    {
        foreach ([Invoice::PERIODICITY_ONCE, Invoice::PERIODICITY_WEEKLY, Invoice::PERIODICITY_MANUAL, 'täglich'] as $periodicity) {
            $this->assertRejected(SeriesRecorder::FIELD_PERIODICITY, fn () => $this->create(['periodicity' => $periodicity]));
        }

        $this->assertSame(0, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_the_end_must_not_lie_before_the_start(): void
    {
        $this->assertRejected(SeriesRecorder::FIELD_END, fn () => $this->create(['recurrence_end' => '2024-12-31']));
        $this->assertSame('2025-01-01', $this->create(['recurrence_end' => '2025-01-01'])->recurrence_end->toDateString());
    }

    // KI-generiert
    public function test_at_least_one_category_is_required(): void
    {
        $this->assertRejected(SeriesRecorder::FIELD_ALLOCATIONS, fn () => $this->create([], []));
    }

    // KI-generiert
    public function test_a_category_may_appear_only_once(): void
    {
        $this->assertRejected(SeriesRecorder::FIELD_ALLOCATIONS, fn () => $this->create([], [
            ['cost_category_id' => $this->interest->id, 'amount' => 1],
            ['cost_category_id' => $this->interest->id, 'amount' => 2],
        ]));
    }

    // KI-generiert
    public function test_an_unknown_category_is_rejected(): void
    {
        $this->assertRejected(SeriesRecorder::FIELD_ALLOCATIONS, fn () => $this->create([], [['cost_category_id' => 999999, 'amount' => 1]]));
    }

    // KI-generiert
    public function test_a_category_of_another_group_is_rejected(): void
    {
        $foreign = CostCategory::create(['name' => 'Fremd', 'user_group_id' => Group::create(['name' => 'Andere', 'owner_id' => User::factory()->create()->id])->id]);

        $this->expectException(GroupMismatchException::class);

        $this->create([], [['cost_category_id' => $foreign->id, 'amount' => 1]]);
    }

    // KI-generiert
    public function test_an_issuer_of_another_group_is_rejected(): void
    {
        $other = Group::create(['name' => 'Andere', 'owner_id' => User::factory()->create()->id]);
        $foreign = InvoiceIssuer::create(['name' => 'Fremd', 'street' => 'A', 'postal_code' => '1', 'city' => 'B', 'user_group_id' => $other->id]);

        $this->expectException(GroupMismatchException::class);

        $this->create(['invoice_issuer_id' => $foreign->id]);
    }

    // KI-generiert
    public function test_the_account_must_belong_to_the_issuer(): void
    {
        $otherIssuer = $this->otherIssuer();
        $account = InvoiceIssuerAccount::create(['invoice_issuer_id' => $otherIssuer->id, 'customer_number' => '1']);

        $this->expectException(GroupMismatchException::class);

        $this->create(['invoice_issuer_account_id' => $account->id]);
    }

    // KI-generiert
    public function test_update_keeps_unspecified_fields_and_replaces_the_allocation(): void
    {
        $series = $this->create(['description' => 'Karte']);

        $updated = app(SeriesRecorder::class)->update($series, ['recurrence_end' => '2027-12-31'], [
            ['cost_category_id' => $this->repayment->id, 'amount' => 8],
        ]);

        $this->assertSame('Karte', $updated->description);
        $this->assertSame('2027-12-31', $updated->recurrence_end->toDateString());
        $this->assertSame([$this->repayment->id], $updated->allocations->pluck('cost_category_id')->all());
        $this->assertSame(8.0, (float) $updated->forecastCosts()->first()->amount);
    }

    // KI-generiert
    public function test_update_without_allocations_keeps_them(): void
    {
        $series = $this->create();

        $updated = app(SeriesRecorder::class)->update($series, ['description' => 'Neu'], null);

        $this->assertSame([$this->interest->id], $updated->allocations->pluck('cost_category_id')->all());
    }

    // KI-generiert
    public function test_changing_the_issuer_resets_the_account_unless_one_is_given(): void
    {
        $account = InvoiceIssuerAccount::create(['invoice_issuer_id' => $this->issuer->id, 'customer_number' => '1']);
        $series = $this->create(['invoice_issuer_account_id' => $account->id]);
        $otherIssuer = $this->otherIssuer();

        $updated = app(SeriesRecorder::class)->update($series, ['invoice_issuer_id' => $otherIssuer->id], null);

        $this->assertNull($updated->invoice_issuer_account_id);
    }

    // KI-generiert
    public function test_an_issuer_change_is_rejected_while_invoices_belong_to_the_series(): void
    {
        $series = $this->create();
        $this->onceInvoice([InvoiceSeries::FIELD_SERIES => $series->id]);
        $otherIssuer = $this->otherIssuer();

        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => app(SeriesRecorder::class)->update($series, ['invoice_issuer_id' => $otherIssuer->id], null));
        $this->assertSame($this->issuer->id, $series->fresh()->invoice_issuer_id);
    }

    // KI-generiert
    public function test_a_once_invoice_of_the_same_issuer_and_group_may_belong_to_the_series(): void
    {
        $series = $this->create();

        $invoice = $this->onceInvoice([InvoiceSeries::FIELD_SERIES => $series->id]);

        $this->assertTrue($invoice->series->is($series));
        $this->assertSame([$invoice->id], $series->invoices()->pluck('id')->all());
    }

    // KI-generiert
    public function test_a_recurring_invoice_may_not_belong_to_a_series(): void
    {
        $series = $this->create();

        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => $this->invoice([InvoiceSeries::FIELD_SERIES => $series->id]));
    }

    // KI-generiert
    public function test_an_invoice_of_another_issuer_may_not_belong_to_the_series(): void
    {
        $series = $this->create();
        $otherIssuer = $this->otherIssuer();

        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => $this->onceInvoice([
            'invoice_issuer_id' => $otherIssuer->id, InvoiceSeries::FIELD_SERIES => $series->id,
        ]));
    }

    // KI-generiert
    public function test_an_invoice_of_another_management_group_may_not_belong_to_the_series(): void
    {
        $series = $this->create();
        $other = ManagementGroup::create(['description' => 'Andere', 'user_group_id' => $this->managementGroup->user_group_id]);

        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => $this->onceInvoice([
            'costable_id' => $other->id, InvoiceSeries::FIELD_SERIES => $series->id,
        ]));
    }

    // KI-generiert
    public function test_an_invoice_without_assignment_may_not_belong_to_a_series(): void
    {
        $series = $this->create();

        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => $this->onceInvoice([
            'costable_type' => null, 'costable_id' => null, InvoiceSeries::FIELD_SERIES => $series->id,
        ]));
    }

    // KI-generiert
    public function test_a_missing_series_is_rejected(): void
    {
        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => $this->onceInvoice([InvoiceSeries::FIELD_SERIES => 999999]));
    }

    // KI-generiert
    public function test_changing_an_invoice_to_recurring_is_rejected_while_it_belongs_to_a_series(): void
    {
        $series = $this->create();
        $invoice = $this->onceInvoice([InvoiceSeries::FIELD_SERIES => $series->id]);

        $this->assertRejected(InvoiceSeries::FIELD_SERIES, fn () => $invoice->update(['periodicity' => Invoice::PERIODICITY_MONTHLY]));
    }
}
