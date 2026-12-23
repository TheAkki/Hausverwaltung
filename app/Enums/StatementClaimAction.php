<?php

namespace App\Enums;

/**
 * Was beim Anlegen der Forderungen aus einer Betriebskostenabrechnung
 * (BillingStatementClaims) mit einem Mietvertrag geschieht:
 *
 * - Create: noch keine offene Forderung, offener Saldo ungleich 0 – neue Forderung.
 * - Replace: offene Forderung vorhanden, offener Saldo ungleich 0 – sie wird ersetzt.
 * - Delete: offene Forderung vorhanden, aber nichts mehr offen – sie wird gelöscht.
 * - None: nichts offen und keine offene Forderung – nichts zu tun.
 *
 * Bezahlte (gebuchte) Forderungen bleiben immer unberührt; sie sind im offenen Saldo
 * schon abgezogen (BillingBalance).
 */
enum StatementClaimAction: string
{
    case Create = 'create';
    case Replace = 'replace';
    case Delete = 'delete';
    case None = 'none';

    /** Ob die Aktion Daten ändert. */
    public function changesData(): bool
    {
        return $this !== self::None;
    }

    /** Ob für die Aktion eine PDF der Abrechnung erzeugt wird. */
    public function needsPdf(): bool
    {
        return $this === self::Create || $this === self::Replace;
    }

    public function label(): string
    {
        return match ($this) {
            self::Create => __('Neue Forderung'),
            self::Replace => __('Offene Forderung ersetzen'),
            self::Delete => __('Offene Forderung löschen'),
            self::None => __('Nichts zu tun'),
        };
    }
}
