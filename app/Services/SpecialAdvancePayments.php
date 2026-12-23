<?php

namespace App\Services;

use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\SpecialAdvancePayment;
use App\Services\Accounts\PaymentAccounts;
use Illuminate\Validation\Rule;

/**
 * Sondervorauszahlungen anlegen und ändern – eine Logik für Web und REST-API
 * (Seeder: SeedsBuchungen mit denselben Regeln für Betrag und Konto).
 *
 * - Der Betrag ist positiv: Eine Sondervorauszahlung ist immer ein Eingang. Eine
 *   Rückzahlung an den Mieter ist eine Forderung mit negativem Betrag.
 * - Das Abrechnungsintervall gehört zur Verwaltungsgruppe des Mietvertrags.
 * - Konto wie bei Forderungen: ohne Angabe das Defaultkonto (BooksOnAccount), bei einer
 *   Änderung ohne Angabe bleibt das bisherige.
 */
final class SpecialAdvancePayments
{
    /** Kleinster erlaubter Betrag (ein Cent). */
    public const MIN_AMOUNT = 0.01;

    /** Größter Betrag, den die Spalte decimal(10,2) aufnimmt. */
    public const MAX_AMOUNT = 99999999.99;

    public function __construct(private readonly PaymentAccounts $accounts) {}

    /**
     * Validierungsregeln für Anlegen und Ändern.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(ManagementGroup $managementGroup): array
    {
        return [
            'billing_interval_id' => ['required', 'integer', Rule::exists('billing_intervals', 'id')->where('management_group_id', $managementGroup->id)],
            'date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:'.self::MIN_AMOUNT, 'max:'.self::MAX_AMOUNT],
            'booking_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            ...PaymentAccounts::accountRules(),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated  nach rules() geprüfte Werte
     */
    public function create(Lease $lease, array $validated): SpecialAdvancePayment
    {
        $validated[SpecialAdvancePayment::FIELD_ACCOUNT] = $this->accounts->requestedId($lease, $validated[SpecialAdvancePayment::FIELD_ACCOUNT] ?? null);

        return SpecialAdvancePayment::create([...$validated, 'lease_id' => $lease->id]);
    }

    /**
     * @param  array<string, mixed>  $validated  nach rules() geprüfte Werte
     */
    public function update(SpecialAdvancePayment $payment, array $validated): SpecialAdvancePayment
    {
        $validated[SpecialAdvancePayment::FIELD_ACCOUNT] = $this->accounts->requestedId($payment->lease, $validated[SpecialAdvancePayment::FIELD_ACCOUNT] ?? null)
            ?? $payment->account_id;

        $payment->update($validated);

        return $payment;
    }
}
