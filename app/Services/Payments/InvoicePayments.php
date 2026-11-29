<?php

namespace App\Services\Payments;

use App\Exceptions\AccountBookingException;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Accounts\PaymentAccounts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Zahlungen einer Rechnung erfassen, ändern und löschen (Konzept.md "#### Zahlungen").
 * Gemeinsame Logik für Seeder, Web und REST-API:
 *
 * - Eine Zahlung gehört zu einem Termin (ausdrücklich oder der dem Zahlungsdatum
 *   nächstgelegene) und hat – mit Kontensystem – ein Konto (PaymentAccounts).
 * - Mehr als der fällige Betrag eines Termins ist ein Fehler, außer die
 *   Betragsüberprüfung ist abgeschaltet.
 * - Dieselbe Zahlung (Termin, Datum, Betrag, Konto) erneut zu erfassen ändert nichts.
 * - Das Buchungsdatum einer einmaligen Rechnung ergibt eine automatische Zahlung über
 *   den fälligen Betrag, solange es keine andere Zahlung gibt; weitere Zahlungen
 *   ersetzen sie.
 */
final class InvoicePayments
{
    private const DATE_FORMAT = 'd.m.Y';

    public function __construct(private readonly PaymentAccounts $accounts) {}

    /**
     * @param  list<PaymentInput>  $inputs
     * @return Collection<int, InvoicePayment> die erfassten (bzw. schon vorhandenen) Zahlungen
     *
     * @throws InvalidPaymentException wenn eine Zahlung nicht zur Rechnung passt
     * @throws AccountBookingException bei einem unzulässigen Konto
     */
    public function record(Invoice $invoice, array $inputs, bool $checkAmount = true): Collection
    {
        return DB::transaction(function () use ($invoice, $inputs, $checkAmount) {
            $invoice->load('costs', 'payments');
            $this->dropAutomaticIfReplaced($invoice, array_map(fn (PaymentInput $input) => $this->resolve($invoice, $input), $inputs));

            // Einzeln nacheinander: der Termin einer Zahlung hängt davon ab, welche Termine
            // die vorherigen schon bezahlt haben.
            $recorded = collect($inputs)->map(function (PaymentInput $input) use ($invoice) {
                $attributes = $this->resolve($invoice, $input);
                $payment = $this->findSame($invoice, $attributes, anyAccount: $input->account === null) ?? $invoice->payments()->create($attributes);
                $invoice->load('payments');

                return $payment;
            });

            $this->assertWithinDue($invoice, $checkAmount, $recorded->map(fn (InvoicePayment $payment) => InvoiceTerms::key($invoice, $payment->period_date))->all());

            return $recorded->values();
        });
    }

    /**
     * Ändert eine Zahlung (Datum, Betrag, Konto, Termin). Ohne Angabe bleibt sie bei
     * ihrem Termin – auch wenn er keine Kostenzeile mehr hat (Zahlung ohne Kategorie).
     *
     * @throws InvalidPaymentException|AccountBookingException
     */
    public function update(InvoicePayment $payment, PaymentInput $input, bool $checkAmount = true): InvoicePayment
    {
        return DB::transaction(function () use ($payment, $input, $checkAmount) {
            $invoice = $payment->invoice;
            $invoice->load('costs', 'payments');
            $currentTerm = $payment->period_date->toDateString();
            $attributes = $this->resolve($invoice, $input, $currentTerm);
            $key = InvoiceTerms::key($invoice, $attributes['period_date']);
            // Eine Zahlung ohne Kategorie, die bei ihrem Termin bleibt, hat keinen fälligen
            // Betrag, an dem sie gemessen werden könnte.
            $waits = $attributes['period_date'] === $currentTerm && ! InvoiceTerms::hasAllocation(InvoiceTerms::dueByTerm($invoice), $key);
            $payment->update($attributes);
            $this->assertWithinDue($invoice, $checkAmount, $waits ? [] : [$key]);

            return $payment->fresh();
        });
    }

    /**
     * Automatische Zahlung aus dem Buchungsdatum einer einmaligen Rechnung, solange sie
     * keine Zahlung hat – zunächst ohne Konto.
     */
    public function recordAutomatic(Invoice $invoice): ?InvoicePayment
    {
        $invoice->load('costs', 'payments');

        if ($invoice->periodicity !== Invoice::PERIODICITY_ONCE || $invoice->booking_date === null || $invoice->payments->isNotEmpty()) {
            return null;
        }

        $due = array_sum(InvoiceTerms::dueByTerm($invoice));

        if (abs($due) <= InvoiceTerms::EPSILON) {
            return null;
        }

        return $invoice->payments()->create([
            'period_date' => InvoiceTerms::termDateFor($invoice, $invoice->booking_date->toDateString()),
            'payment_date' => $invoice->booking_date->toDateString(),
            'amount' => round($due, InvoiceTerms::DECIMALS),
            // Das Konto setzt der Aufrufer danach (PaymentAccounts::assignToInvoice(): das
            // "Konto" der Rechnung bzw. das Defaultkonto) – wie früher bei der gebuchten
            // Kostenzeile; so prüft das Startdatum das richtige Konto.
            'account_id' => null,
        ]);
    }

