<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kontensystem (Konzept.md "#### Buchungen"): Startsaldo und Startdatum eines Kontos
 * bilden seine Initialbuchung; Saldenbuchungen legen den Kontostand zu Beginn oder Ende
 * eines Tages fest.
 *
 * Vorhandene Konten bekommen als Startdatum den frühesten Tag, an dem auf ihnen gebucht
 * wurde (Buchungsdatum einer Ausgabe oder Mietzahlung, Datum einer Umbuchung), sonst den
 * Tag ihrer Anlage – so liegt keine vorhandene Buchung vor der Initialbuchung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->date('start_date')->nullable()->after('initial_balance');
        });

        Schema::create('account_balance_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->date('booking_date');
            $table->string('position', 8);
            $table->decimal('balance', 10, 2);
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['account_id', 'booking_date', 'position'], 'account_balance_bookings_unique');
        });

        foreach (DB::table('accounts')->get(['id', 'created_at']) as $account) {
            DB::table('accounts')->where('id', $account->id)->update([
                'start_date' => $this->earliestBookingDate($account->id)
                    ?? substr((string) ($account->created_at ?? now()->toDateString()), 0, 10),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_balance_bookings');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('start_date');
        });
    }

    private function earliestBookingDate(int $accountId): ?string
    {
        $dates = array_filter([
            // Seit create_invoice_payments_table gibt es account_cost nicht mehr (erneuter Lauf).
            Schema::hasTable('account_cost') ? DB::table('account_cost')->join('costs', 'costs.id', '=', 'account_cost.cost_id')
                ->where('account_cost.account_id', $accountId)->min('costs.booking_date') : null,
            DB::table('account_rent_payment')->join('rent_payments', 'rent_payments.id', '=', 'account_rent_payment.rent_payment_id')
                ->where('account_rent_payment.account_id', $accountId)->min('rent_payments.booking_date'),
            DB::table('account_transfers')
                ->where(fn ($q) => $q->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId))
                ->min('transfer_date'),
        ]);

        return $dates === [] ? null : substr((string) min($dates), 0, 10);
    }
};
