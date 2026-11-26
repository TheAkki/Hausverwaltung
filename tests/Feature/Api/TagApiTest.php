<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\BillingInterval;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Models\User;
use App\Services\Tags\RecordTags;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\TagFixtures;
use Tests\TestCase;

/**
 * Tags über die REST-API (Konzept.md "## API" → Tags): auflisten, löschen, an Rechnungen
 * und Forderungen anbringen, Rechnungen und Forderungen eines Tags auflisten.
 */
class TagApiTest extends TestCase
{
    use RefreshDatabase;
    use TagFixtures;

    private const ADMIN_EMAIL = 'admin@example.org';

    private User $user;

    private Group $group;

    private ManagementGroup $managementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->user = User::factory()->create();
        $this->group = $this->user->groups()->first();
        $this->managementGroup = $this->managementGroupOf($this->user);
        Sanctum::actingAs($this->user, ['*']);
    }

    /**
     * Konzept-Fall: Eine Rechnung hat das Tag "AA", an eine Forderung wird "AA" angehängt –
     * die Suche nach "AA" findet beide.
     */
    public function test_searching_a_tag_finds_the_invoice_and_the_settlement_claim_carrying_it(): void
    {
        $invoice = $this->invoiceIn($this->managementGroup);
        $claim = $this->claimOf($this->leaseIn($this->managementGroup));
        $this->putJson(route('api.invoices.tags.update', $invoice), ['tags' => ['AA']])->assertOk();

        $this->putJson(route('api.settlement-claims.tags.update', $claim), ['tags' => ['AA']])
            ->assertOk()->assertJsonPath('0.name', 'AA');

        $found = $this->getJson(route('api.tags.index', ['name' => 'aa']))
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.name', 'AA')
            ->assertJsonPath('0.invoices_count', 1)
            ->assertJsonPath('0.settlement_claims_count', 1)
            ->json('0.id');
        $this->getJson(route('api.tags.invoices', $found))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $invoice->id);
        $this->getJson(route('api.tags.settlement-claims', $found))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $claim->id);
        $this->getJson(route('api.invoices.index', ['tag' => 'AA', 'show_completed' => 1]))->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.tags.0.name', 'AA');
        $this->getJson(route('api.leases.show', $claim->lease_id))->assertOk()
            ->assertJsonPath('settlement_claims.0.tags.0.name', 'AA');
    }

    public function test_the_index_lists_only_tags_of_own_groups_and_filters_by_group(): void
    {
        $tags = app(RecordTags::class);
        $tags->findOrCreate($this->group->id, 'Heizung');
        $foreign = User::factory()->create()->groups()->first();
        $tags->findOrCreate($foreign->id, 'Fremd');

        $this->getJson(route('api.tags.index'))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Heizung')->assertJsonPath('0.group.id', $this->group->id)
            ->assertJsonMissingPath('0.name_key');
        $this->getJson(route('api.tags.index', ['group_id' => $this->group->id]))->assertOk()->assertJsonCount(1);
        $this->getJson(route('api.tags.index', ['group_id' => $foreign->id]))->assertForbidden();
        $this->getJson(route('api.tags.index', ['name' => str_repeat('x', Tag::NAME_MAX_LENGTH + 1)]))->assertUnprocessable();
        $this->getJson(route('api.tags.show', Tag::where('name', 'Fremd')->sole()))->assertForbidden();
    }

    public function test_tags_can_be_given_when_creating_and_updating_invoices_and_claims(): void
    {
        $this->seed(CostCategorySeeder::class);
        $issuer = InvoiceIssuer::create(['user_group_id' => $this->group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $category = CostCategory::first();
        $interval = BillingInterval::where('management_group_id', $this->managementGroup->id)->first();
        $body = [
            'invoice_issuer_id' => $issuer->id, 'invoice_date' => '2026-01-01', 'periodicity' => 'once', 'amount' => 50,
            'costable' => "management_group:{$this->managementGroup->id}", 'billing_interval_id' => $interval->id,
            'cost_category_id' => $category->id, 'tags' => ['Heizung', 'heizung', 'Wartung'],
        ];

        $id = $this->postJson(route('api.invoices.store'), $body)->assertCreated()
            ->assertJsonPath('tags.*.name', ['Heizung', 'Wartung'])->json('id');
        $series = $this->postJson(route('api.invoices.store'), [
            ...collect($body)->except(['amount', 'cost_category_id', 'billing_interval_id'])->all(),
            'amount' => 60, 'allocations' => [['cost_category_id' => $category->id]], 'tags' => 'Wasser, Heizung',
        ])->assertCreated()->assertJsonPath('tags.*.name', ['Heizung', 'Wasser']);
        $this->assertSame(3, Tag::count());

        $this->putJson(route('api.invoices.update', $id), [
            'invoice_issuer_id' => $issuer->id, 'amount' => 50, 'invoice_date' => '2026-01-01', 'tags' => [],
        ])->assertOk()->assertJsonPath('tags', []);
        $this->putJson(route('api.invoices.update', $series->json('id')), [
            'invoice_issuer_id' => $issuer->id, 'amount' => 60, 'invoice_date' => '2026-01-01',
        ])->assertOk()->assertJsonCount(2, 'tags');

        $lease = $this->leaseIn($this->managementGroup);
        $claimId = $this->postJson(route('api.settlement-claims.store'), [
            'lease_id' => $lease->id, 'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 10, 'tags' => ['BKA'],
        ])->assertCreated()->assertJsonPath('tags.0.name', 'BKA')->json('id');
        $this->putJson(route('api.settlement-claims.update', $claimId), [
            'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 10,
        ])->assertOk()->assertJsonPath('tags.0.name', 'BKA');
        $this->putJson(route('api.settlement-claims.update', $claimId), [
            'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 10, 'tags' => ['Neu'],
        ])->assertOk()->assertJsonPath('tags.*.name', ['Neu']);
    }

    public function test_invalid_tags_are_rejected(): void
    {
        $invoice = $this->invoiceIn($this->managementGroup);
        $route = route('api.invoices.tags.update', $invoice);

        $this->putJson($route, [])->assertJsonValidationErrors('tags');
        $this->putJson($route, ['tags' => ['a,b']])->assertJsonValidationErrors('tags.0');
        $this->putJson($route, ['tags' => [str_repeat('x', Tag::NAME_MAX_LENGTH + 1)]])->assertJsonValidationErrors('tags.0');
        $this->putJson($route, ['tags' => [['x']]])->assertJsonValidationErrors('tags.0');
        $this->putJson($route, ['tags' => range(1, RecordTags::MAX_PER_RECORD + 1)])->assertJsonValidationErrors('tags');
        $this->assertSame(0, Tag::count());
    }

    public function test_foreign_records_and_tags_are_not_accessible(): void
    {
        $other = User::factory()->create();
        $foreignGroup = $this->managementGroupOf($other);
        $invoice = $this->invoiceIn($foreignGroup);
        $claim = $this->claimOf($this->leaseIn($foreignGroup));
        $tag = app(RecordTags::class)->sync($invoice, ['Fremd'])->sole();

        $this->putJson(route('api.invoices.tags.update', $invoice), ['tags' => ['x']])->assertForbidden();
        $this->putJson(route('api.settlement-claims.tags.update', $claim), ['tags' => ['x']])->assertForbidden();
        $this->getJson(route('api.tags.invoices', $tag))->assertForbidden();
        $this->getJson(route('api.tags.settlement-claims', $tag))->assertForbidden();
        $this->deleteJson(route('api.tags.destroy', $tag))->assertForbidden();
        $this->assertSame(['Fremd'], $invoice->tags()->pluck('name')->all());
    }

    public function test_only_group_admins_and_the_administrator_delete_tags(): void
    {
        $tag = app(RecordTags::class)->sync($this->invoiceIn($this->managementGroup), ['AA'])->sole();
        $member = $this->memberOf($this->group, 'user');

        Sanctum::actingAs($member, ['*']);
        $this->getJson(route('api.tags.show', $tag))->assertOk()->assertJsonPath('invoices_count', 1);
        $this->deleteJson(route('api.tags.destroy', $tag))->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]), ['*']);
        $this->deleteJson(route('api.tags.destroy', $tag))->assertNoContent();
        $this->assertSame(0, Tag::count());

        $second = app(RecordTags::class)->findOrCreate($this->group->id, 'BB');
        Sanctum::actingAs($this->user, ['*']);
        $this->deleteJson(route('api.tags.destroy', $second))->assertNoContent();
    }

    public function test_attaching_tags_needs_the_write_permission(): void
    {
        $invoice = $this->invoiceIn($this->managementGroup);
        Sanctum::actingAs($this->user, ['read']);

        $this->getJson(route('api.tags.index'))->assertOk();
        $this->putJson(route('api.invoices.tags.update', $invoice), ['tags' => ['AA']])->assertForbidden();
        $this->assertSame(0, SettlementClaim::count() + Tag::count());
    }
}
