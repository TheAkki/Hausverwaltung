<?php

namespace App\Enums;

/**
 * Dokumentenplatzhalter eines Mietvertrags (Konzept.md "#### Dokumente"): je Platzhalter
 * eine Datei. Fehlt sie ab einem bestimmten Zeitpunkt, erscheint der Mietvertrag in der
 * Liste "Fehlende Dokumente". Die Standardwerte gelten, solange eine Gruppe nichts
 * anderes eingestellt hat.
 */
enum LeaseDocumentSlot: string
{
    case Privacy = 'privacy';
    case Contract = 'contract';
    case HandoverMoveIn = 'handover_move_in';
    case HandoverMoveOut = 'handover_move_out';
    case DepositReceipt = 'deposit_receipt';
    case DepositPayout = 'deposit_payout';

    /** Höchstlänge des gespeicherten Werts (Spalte "slot"). */
    public const MAX_LENGTH = 32;

    public function label(): string
    {
        return match ($this) {
            self::Privacy => __('DSGVO-Erklärung'),
            self::Contract => __('Mietvertrag'),
            self::HandoverMoveIn => __('Übergabeprotokoll Einzug'),
            self::HandoverMoveOut => __('Übergabeprotokoll Auszug'),
            self::DepositReceipt => __('Kautionsbestätigung'),
            self::DepositPayout => __('Kautionsauszahlung'),
        };
    }

    /** Schlüssel in den Seed-Daten (unter "Dokumente" bzw. "Dokumenten-Warnung"). */
    public function seedKey(): string
    {
        return match ($this) {
            self::Privacy => 'DSGVO',
            self::Contract => 'Mietvertrag',
            self::HandoverMoveIn => 'Protokoll-Einzug',
            self::HandoverMoveOut => 'Protokoll-Auszug',
            self::DepositReceipt => 'Kaution-Einzug',
            self::DepositPayout => 'Kaution-Auszug',
        };
    }

    /** "Warnung ab" laut Konzept, solange die Gruppe nichts anderes eingestellt hat. */
    public function defaultWarningStart(): DocumentWarningStart
    {
        return match ($this) {
            self::Privacy => DocumentWarningStart::Created,
            self::Contract, self::HandoverMoveIn => DocumentWarningStart::LeaseStart,
            self::HandoverMoveOut, self::DepositPayout => DocumentWarningStart::LeaseEnd,
            self::DepositReceipt => DocumentWarningStart::ContractStored,
        };
    }

    /** Ob die Gruppe den Platzhalter standardmäßig prüft (Konzept-Tabelle). */
    public function checkedByDefault(): bool
    {
        return ! in_array($this, [self::Privacy, self::DepositPayout], true);
    }

    public static function fromSeedKey(string $key): ?self
    {
        foreach (self::cases() as $slot) {
            if ($slot->seedKey() === $key) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function seedKeys(): array
    {
        return array_map(fn (self $slot) => $slot->seedKey(), self::cases());
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
