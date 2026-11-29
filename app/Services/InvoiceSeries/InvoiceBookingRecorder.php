<?php

namespace App\Services\InvoiceSeries;

use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Payments\InvoiceTerms;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Abbuchungen einer wiederkehrenden Rechnung (Konzept.md "### Rechnung": "Bei
 * regelmäßigen Abbuchungen müssen die Buchungsdaten trotzdem eingetragen werden") –
 * hier der Teil der Zuordnung: Eine Abbuchung mit echten Beträgen je Kategorie setzt die
 * Kostenzeilen ihres Termins auf diese Beträge (z. B. Zins und Tilgung eines Kredits).
 * Die Zahlung selbst erfasst der Aufrufer (App\Services\Payments\InvoicePayments).
 * Gemeinsame Logik für Seeder und REST-API.
 *
 * Termin einer Abbuchung: der kalendarisch nächstgelegene noch nicht bezahlte Termin –
 * eine ein paar Tage zu früh oder zu spät ausgeführte Abbuchung landet so bei ihrem
 * Termin, eine fehlende verschiebt die folgenden nicht, und eine doppelte Abbuchung
 * füllt nicht denselben Termin zweimal. Ein Termin, der an genau diesem Tag schon
 * bezahlt wurde, bleibt der Termin dieser Abbuchung (erneuter Lauf ändert nichts).
 */
final class InvoiceBookingRecorder
{
    /** Wie viele Termine vor und nach dem nächstgelegenen als Kandidaten gelten. */
    private const CANDIDATE_RADIUS = 2;

    public function __construct(private readonly BillingIntervalLocator $intervals) {}

    /**
     * Anker der Terminfolge: der festgehaltene Beginn der Wiederholung, sonst das
     * Buchungs- bzw. Rechnungsdatum.
     */
    public static function anchorOf(Invoice $invoice): string
    {
        return ($invoice->recurrence_start ?? $invoice->booking_date ?? $invoice->invoice_date)->toDateString();
    }

    /**
     * Termin (Periodendatum) einer Abbuchung am $bookingDate.
     */
    public function termFor(Invoice $invoice, string $anchor, string $bookingDate): string
    {
        $invoice->load('costs', 'payments');
        $schedule = OccurrenceSchedule::for($invoice);
        $nearest = $schedule->nearestIndex($anchor, $bookingDate);
        $candidates = collect(range($nearest - self::CANDIDATE_RADIUS, $nearest + self::CANDIDATE_RADIUS))
            ->map(fn (int $n) => $schedule->periodDate($anchor, $n))
            ->merge($invoice->costs->map(fn (Cost $cost) => $cost->period_date?->toDateString())->filter())
            ->unique();
        $target = Carbon::parse($bookingDate);
        $ordered = $candidates->sortBy(fn (string $date) => [abs(Carbon::parse($date)->diffInDays($target, false)), $date])->values();
        $open = InvoiceTerms::openByTerm($invoice);
        $paid = InvoiceTerms::paidByTerm($invoice);

        // Belegt ist ein Termin nur, wenn er Zahlungen hat und nichts mehr offen ist (ein
        // Termin über 0 € ohne Zahlung ist noch frei).
        foreach ($ordered as $date) {
            $key = InvoiceTerms::key($invoice, $date);

            if ($this->paidOn($invoice, $key, $bookingDate) || array_key_exists($key, $open) || ! array_key_exists($key, $paid)) {
                return $date;
            }
        }

        return $schedule->periodDate($anchor, $nearest);
    }

    /**
     * Setzt die Kostenzeilen des Termins auf die echten Beträge der Abbuchung (fehlende
     * Zeilen werden angelegt). Wurde der Termin an genau diesem Tag schon bezahlt, bleibt
     * alles unverändert.
     *
     * @param  list<CostAllocation>  $allocations  echte Beträge je Kategorie
     * @param  BillingInterval|null  $pin  für die ganze Abbuchung angeheftetes Intervall
     * @return array{0: string, 1: Collection<int, Cost>} Termin und seine Kostenzeilen
     */
    public function record(
        Invoice $invoice,
        Model $costable,
        string $anchor,
        string $bookingDate,
        array $allocations,
        ?BillingInterval $pin = null,
    ): array {
        CostAllocation::assertDistinctCategories($allocations, perInterval: true);
        $periodDate = $this->termFor($invoice, $anchor, $bookingDate);

        if (! $this->paidOn($invoice, InvoiceTerms::key($invoice, $periodDate), $bookingDate)) {
            $defaultInterval = $pin ?? $this->intervals->covering(CostableManagementGroup::of($costable), $periodDate);

            foreach ($allocations as $allocation) {
                $this->upsert($invoice, $costable, $periodDate, $allocation, $defaultInterval);
            }
        }

        $rows = $this->costsOf($invoice, $costable)->whereDate('period_date', $periodDate)->orderBy('id')->get();

        return [$periodDate, $rows];
    }

    private function paidOn(Invoice $invoice, string $key, string $bookingDate): bool
    {
        return $invoice->payments->contains(fn (InvoicePayment $payment) => InvoiceTerms::key($invoice, $payment->period_date) === $key
            && $payment->payment_date->toDateString() === $bookingDate);
    }

    private function upsert(
        Invoice $invoice,
        Model $costable,
        string $periodDate,
        CostAllocation $allocation,
        BillingInterval $defaultInterval,
    ): Cost {
        $interval = $allocation->billingInterval ?? $defaultInterval;
        $query = $this->costsOf($invoice, $costable)->where('cost_category_id', $allocation->category->id);

        // Nur ein ausdrücklich angeheftetes Intervall grenzt die Suche ein: sonst fände
        // ein zweiter Anteil derselben Kategorie (anderes Intervall) fälschlich den
        // ersten. Ohne Anheftung darf die vorhandene Prognosezeile auf einem anderen
        // Intervall stehen und wird unten korrigiert.
        if ($allocation->billingInterval !== null) {
            $query->where('billing_interval_id', $interval->id);
        }

        $cost = $query->whereDate('period_date', $periodDate)->orderBy('id')->first()
            ?? new Cost([
                'invoice_id' => $invoice->id,
                'costable_type' => $costable->getMorphClass(),
                'costable_id' => $costable->getKey(),
                'cost_category_id' => $allocation->category->id,
            ]);

        $cost->billing_interval_id = $interval->id;
        $cost->amount = $allocation->amount;
        $cost->period_date = $periodDate;
        $cost->save();

        return $cost;
    }

    /**
     * @return Builder<Cost>
     */
    private function costsOf(Invoice $invoice, Model $costable): Builder
    {
        return Cost::where('invoice_id', $invoice->id)
            ->where('costable_type', $costable->getMorphClass())
            ->where('costable_id', $costable->getKey());
    }
}
