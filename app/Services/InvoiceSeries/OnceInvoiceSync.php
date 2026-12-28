<?php

namespace App\Services\InvoiceSeries;

use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Accounts\PaymentAccounts;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\InvoiceTerms;

/**
 * Zieht Kostenzeile und automatische Zahlung einer einmaligen Rechnung mit, wenn sich
 * ihr Betrag oder ihr Termin (Buchungsdatum, ohne Buchungsdatum das Rechnungsdatum)
 * ändert. Gemeinsame Logik für Web und REST-API.
 *
 * Nur im eindeutigen Fall: genau eine Kostenzeile, die der Rechnung vor der Änderung
 * entsprach (Termin und Betrag), und höchstens die automatische Zahlung aus dem
 * Buchungsdatum. Bei mehreren Kostenzeilen (Aufteilung) oder eigenen Zahlungen (Raten,
 * andere Konten) ist nicht klar, wie die Änderung zu verteilen ist – dann bleibt alles,
 * wie es ist, und das Ergebnis lautet MANUAL.
 */
final class OnceInvoiceSync
{
    /** Antwortfeld der API mit dem Ergebnis. */
    public const RESPONSE_FIELD = 'cost_sync';

    /** Kostenzeile und Zahlung wurden angepasst. */
    public const SYNCED = 'synced';

    /** Betrag und Termin sind gleich geblieben (oder keine einmalige Rechnung). */
    public const UNCHANGED = 'unchanged';

    /** Betrag oder Termin haben sich geändert, Kostenzeilen/Zahlungen bitte von Hand prüfen. */
    public const MANUAL = 'manual';

    public function __construct(
        private readonly BillingIntervalLocator $intervals,
        private readonly InvoicePayments $payments,
        private readonly PaymentAccounts $accounts,
    ) {}

    /**
     * Stand vor der Änderung, den follow() braucht.
     *
     * @return array{anchor: string, amount: float, booking_date: ?string}
     */
    public static function snapshot(Invoice $invoice): array
    {
        return [
            'anchor' => InvoiceBookingRecorder::anchorOf($invoice),
            'amount' => round($invoice->effectiveAmount(), InvoiceTerms::DECIMALS),
            'booking_date' => $invoice->booking_date?->toDateString(),
        ];
    }

    /**
     * @param  array{anchor: string, amount: float, booking_date: ?string}  $before  aus snapshot()
     * @return self::SYNCED|self::UNCHANGED|self::MANUAL
     */
    public function follow(Invoice $invoice, array $before): string
    {
        $invoice->refresh()->load('costs', 'payments');
        $after = self::snapshot($invoice);

        if ($invoice->periodicity !== Invoice::PERIODICITY_ONCE || $this->same($before, $after)) {
            return self::UNCHANGED;
        }

        $cost = $this->mirroringCost($invoice, $before);
        $payment = $invoice->payments->first();

        if ($cost === null || ! $this->paymentFollows($invoice, $payment, $before)) {
            return self::MANUAL;
        }

        $this->moveCost($invoice, $cost, $before, $after);
        $this->movePayment($invoice, $payment, $after);

        return self::SYNCED;
    }

    /** @param array{anchor: string, amount: float, booking_date: ?string} $before */
    private function same(array $before, array $after): bool
    {
        return $before['anchor'] === $after['anchor']
            && abs($before['amount'] - $after['amount']) <= InvoiceTerms::EPSILON
            && $before['booking_date'] === $after['booking_date'];
    }

    /**
     * Die einzige Kostenzeile, sofern sie der Rechnung vor der Änderung entsprach.
     *
     * @param  array{anchor: string, amount: float, booking_date: ?string}  $before
     */
    private function mirroringCost(Invoice $invoice, array $before): ?Cost
    {
        if ($invoice->costs->count() !== 1) {
            return null;
        }

        $cost = $invoice->costs->first();
        $mirrors = $cost->period_date?->toDateString() === $before['anchor']
            && abs((float) $cost->amount - $before['amount']) <= InvoiceTerms::EPSILON;

        return $mirrors ? $cost : null;
    }

    /**
     * Keine Zahlung, oder nur die automatische aus dem alten Buchungsdatum.
     *
     * @param  array{anchor: string, amount: float, booking_date: ?string}  $before
     */
    private function paymentFollows(Invoice $invoice, ?InvoicePayment $payment, array $before): bool
    {
        if ($payment === null) {
            return true;
        }

        return $invoice->payments->count() === 1
            && $before['booking_date'] !== null
            && $payment->payment_date->toDateString() === $before['booking_date']
            && abs((float) $payment->amount - $before['amount']) <= InvoiceTerms::EPSILON;
    }

    /**
     * Termin und Betrag übernehmen. Das Abrechnungsintervall folgt dem Termin, außer es
     * war ausdrücklich angeheftet (passte also schon vorher nicht zum Termin).
     *
     * @param  array{anchor: string, amount: float, booking_date: ?string}  $before
     * @param  array{anchor: string, amount: float, booking_date: ?string}  $after
     */
    private function moveCost(Invoice $invoice, Cost $cost, array $before, array $after): void
    {
        $changes = ['amount' => $after['amount'], 'period_date' => $after['anchor']];
        $managementGroup = CostableManagementGroup::of($invoice->costable);

        if ($before['anchor'] !== $after['anchor']
            && $cost->billing_interval_id === $this->intervals->covering($managementGroup, $before['anchor'])->id) {
            $changes['billing_interval_id'] = $this->intervals->covering($managementGroup, $after['anchor'])->id;
        }

        $cost->update($changes);
    }

    /**
     * Die automatische Zahlung folgt dem Buchungsdatum: verschieben, entfernen (kein
     * Buchungsdatum mehr) oder neu anlegen (erstmals ein Buchungsdatum). Ihr Konto bleibt.
     *
     * @param  array{anchor: string, amount: float, booking_date: ?string}  $after
     */
    private function movePayment(Invoice $invoice, ?InvoicePayment $payment, array $after): void
    {
        if ($payment === null) {
            if ($this->payments->recordAutomatic($invoice) !== null) {
                $this->accounts->assignToInvoice($invoice, null);
            }

            return;
        }

        if ($after['booking_date'] === null) {
            $payment->delete();

            return;
        }

        $payment->update([
            'payment_date' => $after['booking_date'],
            'period_date' => $after['anchor'],
            'amount' => $after['amount'],
        ]);
    }
}
