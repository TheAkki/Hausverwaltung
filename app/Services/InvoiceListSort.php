<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Support\TableSort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;

/**
 * Sortierbare Spalten der Übersicht aller Rechnungen (Konzept.md "#### Übersicht aller
 * Rechnungen"). Sortiert wird in SQL, damit die Paginierung über alle Rechnungen
 * sortiert und nicht nur die gerade sichtbare Seite. Abgeleitete Spalten
 * (Buchungsbeginn/-ende, Periodizität, Zuordnung) bilden dieselbe Logik wie die Anzeige
 * im Modell nach. In die Abfrage gelangen nur feste Ausdrücke dieser Klasse, nie
 * Eingaben des Anwenders.
 */
final class InvoiceListSort
{
    public const COLUMN_INVOICE_DATE = 'invoice_date';

    public const COLUMN_BOOKING_START = 'booking_start';

    public const COLUMN_BOOKING_END = 'booking_end';

    public const COLUMN_ISSUER = 'issuer';

    public const COLUMN_DESCRIPTION = 'description';

    public const COLUMN_AMOUNT = 'amount';

    public const COLUMN_PERIODICITY = 'periodicity';

    public const COLUMN_COSTABLE = 'costable';

    public const COLUMNS = [
        self::COLUMN_INVOICE_DATE, self::COLUMN_BOOKING_START, self::COLUMN_BOOKING_END, self::COLUMN_ISSUER,
        self::COLUMN_DESCRIPTION, self::COLUMN_AMOUNT, self::COLUMN_PERIODICITY, self::COLUMN_COSTABLE,
    ];

    /** Vorgabe wie bisher: neueste Rechnung zuerst. */
    public const DEFAULT_COLUMN = self::COLUMN_INVOICE_DATE;

    public const DEFAULT_DIRECTION = TableSort::DESC;

    /** Reihenfolge der Periodizitäten beim Sortieren: wie im Formular, von einmalig bis händisch. */
    public const PERIODICITY_ORDER = [
        Invoice::PERIODICITY_ONCE, Invoice::PERIODICITY_WEEKLY, Invoice::PERIODICITY_BIWEEKLY, Invoice::PERIODICITY_MONTHLY,
        Invoice::PERIODICITY_QUARTERLY, Invoice::PERIODICITY_YEARLY, Invoice::PERIODICITY_MANUAL,
    ];

    /** Reihenfolge der Zuordnungsebenen, von der Verwaltungsgruppe bis zum Mietvertrag. */
    public const COSTABLE_ORDER = [ManagementGroup::class, ManagementUnit::class, RentalUnit::class, Lease::class];

    private const INVOICES = 'invoices';

    private const PAYMENTS = 'invoice_payments';

    private const ISSUERS = 'invoice_issuers';

    public static function fromRequest(Request $request): TableSort
    {
        return TableSort::fromRequest($request, self::COLUMNS, self::DEFAULT_COLUMN, self::DEFAULT_DIRECTION);
    }

    /**
     * Ordnet nach der gewählten Spalte; bei Gleichstand gilt die Vorgabe (neueste
     * Rechnung zuerst, dann die Id), damit die Seiten der Paginierung stabil bleiben.
     */
    public function apply(Builder $query, TableSort $sort): Builder
    {
        // Nur einer der beiden festen Werte gelangt in die SQL-Ausdrücke.
        $direction = $sort->isAscending() ? TableSort::ASC : TableSort::DESC;

        match ($sort->column) {
            self::COLUMN_INVOICE_DATE => $query->orderBy(self::INVOICES.'.invoice_date', $direction),
            self::COLUMN_BOOKING_START => $this->orderNullsLast($query, $this->bookingDateSql('MIN', self::INVOICES.'.booking_date'), [Invoice::PERIODICITY_ONCE], $direction),
            self::COLUMN_BOOKING_END => $this->orderNullsLast($query, $this->bookingDateSql('MAX', 'NULL'), [Invoice::PERIODICITY_ONCE], $direction),
            self::COLUMN_ISSUER => $this->orderByIssuer($query, $direction),
            self::COLUMN_DESCRIPTION => $this->orderNullsLast($query, 'LOWER('.self::INVOICES.'.description)', [], $direction),
            self::COLUMN_AMOUNT => $query->orderBy(self::INVOICES.'.amount', $direction),
            self::COLUMN_PERIODICITY => $this->orderByPosition($query, self::INVOICES.'.periodicity', self::PERIODICITY_ORDER, $direction),
            self::COLUMN_COSTABLE => $this->orderByCostable($query, $direction),
        };

        return $query->orderByDesc(self::INVOICES.'.invoice_date')->orderByDesc(self::INVOICES.'.id');
    }

    /**
     * Wie Invoice::bookingRangeStart()/bookingRangeEnd(): bei einer einmaligen Rechnung
     * $onceValue, sonst das früheste bzw. späteste Zahlungsdatum.
     */
    private function bookingDateSql(string $aggregate, string $onceValue): string
    {
        $payments = self::PAYMENTS;
        $invoices = self::INVOICES;

        return "CASE WHEN {$invoices}.periodicity = ? THEN {$onceValue} "
            ."ELSE (SELECT {$aggregate}({$payments}.payment_date) FROM {$payments} WHERE {$payments}.invoice_id = {$invoices}.id) END";
    }

    /**
     * Leere Werte (kein Buchungsdatum, keine Beschreibung) stehen in beiden Richtungen
     * hinten.
     *
     * @param  list<string>  $bindings  Bindungen von $expression
     */
    private function orderNullsLast(Builder $query, string $expression, array $bindings, string $direction): Builder
    {
        return $query->orderByRaw("({$expression}) IS NULL", $bindings)
            ->orderByRaw("({$expression}) {$direction}", $bindings);
    }

    /** Nach Name, dann Vorname – wie InvoiceIssuer::fullName(), ohne Groß-/Kleinschreibung. */
    private function orderByIssuer(Builder $query, string $direction): Builder
    {
        foreach (['name', 'first_name'] as $column) {
            $query->orderByRaw(
                '(SELECT LOWER('.self::ISSUERS.".{$column}) FROM ".self::ISSUERS.' WHERE '.self::ISSUERS.'.id = '.self::INVOICES.".invoice_issuer_id) {$direction}"
            );
        }

        return $query;
    }

    /** Zuordnungsebene in der Reihenfolge von COSTABLE_ORDER, darin nach dem Datensatz. */
    private function orderByCostable(Builder $query, string $direction): Builder
    {
        $types = array_map(fn (string $class) => Relation::getMorphAlias($class), self::COSTABLE_ORDER);

        return $this->orderByPosition($query, self::INVOICES.'.costable_type', $types, $direction)
            ->orderBy(self::INVOICES.'.costable_id', $direction);
    }

    /**
     * Ordnet einen Spaltenwert nach seiner Position in $order; unbekannte Werte zählen
     * als letzte Position.
     *
     * @param  list<string>  $order
     */
    private function orderByPosition(Builder $query, string $column, array $order, string $direction): Builder
    {
        $cases = implode(' ', array_fill(0, count($order), 'WHEN ? THEN ?'));
        $bindings = [];

        foreach ($order as $position => $value) {
            array_push($bindings, $value, $position);
        }

        return $query->orderByRaw("CASE {$column} {$cases} ELSE ".count($order)." END {$direction}", $bindings);
    }
}
