<?php

namespace App\Services\Payments;

use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Termine einer Rechnung und ihr Zahlungsstand (Konzept.md "#### Zahlungen").
 *
 * - Eine einmalige Rechnung hat genau einen Termin (alle Kostenzeilen); sein Datum ist
 *   das früheste Periodendatum ihrer Zeilen.
 * - Bei einer wiederkehrenden oder händischen Rechnung ist jedes Periodendatum ihrer
 *   Kostenzeilen ein Termin.
 * - Fällig ist die Summe der Kostenzeilen eines Termins; bezahlt die Summe seiner
 *   Zahlungen. Ein Termin ist bezahlt, wenn die Zahlungen den fälligen Betrag erreichen
 *   (bei negativem Betrag mit umgekehrtem Vorzeichen).
 *
 * Arbeitet auf geladenen Relationen (costs, payments), damit Listen keine N+1-Abfragen
 * erzeugen; scopeOpen() ist das Gegenstück in SQL.
 */
final class InvoiceTerms
{
    /** Rundungstoleranz für Eurobeträge. */
    public const EPSILON = 0.005;

    /** Nachkommastellen von Eurobeträgen. */
    public const DECIMALS = 2;

    /** Schlüssel des einzigen Termins einer einmaligen Rechnung. */
    public const SINGLE_TERM = 'once';

    private const DATE_LENGTH = 10;

    /**
     * Termin-Schlüssel eines Periodendatums dieser Rechnung.
     */
    public static function key(Invoice $invoice, CarbonInterface|string|null $periodDate): string
    {
        if ($invoice->periodicity === Invoice::PERIODICITY_ONCE || $periodDate === null) {
            return self::SINGLE_TERM;
        }

        return substr($periodDate instanceof CarbonInterface ? $periodDate->toDateString() : $periodDate, 0, self::DATE_LENGTH);
    }

    /**
     * Fällige Beträge je Termin (nach Datum sortiert).
     *
     * @return array<string, float>
     */
    public static function dueByTerm(Invoice $invoice): array
    {
        return self::sumByTerm($invoice, $invoice->costs, fn (Cost $cost) => $cost->period_date);
    }

    /**
     * Bezahlte Beträge je Termin.
     *
     * @return array<string, float>
     */
    public static function paidByTerm(Invoice $invoice): array
    {
        return self::sumByTerm($invoice, $invoice->payments, fn (InvoicePayment $payment) => $payment->period_date);
    }

    /**
     * Noch offener Rest eines Termins (0, wenn bezahlt; nie über den fälligen Betrag hinaus negativ).
     */
    public static function openAmount(float $due, float $paid): float
    {
        $rest = round($due - $paid, self::DECIMALS);

        if (abs($rest) <= self::EPSILON || ($due >= 0 ? $rest < 0 : $rest > 0)) {
            return 0.0;
        }

        return $rest;
    }

    /**
     * Ob eine weitere Zahlung den fälligen Betrag übersteigen würde.
     */
    public static function exceeds(float $due, float $paid): bool
    {
        return $due >= 0 ? $paid > $due + self::EPSILON : $paid < $due - self::EPSILON;
    }

    /**
     * Offene Reste je Termin (nur Termine mit Rest).
     *
     * @return array<string, float>
     */
    public static function openByTerm(Invoice $invoice): array
    {
        $paid = self::paidByTerm($invoice);
        $open = [];

        foreach (self::dueByTerm($invoice) as $key => $due) {
            $rest = self::openAmount($due, $paid[$key] ?? 0.0);

            if ($rest !== 0.0) {
                $open[$key] = $rest;
            }
        }

        return $open;
    }

    /**
     * Erledigt: mindestens eine Kostenzeile und jeder Termin bezahlt.
     */
    public static function isFullyPaid(Invoice $invoice): bool
    {
        return $invoice->costs->isNotEmpty() && self::openByTerm($invoice) === [];
    }

    /**
     * Ob ein Termin etwas zum Umlegen hat: mindestens eine Kostenzeile und eine Summe
     * ungleich 0. Sonst fehlen seine Zahlungen in den Auswertungen nach Kategorie
     * (PaymentShares) – sie sind "ohne Kategorie".
     *
     * @param  array<string, float>  $dueByTerm  Ergebnis von dueByTerm()
     */
    public static function hasAllocation(array $dueByTerm, string $key): bool
    {
        return abs($dueByTerm[$key] ?? 0.0) > self::EPSILON;
    }

    /**
     * Zahlungen ohne Kategorie: ihr Termin hat (nicht mehr) etwas zum Umlegen, etwa weil
     * seine letzte Kostenzeile gelöscht wurde. Sie bleiben erhalten und zählen wieder,
     * sobald der Termin Kostenzeilen hat (Konzept.md "#### Zahlungen").
     *
     * @return Collection<int, InvoicePayment>
     */
    public static function unassignedPayments(Invoice $invoice): Collection
    {
        $due = self::dueByTerm($invoice);

        return $invoice->payments
            ->reject(fn (InvoicePayment $payment) => self::hasAllocation($due, self::key($invoice, $payment->period_date)))
            ->values();
    }

    /**
     * Ob der Termin dieser Kostenzeile vollständig bezahlt ist.
     */
    public static function isCostPaid(Invoice $invoice, Cost $cost): bool
    {
        return ! array_key_exists(self::key($invoice, $cost->period_date), self::openByTerm($invoice));
    }

