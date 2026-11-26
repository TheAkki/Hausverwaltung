<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Invoice;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Models\User;
use App\Services\Tags\RecordTags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\TagFixtures;
use Tests\TestCase;

/**
 * Die gemeinsame Tag-Logik (Konzept.md "#### Tags"): Namen bereinigen, je Gruppe ohne
 * Rücksicht auf Groß- und Kleinschreibung wiedererkennen, fehlende anlegen, Tags setzen.
 */
class RecordTagsTest extends TestCase
{
    use RefreshDatabase;
    use TagFixtures;

    private RecordTags $tags;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tags = app(RecordTags::class);
        $this->user = User::factory()->create();
    }

    public function test_split_reads_the_form_text_and_lists(): void
    {
        $this->assertSame(['Heizung', 'Wartung 2026'], RecordTags::split(' Heizung ,, Wartung   2026 ,'));
        $this->assertSame(['A', '2026', '1.5'], RecordTags::split(['A', 2026, 1.5, ['x'], null, ' ']));
        $this->assertSame([], RecordTags::split(null));
    }

    public function test_normalize_drops_duplicates_ignoring_case_and_keeps_the_first_spelling(): void
    {
        $this->assertSame(['Heizung', 'öl'], RecordTags::normalize(['Heizung', 'heizung', ' öl', 'ÖL', 'Öl']));
    }

    public function test_valid_keeps_only_names_that_pass_the_rules(): void
    {
        $names = RecordTags::valid(['ok', 'a,b', str_repeat('x', Tag::NAME_MAX_LENGTH + 1), "tab\x07", ...range(1, RecordTags::MAX_PER_RECORD + 5)]);

        $this->assertSame('ok', $names[0]);
        $this->assertCount(RecordTags::MAX_PER_RECORD, $names);
        $this->assertNotContains('a,b', $names);
    }

    public function test_sync_creates_missing_tags_in_the_group_and_reuses_existing_ones(): void
    {
        $managementGroup = $this->managementGroupOf($this->user);
        $invoice = $this->invoiceIn($managementGroup);
        $existing = $this->tags->findOrCreate($managementGroup->user_group_id, 'Heizung');

        $result = $this->tags->sync($invoice, ['heizung', 'Wartung', 'WARTUNG']);

        $this->assertSame(['Heizung', 'Wartung'], $result->pluck('name')->all());
        $this->assertTrue($invoice->tags->contains($existing));
        $this->assertSame(2, Tag::where('group_id', $managementGroup->user_group_id)->count());

        $this->tags->sync($invoice, []);
        $this->assertSame(0, $invoice->tags()->count());
        $this->assertSame(2, Tag::count(), 'Ungenutzte Tags bleiben bestehen.');
    }

    public function test_the_same_name_in_another_group_is_a_separate_tag(): void
    {
        $other = User::factory()->create();
        $mine = $this->invoiceIn($this->managementGroupOf($this->user));
        $theirs = $this->invoiceIn($this->managementGroupOf($other));

        $this->tags->sync($mine, ['Heizung']);
        $this->tags->sync($theirs, ['Heizung']);

        $this->assertNotSame($mine->tags()->sole()->id, $theirs->tags()->sole()->id);
        $this->assertSame(['Heizung'], $this->tags->suggestions($this->user));
        $this->assertSame([$this->user->groups()->first()->id], $this->tags->visibleTo($this->user)->pluck('group_id')->all());
    }

    public function test_suggestions_list_each_name_once_across_the_users_groups(): void
    {
        $shared = Group::create(['name' => 'GbR', 'owner_id' => $this->user->id]);
        $shared->users()->syncWithoutDetaching([$this->user->id => ['role' => 'admin']]);
        $this->tags->findOrCreate($this->user->groups()->first()->id, 'Heizung');
        $this->tags->findOrCreate($shared->id, 'HEIZUNG');
        $this->tags->findOrCreate($shared->id, 'Abfall');

        $this->assertSame(['Abfall', 'HEIZUNG'], $this->tags->suggestions($this->user->fresh()));
        $this->assertCount(2, $this->tags->visibleTo($this->user->fresh(), $shared->id));
    }

    public function test_counts_and_group_lists(): void
    {
        $managementGroup = $this->managementGroupOf($this->user);
        $this->tags->sync($this->invoiceIn($managementGroup), ['Heizung']);
        $this->tags->sync($this->claimOf($this->leaseIn($managementGroup)), ['Heizung', 'BKA']);

        $tags = $this->tags->ofGroup($this->user->groups()->first());

        $this->assertSame(['BKA', 'Heizung'], $tags->pluck('name')->all());
        $this->assertSame([0, 1], $tags->pluck('invoices_count')->all());
        $this->assertSame([1, 1], $tags->pluck('settlement_claims_count')->all());
    }

    public function test_an_invoice_without_management_group_uses_the_group_of_its_issuer(): void
    {
        $invoice = $this->invoiceIn($this->managementGroupOf($this->user));
        $invoice->update(['costable_type' => null, 'costable_id' => null]);

        $this->assertSame($invoice->invoiceIssuer->user_group_id, $this->tags->groupIdOf($invoice->fresh()));
    }

    public function test_a_record_without_group_cannot_have_tags(): void
    {
        $this->expectException(ValidationException::class);

        $this->tags->sync(new SettlementClaim, ['Heizung']);
    }

    public function test_deleting_a_record_or_a_tag_removes_the_links(): void
    {
        $managementGroup = $this->managementGroupOf($this->user);
        $invoice = $this->invoiceIn($managementGroup);
        $claim = $this->claimOf($this->leaseIn($managementGroup));
        $this->tags->sync($invoice, ['Heizung', 'Wasser']);
        $this->tags->sync($claim, ['Heizung']);

        $invoice->delete();
        $this->assertSame(0, DB::table('invoice_tag')->count());

        $this->tags->delete(Tag::where('name', 'Heizung')->sole());
        $this->assertSame(0, DB::table('settlement_claim_tag')->count());
        $this->assertSame(['Wasser'], Tag::pluck('name')->all());
        $this->assertSame(0, Invoice::count());
    }
}
