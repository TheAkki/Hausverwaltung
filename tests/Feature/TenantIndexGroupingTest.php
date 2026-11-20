<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Die Mieterliste ist nach der Gruppe gruppiert, in der die Mieter angelegt sind.
 */
class TenantIndexGroupingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Group $personal;

    private Group $shared;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->personal = $this->user->groups()->first();
        $this->personal->update(['name' => 'Zuhause']);
        $this->shared = Group::create(['name' => 'Erbengemeinschaft Beispiel', 'owner_id' => $this->user->id]);
        $this->shared->users()->attach($this->user->id, ['role' => 'admin']);
    }

    private function tenant(Group $group, string $lastName, string $firstName = 'Max'): Tenant
    {
        return Tenant::create([
            'user_group_id' => $group->id, 'first_name' => $firstName, 'last_name' => $lastName,
            'street' => 'Musterstraße 1', 'postal_code' => '01234', 'city' => 'Musterstadt',
        ]);
    }

    /**
     * @return array<string, list<string>> Gruppenüberschrift => Mieternamen
     */
    private function sections(string $html): array
    {
        preg_match_all('/<tbody[^>]*data-tenant-group="\d+">(.*?)<\/tbody>/s', $html, $bodies);

        $sections = [];
        foreach ($bodies[1] as $body) {
            preg_match('/<th[^>]*>\s*(.*?)\s*<span/s', $body, $heading);
            preg_match_all('/class="hover:underline">([^<]+)</', $body, $names);
            $sections[trim($heading[1])] = $names[1];
        }

        return $sections;
    }

    public function test_tenants_are_listed_per_group_alphabetically_with_their_count(): void
    {
        $this->tenant($this->personal, 'Schulz', 'Stefan');
        $this->tenant($this->shared, 'Meier', 'Maria');
        $this->tenant($this->shared, 'Becker', 'Bernd');
        $this->tenant($this->personal, 'Albers', 'Anna');

        $response = $this->actingAs($this->user)->get(route('tenants.index'))->assertOk();

        $this->assertSame([
            'Erbengemeinschaft Beispiel' => ['Bernd Becker', 'Maria Meier'],
            'Zuhause' => ['Anna Albers', 'Stefan Schulz'],
        ], $this->sections($response->getContent()));
        $response->assertSee('(2 Mieter)', false);
    }

    public function test_the_count_covers_all_pages_and_a_group_continues_on_the_next_page(): void
    {
        foreach (range(1, 21) as $number) {
            $this->tenant($this->shared, sprintf('Mieter%02d', $number));
        }
        $this->tenant($this->personal, 'Albers');

        $first = $this->sections($this->actingAs($this->user)->get(route('tenants.index'))->getContent());
        $second = $this->actingAs($this->user)->get(route('tenants.index', ['page' => 2]));

        $this->assertSame(['Erbengemeinschaft Beispiel'], array_keys($first));
        $this->assertCount(20, $first['Erbengemeinschaft Beispiel']);
        $this->assertSame([
            'Erbengemeinschaft Beispiel' => ['Max Mieter21'],
            'Zuhause' => ['Max Albers'],
        ], $this->sections($second->getContent()));
        $second->assertSee('(21 Mieter)', false);
        $second->assertSee('(1 Mieter)', false);
    }

    public function test_tenants_of_foreign_groups_and_an_empty_list(): void
    {
        $stranger = User::factory()->create();
        $this->tenant($stranger->groups()->first(), 'Fremd');

        $response = $this->actingAs($this->user)->get(route('tenants.index'))->assertOk();

        $this->assertSame([], $this->sections($response->getContent()));
        $response->assertSee(__('Noch keine Mieter angelegt.'));
        $response->assertDontSee('Fremd');
    }

    public function test_the_count_is_translated_in_english(): void
    {
        $this->tenant($this->shared, 'Meier');
        $this->tenant($this->personal, 'Albers');
        $this->tenant($this->personal, 'Becker');

        $this->actingAs($this->user)->get(route('locale.switch', 'en'));
        $response = $this->actingAs($this->user)->get(route('tenants.index'));

        $response->assertSee('(1 tenant)', false);
        $response->assertSee('(2 tenants)', false);
    }
}
