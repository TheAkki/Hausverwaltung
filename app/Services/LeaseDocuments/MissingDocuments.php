<?php

namespace App\Services\LeaseDocuments;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Fehlende Dokumente (Konzept.md "#### Dokumente"): Ein Platzhalter fehlt, wenn ihn die
 * Gruppe prüft, die Checkbox im Mietvertrag gesetzt ist, keine Datei hinterlegt ist und
 * sein Zeitpunkt "Warnung ab" erreicht ist. Gekoppelte Mietverträge (z. B. ein Stellplatz
 * am Mietvertrag der Wohnung) werden nicht geprüft. Eine Logik für die Liste, das
 * Dashboard, die Mietvertragsseite und die REST-API.
 */
final class MissingDocuments
{
    /** Spalten der Platzhalter-Dokumente, die für die Auswertung reichen. */
    private const DOCUMENT_COLUMNS = ['id', 'lease_id', 'slot', 'original_name', 'created_at'];

    public function __construct(
        private readonly DocumentWarningSettings $settings,
        private readonly LeaseDocumentSlots $slots,
    ) {}

    /**
     * Alle fehlenden Dokumente der Mietverträge, die der Benutzer sehen darf – die am
     * längsten fehlenden zuerst.
     *
     * @return Collection<int, SlotStatus>
     */
    public function forUser(User $user): Collection
    {
        $leases = Lease::visibleTo($user)
            ->whereNull('coupled_to_lease_id')
            ->with([
                'documents' => fn ($query) => $query->whereNotNull('slot')->select(self::DOCUMENT_COLUMNS),
                'documentChecks', 'tenants', 'rentalUnit.managementUnit.managementGroup',
            ])
            ->get();
        $rules = $this->settings->forGroupIds($leases->map(fn (Lease $lease) => $this->groupIdOf($lease)));
        $today = Carbon::today();

        return $leases
            // array_values: die Zustände sind je Platzhalter geschlüsselt und würden sich sonst gegenseitig überschreiben.
            ->flatMap(fn (Lease $lease) => array_values($this->evaluate($lease, $rules[$this->groupIdOf($lease)], $today)))
            ->filter(fn (SlotStatus $status) => $status->isMissing())
            ->sortBy([fn (SlotStatus $a, SlotStatus $b) => $a->dueFrom <=> $b->dueFrom, fn (SlotStatus $a, SlotStatus $b) => $a->lease->id <=> $b->lease->id])
            ->values();
    }

    /**
     * Der Zustand aller Platzhalter eines Mietvertrags.
     *
     * @return array<string, SlotStatus> Platzhalter-Wert => Zustand
     */
    public function forLease(Lease $lease): array
    {
        $lease->loadMissing('documents', 'documentChecks', 'rentalUnit.managementUnit.managementGroup');
        $rules = $this->settings->forGroupIds([$this->groupIdOf($lease)]);

        return $this->evaluate($lease, $rules[$this->groupIdOf($lease)], Carbon::today());
    }

    /**
     * @param  array<string, WarningRule>  $rules
     * @return array<string, SlotStatus>
     */
    private function evaluate(Lease $lease, array $rules, CarbonInterface $today): array
    {
        $documents = $lease->documents->whereNotNull('slot')->keyBy(fn (LeaseDocument $document) => $document->slot->value);
        $checks = $this->slots->checks($lease);
        $statuses = [];

        foreach (LeaseDocumentSlot::cases() as $slot) {
            $rule = $rules[$slot->value];
            $statuses[$slot->value] = new SlotStatus(
                $lease, $slot, $documents->get($slot->value), $rule->active, $checks[$slot->value],
                $rule->start, $this->dueFrom($lease, $rule->start, $documents), $today,
                $lease->coupled_to_lease_id !== null,
            );
        }

        return $statuses;
    }

    /**
     * @param  Collection<string, LeaseDocument>  $documents
     */
    private function dueFrom(Lease $lease, DocumentWarningStart $start, Collection $documents): ?CarbonInterface
    {
        return match ($start) {
            DocumentWarningStart::Created => $lease->created_at,
            DocumentWarningStart::ContractStored => $documents->get(LeaseDocumentSlot::Contract->value)?->created_at,
            DocumentWarningStart::LeaseStart => $lease->start_date,
            DocumentWarningStart::LeaseEnd => $lease->end_date,
        };
    }

    private function groupIdOf(Lease $lease): int
    {
        return $lease->rentalUnit->managementUnit->managementGroup->user_group_id;
    }
}
