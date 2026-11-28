<?php

namespace App\Services\InvoiceSeries;

use App\Exceptions\AccountBookingException;
use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\Invoice;
use App\Services\Accounts\CostAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Teilzahlungen einer einmaligen Rechnung (z. B. eine Abschlagszahlung von einem
 * Gesellschafterkonto und der Rest vom Geschäftskonto). Gemeinsame Logik für Seeder
 * ("Buchung-*" unter einer einmaligen Rechnung) und REST-API (Abbuchungen einer
 * einmaligen Rechnung):
 *
 * - Jede Teilzahlung wird eine gebuchte Kostenzeile je Kategorie mit eigenem Datum,
 *   Betrag und Konto (InvoiceBookingRecorder, CostAccounts).
 * - Die automatische Buchung des vollen Betrags am Buchungsdatum der Rechnung ersetzen
 *   die Teilzahlungen; das Buchungsdatum der Rechnung selbst bleibt unverändert.
 * - Ein nicht bezahlter Rest bleibt als offene Kostenzeile stehen, die Rechnung gilt
 *   dann als offen. Mehr als der Rechnungsbetrag je Kategorie ist ein Fehler, außer die
 *   Betragsprüfung ist abgeschaltet.
 * - Dieselben Teilzahlungen erneut zu buchen ändert nichts.
 */
final class PartialPayments
{
    /** Rundungstoleranz für Eurobeträge. */
    private const EPSILON = 0.005;

    /** Nachkommastellen von Eurobeträgen. */
    private const DECIMALS = 2;

    public function __construct(
        private readonly InvoiceBookingRecorder $recorder,
        private readonly CostAccounts $accounts,
    ) {}

    /**
     * @param  list<PartialPayment>  $payments
     * @param  BillingInterval|null  $pin  für alle Zahlungen angeheftetes Abrechnungsintervall
     * @return Collection<int, Cost> die gebuchten Zeilen
     *
     * @throws InvalidPaymentException wenn die Teilzahlungen nicht zur Rechnung passen
     * @throws AccountBookingException bei einem unzulässigen Konto
     */
    public function record(Invoice $invoice, array $payments, bool $checkAmount = true, ?BillingInterval $pin = null): Collection
    {
        if ($invoice->periodicity !== Invoice::PERIODICITY_ONCE) {
            throw new InvalidPaymentException('Teilzahlungen gibt es nur bei einer einmaligen Rechnung.');
        }

        $costable = $invoice->costable;

        return DB::transaction(function () use ($invoice, $costable, $payments, $checkAmount, $pin) {
            $this->reopenAutomaticBooking($invoice, $costable, $payments);
            $totals = $this->totalsByCategory($invoice, $costable);
            $this->assertCategories($payments, $totals);

            $anchor = InvoiceBookingRecorder::anchorOf($invoice);
            $booked = collect();

            foreach ($payments as $payment) {
                $rows = $this->recorder->record($invoice, $costable, $anchor, $payment->date, $payment->allocations, $pin)->map->fresh();
                $this->accounts->assignTo($costable, $rows, $payment->account);
                $booked = $booked->merge($rows);
            }

            $this->settleRemainders($invoice, $costable, $totals, $checkAmount);

            return $booked->map->fresh()->values();
        });
    }

    /**
     * Eine einmalige Rechnung mit Buchungsdatum hat je Kategorie eine Zeile, die an
     * diesem Datum über den vollen Betrag gebucht ist. Teilzahlungen ersetzen diese
     * Buchung: die Zeilen werden wieder offen (ohne Konto). Sind die Teilzahlungen genau
     * diese Buchung, bleibt alles, wie es ist.
     *
     * @param  list<PartialPayment>  $payments
     */
    private function reopenAutomaticBooking(Invoice $invoice, Model $costable, array $payments): void
    {
        $bookingDate = $invoice->booking_date?->toDateString();
        $rows = $this->costsOf($invoice, $costable)->get();

        if ($bookingDate === null || $rows->isEmpty()
            || $rows->groupBy('cost_category_id')->contains(fn (Collection $group) => $group->count() > 1)
            || $rows->contains(fn (Cost $cost) => $cost->booking_date?->toDateString() !== $bookingDate)
            || $this->matchesRows($payments, $bookingDate, $rows)) {
            return;
        }

        foreach ($rows as $cost) {
            $cost->accounts()->detach();
            $cost->update(['booking_date' => null]);
        }
    }

