<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lease;
use App\Services\RentPaymentBooker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Eingegangene Mietzahlungen eines Mietvertrags buchen (z. B. vom Kontoauszug) – dieselbe
 * Logik wie der Seeder (RentPaymentBooker). "booking_dates" sind reine Zahlungsdaten,
 * "payments" Zahlungen mit optionalem Monat ("month", JJJJ-MM). Ohne Monat entscheidet
 * der Server: Halbmonatsregel, und ist dieser Monat schon belegt oder der Mietvertrag
 * beendet, die älteste offene Miete bis zum Zahlungsdatum. Eine Zahlung ohne Monat, zu
 * der keine offene Miete passt, wird mit "rent_payment": null zurückgemeldet; ein
 * angegebener Monat ohne offene Miete ist ein Fehler (422, dann wird nichts gebucht).
 */
class RentPaymentBookingController extends Controller
{
    private const DATES = 'booking_dates';

    private const PAYMENTS = 'payments';

    public function store(Request $request, Lease $lease, RentPaymentBooker $booker): JsonResponse
    {
        $this->authorize('update', $lease);

        $validated = $request->validate([
            self::DATES => ['required_without:'.self::PAYMENTS, 'array', 'min:1'],
            self::DATES.'.*' => ['required', 'date_format:Y-m-d'],
            self::PAYMENTS => ['required_without:'.self::DATES, 'array', 'min:1'],
            self::PAYMENTS.'.*.booking_date' => ['required', 'date_format:Y-m-d'],
            self::PAYMENTS.'.*.month' => ['nullable', 'date_format:'.RentPaymentBooker::MONTH_FORMAT],
        ]);

        $entries = $this->entries($validated);

        try {
            $booked = $booker->bookAll($lease->load('leaseIntervals'), $entries);
        } catch (\InvalidArgumentException $exception) {
            $field = isset($validated[self::PAYMENTS]) ? self::PAYMENTS : self::DATES;

            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        return response()->json(array_map(
            fn (array $entry, $payment) => [
                'booking_date' => $entry[RentPaymentBooker::KEY_DATE],
                'month' => $entry[RentPaymentBooker::KEY_MONTH],
                'rent_payment' => $payment,
            ],
            $entries,
            $booked
        ));
    }

    /**
     * Zahlungen in der Reihenfolge der Anfrage: erst "booking_dates", dann "payments".
     *
     * @param  array<string, mixed>  $validated
     * @return list<array{date: string, month: string|null}>
     */
    private function entries(array $validated): array
    {
        $entries = array_map(
            fn (string $date) => [RentPaymentBooker::KEY_DATE => $date, RentPaymentBooker::KEY_MONTH => null],
            $validated[self::DATES] ?? []
        );

        foreach ($validated[self::PAYMENTS] ?? [] as $payment) {
            $entries[] = [RentPaymentBooker::KEY_DATE => $payment['booking_date'], RentPaymentBooker::KEY_MONTH => $payment['month'] ?? null];
        }

        return $entries;
    }
}
