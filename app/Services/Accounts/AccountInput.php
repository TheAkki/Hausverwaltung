<?php

namespace App\Services\Accounts;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\ManagementGroup;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gemeinsame Validierung und Übernahme der Eingaben für Konten, Umbuchungen und
 * Saldenbuchungen – für Weboberfläche und REST-API gleich.
 */
final class AccountInput
{
    /** Größter Betrag, den die Spalten (decimal 10,2) aufnehmen. */
    public const MAX_AMOUNT = 99999999.99;

    /** Kleinster Umbuchungsbetrag: Umbuchungen sind immer positiv. */
    public const MIN_TRANSFER_AMOUNT = 0.01;

    public const MAX_NAME_LENGTH = 255;

    public const MAX_COMMENT_LENGTH = 2000;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function accountRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::MAX_NAME_LENGTH],
            Account::FIELD_TYPE => ['sometimes', 'required', Rule::in(Account::TYPES)],
            'description' => ['nullable', 'string', 'max:'.self::MAX_COMMENT_LENGTH],
            'initial_balance' => ['nullable', 'numeric', 'between:'.-self::MAX_AMOUNT.','.self::MAX_AMOUNT],
            Account::FIELD_START_DATE => ['required', 'date'],
            'is_default' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Ohne Angabe der Kontoart bleibt sie unverändert (neu: Bankkonto).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function accountAttributes(Request $request, array $validated): array
    {
        return [
            ...(array_key_exists(Account::FIELD_TYPE, $validated) ? [Account::FIELD_TYPE => $validated[Account::FIELD_TYPE]] : []),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'initial_balance' => $validated['initial_balance'] ?? 0,
            Account::FIELD_START_DATE => $validated[Account::FIELD_START_DATE],
            'is_default' => $request->boolean('is_default'),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function transferRules(): array
    {
        return [
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required', 'integer', 'different:from_account_id'],
            'amount' => ['required', 'numeric', 'min:'.self::MIN_TRANSFER_AMOUNT, 'max:'.self::MAX_AMOUNT],
            'transfer_date' => ['required', 'date'],
            'comment' => ['nullable', 'string', 'max:'.self::MAX_COMMENT_LENGTH],
        ];
    }

    /**
     * Beide Konten einer Umbuchung gehören zur Verwaltungsgruppe (Konzept.md: "Alle Konten
     * zwischen denen gebucht wird müssen sich in der selben Gruppe befinden").
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws ValidationException
     */
    public static function assertTransferAccountsIn(ManagementGroup $managementGroup, array $validated): void
    {
        $accountIds = $managementGroup->accounts()->pluck('id');

        if (! $accountIds->contains((int) $validated['from_account_id']) || ! $accountIds->contains((int) $validated['to_account_id'])) {
            throw ValidationException::withMessages([
                'to_account_id' => __('Beide Konten müssen zur selben Verwaltungsgruppe gehören.'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function transferAttributes(array $validated): array
    {
        return [
            'from_account_id' => (int) $validated['from_account_id'],
            'to_account_id' => (int) $validated['to_account_id'],
            'amount' => $validated['amount'],
            'transfer_date' => $validated['transfer_date'],
            'comment' => $validated['comment'] ?? null,
        ];
    }

    /**
     * Externe Sondertilgung: positiver Betrag (LoanAccounts prüft zusätzlich Kontoart und
     * Startdatum).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function externalRepaymentRules(): array
    {
        return [
            'repayment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:'.self::MIN_TRANSFER_AMOUNT, 'max:'.self::MAX_AMOUNT],
            'comment' => ['nullable', 'string', 'max:'.self::MAX_COMMENT_LENGTH],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function externalRepaymentAttributes(array $validated): array
    {
        return [
            'repayment_date' => $validated['repayment_date'],
            'amount' => $validated['amount'],
            'comment' => $validated['comment'] ?? null,
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function balanceBookingRules(): array
    {
        return [
            'booking_date' => ['required', 'date'],
            'position' => ['required', Rule::in(AccountBalanceBooking::POSITIONS)],
            'balance' => ['required', 'numeric', 'between:'.-self::MAX_AMOUNT.','.self::MAX_AMOUNT],
            'comment' => ['nullable', 'string', 'max:'.self::MAX_COMMENT_LENGTH],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function balanceBookingAttributes(array $validated): array
    {
        return [
            'booking_date' => $validated['booking_date'],
            'position' => $validated['position'],
            'balance' => $validated['balance'],
            'comment' => $validated['comment'] ?? null,
        ];
    }

    /**
     * Konto der Verwaltungsgruppe für eine Saldenbuchung.
     *
     * @throws ValidationException
     */
    public static function accountOf(ManagementGroup $managementGroup, mixed $accountId): Account
    {
        $account = $managementGroup->accounts()->whereKey((int) $accountId)->first();

        if ($account === null) {
            throw ValidationException::withMessages([
                'account_id' => __('Das Konto gehört nicht zur Verwaltungsgruppe „:management_group“.', [
                    'management_group' => $managementGroup->description,
                ]),
            ]);
        }

        return $account;
    }

    /**
     * Nur ein Konto ist Defaultkonto der Verwaltungsgruppe.
     */
    public static function resetDefaultIfRequested(Request $request, ManagementGroup $managementGroup, ?Account $except = null): void
    {
        if ($request->boolean('is_default')) {
            $managementGroup->accounts()->when($except, fn ($q) => $q->whereKeyNot($except->id))->update(['is_default' => false]);
        }
    }
}
