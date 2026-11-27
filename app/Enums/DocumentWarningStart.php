<?php

namespace App\Enums;

/**
 * Ab wann ein fehlendes Dokument eines Mietvertrags gemeldet wird (Konzept.md
 * "##### Überprüfung auf fehlende Dokumente"): sofort nach dem Anlegen, sobald der
 * unterschriebene Mietvertrag als Datei hinterlegt ist, ab Beginn oder ab Ende des
 * Mietvertrags.
 */
enum DocumentWarningStart: string
{
    case Created = 'created';
    case ContractStored = 'contract_stored';
    case LeaseStart = 'lease_start';
    case LeaseEnd = 'lease_end';

    /**
     * Schreibweisen in den Seed-Daten (klein geschrieben, Leerraum zusammengefasst);
     * enthalten auch die Varianten aus Konzept.md ("Begin Mietvertrag",
     * "Mietvertrag exisitier").
     */
    private const SEED_NAMES = [
        'erstellen' => self::Created,
        'mietvertrag hinterlegt' => self::ContractStored,
        'mietvertrag existiert' => self::ContractStored,
        'mietvertrag exisitier' => self::ContractStored,
        'beginn mietvertrag' => self::LeaseStart,
        'begin mietvertrag' => self::LeaseStart,
        'ende mietvertrag' => self::LeaseEnd,
    ];

    public function label(): string
    {
        return match ($this) {
            self::Created => __('Erstellen'),
            self::ContractStored => __('Mietvertrag hinterlegt'),
            self::LeaseStart => __('Beginn Mietvertrag'),
            self::LeaseEnd => __('Ende Mietvertrag'),
        };
    }

    /**
     * Der Zeitpunkt aus den Seed-Daten – der deutsche Name oder der API-Wert; null,
     * wenn er unbekannt ist.
     */
    public static function fromName(string $name): ?self
    {
        $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

        return self::SEED_NAMES[$key] ?? self::tryFrom($key);
    }

    /**
     * Die deutschen Namen für Fehlermeldungen.
     *
     * @return list<string>
     */
    public static function labels(): array
    {
        return array_map(fn (self $start) => $start->label(), self::cases());
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
