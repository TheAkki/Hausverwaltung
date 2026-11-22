<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Suchdialog der Rechnungsübersicht: Gleichnamige Kategorien verschiedener Gruppen
 * (z. B. persönliche Gruppe und GbR) erscheinen einmal; die Suche findet Rechnungen
 * mit jeder sichtbaren Kategorie dieses Namens.
 */
class InvoiceSearchCategoryTest extends TestCase
{
    use RefreshDatabase;

    private const CATEGORY = 'Lohnkosten';

    private User $user;

    /** @var array<string, array{CostCategory, Invoice}> */
    private array $byGroup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $shared = Group::create(['name' => 'GbR', 'owner_id' => $this->user->id]);
        $shared->users()->attach($this->user->id, ['role' => 'admin']);
        $foreign = User::factory()->create()->personalGroup();

        foreach (['persönlich' => $this->user->personalGroup(), 'GbR' => $shared, 'fremd' => $foreign] as $key => $group) {
            $this->byGroup[$key] = $this->invoiceWithCategory($group, "Rechnung {$key}");
        }
    }

    /**
     * @return array{CostCategory, Invoice}
     */
    private function invoiceWithCategory(Group $group, string $description): array
    {
        $category = CostCategory::create(['name' => self::CATEGORY, 'user_group_id' => $group->id, 'is_relevant_for_billing' => true]);
        $managementGroup = ManagementGroup::create(['description' => "VG {$description}", 'user_group_id' => $group->id]);
        $issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Lohnbüro', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'description' => $description, 'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        $invoice->costs()->create([
            'cost_category_id' => $category->id, 'amount' => 10, 'period_date' => '2026-01-01',
            'billing_interval_id' => $managementGroup->billingIntervals()->first()->id,
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);

        return [$category, $invoice];
    }

    private function search(int $categoryId): string
    {
        return $this->actingAs($this->user)->get(route('invoices.index', ['cost_category_id' => $categoryId]))->assertOk()->getContent();
    }

    // KI-generiert
    public function test_a_category_name_is_offered_only_once(): void
    {
        $html = $this->actingAs($this->user)->get(route('invoices.index'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '>'.self::CATEGORY.'</option>'));
    }

    // KI-generiert
    public function test_searching_by_a_category_finds_it_in_every_visible_group(): void
    {
        foreach (['persönlich', 'GbR'] as $chosen) {
            $html = $this->search($this->byGroup[$chosen][0]->id);

            $this->assertStringContainsString('Rechnung persönlich', $html, $chosen);
            $this->assertStringContainsString('Rechnung GbR', $html, $chosen);
            $this->assertStringNotContainsString('Rechnung fremd', $html, $chosen);
        }
    }

    // KI-generiert
    public function test_a_foreign_or_unknown_category_finds_nothing(): void
    {
        foreach ([$this->byGroup['fremd'][0]->id, 999999] as $categoryId) {
            $html = $this->search($categoryId);

            $this->assertStringNotContainsString('Rechnung persönlich', $html);
            $this->assertStringNotContainsString('Rechnung GbR', $html);
        }
    }
}