    /**
     * Ob die Teilzahlungen genau eine Zahlung am Buchungsdatum über die Beträge der
     * vorhandenen Zeilen sind.
     *
     * @param  list<PartialPayment>  $payments
     * @param  Collection<int, Cost>  $rows
     */
    private function matchesRows(array $payments, string $bookingDate, Collection $rows): bool
    {
        if (count($payments) !== 1 || $payments[0]->date !== $bookingDate) {
            return false;
        }

        $paid = collect($payments[0]->allocations)->mapWithKeys(fn (CostAllocation $allocation) => [
            $allocation->category->id => round($allocation->amount, self::DECIMALS),
        ])->sortKeys()->all();
        $existing = $rows->mapWithKeys(fn (Cost $cost) => [
            $cost->cost_category_id => round((float) $cost->amount, self::DECIMALS),
        ])->sortKeys()->all();

        return $paid === $existing;
    }

    /**
     * Rechnungsbetrag je Kategorie: die Summe aller Zeilen (gebucht und offen) sowie die
     * erste Zeile als Vorlage für einen offenen Rest.
     *
     * @return array<int, array{total: float, template: Cost}>
     */
    private function totalsByCategory(Invoice $invoice, Model $costable): array
    {
        return $this->costsOf($invoice, $costable)->orderBy('id')->get()
            ->groupBy('cost_category_id')
            ->map(fn (Collection $group) => [
                'total' => round((float) $group->sum('amount'), self::DECIMALS),
                'template' => $group->first(),
            ])->all();
    }

    /**
     * @param  list<PartialPayment>  $payments
     * @param  array<int, array{total: float, template: Cost}>  $totals
     */
    private function assertCategories(array $payments, array $totals): void
    {
        foreach ($payments as $payment) {
            foreach ($payment->allocations as $allocation) {
                if (! isset($totals[$allocation->category->id])) {
                    throw new InvalidPaymentException(
                        "Die Kategorie \"{$allocation->category->name}\" der Zahlung vom {$payment->date} gehört nicht zu dieser Rechnung."
                    );
                }
            }
        }
    }

    /**
     * Prüft je Kategorie die gebuchte Summe gegen den Rechnungsbetrag und lässt den
     * nicht bezahlten Rest als genau eine offene Zeile stehen.
     *
     * @param  array<int, array{total: float, template: Cost}>  $totals
     */
    private function settleRemainders(Invoice $invoice, Model $costable, array $totals, bool $checkAmount): void
    {
        foreach ($totals as $categoryId => ['total' => $total, 'template' => $template]) {
            $rows = $this->costsOf($invoice, $costable)->where('cost_category_id', $categoryId)->orderBy('id')->get();
            $paid = round((float) $rows->whereNotNull('booking_date')->sum('amount'), self::DECIMALS);

            if ($checkAmount && $this->exceeds($paid, $total)) {
                throw new InvalidPaymentException(sprintf(
                    'Die Zahlungen für "%s" (%s) übersteigen den Rechnungsbetrag (%s).',
                    $template->costCategory->name, number_format($paid, self::DECIMALS, ',', '.'), number_format($total, self::DECIMALS, ',', '.'),
                ));
            }

            $this->keepRemainder($rows->whereNull('booking_date')->values(), $template, round($total - $paid, self::DECIMALS), $total);
        }
    }

    /**
     * @param  Collection<int, Cost>  $open
     */
    private function keepRemainder(Collection $open, Cost $template, float $remainder, float $total): void
    {
        $hasRemainder = abs($remainder) > self::EPSILON && ($remainder > 0) === ($total > 0);
        $row = $hasRemainder ? $open->shift() : null;
        $open->each->delete();

        if (! $hasRemainder) {
            return;
        }

        $row ??= $template->replicate(['booking_date']);
        $row->booking_date = null;
        $row->amount = $remainder;
        $row->period_date = $template->period_date;
        $row->billing_interval_id = $template->billing_interval_id;
        $row->save();
    }

    private function exceeds(float $paid, float $total): bool
    {
        return $total >= 0 ? $paid > $total + self::EPSILON : $paid < $total - self::EPSILON;
    }

    /**
     * @return Builder<Cost>
     */
    private function costsOf(Invoice $invoice, Model $costable)
    {
        return Cost::where('invoice_id', $invoice->id)
            ->where('costable_type', $costable->getMorphClass())
            ->where('costable_id', $costable->getKey());
    }
}
