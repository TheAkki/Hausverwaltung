<?php

namespace Tests\Feature;

use App\Models\BillingInterval;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\BillingTemplateSeeder;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * KI-generiert: Die Betriebskostenabrechnung akzeptiert nur Abrechnungsintervalle der
 * Verwaltungsgruppe ihrer Verwaltungseinheit. Ein fremdes Intervall ergibt 404, auch wenn
 * der Benutzer die andere Verwaltungsgruppe sehen darf (sonst würden Zeitraum und Kosten
 * verschiedener Verwaltungsgruppen vermischt). Alle Namen sind fiktiv.
 */
class BillingStatementIntervalOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ManagementUnit $managementUnit;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->seed(BillingTemplateSeeder::class);

        $this->user = User::factory()->create();
        $managementGroup = $this->makeManagementGroup($this->user, 'Gruppe A');
        $this->managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Beispielweg 1', 'postal_code' => '00000', 'city' => 'Beispielstadt',
        ]);
        $rentalUnit = $this->managementUnit->rentalUnits()->create([
            'type' => 'Wohnung', 'size' => 50, 'is_relevant_for_billing' => true,
        ]);
        $tenant = Tenant::create([
            'first_name' => 'Erika', 'last_name' => 'Beispiel',
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
        $this->lease = Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01',
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 400,
        ]);
        $this->lease->tenants()->attach($tenant->id);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function statementRoutes(): array
    {
        return [
            'Vorschau' => ['billing-statements.show', false],
            'PDF' => ['billing-statements.pdf', false],
            'ZIP' => ['billing-statements.zip', false],
            'Vorschau Mietvertrag' => ['billing-statements.show-lease', true],
            'PDF Mietvertrag' => ['billing-statements.pdf-lease', true],
        ];
    }

    #[DataProvider('statementRoutes')]
    public function test_the_own_interval_is_rendered(string $routeName, bool $withLease): void
    {
        $this->actingAs($this->user)
            ->get($this->statementUrl($routeName, $withLease, $this->ownInterval()))
            ->assertOk();
    }

    #[DataProvider('statementRoutes')]
    public function test_an_interval_of_another_visible_management_group_is_not_found(string $routeName, bool $withLease): void
    {
        $foreignInterval = $this->intervalOf($this->makeManagementGroup($this->user, 'Gruppe B'));

        $this->actingAs($this->user)
            ->get($this->statementUrl($routeName, $withLease, $foreignInterval))
            ->assertNotFound();
    }

    #[DataProvider('statementRoutes')]
    public function test_an_interval_of_a_foreign_users_management_group_is_not_found(string $routeName, bool $withLease): void
    {
        $foreignInterval = $this->intervalOf($this->makeManagementGroup(User::factory()->create(), 'Fremde Gruppe'));

        $this->actingAs($this->user)
            ->get($this->statementUrl($routeName, $withLease, $foreignInterval))
            ->assertNotFound();
    }

    public function test_an_outsider_is_forbidden_before_the_interval_is_checked(): void
    {
        $foreignInterval = $this->intervalOf($this->makeManagementGroup($this->user, 'Gruppe B'));

        $this->actingAs(User::factory()->create())
            ->get($this->statementUrl('billing-statements.show', false, $foreignInterval))
            ->assertForbidden();
    }

    private function makeManagementGroup(User $owner, string $description): ManagementGroup
    {
        return ManagementGroup::create([
            'description' => $description,
            'user_group_id' => $owner->groups()->first()->id,
        ]);
    }

    private function ownInterval(): BillingInterval
    {
        return $this->intervalOf($this->managementUnit->managementGroup);
    }

    private function intervalOf(ManagementGroup $managementGroup): BillingInterval
    {
        return $managementGroup->billingIntervals()->firstOrFail();
    }

    private function statementUrl(string $routeName, bool $withLease, BillingInterval $billingInterval): string
    {
        $parameters = [$this->managementUnit, $billingInterval];

        return route($routeName, $withLease ? [...$parameters, $this->lease] : $parameters);
    }
}
