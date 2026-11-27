<?php

namespace App\Services\LeaseDocuments;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Lease;
use App\Models\LeaseDocument;
use Carbon\CarbonInterface;

/**
 * Zustand eines Dokumentenplatzhalters bei einem Mietvertrag: vorhanden, fehlend (seit
 * wann), noch nicht fällig oder nicht geprüft (Gruppe oder Checkbox aus, oder ein
 * gekoppelter Mietvertrag – Konzept.md "#### Dokumente").
 */
final readonly class SlotStatus
{
    public const PRESENT = 'present';

    public const MISSING = 'missing';

    public const PENDING = 'pending';

    public const UNCHECKED = 'unchecked';

    public function __construct(
        public Lease $lease,
        public LeaseDocumentSlot $slot,
        public ?LeaseDocument $document,
        public bool $checkedByGroup,
        public bool $checkedByLease,
        public DocumentWarningStart $start,
        /** Ab wann das Fehlen gemeldet wird; null, solange der Zeitpunkt nicht feststeht (z. B. kein Vertragsende). */
        public ?CarbonInterface $dueFrom,
        public CarbonInterface $today,
        /** Gekoppelte Mietverträge werden nicht geprüft (Konzept.md "#### Dokumente"). */
        public bool $coupled = false,
    ) {}

    /** Ob der Platzhalter bei diesem Mietvertrag überhaupt geprüft wird. */
    public function isChecked(): bool
    {
        return $this->checkedByGroup && $this->checkedByLease && ! $this->coupled;
    }

    public function state(): string
    {
        return match (true) {
            $this->document !== null => self::PRESENT,
            ! $this->isChecked() => self::UNCHECKED,
            $this->dueFrom !== null && $this->dueFrom->copy()->startOfDay()->lte($this->today) => self::MISSING,
            default => self::PENDING,
        };
    }

    public function isMissing(): bool
    {
        return $this->state() === self::MISSING;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'slot' => $this->slot->value,
            'label' => $this->slot->label(),
            'state' => $this->state(),
            'document' => $this->document?->only(['id', 'original_name', 'created_at']),
            'checked_by_group' => $this->checkedByGroup,
            'checked_by_lease' => $this->checkedByLease,
            'coupled' => $this->coupled,
            'warning_start' => $this->start->value,
            'due_from' => $this->dueFrom?->toDateString(),
        ];
    }
}