    /**
     * @return array{period_date: string, payment_date: string, amount: float, account_id: ?int}
     */
    private function resolve(Invoice $invoice, PaymentInput $input, ?string $currentTerm = null): array
    {
        $periodDate = $input->periodDate ?? $currentTerm;
        $term = $periodDate !== null
            ? $this->existingTerm($invoice, $periodDate, $currentTerm)
            : InvoiceTerms::termDateFor($invoice, $input->date);

        if ($term === null) {
            throw new InvalidPaymentException(__('Die Rechnung hat noch keine Kostenzeile; eine Zahlung braucht einen Termin.'));
        }

        return [
            'period_date' => $term,
            'payment_date' => Carbon::parse($input->date)->toDateString(),
            'amount' => round($input->amount, InvoiceTerms::DECIMALS),
            'account_id' => $this->accountId($invoice, $input),
        ];
    }

    /**
     * Ein angegebenes Konto wird geprüft (PaymentAccounts::accountFor()); ohne Angabe das
     * Defaultkonto, sofern es eines gibt. Eine Zahlung hat immer einen Termin, also eine
     * Kostenzeile – und damit eine Zuordnung.
     */
    private function accountId(Invoice $invoice, PaymentInput $input): ?int
    {
        $costable = $this->costableOf($invoice);

        return $input->account === null
            ? $this->accounts->defaultFor($costable)?->id
            : $this->accounts->accountFor($costable, $input->account)?->id;
    }

    /**
     * Zuordnung der Rechnung, sonst die ihrer ersten Kostenzeile.
     */
    private function costableOf(Invoice $invoice): ?Model
    {
        return $invoice->costable ?? $invoice->costs->sortBy('id')->first()?->costable;
    }

    /**
     * Ein Termin mit Kostenzeilen – oder der bisherige Termin einer geänderten Zahlung.
     */
    private function existingTerm(Invoice $invoice, string $periodDate, ?string $currentTerm): string
    {
        $date = Carbon::parse($periodDate)->toDateString();

        if ($invoice->periodicity === Invoice::PERIODICITY_ONCE) {
            return InvoiceTerms::termDateFor($invoice, $date) ?? $date;
        }

        $exists = $invoice->costs->contains(fn ($cost) => $cost->period_date?->toDateString() === $date);

        if (! $exists && $date !== $currentTerm) {
            throw new InvalidPaymentException(__('Die Rechnung hat keinen Termin am :date.', ['date' => Carbon::parse($date)->format(self::DATE_FORMAT)]));
        }

        return $date;
    }

    /**
     * Dieselbe Zahlung (Termin, Datum, Betrag, Konto). Ohne angegebenes Konto zählt jede
     * solche Zahlung – eine frühere behält ihr Konto, wie früher eine gebuchte Zeile.
     *
     * @param  array{period_date: string, payment_date: string, amount: float, account_id: ?int}  $attributes
     */
    private function findSame(Invoice $invoice, array $attributes, bool $anyAccount): ?InvoicePayment
    {
        return $invoice->payments()
            ->whereDate('period_date', $attributes['period_date'])
            ->whereDate('payment_date', $attributes['payment_date'])
            ->where('amount', $attributes['amount'])
            ->when(! $anyAccount, fn ($query) => $query->where('account_id', $attributes['account_id']))
            ->first();
    }

    /**
     * Die automatische Zahlung einer einmaligen Rechnung (einzige Zahlung, am
     * Buchungsdatum, über den fälligen Betrag) weicht ausdrücklichen Zahlungen – außer
     * sie sind genau diese Zahlung.
     *
     * @param  list<array{period_date: string, payment_date: string, amount: float, account_id: ?int}>  $resolved
     */
    private function dropAutomaticIfReplaced(Invoice $invoice, array $resolved): void
    {
        $automatic = $this->automaticPayment($invoice);

        if ($automatic === null) {
            return;
        }

        $same = count($resolved) === 1
            && $resolved[0]['payment_date'] === $automatic->payment_date->toDateString()
            && abs($resolved[0]['amount'] - (float) $automatic->amount) <= InvoiceTerms::EPSILON;

        if (! $same) {
            $automatic->delete();
            $invoice->load('payments');
        }
    }

    private function automaticPayment(Invoice $invoice): ?InvoicePayment
    {
        if ($invoice->periodicity !== Invoice::PERIODICITY_ONCE || $invoice->booking_date === null || $invoice->payments->count() !== 1) {
            return null;
        }

        $payment = $invoice->payments->first();
        $due = array_sum(InvoiceTerms::dueByTerm($invoice));

        return $payment->payment_date->isSameDay($invoice->booking_date) && abs((float) $payment->amount - $due) <= InvoiceTerms::EPSILON
            ? $payment
            : null;
    }

    /**
     * Prüft nur die Termine, die diese Zahlungen betreffen: eine Zahlung ohne Kategorie
     * an einem anderen Termin (ohne Kostenzeile) soll keine weitere Zahlung blockieren.
     *
     * @param  list<string>  $keys  Termin-Schlüssel
     *
     * @throws InvalidPaymentException
     */
    private function assertWithinDue(Invoice $invoice, bool $checkAmount, array $keys): void
    {
        if (! $checkAmount) {
            return;
        }

        $invoice->load('payments');
        $due = InvoiceTerms::dueByTerm($invoice);
        $paidByTerm = array_intersect_key(InvoiceTerms::paidByTerm($invoice), array_flip($keys));

        foreach ($paidByTerm as $key => $paid) {
            if (InvoiceTerms::exceeds($due[$key] ?? 0.0, $paid)) {
                throw new InvalidPaymentException(__('Die Zahlungen (:paid €) übersteigen den fälligen Betrag (:due €).', [
                    'paid' => euro($paid), 'due' => euro($due[$key] ?? 0.0),
                ]));
            }
        }
    }
}