    /**
     * Bezahlter Anteil (0 bis 1) des Termins dieser Kostenzeile.
     */
    public static function paidShare(Invoice $invoice, Cost $cost): float
    {
        $key = self::key($invoice, $cost->period_date);
        $due = self::dueByTerm($invoice)[$key] ?? 0.0;

        if (abs($due) <= self::EPSILON) {
            return 1.0;
        }

        return max(0.0, min(1.0, (self::paidByTerm($invoice)[$key] ?? 0.0) / $due));
    }

    /**
     * Datum des Termins, zu dem eine Zahlung ohne ausdrücklichen Termin gehört: bei einer
     * einmaligen Rechnung ihr einziger Termin, sonst der dem Zahlungsdatum nächstgelegene
     * noch offene bzw. noch nie bezahlte Termin (bei Gleichstand der frühere) – oder der
     * Termin, der an genau diesem Tag schon bezahlt wurde. Sind alle bezahlt, der nächstgelegene. Null, wenn
     * es keine Kostenzeile gibt.
     */
    public static function termDateFor(Invoice $invoice, string $paymentDate): ?string
    {
        $dates = $invoice->costs->map(fn (Cost $cost) => $cost->period_date?->toDateString())->filter()->unique()->sort()->values();

        if ($dates->isEmpty()) {
            return null;
        }

        if ($invoice->periodicity === Invoice::PERIODICITY_ONCE) {
            return $dates->first();
        }

        $target = Carbon::parse($paymentDate);
        $ordered = $dates->sortBy(fn (string $date) => [abs(Carbon::parse($date)->diffInDays($target, false)), $date])->values();
        $open = self::openByTerm($invoice);
        $paid = self::paidByTerm($invoice);
        $paidThatDay = $invoice->payments
            ->filter(fn (InvoicePayment $payment) => $payment->payment_date->toDateString() === $target->toDateString())
            ->map(fn (InvoicePayment $payment) => self::key($invoice, $payment->period_date));

        return $ordered->first(fn (string $date) => $paidThatDay->contains($date) || array_key_exists($date, $open) || ! array_key_exists($date, $paid))
            ?? $ordered->first();
    }

    /**
     * Ältester noch offener Termin (Vorbelegung in der Weboberfläche), sonst der erste.
     */
    public static function oldestOpenTermDate(Invoice $invoice): ?string
    {
        $open = array_keys(self::openByTerm($invoice));
        $dates = $invoice->costs->map(fn (Cost $cost) => $cost->period_date?->toDateString())->filter()->unique()->sort()->values();

        if ($invoice->periodicity === Invoice::PERIODICITY_ONCE) {
            return $dates->first();
        }

        return collect($open)->sort()->first() ?? $dates->first();
    }

    /**
     * Rechnungen mit mindestens einem nicht vollständig bezahlten Termin (in SQL).
     *
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    public static function whereHasOpenTerm(Builder $query): Builder
    {
        // Ohne GROUP BY (portabel für SQLite und MariaDB im strikten Modus): je Kostenzeile
        // die Summen ihres Termins als korrelierte Unterabfragen.
        $epsilon = self::EPSILON;
        $sameTerm = fn (string $alias) => "(invoices.periodicity = '".Invoice::PERIODICITY_ONCE."' or date({$alias}.period_date) = date(c.period_date))";
        $due = "(select sum(c2.amount) from costs c2 where c2.invoice_id = invoices.id and {$sameTerm('c2')})";
        $paid = "coalesce((select sum(p.amount) from invoice_payments p where p.invoice_id = invoices.id and {$sameTerm('p')}), 0)";

        return $query->whereExists(fn ($sub) => $sub->select(DB::raw(1))
            ->from('costs as c')
            ->whereColumn('c.invoice_id', 'invoices.id')
            ->whereRaw("(({$due} > {$epsilon} and {$due} - {$paid} > {$epsilon}) or ({$due} < -{$epsilon} and {$due} - {$paid} < -{$epsilon}))"));
    }

    /**
     * Rechnungen mit mindestens einer Zahlung ohne Kategorie (in SQL; Gegenstück zu
     * unassignedPayments()).
     *
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    public static function whereHasUnassignedPayment(Builder $query): Builder
    {
        $epsilon = self::EPSILON;
        $due = "coalesce((select sum(c.amount) from costs c where c.invoice_id = invoices.id and (invoices.periodicity = '".Invoice::PERIODICITY_ONCE."' or date(c.period_date) = date(p.period_date))), 0)";

        return $query->whereExists(fn ($sub) => $sub->select(DB::raw(1))
            ->from('invoice_payments as p')
            ->whereColumn('p.invoice_id', 'invoices.id')
            ->whereRaw("abs({$due}) <= {$epsilon}"));
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $items
     * @param  callable(T): (CarbonInterface|string|null)  $dateOf
     * @return array<string, float>
     */
    private static function sumByTerm(Invoice $invoice, Collection $items, callable $dateOf): array
    {
        $sums = [];

        foreach ($items as $item) {
            $key = self::key($invoice, $dateOf($item));
            $sums[$key] = ($sums[$key] ?? 0.0) + (float) $item->amount;
        }

        ksort($sums);

        return array_map(fn (float $sum) => round($sum, self::DECIMALS), $sums);
    }
}
