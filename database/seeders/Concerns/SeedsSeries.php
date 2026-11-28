<?php

namespace Database\Seeders\Concerns;

use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceSeries;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Services\InvoiceSeries\CostableManagementGroup;
use App\Services\InvoiceSeries\SeriesRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Seeds the "Serien" block (Konzept.md "### Serien" unter "## Testdaten"): wie der Block
 * "Rechnungen" spiegelt er die Verwaltungsstruktur, die Ebene eines "Serie-N" ist seine
 * Zuordnung. Angelegt wird über SeriesRecorder – dieselbe Logik wie Web und API.
 *
 * Eine Rechnung verweist mit "Serie: Serie-N" auf die Serie derselben Ebene
 * (seriesForReference()); deshalb wird der Block vor "Rechnungen" und "Buchungen"
 * geseedet.
 */
trait SeedsSeries
{
    /** Knoten des Blocks und Präfix der Einträge. */
    private const SERIES_BLOCK = 'Serien';

    private const SERIES_PREFIX = 'Serie';

    /** Erlaubte Einträge einer Serie. */
    private const SERIES_KEYS = ['Rechnungssteller', 'Account', 'Beschreibung', 'Wiederholung', 'Anfang', 'Ende', 'Betrag', 'Zuordnung'];

    /** Pflichteinträge einer Serie. */
    private const SERIES_REQUIRED_KEYS = ['Rechnungssteller', 'Wiederholung', 'Anfang', 'Zuordnung'];

    /** Unterebenen je Ebene der Verwaltungsstruktur. */
    private const SERIES_CHILD_LEVELS = [
        'Verwaltungsgruppe' => 'Verwaltungseinheit',
        'Verwaltungseinheit' => 'Mieteinheit',
        'Mieteinheit' => 'Mietvertrag',
        'Mietvertrag' => null,
    ];

    /**
     * Die geseedeten Serien je Zuordnung ("morph:id") und Nummer.
     *
     * @var array<string, array<string, InvoiceSeries>>
     */
    private array $seriesByCostable = [];

    /**
     * @param  array<string, mixed>  $serienData
     * @param  array<string, ManagementGroup>  $managementGroupsByKey
     * @param  array<string, array<string, ManagementUnit>>  $managementUnitsByKey
     * @param  array<string, array<string, array<string, RentalUnit>>>  $rentalUnitsByKey
     * @param  array<string, array<string, array<string, array<string, Lease>>>>  $leasesByKey
     * @param  array<string, InvoiceIssuer>  $invoiceIssuersByKey
     * @param  array<string, array<string, InvoiceIssuerAccount>>  $invoiceIssuerAccountsByKey
     */
    private function seedSerien(
        mixed $serienData,
        array $managementGroupsByKey,
        array $managementUnitsByKey,
        array $rentalUnitsByKey,
        array $leasesByKey,
        array $invoiceIssuersByKey,
        array $invoiceIssuerAccountsByKey,
    ): void {
        if (! is_array($serienData)) {
            throw new \RuntimeException('Serien: Der Block muss die Verwaltungsstruktur enthalten (z. B. "Verwaltungsgruppe-1: Serie-0: …").');
        }

        $this->enterSeedContext(self::SERIES_BLOCK);
        $this->assertOnlyLevelKeys($serienData, ['Verwaltungsgruppe'], self::SERIES_BLOCK);

        foreach ($this->entriesMatchingWithKeys($serienData, 'Verwaltungsgruppe') as $vgKey => $vgData) {
            $managementGroup = $managementGroupsByKey[$vgKey] ?? null;
            $this->assertLevelExists($managementGroup, "Verwaltungsgruppe-{$vgKey}");
            $this->seedSeriesLevel($vgData, $managementGroup, 'Verwaltungsgruppe', "Verwaltungsgruppe-{$vgKey}", $invoiceIssuersByKey, $invoiceIssuerAccountsByKey);

            foreach ($this->entriesMatchingWithKeys($vgData, 'Verwaltungseinheit') as $veKey => $veData) {
                $managementUnit = $managementUnitsByKey[$vgKey][$veKey] ?? null;
                $vePath = "Verwaltungsgruppe-{$vgKey}.Verwaltungseinheit-{$veKey}";
                $this->assertLevelExists($managementUnit, $vePath);
                $this->seedSeriesLevel($veData, $managementUnit, 'Verwaltungseinheit', $vePath, $invoiceIssuersByKey, $invoiceIssuerAccountsByKey);

                foreach ($this->entriesMatchingWithKeys($veData, 'Mieteinheit') as $meKey => $meData) {
                    $rentalUnit = $rentalUnitsByKey[$vgKey][$veKey][$meKey] ?? null;
                    $mePath = "{$vePath}.Mieteinheit-{$meKey}";
                    $this->assertLevelExists($rentalUnit, $mePath);
                    $this->seedSeriesLevel($meData, $rentalUnit, 'Mieteinheit', $mePath, $invoiceIssuersByKey, $invoiceIssuerAccountsByKey);

                    foreach ($this->entriesMatchingWithKeys($meData, 'Mietvertrag') as $mvKey => $mvData) {
                        $lease = $leasesByKey[$vgKey][$veKey][$meKey][$mvKey] ?? null;
                        $mvPath = "{$mePath}.Mietvertrag-{$mvKey}";
                        $this->assertLevelExists($lease, $mvPath);
                        $this->seedSeriesLevel($mvData, $lease, 'Mietvertrag', $mvPath, $invoiceIssuersByKey, $invoiceIssuerAccountsByKey);
                    }
                }
            }
        }

        $this->leaveSeedContext();
    }

