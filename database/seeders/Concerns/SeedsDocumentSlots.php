<?php

namespace Database\Seeders\Concerns;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\Lease;
use App\Services\LeaseDocuments\DocumentWarningSettings;
use App\Services\LeaseDocuments\LeaseDocumentSlots;

/**
 * Dokumentenplatzhalter in den Seed-Daten (Konzept.md "## Testdaten"):
 * - "Dokumente" eines Mietvertrags: je Platzhalter (DSGVO, Mietvertrag, …) optional
 *   "Datei" (lokaler Pfad, relativ zur Seed-Datei) und "Aktiv" (Checkbox "Prüfen");
 *   unter "Other" weitere Dokumente "Datei-*" mit "Datei" und "Beschreibung".
 * - "Dokumenten-Warnung" einer Group-*: je Platzhalter "Aktiv" und "WarnungAb".
 * Ein erneuter Lauf ersetzt keine Datei gleichen Namens. Fehlerhafte Angaben brechen
 * den Seed ab, statt still übergangen zu werden.
 */
trait SeedsDocumentSlots
{
    private const SLOT_DOCUMENTS_KEY = 'Dokumente';

    private const OTHER_DOCUMENTS_KEY = 'Other';

    private const OTHER_DOCUMENT_PREFIX = 'Datei';

    private const SLOT_FILE_KEY = 'Datei';

    private const SLOT_ACTIVE_KEY = 'Aktiv';

    private const OTHER_DESCRIPTION_KEY = 'Beschreibung';

    private const DOCUMENT_WARNINGS_KEY = 'Dokumenten-Warnung';

    private const WARNING_START_KEY = 'WarnungAb';

    /**
     * @param  string  $context  Bezeichnung des Mietvertrags in Fehlermeldungen
     */
    private function seedLeaseDocumentSlots(Lease $lease, mixed $data, string $context): void
    {
        if ($data === null) {
            return;
        }

        $context = "{$context}, ".self::SLOT_DOCUMENTS_KEY;
        $entries = $this->documentSettingsMap($data, [...LeaseDocumentSlot::seedKeys(), self::OTHER_DOCUMENTS_KEY], $context);
        $checks = [];

        foreach ($entries as $key => $entry) {
            if ($key === self::OTHER_DOCUMENTS_KEY) {
                $this->seedOtherDocuments($lease, $entry, "{$context}.{$key}");

                continue;
            }

            $slot = LeaseDocumentSlot::fromSeedKey($key);
            $values = $this->documentSettingsMap($entry ?? [], [self::SLOT_FILE_KEY, self::SLOT_ACTIVE_KEY], "{$context}.{$key}");

            if (isset($values[self::SLOT_FILE_KEY])) {
                $this->storeSeedDocument(fn () => app(LeaseDocumentSlots::class)->storePathInSlot(
                    $lease, $slot, $this->resolveLocalAssetPath($this->documentPath($values[self::SLOT_FILE_KEY], "{$context}.{$key}"))
                ), "{$context}.{$key}");
            }

            if (array_key_exists(self::SLOT_ACTIVE_KEY, $values)) {
                $checks[$slot->value] = $this->documentFlag($values[self::SLOT_ACTIVE_KEY], "{$context}.{$key}");
            }
        }

        app(LeaseDocumentSlots::class)->updateChecks($lease, $checks);
    }

