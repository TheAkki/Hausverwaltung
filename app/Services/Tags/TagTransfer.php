<?php

namespace App\Services\Tags;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Services\GroupOwnership\ManagementGroupCostables;
use App\Services\GroupOwnership\TransferReport;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Nimmt beim Verschieben einer Verwaltungsgruppe (ManagementGroupTransfer) die Tags
 * ihrer Rechnungen und Forderungen mit in die neue Benutzergruppe – nach denselben
 * Regeln wie die übrigen Stammdaten: ein gleichnamiges Tag der neuen Gruppe wird
 * verwendet, ein auch anderswo verwendetes kopiert, sonst zieht das Tag mit um.
 */
final class TagTransfer
{
    /** Verknüpfungstabelle und Spalte des Datensatzes je Art. */
    private const PIVOTS = [
        'invoice_tag' => 'invoice_id',
        'settlement_claim_tag' => 'settlement_claim_id',
    ];

    public function __construct(private readonly RecordTags $tags) {}

    /**
     * @param  array<string, list<int>>  $idsByType  Kostenstellen der Verwaltungsgruppe (ManagementGroupCostables)
     */
    public function move(array $idsByType, int $targetGroupId, TransferReport $report): void
    {
        $recordIds = $this->recordIds($idsByType);

        foreach ($this->foreignTags($recordIds, $targetGroupId) as $tag) {
            $label = __('Tag „:name“', ['name' => $tag->name]);
            $equal = Tag::where('group_id', $targetGroupId)->where('name_key', $tag->name_key)->first();

            if ($equal === null && ! $this->usedElsewhere($tag, $recordIds)) {
                $tag->update(['group_id' => $targetGroupId]);
                $report->moved[] = $label;

                continue;
            }

            if ($equal !== null) {
                $report->reused[] = $label;
            } else {
                $report->copied[] = $label;
            }
            $this->repoint($recordIds, $tag->id, ($equal ?? $this->tags->findOrCreate($targetGroupId, $tag->name))->id);
        }
    }

    /**
     * Ids der Rechnungen und Forderungen der Verwaltungsgruppe je Verknüpfungstabelle.
     *
     * @param  array<string, list<int>>  $idsByType
     * @return array<string, list<int>>
     */
    private function recordIds(array $idsByType): array
    {
        $rentalUnitIds = $idsByType[(new RentalUnit)->getMorphClass()] ?? [];
        $leaseIds = $idsByType[(new Lease)->getMorphClass()] ?? [];

        return [
            'invoice_tag' => ManagementGroupCostables::constrain(Invoice::query(), $idsByType)->pluck('id')->all(),
            'settlement_claim_tag' => SettlementClaim::whereIn('lease_id', $leaseIds)
                ->orWhereIn('rental_unit_id', $rentalUnitIds)->pluck('id')->all(),
        ];
    }

    /**
     * Tags dieser Datensätze, die nicht zur neuen Gruppe gehören.
     *
     * @param  array<string, list<int>>  $recordIds
     * @return Collection<int, Tag>
     */
    private function foreignTags(array $recordIds, int $targetGroupId)
    {
        $tagIds = collect(self::PIVOTS)->flatMap(
            fn (string $column, string $table) => DB::table($table)->whereIn($column, $recordIds[$table])->pluck('tag_id')
        )->unique();

        return Tag::whereIn('id', $tagIds)->where('group_id', '!=', $targetGroupId)->orderBy('id')->get();
    }

    /**
     * @param  array<string, list<int>>  $recordIds
     */
    private function usedElsewhere(Tag $tag, array $recordIds): bool
    {
        foreach (self::PIVOTS as $table => $column) {
            if (DB::table($table)->where('tag_id', $tag->id)->whereNotIn($column, $recordIds[$table])->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hängt die Datensätze von $old auf $new um; schon mit $new verknüpfte verlieren nur $old.
     *
     * @param  array<string, list<int>>  $recordIds
     */
    private function repoint(array $recordIds, int $old, int $new): void
    {
        foreach (self::PIVOTS as $table => $column) {
            $ids = $recordIds[$table];
            $alreadyLinked = DB::table($table)->whereIn($column, $ids)->where('tag_id', $new)->pluck($column);

            DB::table($table)->whereIn($column, $alreadyLinked)->where('tag_id', $old)->delete();
            DB::table($table)->whereIn($column, $ids)->where('tag_id', $old)->update(['tag_id' => $new]);
        }
    }
}
