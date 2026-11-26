<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Models\User;
use App\Services\Tags\RecordTags;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TagFixtures;
use Tests\TestCase;

/**
 * Tags in der Weboberfläche (Konzept.md "#### Tags"): Textfeld in den Formularen von
 * Rechnung und Forderung, Anzeige in den Listen, Suchkriterium in "Rechnungen finden"
 * und Löschen auf der Administrationsseite der Gruppe.
 */
class TagsWebTest extends TestCase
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
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceForm(string $tags): array
    {
        $this->seed(CostCategorySeeder::class);
        $issuer = InvoiceIssuer::create(['user_group_id' => $this->group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        return [
            'invoice_issuer_id' => $issuer->id, 'invoice_date' => '2026-01-01', 'periodicity' => 'once', 'amount' => 80,
            'costable' => "management_group:{$this->managementGroup->id}",
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => CostCategory::first()->id, 'tags' => $tags,
        ];
    }

    public function test_an_invoice_is_created_with_tags_from_the_text_field(): void
    {
        app(RecordTags::class)->findOrCreate($this->group->id, 'Heizung');

        $this->actingAs($this->user)->post(route('invoices.store'), $this->invoiceForm(' heizung, Wartung ,, HEIZUNG'))
            ->assertRedirect();

        $this->assertSame(['Heizung', 'Wartung'], Invoice::sole()->tags()->pluck('name')->all());
        $this->assertSame(2, Tag::where('group_id', $this->group->id)->count());
    }

    public function test_invalid_tags_reject_the_whole_invoice(): void
    {
        $this->actingAs($this->user)->post(route('invoices.store'), $this->invoiceForm(str_repeat('x', Tag::NAME_MAX_LENGTH + 1)))
            ->assertSessionHasErrors('tags.0');

        $this->assertSame(0, Invoice::count());
    }

    public function test_editing_an_invoice_sets_or_removes_its_tags(): void
    {
        $invoice = $this->invoiceIn($this->managementGroup);
        app(RecordTags::class)->sync($invoice, ['Alt']);
        $body = ['invoice_issuer_id' => $invoice->invoice_issuer_id, 'amount' => 100, 'invoice_date' => '2026-01-01'];

        $this->actingAs($this->user)->get(route('invoices.edit', $invoice))->assertOk()
            ->assertSee('value="Alt"', false)->assertSee('tags-suggestions');

        $this->put(route('invoices.update', $invoice), [...$body, 'tags' => 'Neu'])->assertRedirect();
        $this->assertSame(['Neu'], $invoice->tags()->pluck('name')->all());

        $this->put(route('invoices.update', $invoice), [...$body, 'tags' => ''])->assertRedirect();
        $this->assertSame([], $invoice->tags()->pluck('name')->all());
        $this->assertSame(2, Tag::count());
    }

    public function test_the_list_shows_tags_and_the_search_finds_invoices_by_tag(): void
    {
        $tagged = $this->invoiceIn($this->managementGroup, 'Mit Tag');
        $this->invoiceIn($this->managementGroup, 'Ohne Tag');
        app(RecordTags::class)->sync($tagged, ['AA']);

        $this->actingAs($this->user)->get(route('invoices.index'))->assertOk()
            ->assertSee('data-tag-list', false)->assertSee('<option value="AA"', false);
        $this->get(route('invoices.index', ['tag' => 'aa']))->assertOk()
            ->assertSee('Mit Tag')->assertDontSee('Ohne Tag');
        $this->get(route('invoices.index', ['tag' => 'aa', 'description' => 'Ohne', 'match' => 'any']))->assertOk()
            ->assertSee('Mit Tag')->assertSee('Ohne Tag');
        $this->get(route('invoices.index', ['tag' => ['AA']]))->assertOk()->assertSee('Ohne Tag');
        $this->get(route('invoices.show', $tagged))->assertOk()->assertSee('AA');
    }

    /**
     * Konzept-Fall: Eine Rechnung hat das Tag "AA", an eine Forderung wird "AA" angehängt –
     * die Suche nach "AA" in "Rechnungen finden" zeigt beide.
     */
    public function test_searching_a_tag_shows_the_invoice_and_the_settlement_claim(): void
    {
        $invoice = $this->invoiceIn($this->managementGroup, 'Rechnung mit AA');
        app(RecordTags::class)->sync($invoice, ['AA']);
        $lease = $this->leaseIn($this->managementGroup);
        $claim = $this->claimOf($lease);
        $claim->update(['notes' => 'Forderung mit AA']);

        $this->actingAs($this->user)->put(route('settlement-claims.update', $claim), [
            'billing_interval_id' => $claim->billing_interval_id, 'date' => '2026-03-01', 'amount' => 120.5,
            'notes' => 'Forderung mit AA', 'tags' => 'AA',
        ])->assertRedirect();
        $this->assertSame(1, Tag::count(), 'Rechnung und Forderung teilen sich das Tag "AA".');

        $this->get(route('invoices.index', ['tag' => 'AA', 'show_completed' => 1]))->assertOk()
            ->assertSee('Rechnung mit AA')
            ->assertSee('data-tagged-claims', false)
            ->assertSee('Forderung mit AA')
            ->assertSee(route('settlement-claims.edit', $claim));
    }

    public function test_without_tag_search_no_claims_are_listed_and_unmatched_tags_say_so(): void
    {
        app(RecordTags::class)->sync($this->claimOf($this->leaseIn($this->managementGroup)), ['AA']);

        $this->actingAs($this->user)->get(route('invoices.index'))->assertOk()->assertDontSee('data-tagged-claims', false);
        $this->get(route('invoices.index', ['tag' => 'BB']))->assertOk()->assertSee('Keine Forderungen mit diesem Tag.');
    }

    public function test_the_tag_search_shows_vacancy_claims_but_never_claims_of_other_groups(): void
    {
        $rentalUnit = $this->leaseIn($this->managementGroup)->rentalUnit;
        $vacancy = SettlementClaim::create([
            'rental_unit_id' => $rentalUnit->id, 'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-04-01', 'amount' => 30, 'notes' => 'Leerstand mit AA',
        ]);
        app(RecordTags::class)->sync($vacancy, ['AA']);
        $foreign = $this->claimOf($this->leaseIn($this->managementGroupOf(User::factory()->create())));
        $foreign->update(['notes' => 'Fremde Forderung']);
        app(RecordTags::class)->sync($foreign, ['AA']);

        $this->actingAs($this->user)->get(route('invoices.index', ['tag' => 'aa']))->assertOk()
            ->assertSee('Leerstand mit AA')->assertDontSee('Fremde Forderung');
    }

    public function test_the_search_never_finds_invoices_of_other_groups(): void
    {
        $foreign = $this->invoiceIn($this->managementGroupOf(User::factory()->create()), 'Fremde Rechnung');
        app(RecordTags::class)->sync($foreign, ['AA']);

        $this->actingAs($this->user)->get(route('invoices.index', ['tag' => 'AA', 'show_completed' => 1]))->assertOk()
            ->assertDontSee('Fremde Rechnung')->assertDontSee('<option value="AA"', false);
    }

    public function test_a_settlement_claim_gets_tags_in_its_forms_and_keeps_them_when_booked_from_the_lease(): void
    {
        $lease = $this->leaseIn($this->managementGroup);
        $interval = $this->managementGroup->billingIntervals()->first();
        $this->actingAs($this->user)->get(route('settlement-claims.create', ['lease_id' => $lease->id]))->assertOk()->assertSee('name="tags"', false);

        $this->post(route('settlement-claims.store'), [
            'lease_id' => $lease->id, 'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 20, 'tags' => 'AA, BKA',
        ])->assertRedirect();
        $claim = SettlementClaim::sole();
        $this->assertSame(['AA', 'BKA'], $claim->tags()->pluck('name')->all());

        // Das Buchungsformular auf der Mietvertragsseite schickt keine Tags mit.
        $this->put(route('settlement-claims.update', $claim), [
            'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 20, 'booking_date' => '2026-03-05',
        ])->assertRedirect();
        $this->assertSame(['AA', 'BKA'], $claim->tags()->pluck('name')->all());
        $this->get(route('leases.show', $lease))->assertOk()->assertSee('BKA');

        $this->get(route('settlement-claims.edit', $claim))->assertOk()->assertSee('value="AA, BKA"', false);
        $this->put(route('settlement-claims.update', $claim), [
            'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 20, 'tags' => 'AA',
        ])->assertRedirect();
        $this->assertSame(['AA'], $claim->tags()->pluck('name')->all());
    }

    public function test_the_invoice_tag_and_the_claim_tag_are_one_tag_on_the_administration_page(): void
    {
        app(RecordTags::class)->sync($this->invoiceIn($this->managementGroup), ['AA']);
        app(RecordTags::class)->sync($this->claimOf($this->leaseIn($this->managementGroup)), ['aa']);

        $this->actingAs($this->user)->get(route('groups.administration', $this->group))->assertOk()
            ->assertSeeInOrder(['data-group-tags', 'AA', '1', '1'], false)
            ->assertSee(route('invoices.index', ['tag' => 'AA', 'show_completed' => 1]));
        $this->assertSame(1, Tag::count());
    }

    public function test_group_admins_and_the_administrator_delete_tags_from_every_record(): void
    {
        $invoice = $this->invoiceIn($this->managementGroup);
        $tag = app(RecordTags::class)->sync($invoice, ['AA'])->sole();

        $this->actingAs($this->user)->delete(route('groups.tags.destroy', [$this->group, $tag]))
            ->assertRedirect(route('groups.administration', $this->group).'#tags')
            ->assertSessionHas('group-administration-status');
        $this->assertSame(0, Tag::count());
        $this->assertSame(0, $invoice->tags()->count());

        $second = app(RecordTags::class)->findOrCreate($this->group->id, 'BB');
        $this->actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]))
            ->delete(route('groups.tags.destroy', [$this->group, $second]))->assertRedirect();
        $this->assertSame(0, Tag::count());
    }

    public function test_members_cannot_delete_and_tags_of_other_groups_are_not_found(): void
    {
        $tag = app(RecordTags::class)->findOrCreate($this->group->id, 'AA');
        $member = $this->memberOf($this->group, 'user');

        $this->actingAs($member)->delete(route('groups.tags.destroy', [$this->group, $tag]))->assertForbidden();

        $otherGroup = User::factory()->create()->groups()->first();
        $foreign = app(RecordTags::class)->findOrCreate($otherGroup->id, 'Fremd');
        $this->actingAs($this->user)->delete(route('groups.tags.destroy', [$this->group, $foreign]))->assertNotFound();
        $this->assertSame(2, Tag::count());
    }
}
