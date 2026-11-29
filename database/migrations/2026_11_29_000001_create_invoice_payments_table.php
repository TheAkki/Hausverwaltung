<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zahlung und Zuordnung getrennt (Konzept.md "#### Zahlungen"): Zahlungen einer Rechnung
 * (Datum, Betrag, Konto, Termin) stehen in invoice_payments; Kostenzeilen verlieren ihr
 * Buchungsdatum und ihre Konten (account_cost).
 *
 * Übernahme ohne Verlust: Jede gebuchte Kostenzeile wird zu Zahlungen ihres Termins am
 * Buchungsdatum – je Konto mit dessen Betrag, ohne Konto über den Betrag der Zeile.
 * Gleiche Zahlungen (Rechnung, Termin, Datum, Konto) werden zusammengefasst. Bei einer
 * einmaligen Rechnung ist der Termin das früheste Periodendatum ihrer Zeilen.
 *
 * Zurückrollen: Eine Zeile gilt als gebucht, wenn ihr Termin vollständig bezahlt ist –
 * am spätesten Zahlungsdatum, auf dem Konto der Zahlungen, wenn es genau eines ist.
 */
return new class extends Migration
{
    private const TABLE = 'invoice_payments';

    private const ONCE = 'once';

    private const CHUNK = 500;

    /** Rundungstoleranz für Eurobeträge. */
    private const EPSILON = 0.005;

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->date('period_date');
            $table->date('payment_date');
            $table->decimal('amount', 10, 2);
            // Ein gelöschtes Konto lässt die Zahlung bestehen (wie früher die gebuchte Kostenzeile).
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['invoice_id', 'period_date']);
            $table->index(['account_id', 'payment_date']);
        });

        $this->movePayments();

        Schema::dropIfExists('account_cost');
        Schema::table('costs', fn (Blueprint $table) => $table->dropColumn('booking_date'));
    }

    public function down(): void
    {
        Schema::table('costs', fn (Blueprint $table) => $table->date('booking_date')->nullable());
        Schema::create('account_cost', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cost_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->timestamps();
        });

        $this->restoreBookings();

        Schema::dropIfExists(self::TABLE);
    }

    private function movePayments(): void
    {
        $onceAnchors = DB::table('costs')->join('invoices', 'invoices.id', '=', 'costs.invoice_id')
            ->where('invoices.periodicity', self::ONCE)
            ->groupBy('costs.invoice_id')
            ->selectRaw('costs.invoice_id, min(costs.period_date) as anchor')
            ->pluck('anchor', 'invoice_id');
        $accounts = DB::table('account_cost')->get(['cost_id', 'account_id', 'amount'])->groupBy('cost_id');
        $payments = [];

        DB::table('costs')->whereNotNull('booking_date')->whereNotNull('invoice_id')->orderBy('id')
            ->chunk(self::CHUNK, function ($costs) use ($onceAnchors, $accounts, &$payments) {
                foreach ($costs as $cost) {
                    $term = substr((string) ($onceAnchors[$cost->invoice_id] ?? $cost->period_date), 0, 10);
                    $date = substr((string) $cost->booking_date, 0, 10);
                    $assigned = 0.0;

                    foreach ($accounts[$cost->id] ?? [] as $row) {
                        $this->add($payments, $cost->invoice_id, $term, $date, $row->account_id, (float) $row->amount);
                        $assigned += (float) $row->amount;
                    }

                    $this->add($payments, $cost->invoice_id, $term, $date, null, (float) $cost->amount - $assigned);
                }
            });

        $now = now();
        $rows = array_values(array_filter(array_map(fn (array $payment) => [...$payment, 'amount' => round($payment['amount'], 2), 'created_at' => $now, 'updated_at' => $now], $payments),
            fn (array $payment) => abs($payment['amount']) > self::EPSILON));

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table(self::TABLE)->insert($chunk);
        }
    }

    /**
     * @param  array<string, array{invoice_id: int, period_date: string, payment_date: string, account_id: ?int, amount: float}>  $payments
     */
    private function add(array &$payments, int $invoiceId, string $term, string $date, ?int $accountId, float $amount): void
    {
        $key = implode('|', [$invoiceId, $term, $date, $accountId ?? '']);
        $payments[$key] ??= ['invoice_id' => $invoiceId, 'period_date' => $term, 'payment_date' => $date, 'account_id' => $accountId, 'amount' => 0.0];
        $payments[$key]['amount'] += $amount;
    }

    private function restoreBookings(): void
    {
        $invoices = DB::table('invoices')->pluck('periodicity', 'id');

        foreach (DB::table(self::TABLE)->get()->groupBy('invoice_id') as $invoiceId => $payments) {
            $once = ($invoices[$invoiceId] ?? self::ONCE) === self::ONCE;
            $costs = DB::table('costs')->where('invoice_id', $invoiceId)->get();
            $terms = $once ? ['' => $costs] : $costs->groupBy(fn ($cost) => substr((string) $cost->period_date, 0, 10))->all();

            foreach ($terms as $term => $rows) {
                $termPayments = $once ? $payments : $payments->filter(fn ($payment) => substr((string) $payment->period_date, 0, 10) === $term);
                $due = (float) collect($rows)->sum('amount');

                if ($termPayments->isEmpty() || abs($due - (float) $termPayments->sum('amount')) > self::EPSILON) {
                    continue;
                }

                $this->markBooked(collect($rows), substr((string) $termPayments->max('payment_date'), 0, 10), $termPayments->pluck('account_id')->unique()->values());
            }
        }
    }

    private function markBooked($rows, string $date, $accountIds): void
    {
        $now = now();

        foreach ($rows as $cost) {
            DB::table('costs')->where('id', $cost->id)->update(['booking_date' => $date]);

            if ($accountIds->count() === 1 && $accountIds->first() !== null) {
                DB::table('account_cost')->insert([
                    'account_id' => $accountIds->first(), 'cost_id' => $cost->id, 'amount' => $cost->amount, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
};
