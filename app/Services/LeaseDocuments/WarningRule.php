<?php

namespace App\Services\LeaseDocuments;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;

/**
 * Einstellung einer Gruppe für einen Dokumentenplatzhalter: ob er geprüft wird und ab
 * wann ein Fehlen gemeldet wird.
 */
final readonly class WarningRule
{
    public function __construct(
        public LeaseDocumentSlot $slot,
        public bool $active,
        public DocumentWarningStart $start,
    ) {}

    public static function default(LeaseDocumentSlot $slot): self
    {
        return new self($slot, $slot->checkedByDefault(), $slot->defaultWarningStart());
    }

    /**
     * @return array{slot: string, label: string, active: bool, warning_start: string, warning_start_label: string}
     */
    public function toArray(): array
    {
        return [
            'slot' => $this->slot->value,
            'label' => $this->slot->label(),
            'active' => $this->active,
            'warning_start' => $this->start->value,
            'warning_start_label' => $this->start->label(),
        ];
    }
}
