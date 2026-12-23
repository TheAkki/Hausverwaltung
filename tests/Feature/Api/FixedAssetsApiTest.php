<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\FixedAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\TestCase;

/**
 * REST-API des Anlageverzeichnisses und der Block "depreciation" der Steuerübersicht
 * (Konzept.md "#### Abschreibungen (AfA)").
 */
class FixedAssetsApiTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem(false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'management_group_id' => $this->managementGroup->id,
            'type' => FixedAsset::TYPE_BUILDING,
            'description' => 'Wohngebäude',
            'acquisition_date' => '2026-03-01',
            'acquisition_cost' => 300000,
            'depreciation_rate' => 2,
            ...$overrides,
        ];
    }

    // KI-generiert
    public function test_an_asset_is_created_and_returned_with_its_plan(): void
    {
        Sanctum::actingAs($this->owner, ['*']);

        $response = $this->postJson(route('api.fixed-assets.store'), $this->payload())->assertCreated();

        $response->assertJsonPath('description', 'Wohngebäude')
            ->assertJsonPath('plan.0.year', 2026)
            ->assertJsonPath('plan.0.depreciation', 5000)
            ->assertJsonPath('plan.1.depreciation', 6000);
        $this->assertSame(2076, collect($response->json('plan'))->last()['year']);
    }

    // KI-generiert
    public function test_list_show_update_and_delete(): void
    {
        Sanctum::actingAs($this->owner, ['*']);
        $id = $this->postJson(route('api.fixed-assets.store'), $this->payload())->json('id');

        $this->getJson(route('api.fixed-assets.index', $this->managementGroup))->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id);
        $this->getJson(route('api.fixed-assets.show', $id))->assertOk()->assertJsonPath('depreciation_rate', '2.00');

        $this->putJson(route('api.fixed-assets.update', $id), $this->payload([
            'type' => FixedAsset::TYPE_MOVABLE, 'useful_life_years' => 5, 'depreciation_rate' => null,
            'disposal_date' => '2027-12-31', 'disposal_type' => FixedAsset::DISPOSAL_SALE,
        ]))->assertOk()->assertJsonPath('useful_life_years', 5)->assertJsonPath('depreciation_rate', null);

        $this->deleteJson(route('api.fixed-assets.destroy', $id))->assertNoContent();
        $this->assertSame(0, FixedAsset::count());
    }

    // KI-generiert
    public function test_validation_errors_are_reported(): void
    {
        Sanctum::actingAs($this->owner, ['*']);

        $this->postJson(route('api.fixed-assets.store'), $this->payload(['useful_life_years' => 10]))
            ->assertUnprocessable()->assertJsonValidationErrors('useful_life_years');
        $this->postJson(route('api.fixed-assets.store'), $this->payload(['disposal_date' => '2025-01-01', 'disposal_type' => 'sale']))
            ->assertUnprocessable()->assertJsonValidationErrors('disposal_date');
        $this->postJson(route('api.fixed-assets.store'), ['management_group_id' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('management_group_id');
    }

    // KI-generiert
    public function test_outsiders_get_no_access(): void
    {
        $asset = FixedAsset::create([...collect($this->payload())->except('management_group_id')->all(), 'management_group_id' => $this->managementGroup->id]);
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson(route('api.fixed-assets.index', $this->managementGroup))->assertForbidden();
        $this->getJson(route('api.fixed-assets.show', $asset))->assertForbidden();
        $this->postJson(route('api.fixed-assets.store'), $this->payload())->assertNotFound();
        $this->putJson(route('api.fixed-assets.update', $asset), $this->payload(['description' => 'X']))->assertForbidden();
        $this->deleteJson(route('api.fixed-assets.destroy', $asset))->assertForbidden();

        $this->assertSame('Wohngebäude', $asset->fresh()->description);
    }

    // KI-generiert
    public function test_the_tax_overview_reports_the_depreciation_of_the_year(): void
    {
        Sanctum::actingAs($this->owner, ['*']);
        $this->postJson(route('api.fixed-assets.store'), $this->payload())->assertCreated();
        $this->postJson(route('api.fixed-assets.store'), $this->payload([
            'type' => FixedAsset::TYPE_MOVABLE, 'description' => 'Waschmaschine', 'acquisition_cost' => 600,
            'depreciation_rate' => null, 'useful_life_years' => 5, 'acquisition_date' => '2025-01-01',
            'disposal_date' => '2026-06-30', 'disposal_type' => FixedAsset::DISPOSAL_SCRAPPING,
        ]))->assertCreated();

        $response = $this->getJson(route('api.reports.tax-overview', ['managementGroup' => $this->managementGroup, 'year' => 2026]))->assertOk();

        $response->assertJsonCount(2, 'depreciation.assets')
            ->assertJsonPath('depreciation.assets.0.description', 'Waschmaschine')
            ->assertJsonPath('depreciation.assets.0.depreciation', 60)        // Januar bis Juni: 6 × 10 €
            ->assertJsonPath('depreciation.assets.0.disposal_write_off', 420) // 600 − 120 − 60
            ->assertJsonPath('depreciation.assets.0.is_low_value', true)
            ->assertJsonPath('depreciation.assets.1.depreciation', 5000)
            ->assertJsonPath('depreciation.total_depreciation', 5060)
            ->assertJsonPath('depreciation.total_write_off', 420)
            ->assertJsonPath('depreciation.total', 5480)
            ->assertJsonPath('total_expenses', 5480);
    }

    // KI-generiert
    public function test_the_tax_overview_of_a_year_without_assets_has_an_empty_block(): void
    {
        Sanctum::actingAs($this->owner, ['*']);

        $this->getJson(route('api.reports.tax-overview', ['managementGroup' => $this->managementGroup, 'year' => 2026]))
            ->assertOk()->assertJsonPath('depreciation.assets', [])->assertJsonPath('depreciation.total', 0);
    }
}
