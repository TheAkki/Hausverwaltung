<?php

namespace App\Enums;

/**
 * Rolle eines Mitglieds in einer Benutzergruppe (Pivot group_user.role, Konzept.md
 * "### Benutzergruppen"): Admins verwalten die Gruppe, Benutzer arbeiten mit den
 * Daten, Viewer lesen nur. Ein Viewer darf exportieren und Dokumente erstellen
 * (Backup, Betriebskostenabrechnung als PDF), aber nichts ändern – auch nicht mit
 * einem API-Token, der die Berechtigung "Schreiben" hat.
 */
enum GroupRole: string
{
    case Admin = 'admin';
    case User = 'user';
    case Viewer = 'viewer';

    /**
     * Die Rolle eines Pivot-Werts. Ein unbekannter oder fehlender Wert gilt als
     * Viewer: lieber nur lesen als unerwartet schreiben.
     */
    public static function fromPivot(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Viewer) : self::Viewer;
    }

    /** Ob die Rolle die Daten der Gruppe ändern darf. */
    public function canWrite(): bool
    {
        return $this !== self::Viewer;
    }

    public function label(): string
    {
        return match ($this) {
            self::Admin => __('Admin'),
            self::User => __('Benutzer'),
            self::Viewer => __('Nur Lesen'),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Die Rollen, die schreiben dürfen.
     *
     * @return list<string>
     */
    public static function writingValues(): array
    {
        return array_values(array_map(
            fn (self $role) => $role->value,
            array_filter(self::cases(), fn (self $role) => $role->canWrite()),
        ));
    }
}
