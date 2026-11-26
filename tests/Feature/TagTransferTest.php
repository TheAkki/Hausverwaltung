<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Tag;
use App\Models\User;
use App\Services\GroupOwnership\ManagementGroupTransfer;
use App\Services\Tags\RecordTags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TagFixtures;
use Tests\TestCase;

/**
 * Wird eine Verwaltungsgruppe in eine andere Benutzergruppe verschoben, nehmen ihre
 * Rechnungen und Forderungen ihre Tags mit: gleichnamige Tags der neuen Gruppe werden
 * verwendet, anderswo verwendete kopiert, sonst zieht das Tag um.
 */
class TagTransferTest extends TestCase
{
    use RefreshDatabase;
    use TagFixtures;

    private User $user;

    private Group $source;

    private Group $target;

    private RecordTags $tags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->source = $this->user->groups()->first();
        $this->target = Group::create(['name' => 'GbR', 'owner_id' => $this->user->id]);
        $this->target->users()->syncWithoutDetaching([$this->user->id => ['role' => 'admin']]);
        $this->tags = app(RecordTags::class);
    }

    public function test_tags_move_are_copied_or_reused_and_stay_with_the_records(): void
    {
        $moving = $this->managementGroupOf($this->user, $this->source);
        $staying = $this->managementGroupOf($this->user, $this->source);
        $invoice = $this->invoiceIn($moving);
        $claim = $this->claimOf($this->leaseIn($moving));
        $this->tags->sync($invoice, ['Nur hier', 'Geteilt', 'Vorhanden']);
        $this->tags->sync($claim, ['Nur hier', 'Geteilt']);
        $this->tags->sync($this->invoiceIn($staying), ['Geteilt']);
        $existing = $this->tags->findOrCreate($this->target->id, 'VORHANDEN');

        $report = app(ManagementGroupTransfer::class)->move($moving, $this->target->id);

        $this->assertContains('Tag „Nur hier“', $report->moved);
        $this->assertContains('Tag „Geteilt“', $report->copied);
        $this->assertContains('Tag „Vorhanden“', $report->reused);
        $this->assertSame([$this->target->id], $invoice->tags()->pluck('group_id')->unique()->values()->all());
        $this->assertSame(['Geteilt', 'Nur hier', 'VORHANDEN'], $invoice->tags()->pluck('name')->all());
        $this->assertTrue($invoice->tags->contains($existing));
        $this->assertSame([$this->target->id], $claim->tags()->pluck('group_id')->unique()->values()->all());
        $this->assertSame(1, Tag::where('group_id', $this->target->id)->where('name', 'Geteilt')->count());
        $this->assertSame(['Geteilt', 'Vorhanden'], Tag::where('group_id', $this->source->id)->orderBy('name')->pluck('name')->all());
    }

    public function test_a_record_already_linked_to_the_target_tag_keeps_one_link(): void
    {
        $moving = $this->managementGroupOf($this->user, $this->source);
        $invoice = $this->invoiceIn($moving);
        $this->tags->sync($invoice, ['Heizung']);
        $foreignTag = $this->tags->findOrCreate($this->target->id, 'heizung');
        $invoice->tags()->attach($foreignTag->id);

        app(ManagementGroupTransfer::class)->move($moving, $this->target->id);

        $this->assertSame([$foreignTag->id], $invoice->tags()->pluck('tags.id')->all());
    }
}
