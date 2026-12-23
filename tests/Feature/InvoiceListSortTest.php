<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Services\InvoiceListSort;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\TestCase;

/**
 * Sortierbare Spalten der Übersicht aller Rechnungen (InvoiceListSort): jede Spalte in
 * beiden Richtungen, leere Werte hinten, Sortierung über alle Seiten der Paginierung
 * und das Erhalten der Sortierung in Links und Suchformular.
 */
class InvoiceListSortTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    /** @var array<string, Invoice> */
    private array $invoices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();
    }

    private function issuer(string $name, ?string $firstName = null): InvoiceIssuer
    {
        return InvoiceIssuer::create([
            'user_group_id' => $this->managementGroup->user_group_id, 'name' => $name, 'first_name' => $firstName,
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
    }

    private function invoice(InvoiceIssuer $issuer, Model $costable, array $attributes): Invoice
    {
        return Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->id,
            'periodicity' => Invoice::PERIODICITY_ONCE, ...$attributes,
        ]);
    }

    /**
     * Vier Rechnungen, die sich in jeder Spalte anders ordnen (A–D).
     */
    private function makeFixture(): void
    {
        $lease = $this->makeLease();
        $rentalUnit = $lease->rentalUnit;
        $managementUnit = $rentalUnit->managementUnit;

        $this->invoices['A'] = $this->invoice($this->issuer('Zeta Werke'), $this->managementGroup, [
            'invoice_date' => '2026-03-01', 'booking_date' => '2026-03-05', 'amount' => 50, 'description' => 'beta',
        ]);
        $this->invoices['B'] = $this->invoice($this->issuer('Alpha', 'Berta'), $lease, [
            'invoice_date' => '2026-01-01', 'amount' => 300, 'description' => 'Alpha', 'periodicity' => Invoice::PERIODICITY_MONTHLY,
        ]);
        $this->invoices['B']->payments()->create(['period_date' => '2026-04-01', 'payment_date' => '2026-04-01', 'amount' => 150]);
        $this->invoices['B']->payments()->create(['period_date' => '2026-02-01', 'payment_date' => '2026-02-01', 'amount' => 150]);
        $this->invoices['C'] = $this->invoice($this->issuer('alpha', 'Anna'), $managementUnit, [
            'invoice_date' => '2026-02-01', 'amount' => 10,
        ]);
        $this->invoices['D'] = $this->invoice($this->issuer('Mitte'), $rentalUnit, [
            'invoice_date' => '2026-04-01', 'amount' => 1000, 'description' => 'gamma', 'periodicity' => Invoice::PERIODICITY_YEARLY,
        ]);
    }

    /** @return list<string> Buchstaben der Rechnungen in der angezeigten Reihenfolge */
    private function sortedLetters(array $query): array
    {
        $ids = $this->actingAs($this->owner)->get(route('invoices.index', ['show_completed' => 1, ...$query]))
            ->assertOk()->viewData('invoices')->pluck('id')->all();
        $letters = array_flip(array_map(fn (Invoice $invoice) => $invoice->id, $this->invoices));

        return array_map(fn (int $id) => $letters[$id], $ids);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function columns(): array
    {
        return [
            'Rechnungsdatum' => [InvoiceListSort::COLUMN_INVOICE_DATE, ['B', 'C', 'A', 'D'], ['D', 'A', 'C', 'B']],
            // Leere Werte (C: kein Buchungsdatum, D: keine Zahlung) hinten, untereinander neueste zuerst.
            'Buchungsbeginn' => [InvoiceListSort::COLUMN_BOOKING_START, ['B', 'A', 'D', 'C'], ['A', 'B', 'D', 'C']],
            'Buchungsende' => [InvoiceListSort::COLUMN_BOOKING_END, ['B', 'D', 'A', 'C'], ['B', 'D', 'A', 'C']],
            'Rechnungssteller nach Name, dann Vorname' => [InvoiceListSort::COLUMN_ISSUER, ['C', 'B', 'D', 'A'], ['A', 'D', 'B', 'C']],
            'Beschreibung ohne Groß-/Kleinschreibung' => [InvoiceListSort::COLUMN_DESCRIPTION, ['B', 'A', 'D', 'C'], ['D', 'A', 'B', 'C']],
            'Betrag' => [InvoiceListSort::COLUMN_AMOUNT, ['C', 'A', 'B', 'D'], ['D', 'B', 'A', 'C']],
            'Periodizität' => [InvoiceListSort::COLUMN_PERIODICITY, ['A', 'C', 'B', 'D'], ['D', 'B', 'A', 'C']],
            'Zuordnungsebene' => [InvoiceListSort::COLUMN_COSTABLE, ['A', 'C', 'D', 'B'], ['B', 'D', 'C', 'A']],
        ];
    }

    /**
     * @param  list<string>  $ascending
     * @param  list<string>  $descending
     */
    #[DataProvider('columns')]
    public function test_each_column_sorts_in_both_directions(string $column, array $ascending, array $descending): void
    {
        $this->makeFixture();

        $this->assertSame($ascending, $this->sortedLetters(['sort' => $column, 'direction' => 'asc']));
        $this->assertSame($descending, $this->sortedLetters(['sort' => $column, 'direction' => 'desc']));
    }

    public function test_without_or_with_an_invalid_sort_the_newest_invoice_comes_first(): void
    {
        $this->makeFixture();

        $this->assertSame(['D', 'A', 'C', 'B'], $this->sortedLetters([]));
        $this->assertSame(['D', 'A', 'C', 'B'], $this->sortedLetters(['sort' => 'id) desc --', 'direction' => 'asc']));
        $this->assertSame(['C', 'A', 'B', 'D'], $this->sortedLetters(['sort' => 'amount', 'direction' => 'down']));
    }

    public function test_sorting_spans_all_pages_of_the_pagination(): void
    {
        $issuer = $this->issuer('Versorger');

        // Der kleinste Betrag ist die älteste Rechnung: ohne Sortierung stünde er auf Seite 2.
        foreach (range(1, 21) as $amount) {
            $this->invoice($issuer, $this->managementGroup, ['invoice_date' => Carbon::parse(self::START)->addDays($amount)->toDateString(), 'amount' => $amount]);
        }

        $page = fn (int $number) => $this->actingAs($this->owner)
            ->get(route('invoices.index', ['show_completed' => 1, 'sort' => 'amount', 'direction' => 'asc', 'page' => $number]))
            ->viewData('invoices');

        $this->assertSame(range(1, 20), $page(1)->pluck('amount')->map(fn ($amount) => (int) $amount)->all());
        $this->assertSame([21], $page(2)->pluck('amount')->map(fn ($amount) => (int) $amount)->all());
        $this->assertStringContainsString('sort=amount', $page(1)->nextPageUrl());
    }

    public function test_sorting_does_not_reveal_foreign_invoices(): void
    {
        $this->makeFixture();
        $foreignGroup = $this->foreignManagementGroup();
        $foreign = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::create(['user_group_id' => $foreignGroup->user_group_id, 'name' => 'Aaa', 'street' => 'A', 'postal_code' => '1', 'city' => 'B'])->id,
            'costable_type' => $foreignGroup->getMorphClass(), 'costable_id' => $foreignGroup->id,
            'invoice_date' => '2026-01-01', 'amount' => 1, 'periodicity' => Invoice::PERIODICITY_ONCE,
        ]);

        $ids = $this->actingAs($this->owner)->get(route('invoices.index', ['show_completed' => 1, 'sort' => 'issuer']))
            ->viewData('invoices')->pluck('id');

        $this->assertNotContains($foreign->id, $ids);
        $this->assertCount(4, $ids);
    }

    public function test_the_headers_link_to_the_next_direction_and_keep_the_filters(): void
    {
        $this->makeFixture();

        $response = $this->actingAs($this->owner)->get(route('invoices.index', ['show_completed' => 1, 'sort' => 'amount', 'direction' => 'asc', 'page' => 1]));

        $response->assertSee('aria-sort="ascending" data-sort-column="amount"', false)
            ->assertSee('aria-sort="none" data-sort-column="invoice_date"', false)
            ->assertSee('/invoices?show_completed=1&amp;sort=amount&amp;direction=desc"', false)
            ->assertSee('/invoices?show_completed=1&amp;sort=issuer&amp;direction=asc"', false)
            ->assertSee(__('Sortieren nach :column', ['column' => __('Betrag')]));
    }

    public function test_the_search_form_keeps_a_chosen_sort_only(): void
    {
        $this->makeFixture();

        $this->actingAs($this->owner)->get(route('invoices.index', ['sort' => 'amount', 'direction' => 'desc']))
            ->assertSee('<input type="hidden" name="sort" value="amount">', false)
            ->assertSee('<input type="hidden" name="direction" value="desc">', false);
        $this->actingAs($this->owner)->get(route('invoices.index', ['sort' => ['amount'], 'direction' => 'x']))
            ->assertSee('<input type="hidden" name="sort" value="invoice_date">', false)
            ->assertSee('<input type="hidden" name="direction" value="desc">', false);
        $this->actingAs($this->owner)->get(route('invoices.index'))
            ->assertDontSee('<input type="hidden" name="sort"', false);
    }
}
