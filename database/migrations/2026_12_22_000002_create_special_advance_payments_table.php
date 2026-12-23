<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sondervorauszahlungen (Konzept.md "##### Sondervorauszahlung"): eine zusätzliche
 * Betriebskostenvorauszahlung des Mieters für ein Abrechnungsintervall, neben den
 * monatlichen Vorauszahlungen der Mietintervalle. Sie steht auf derselben Ebene wie eine
 * Forderung (am Mietvertrag), hat wie diese ein Konto und einen Beleg und mindert mit
 * Buchungsdatum den Saldo der Betriebskostenabrechnung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('special_advance_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->constrained()->cascadeOnDelete();
            $table->foreignId('billing_interval_id')->constrained()->cascadeOnDelete();
            // Wird das Konto gelöscht, bleibt die Sondervorauszahlung ohne Konto erhalten
            // (wie Forderungen und die Zahlungen einer Rechnung).
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 10, 2);
            $table->date('date');
            $table->date('booking_date')->nullable();
            $table->text('notes')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_original_name')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'booking_date']);
            $table->index(['lease_id', 'billing_interval_id']);
            $table->index('billing_interval_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_advance_payments');
    }
};
