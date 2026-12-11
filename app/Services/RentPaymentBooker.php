<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\RentPayment;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bucht eingegangene Mietzahlungen. Gemeinsame Logik für Seeder und REST-API.
 *
 * Welcher Monat mit einer Zahlung bezahlt wurde:
 * 1. Ist der Monat angegeben, gilt er (bookMonth()). Das braucht es nur, wenn die
 *    folgenden Regeln nicht eindeutig sind.
 * 2. Sonst entscheidet die Halbmonatsregel (periodFor()).
 * 3. Ist deren Monat schon von einer anderen Zahlung belegt (etwa zwei Mieten am selben
 *    Tag) oder liegt er nach dem Ende des Mietvertrags (nachträglich bezahlte Miete),
 *    bezahlt die Zahlung die älteste noch offene Miete des Mietvertrags bis zum
 *    Zahlungsdatum (bookOldestOpen()).
 *
 * Erneutes Buchen derselben Zahlungen ändert nichts: Eine schon mit genau diesem Datum
 * gebuchte Miete gilt als diese Zahlung, jede aber nur für eine Zahlung des Aufrufs.
 *
 * Ein gekoppelter Mietvertrag bucht keine eigenen Zahlungen (Konzept.md "###
 * Mietvertrag": "Eine Buchung ist dann für diesen Mietvertrag nicht nötig, sondern
 * wird mit der Buchung im referenzierten Mietvertrag verbucht").
 */
final class RentPaymentBooker
{
    /**
     * Höchstens so viele Tage vor dem erwarteten Zahltag des Folgemonats gilt eine
     * Zahlung bereits als Miete für den Folgemonat.
     */
    public const EARLY_PAYMENT_DAYS = 15;

    /** Format eines ausdrücklich angegebenen Monats (z. B. "2023-07"). */
    public const MONTH_FORMAT = 'Y-m';

    /** Muster dazu (Monat 01–12). */
    public const MONTH_PATTERN = '/^\d{4}-(0[1-9]|1[0-2])$/';

    /** Schlüssel einer Zahlung mit Monat: ['date' => 'Y-m-d', 'month' => 'Y-m'|null]. */
    public const KEY_DATE = 'date';

    public const KEY_MONTH = 'month';

    public function __construct(private readonly RentPaymentGenerator $generator) {}

    /**
     * Bucht die Zahlungen eines Mietvertrags. Eine Zahlung ist ein Datum ('Y-m-d') oder
     * ['date' => 'Y-m-d', 'month' => 'Y-m'|null]. Zahlungen mit Monat werden zuerst
     * gebucht, damit die übrigen die verbleibenden Mieten verteilen. Eine Zahlung ohne
     * Monat, zu der keine Miete passt, bleibt unberücksichtigt (null) und die Miete
     * offen; ein angegebener Monat ohne offene Miete ist dagegen ein Fehler, und dann
     * wird nichts gebucht.
     *
     * @param  list<string|array{date: string, month?: string|null}>  $entries
     * @return list<RentPayment|null> je Zahlung (in derselben Reihenfolge) die gebuchte Miete
     *
     * @throws \InvalidArgumentException bei einem gekoppelten Mietvertrag
     * @throws InvalidRentMonthException wenn ein angegebener Monat keine offene Miete hat
     */
    public function bookAll(Lease $lease, array $entries): array
    {
        if ($lease->coupled_to_lease_id !== null) {
            throw new \InvalidArgumentException(
                'Der Mietvertrag ist an einen anderen Mietvertrag gekoppelt; Zahlungen werden beim referenzierten Mietvertrag gebucht.'
            );
        }

        foreach ($lease->leaseIntervals as $interval) {
            $this->generator->generate($interval);
        }

        $entries = array_map(fn ($entry) => $this->normalize($entry), array_values($entries));

        return DB::transaction(function () use ($lease, $entries) {
            $booked = array_fill(0, count($entries), null);
            $claimed = [];

            foreach ($entries as $i => [$date, $month]) {
                if ($month !== null) {
                    $booked[$i] = $this->bookMonth($lease, $date, $month, $claimed);
                }
            }

            foreach ($entries as $i => [$date, $month]) {
                if ($month === null) {
                    $booked[$i] = $this->bookOne($lease, $date, $claimed);
                }
            }

            return $booked;
        });
    }

    /**
     * Monat, für den eine am $date eingegangene Zahlung gilt: Liegt sie nach dem
     * erwarteten Zahltag dieses Monats und höchstens EARLY_PAYMENT_DAYS vor (oder nach)
     * dem des Folgemonats, ist es die Miete des Folgemonats, sonst die des eigenen.
     * Der erwartete Zahltag ist der Tag des Mietbeginns (meist der 1.).
     */
    public function periodFor(string $date, int $expectedDayOfMonth = 1): Carbon
    {
        $parsed = Carbon::parse($date);
        $thisMonthExpected = $this->clampedDay($parsed->copy()->startOfMonth(), $expectedDayOfMonth);
        $nextMonthExpected = $this->clampedDay($parsed->copy()->startOfMonth()->addMonthNoOverflow(), $expectedDayOfMonth);

        // abs(): diffInDays() ist vorzeichenbehaftet (Carbon 3).
        return $parsed->gt($thisMonthExpected) && abs($parsed->diffInDays($nextMonthExpected)) <= self::EARLY_PAYMENT_DAYS
            ? $nextMonthExpected->copy()->startOfMonth()
            : $parsed->copy()->startOfMonth();
    }

    /**
     * @param  string|array{date?: string, month?: string|null}  $entry
     * @return array{0: string, 1: string|null}
     */
    private function normalize(string|array $entry): array
    {
        return is_string($entry)
            ? [$entry, null]
            : [(string) ($entry[self::KEY_DATE] ?? ''), $entry[self::KEY_MONTH] ?? null];
    }

    /**
     * Zahlung mit angegebenem Monat: bucht dessen offene Miete.
     *
     * @param  list<int>  $claimed
     *
     * @throws InvalidRentMonthException
     */
    private function bookMonth(Lease $lease, string $date, string $month, array &$claimed): RentPayment
    {
        if (preg_match(self::MONTH_PATTERN, $month) !== 1) {
            throw new InvalidRentMonthException("\"{$month}\" ist kein Monat im Format JJJJ-MM.");
        }

        $monthStart = Carbon::createFromFormat('!'.self::MONTH_FORMAT, $month);

        $payments = $this->leasePayments($lease)->whereDate('period_date', $monthStart);

        if (! (clone $payments)->exists()) {
            throw new InvalidRentMonthException("Für {$monthStart->format('m.Y')} gibt es in diesem Mietvertrag keine Miete.");
        }

        return $this->bookIn($payments, $date, $claimed)
            ?? throw new InvalidRentMonthException("Die Miete für {$monthStart->format('m.Y')} ist schon gebucht.");
    }

    /**
     * Zahlung ohne Monat: Halbmonatsregel, sonst die älteste offene Miete.
     *
     * @param  list<int>  $claimed
     */
    private function bookOne(Lease $lease, string $date, array &$claimed): ?RentPayment
    {
        $monthStart = $this->periodFor($date, $lease->start_date->day);
        $interval = $lease->leaseIntervals->first(
            fn ($leaseInterval) => $leaseInterval->start_date->lte($monthStart->copy()->endOfMonth())
                && ($leaseInterval->end_date === null || $leaseInterval->end_date->gte($monthStart))
        );

        if ($interval !== null) {
            $payment = $this->bookIn(
                RentPayment::where('lease_interval_id', $interval->id)->whereDate('period_date', $monthStart),
                $date,
                $claimed
            );

            if ($payment !== null) {
                return $payment;
            }
        } elseif (! $this->endedBefore($lease, $monthStart)) {
            return null;
        }

        return $this->bookOldestOpen($lease, $date, $claimed);
    }

    private function endedBefore(Lease $lease, Carbon $monthStart): bool
    {
        return $lease->end_date !== null && $lease->end_date->lt($monthStart);
    }

    /**
     * Die älteste noch offene Miete des Mietvertrags, deren Monat spätestens im Monat
     * des Zahlungsdatums beginnt.
     *
     * @param  list<int>  $claimed
     */
    private function bookOldestOpen(Lease $lease, string $date, array &$claimed): ?RentPayment
    {
        return $this->bookIn(
            $this->leasePayments($lease)->whereDate('period_date', '<=', $date)->orderBy('period_date'),
            $date,
            $claimed
        );
    }

    /** @return Builder<RentPayment> */
    private function leasePayments(Lease $lease): Builder
    {
        return RentPayment::whereIn('lease_interval_id', $lease->leaseIntervals->modelKeys());
    }

    /**
     * Bucht unter $payments die erste Miete für diese Zahlung: eine schon mit genau
     * diesem Datum gebuchte (erneutes Buchen ändert nichts), sonst die erste offene.
     * Jede Miete gilt nur für eine Zahlung des Aufrufs ($claimed).
     *
     * @param  Builder<RentPayment>  $payments
     * @param  list<int>  $claimed
     */
    private function bookIn(Builder $payments, string $date, array &$claimed): ?RentPayment
    {
        $payments->whereNotIn('id', $claimed);
        $payment = (clone $payments)->whereDate('booking_date', $date)->first();

        if ($payment === null) {
            $payment = $payments->whereNull('booking_date')->first();
            $payment?->update(['booking_date' => $date]);
        }

        if ($payment !== null) {
            $claimed[] = $payment->id;
        }

        return $payment;
    }

    private function clampedDay(Carbon $monthStart, int $day): Carbon
    {
        return $monthStart->copy()->day(min($day, $monthStart->daysInMonth));
    }
}
