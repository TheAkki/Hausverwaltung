<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Konzept.md "### Kosten": Die Hauptkategorie bestimmt Abrechnungs- und Steuerrelevanz
 * ihrer Unterkategorien – auch wenn sie erst nach ihnen angelegt wird (z. B. im Seeder,
 * wo "Werbungskosten::Garten" vor "Werbungskosten" stehen kann).
 */
class CostCategoryLateMainCategoryTest extends TestCase
{
    use RefreshDatabase;

    private function category(string $name, ?int $groupId, bool $billing = true, bool $tax = true): CostCategory
    {
        return CostCategory::create([
            'user_group_id' => $groupId, 'name' => $name, 'is_relevant_for_billing' => $billing, 'is_tax_relevant' => $tax,
        ]);
    }

    // KI-generiert
    public function test_a_main_category_created_after_its_subcategories_passes_its_flags_on(): void
    {
        $groupId = User::factory()->create()->groups()->first()->id;
        $deep = $this->category('Werbungskosten::Garten::Werkzeug', $groupId);
        $sub = $this->category('Werbungskosten::Garten', $groupId);

        $this->category('Werbungskosten', $groupId, billing: false, tax: true);

        foreach ([$deep, $sub] as $category) {
            $category->refresh();
            $this->assertFalse($category->is_relevant_for_billing, $category->name);
            $this->assertTrue($category->is_tax_relevant, $category->name);
        }
    }

    // KI-generiert
    public function test_a_late_main_category_only_affects_subcategories_of_its_own_group(): void
    {
        $mine = User::factory()->create()->groups()->first()->id;
        $other = User::factory()->create()->groups()->first()->id;
        $foreign = $this->category('Werbungskosten::Garten', $other);

        $this->category('Werbungskosten', $mine, billing: false, tax: false);

        $foreign->refresh();
        $this->assertTrue($foreign->is_relevant_for_billing);
        $this->assertTrue($foreign->is_tax_relevant);
    }

    // KI-generiert
    public function test_a_late_system_main_category_affects_subcategories_in_every_group(): void
    {
        $sub = $this->category('Spende::Verein', User::factory()->create()->groups()->first()->id);

        $this->category('Spende', null, billing: false, tax: false);

        $sub->refresh();
        $this->assertFalse($sub->is_relevant_for_billing);
        $this->assertFalse($sub->is_tax_relevant);
    }

    // KI-generiert
    public function test_a_similarly_named_category_is_not_a_subcategory(): void
    {
        $groupId = User::factory()->create()->groups()->first()->id;
        $lookalike = $this->category('Werbungskostenpauschale', $groupId);

        $this->category('Werbungskosten', $groupId, billing: false, tax: false);

        $this->assertTrue($lookalike->refresh()->is_relevant_for_billing);
    }
}
