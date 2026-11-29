<?php

namespace App\Services\Accounts;

use App\Models\Account;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Feinübersicht eines Kontos (Konzept.md "##### Feinübersicht"): Stand zu Beginn,
 * jede Buchung des Zeitraums mit dem Stand danach und der Stand am Ende. Gemeinsam für
 * die Webseite und die API.
 */
class AccountStatement
{
    /** Zeitraum der Feinübersicht als Anfrage-Parameter. */
    public const RANGE_RULES = ['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']];

    public function __construct(
        private readonly AccountLedger $ledger,
        private readonly AccountLedgerLabels $labels,
    ) {}

    /**
     * Zeitraum aus "from"/"to" (Y-m-d), Standard ist das laufende Jahr.
     *
     * @param  array{from?: ?string, to?: ?string}  $range  bereits als Datum validiert
     * @return array{0: string, 1: string}
     *
     * @throws ValidationException wenn das Ende vor dem Anfang liegt
     */
    public static function range(array $range): array
    {
        $from = Carbon::parse($range['from'] ?? now()->startOfYear())->toDateString();
        $to = Carbon::parse($range['to'] ?? now()->endOfYear())->toDateString();

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => __('Das Enddatum darf nicht vor dem Startdatum liegen.')]);
        }

        return [$from, $to];
    }

    /**
     * @return array{from: string, to: string, opening: float, entries: list<array<string, mixed>>, closing: float, labels: array<string, array{label: string, detail: ?string, url: ?string, edits: bool}>}
     */
    public function for(Account $account, string $from, string $to): array
    {
        $accountLedger = $this->ledger->forAccounts(collect([$account]))[$account->id];
        $entries = AccountLedger::between($accountLedger, $from, $to);
        $opening = AccountLedger::balanceBefore($accountLedger, $from);

        return [
            'from' => $from,
            'to' => $to,
            'opening' => $opening,
            'entries' => $entries,
            'closing' => $entries === [] ? $opening : end($entries)['balance'],
            'labels' => $this->labels->for($entries, $account),
        ];
    }
}
