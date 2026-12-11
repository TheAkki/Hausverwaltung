<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Konto einer Forderung (Konzept.md "### Kontosystem"): Eine gebuchte Forderung zählt an
 * ihrem Buchungsdatum im Kontostand dieses Kontos. Wird das Konto gelöscht, bleibt die
 * Forderung ohne Konto erhalten (wie die Zahlungen einer Rechnung).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settlement_claims', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('billing_interval_id')->constrained()->nullOnDelete();
            $table->index(['account_id', 'booking_date']);
        });
    }

    public function down(): void
    {
        Schema::table('settlement_claims', function (Blueprint $table) {
            $table->dropIndex(['account_id', 'booking_date']);
            $table->dropConstrainedForeignId('account_id');
        });
    }
};