    private function seedOtherDocuments(Lease $lease, mixed $data, string $context): void
    {
        if ($data === null) {
            return;
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new \RuntimeException("{$context}: erwartet Einträge \"".self::OTHER_DOCUMENT_PREFIX.'-*" mit "'.self::SLOT_FILE_KEY.'" und "'.self::OTHER_DESCRIPTION_KEY.'".');
        }

        foreach ($data as $key => $entry) {
            $key = (string) $key;

            if ($key !== self::OTHER_DOCUMENT_PREFIX && ! str_starts_with($key, self::OTHER_DOCUMENT_PREFIX.'-')) {
                throw new \RuntimeException("{$context}: unbekannter Eintrag \"{$key}\" – erwartet \"".self::OTHER_DOCUMENT_PREFIX.'-*".');
            }

            $values = $this->documentSettingsMap($entry ?? [], [self::SLOT_FILE_KEY, self::OTHER_DESCRIPTION_KEY], "{$context}.{$key}");
            $path = $this->documentPath($values[self::SLOT_FILE_KEY] ?? null, "{$context}.{$key}");
            $description = $values[self::OTHER_DESCRIPTION_KEY] ?? null;

            if ($description !== null && ! is_scalar($description)) {
                throw new \RuntimeException("{$context}.{$key}: \"".self::OTHER_DESCRIPTION_KEY.'" muss ein Text sein.');
            }

            $this->storeSeedDocument(fn () => app(LeaseDocumentSlots::class)->storePathAsOther(
                $lease, $this->resolveLocalAssetPath($path), $description === null ? null : (string) $description
            ), "{$context}.{$key}");
        }
    }

    /**
     * @param  string  $context  Bezeichnung der Gruppe in Fehlermeldungen
     */
    private function seedDocumentWarnings(Group $group, mixed $data, string $context): void
    {
        if ($data === null) {
            return;
        }

        $context = "{$context}, ".self::DOCUMENT_WARNINGS_KEY;
        $warnings = [];

        foreach ($this->documentSettingsMap($data, LeaseDocumentSlot::seedKeys(), $context) as $key => $entry) {
            $values = $this->documentSettingsMap($entry ?? [], [self::SLOT_ACTIVE_KEY, self::WARNING_START_KEY], "{$context}.{$key}");
            $warning = [];

            if (array_key_exists(self::SLOT_ACTIVE_KEY, $values)) {
                $warning[DocumentWarningSettings::FIELD_ACTIVE] = $this->documentFlag($values[self::SLOT_ACTIVE_KEY], "{$context}.{$key}");
            }

            if (isset($values[self::WARNING_START_KEY])) {
                $warning[DocumentWarningSettings::FIELD_START] = $this->warningStart($values[self::WARNING_START_KEY], "{$context}.{$key}")->value;
            }

            $warnings[LeaseDocumentSlot::fromSeedKey($key)->value] = $warning;
        }

        app(DocumentWarningSettings::class)->update($group, $warnings);
    }

    /**
     * Ein Abschnitt mit benannten Einträgen; andere Schlüssel als $allowed brechen ab.
     *
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function documentSettingsMap(mixed $data, array $allowed, string $context): array
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new \RuntimeException("{$context}: erwartet die Einträge ".implode(', ', $allowed).'.');
        }

        $unknown = array_diff(array_map('strval', array_keys($data)), $allowed);

        if ($unknown !== []) {
            throw new \RuntimeException("{$context}: unbekannte Einträge \"".implode('", "', $unknown).'". Erlaubt sind: '.implode(', ', $allowed).'.');
        }

        return $data;
    }

    private function documentPath(mixed $path, string $context): string
    {
        $path = is_string($path) ? trim($path) : '';

        if ($path === '') {
            throw new \RuntimeException("{$context}: \"".self::SLOT_FILE_KEY.'" braucht einen Pfad.');
        }

        return $path;
    }

    private function documentFlag(mixed $value, string $context): bool
    {
        if (! is_bool($value)) {
            throw new \RuntimeException("{$context}: \"".self::SLOT_ACTIVE_KEY.'" muss true oder false sein.');
        }

        return $value;
    }

    private function warningStart(mixed $value, string $context): DocumentWarningStart
    {
        $start = is_string($value) ? DocumentWarningStart::fromName($value) : null;

        if ($start === null) {
            throw new \RuntimeException("{$context}: \"".self::WARNING_START_KEY.'" muss einer dieser Werte sein: '.implode(', ', DocumentWarningStart::labels()).'.');
        }

        return $start;
    }

    /**
     * @param  callable(): mixed  $store
     */
    private function storeSeedDocument(callable $store, string $context): void
    {
        try {
            $store();
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            throw new \RuntimeException("{$context}: {$exception->getMessage()}", previous: $exception);
        }
    }
}
