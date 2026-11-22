<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Die Kategorienliste (/cost-categories) ist nach Herkunft gruppiert: zuerst
 * "Systemweit", dann je Benutzergruppe alphabetisch; Unterkategorien stehen eingerückt
 * unter ihrer Überkategorie, sofern die im selben Abschnitt steht.
 */
class CostCategoryOriginSectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['name' => 'Erika']);
    }

    private function category(string $name, ?Group $group = null): CostCategory
    {
        return CostCategory::create([
            'user_group_id' => $group?->id, 'name' => $name, 'is_relevant_for_billing' => false, 'is_tax_relevant' => false,
        ]);
    }

    private function sharedGroup(string $name): Group
    {
        $group = Group::create(['name' => $name, 'owner_id' => $this->user->id]);
        $group->users()->attach($this->user->id, ['role' => 'admin']);

        return $group;
    }

    private function page(): string
    {
        return $this->actingAs($this->user)->get(route('cost-categories.index'))->assertOk()->getContent();
    }

    /**
     * Inhalt des Abschnitts einer Herkunft (vom Abschnittsbeginn bis zum nächsten).
     */
    private function section(string $html, string $label): string
    {
        $start = strpos($html, 'data-origin="'.e($label).'"');
        $this->assertNotFalse($start, "Abschnitt {$label} fehlt.");
        $end = strpos($html, '</tbody>', $start);

        return substr($html, $start, $end - $start);
    }

    // KI-generiert
    public function test_system_categories_come_first_then_groups_alphabetically(): void
    {
        $personal = $this->user->groups()->first();
        $this->category('Zinsen');
        $this->category('Eigene', $personal);
        $this->category('Geteilt', $this->sharedGroup('Alpha GbR'));

        $html = $this->page();

        $positions = array_map(fn (string $label) => strpos($html, 'data-origin="'.e($label).'"'), ['Systemweit', 'Alpha GbR', $personal->name]);
        $this->assertSame($positions, collect($positions)->sort()->values()->all());
        $this->assertNotContains(false, $positions);
        $this->assertStringContainsString('Zinsen', $this->section($html, 'Systemweit'));
        $this->assertStringContainsString('Geteilt', $this->section($html, 'Alpha GbR'));
        $this->assertStringContainsString('Eigene', $this->section($html, $personal->name));
        $this->assertStringNotContainsString('Eigene', $this->section($html, 'Systemweit'));
    }

    // KI-generiert
    public function test_each_section_shows_its_origin_and_count(): void
    {
        $this->category('Heizkosten');
        $this->category('Zinsen');

        $this->actingAs($this->user)->get(route('cost-categories.index'))
            ->assertOk()
            ->assertSeeInOrder(['Herkunft', 'Systemweit', '(2)'])
            ->assertDontSee('<th class="px-6 py-3">Herkunft</th>', false);
    }

    // KI-generiert
    public function test_a_subcategory_is_indented_under_its_parent_in_the_same_section(): void
    {
        $this->category('Hauswart');
        $this->category('Hauswart::Winterdienst');

        $section = $this->section($this->page(), 'Systemweit');

        $this->assertStringContainsString('└', $section);
        $this->assertStringContainsString('Winterdienst', $section);
        $this->assertStringNotContainsString('Hauswart::Winterdienst', $section);
    }

    // KI-generiert
    public function test_a_subcategory_whose_parent_is_in_another_section_shows_its_full_name(): void
    {
        $this->category('Erhaltungsaufwand');
        $this->category('Erhaltungsaufwand::Reinigung', $this->user->groups()->first());

        $section = $this->section($this->page(), $this->user->groups()->first()->name);

        $this->assertStringContainsString('Erhaltungsaufwand::Reinigung', $section);
        $this->assertStringNotContainsString('└', $section);
    }

    // KI-generiert
    public function test_without_any_category_the_page_still_renders(): void
    {
        $this->actingAs($this->user)->get(route('cost-categories.index'))
            ->assertOk()
            ->assertDontSee('data-origin', false);
    }

    // KI-generiert
    public function test_the_section_heading_is_translated(): void
    {
        $this->category('Zinsen');

        $this->actingAs($this->user)->withSession(['locale' => 'en'])->get(route('cost-categories.index'))
            ->assertOk()
            ->assertSee('System-wide', false);
    }
}
