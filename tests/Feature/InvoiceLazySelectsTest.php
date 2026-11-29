<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ManagementGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Nachgeladene Auswahllisten auf der Rechnungsseite (resources/js/lazy-select.js): Jede
 * Kostenzeile rendert nur ihre gewählte Kategorie (plus Platzhalter für die Breite), die
 * vollständigen Listen stehen einmal als JSON auf der Seite. Ebenso das Ziel-Intervall
 * unter "Teilen" und der Termin der Zahlungszeilen. Mehr Zeilen bedeuten so nicht mehr
 * Optionen je Zeile.
 */
class InvoiceLazySelectsTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $water;

    private CostCategory $heating;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->water = CostCategory::create(['name' => 'Wasser', 'is_relevant_for_billing' => true]);
        $this->heating = CostCategory::create(['name' => 'Heizkosten </script><b>x</b>', 'is_relevant_for_billing' => true]);
    }

    private function interval(): BillingInterval
    {
        return $this->managementGroup->billingIntervals()->orderBy('start_date')->firstOrFail();
    }

    private function invoice(string $periodicity = 'once'): Invoice
    {
        return Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 30, 'invoice_date' => '2026-01-01', 'periodicity' => $periodicity,
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
    }

    private function cost(Invoice $invoice, CostCategory $category, string $date = '2026-01-01', $costable = null): Cost
    {
        $costable ??= $this->managementGroup;

        return Cost::create([
            'invoice_id' => $invoice->id, 'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->id,
            'billing_interval_id' => $this->interval()->id, 'cost_category_id' => $category->id, 'amount' => 10, 'period_date' => $date,
        ]);
    }

    private function show(Invoice $invoice, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->get(route('invoices.show', $invoice))->assertOk();
    }

    /**
     * @return array<string, list<array{value: int|string, label: string}>>
     */
    private function lists(string $html): array
    {
        preg_match_all('~<script type="application/json" data-lazy-option-lists>(.*?)</script>~s', $html, $matches);

        return array_merge(...array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $matches[1] ?: ['{}']));
    }

    /**
     * Inhalt aller Auswahllisten mit dem Namen.
     *
     * @return list<array{attributes: string, options: string}>
     */
    private function selects(string $html, string $name): array
    {
        preg_match_all('~<select name="'.$name.'"([^>]*)>(.*?)</select>~s', $html, $matches, PREG_SET_ORDER);

        return array_map(fn (array $match) => ['attributes' => $match[1], 'options' => $match[2]], $matches);
    }

    // KI-generiert
    public function test_each_cost_row_renders_only_its_category_and_the_list_once(): void
    {
        $invoice = $this->invoice();
        $this->cost($invoice, $this->water);
        $this->cost($invoice, $this->heating, '2026-02-01');

        $html = $this->show($invoice)->getContent();
        $selects = $this->selects($html, 'cost_category_id');

        $this->assertCount(2, $selects);
        foreach ($selects as $select) {
            $this->assertStringContainsString('data-lazy-options="categories"', $select['attributes']);
            // Gewählte Kategorie plus Platzhalter – nicht die ganze Liste.
            $this->assertSame(2, substr_count($select['options'], '<option'));
            $this->assertSame(1, substr_count($select['options'], 'data-lazy-placeholder'));
        }
        $this->assertStringContainsString('<option value="'.$this->water->id.'" selected>Wasser</option>', $selects[0]['options']);

        $names = array_column($this->lists($html)['categories'], 'label');
        $this->assertContains('Wasser', $names);
        $this->assertContains($this->heating->name, $names);
        // Die Bezeichnung ist Text: Sie beendet das JSON-Skript nicht.
        $this->assertStringNotContainsString('</script><b>x</b>', $html);
        // Platzhalter = längste Bezeichnung der Liste.
        $this->assertStringContainsString('data-lazy-placeholder>'.e(collect($names)->sortByDesc(fn ($name) => mb_strlen($name))->first()).'</option>', $selects[0]['options']);
    }

    // KI-generiert
    public function test_more_rows_do_not_add_options_per_row(): void
    {
        $invoice = $this->invoice('monthly');
        foreach (['2026-01-01', '2026-02-01', '2026-03-01'] as $date) {
            $this->cost($invoice, $this->water, $date);
        }
        $few = substr_count($this->show($invoice)->getContent(), '<option');

        foreach (['2026-04-01', '2026-05-01', '2026-06-01'] as $date) {
            $this->cost($invoice, $this->water, $date);
        }
        $many = substr_count($this->show($invoice)->getContent(), '<option');

        // Je weitere Zeile höchstens die gewählte Option und der Platzhalter – plus ein
        // Termin mehr in "Zahlung hinzufügen".
        $this->assertLessThanOrEqual($few + 3 * 3, $many);
    }

    // KI-generiert
    public function test_lease_rows_use_the_individual_categories_and_keep_another_current_one(): void
    {
        $individual = CostCategory::create(['name' => 'Schaden', 'is_relevant_for_billing' => true]);
        $this->managementGroup->costCategories()->attach($individual->id, ['allocation_key' => 'individual']);
        $this->managementGroup->costCategories()->attach($this->water->id, ['allocation_key' => 'area']);
        $lease = $this->makeLease($this->user, $this->makeRentalUnit($this->user, managementUnit: $this->makeManagementUnit($this->user, $this->managementGroup)));
        $invoice = $this->invoice();
        // Eine nicht-individuelle Kategorie am Mietvertrag (z. B. aus einem Import).
        $this->cost($invoice, $this->water, costable: $lease);

        $html = $this->show($invoice)->getContent();
        $select = $this->selects($html, 'cost_category_id')[0];
        $key = 'categories:'.$this->managementGroup->id;

        $this->assertStringContainsString('data-lazy-options="'.$key.'"', $select['attributes']);
        $this->assertStringContainsString('<option value="'.$this->water->id.'" selected>Wasser</option>', $select['options']);
        $this->assertSame([['value' => $individual->id, 'label' => 'Schaden']], $this->lists($html)[$key]);
    }

    // KI-generiert
    public function test_the_split_target_is_filled_on_opening_without_the_own_interval(): void
    {
        $invoice = $this->invoice();
        $cost = $this->cost($invoice, $this->water);
        $last = $this->interval();
        $this->managementGroup->billingIntervals()->create([
            'start_date' => $last->end_date->copy()->addDay(), 'end_date' => $last->end_date->copy()->addYear(),
        ]);
        $intervals = $this->managementGroup->billingIntervals()->orderBy('start_date')->get();
        $this->assertGreaterThan(1, $intervals->count());

        $html = $this->show($invoice)->getContent();
        $select = $this->selects($html, 'billing_interval_id')[0];
        $key = 'intervals:'.$this->managementGroup->getMorphClass().':'.$this->managementGroup->id;

        $this->assertStringContainsString('data-lazy-options="'.$key.'"', $select['attributes']);
        $this->assertStringContainsString('data-lazy-exclude="'.$cost->billing_interval_id.'"', $select['attributes']);
        $this->assertStringContainsString('required', $select['attributes']);
        $this->assertSame(1, substr_count($select['options'], '<option'));
        $this->assertEqualsCanonicalizing($intervals->pluck('id')->all(), array_column($this->lists($html)[$key], 'value'));
    }

    // KI-generiert
    public function test_payment_rows_render_only_their_term(): void
    {
        $invoice = $this->invoice('monthly');
        $this->cost($invoice, $this->water, '2026-01-01');
        $this->cost($invoice, $this->water, '2026-02-01');
        InvoicePayment::create(['invoice_id' => $invoice->id, 'period_date' => '2026-02-01', 'payment_date' => '2026-02-03', 'amount' => 10]);
        InvoicePayment::create(['invoice_id' => $invoice->id, 'period_date' => '2026-03-15', 'payment_date' => '2026-03-16', 'amount' => 5]);

        $html = $this->show($invoice)->getContent();
        $rows = array_values(array_filter($this->selects($html, 'period_date'), fn (array $select) => str_contains($select['attributes'], 'data-lazy-options="terms"')));

        $this->assertCount(2, $rows);
        $this->assertSame('<option value="2026-02-01" selected>01.02.2026</option>', trim($rows[0]['options']));
        $this->assertStringContainsString('<option value="2026-03-15" selected>'.__(':date (ohne Kostenzeile)', ['date' => '15.03.2026']).'</option>', $rows[1]['options']);
        $this->assertSame([['value' => '2026-01-01', 'label' => '01.01.2026'], ['value' => '2026-02-01', 'label' => '01.02.2026']], $this->lists($html)['terms']);
    }

    // KI-generiert
    public function test_saving_another_field_without_opening_the_list_keeps_the_category(): void
    {
        $invoice = $this->invoice();
        $cost = $this->cost($invoice, $this->heating);

        // Das Formular schickt die einzige vorgerenderte Option – die bisherige Kategorie.
        $this->actingAs($this->user)->put(route('costs.update', $cost), [
            'billing_interval_id' => $cost->billing_interval_id, 'period_date' => '2026-03-01',
            'cost_category_id' => $this->heating->id, 'amount' => '12,50',
        ])->assertRedirect();

        $this->assertSame($this->heating->id, $cost->fresh()->cost_category_id);
        $this->assertSame('2026-03-01', $cost->fresh()->period_date->toDateString());
    }

    // KI-generiert
    public function test_a_viewer_gets_no_lists_and_no_selects(): void
    {
        $invoice = $this->invoice('monthly');
        $this->cost($invoice, $this->water);
        InvoicePayment::create(['invoice_id' => $invoice->id, 'period_date' => '2026-01-01', 'payment_date' => '2026-01-03', 'amount' => 10]);
        $viewer = User::factory()->create();
        Group::findOrFail($this->managementGroup->user_group_id)->users()->attach($viewer->id, ['role' => 'viewer']);

        $html = $this->show($invoice, $viewer)->getContent();

        $this->assertStringNotContainsString('data-lazy-option-lists', $html);
        $this->assertStringNotContainsString('data-lazy-options', $html);
    }
}