    /**
     * Die Serie, auf die eine Rechnung mit "Serie: Serie-N" verweist – nur auf derselben
     * Ebene (Zuordnung). Null ohne Verweis.
     *
     * @param  array<string, mixed>  $rechnungData
     */
    private function seriesForReference(array $rechnungData, Model $costable, string $context): ?InvoiceSeries
    {
        $reference = trim((string) ($rechnungData[self::SERIES_PREFIX] ?? ''));

        if ($reference === '') {
            return null;
        }

        $suffix = $this->normalizeReferenceKey($reference, self::SERIES_PREFIX.'-');
        $series = $this->seriesByCostable[$this->costableKey($costable)][$suffix] ?? null;

        if ($series === null) {
            throw new \RuntimeException(
                "Rechnung {$context}: \"Serie: {$reference}\" gibt es auf dieser Ebene nicht. Serien stehen im Block \"Serien\" der Stammdaten auf derselben Ebene wie die Rechnung."
            );
        }

        return $series;
    }

    /**
     * Ein "Serie-*" gehört in den Block "Serien", nicht zu den Rechnungen.
     *
     * @param  array<string, mixed>  $data
     */
    private function rejectSeriesAmongInvoices(array $data, string $block): void
    {
        foreach (array_keys($this->entriesMatchingWithKeys($data, self::SERIES_PREFIX)) as $suffix) {
            throw new \RuntimeException(
                "{$block}: \"".self::SERIES_PREFIX."-{$suffix}\" ist keine Rechnung. Serien stehen im eigenen Block \"Serien\" der Stammdaten."
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, InvoiceIssuer>  $invoiceIssuersByKey
     * @param  array<string, array<string, InvoiceIssuerAccount>>  $invoiceIssuerAccountsByKey
     */
    private function seedSeriesLevel(array $data, Model $costable, string $level, string $path, array $invoiceIssuersByKey, array $invoiceIssuerAccountsByKey): void
    {
        $child = self::SERIES_CHILD_LEVELS[$level];
        $this->assertOnlyLevelKeys($data, array_filter([self::SERIES_PREFIX, $child]), self::SERIES_BLOCK." › {$path}");

        foreach ($this->entriesMatchingWithKeys($data, self::SERIES_PREFIX) as $suffix => $seriesData) {
            $context = self::SERIES_BLOCK." › {$path}.".self::SERIES_PREFIX."-{$suffix}";
            $this->seriesByCostable[$this->costableKey($costable)][$suffix] = $this->seedOneSeries(
                $seriesData, $costable, $context, $invoiceIssuersByKey, $invoiceIssuerAccountsByKey,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, InvoiceIssuer>  $invoiceIssuersByKey
     * @param  array<string, array<string, InvoiceIssuerAccount>>  $invoiceIssuerAccountsByKey
     */
    private function seedOneSeries(array $data, Model $costable, string $context, array $invoiceIssuersByKey, array $invoiceIssuerAccountsByKey): InvoiceSeries
    {
        $this->assertKnownKeys($data, self::SERIES_KEYS, [], $context);

        foreach (self::SERIES_REQUIRED_KEYS as $key) {
            if (! isset($data[$key]) || $data[$key] === '') {
                throw new \RuntimeException("{$context}: Der Eintrag \"{$key}\" fehlt.");
            }
        }

        $issuerKey = $this->normalizeReferenceKey((string) $data['Rechnungssteller'], 'Rechnungssteller-');
        $issuer = $invoiceIssuersByKey[$issuerKey] ?? null;

        if ($issuer === null) {
            throw new \RuntimeException("{$context}: unbekannter Rechnungssteller \"{$data['Rechnungssteller']}\".");
        }

        $account = null;
        if (isset($data['Account']) && $data['Account'] !== '') {
            $account = $invoiceIssuerAccountsByKey[$issuerKey][$this->normalizeReferenceKey((string) $data['Account'], 'Kundenaccount-')] ?? null;

            if ($account === null) {
                throw new \RuntimeException("{$context}: unbekannter Kundenaccount \"{$data['Account']}\" des Rechnungsstellers.");
            }
        }

        $attributes = [
            'invoice_issuer_id' => $issuer->id,
            'invoice_issuer_account_id' => $account?->id,
            'description' => $data['Beschreibung'] ?? null,
            'periodicity' => $this->mapPeriodicity((string) $data['Wiederholung']),
            'recurrence_start' => $this->requiredSeriesDate($data['Anfang'], 'Anfang', $context),
            'recurrence_end' => isset($data['Ende']) && $data['Ende'] !== '' ? $this->requiredSeriesDate($data['Ende'], 'Ende', $context) : null,
        ];

        $existing = $this->existingSeries($costable, $attributes);
        if ($existing !== null) {
            return $existing;
        }

        $allocations = $this->seriesAllocations($data, $costable, $context);

        try {
            return app(SeriesRecorder::class)->create($costable, $attributes, $allocations);
        } catch (ValidationException $exception) {
            throw new \RuntimeException("{$context}: ".implode(' ', $exception->validator->errors()->all()), previous: $exception);
        }
    }

    /**
     * "Zuordnung: Kategorie" (mit "Betrag" der Serie als Startwert) oder
     * "Kategorie-n"/"Betrag-n" (dann ohne "Betrag" der Serie).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{cost_category_id: int, amount: float}>
     */
    private function seriesAllocations(array $data, Model $costable, string $context): array
    {
        $zuordnung = is_array($data['Zuordnung']) ? $data['Zuordnung'] : [];
        $pairs = $this->pairedEntries($zuordnung, 'Betrag', 'Kategorie');
        $hasAmount = isset($data['Betrag']) && $data['Betrag'] !== '';

        if ($pairs !== [] && $hasAmount) {
            throw new \RuntimeException("{$context}: Bei mehreren Kategorien (\"Kategorie-n\"/\"Betrag-n\") ist \"Betrag\" nicht erlaubt – der Startwert ist die Summe der \"Betrag-n\".");
        }

        if ($pairs === [] && ! empty($zuordnung['Kategorie'])) {
            $amount = $hasAmount ? $this->parseDecimal($data['Betrag']) : 0.0;

            if ($amount === null) {
                throw new \RuntimeException("{$context}: \"Betrag\" ist keine gültige Zahl.");
            }

            $pairs = [[$amount, (string) $zuordnung['Kategorie']]];
        }

        if ($pairs === []) {
            throw new \RuntimeException("{$context}: Die Zuordnung ergibt keine Kategorie.");
        }

        $managementGroup = CostableManagementGroup::of($costable);

        return array_map(function (array $pair) use ($managementGroup, $context) {
            $category = $this->resolveCostCategoryForSeeding($managementGroup, $pair[1]);

            if ($category === null) {
                throw new \RuntimeException("{$context}: unbekannte Kategorie \"{$pair[1]}\".");
            }

            return ['cost_category_id' => $category->id, 'amount' => (float) $pair[0]];
        }, $pairs);
    }

    /**
     * Bei einem zweiten Seed-Lauf: dieselbe Serie (gleiche Zuordnung, gleicher
     * Rechnungssteller, Beginn, Periodizität und Beschreibung) wird wiederverwendet.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function existingSeries(Model $costable, array $attributes): ?InvoiceSeries
    {
        $description = $attributes['description'];

        return InvoiceSeries::where('costable_type', $costable->getMorphClass())
            ->where('costable_id', $costable->getKey())
            ->where('invoice_issuer_id', $attributes['invoice_issuer_id'])
            ->where('periodicity', $attributes['periodicity'])
            ->whereDate('recurrence_start', $attributes['recurrence_start'])
            ->where(fn ($q) => $description === null ? $q->whereNull('description') : $q->where('description', $description))
            ->first();
    }

    private function requiredSeriesDate(mixed $value, string $key, string $context): string
    {
        try {
            $date = $this->parseDate($value);
        } catch (\Throwable) {
            $date = null;
        }

        if ($date === null) {
            throw new \RuntimeException("{$context}: \"{$key}\" ist kein gültiges Datum.");
        }

        return $date;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $prefixes
     */
    private function assertOnlyLevelKeys(array $data, array $prefixes, string $context): void
    {
        $this->assertKnownKeys($data, [], array_values($prefixes), $context);
    }

    private function assertLevelExists(?Model $costable, string $path): void
    {
        if ($costable === null) {
            throw new \RuntimeException(self::SERIES_BLOCK.": \"{$path}\" gibt es in der Verwaltungsstruktur nicht.");
        }
    }

    private function costableKey(Model $costable): string
    {
        return $costable->getMorphClass().':'.$costable->getKey();
    }
}
