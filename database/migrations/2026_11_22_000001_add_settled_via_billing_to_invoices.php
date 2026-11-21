<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Wird über die Betriebskostenabrechnung verrechnet": eine solche Rechnung wird nicht
 * direkt beglichen und gilt deshalb nie als offen (bleibt aber buchbar). Vorhandene
 * Rechnungen an einem Mietvertrag bekommen den Schalter wie neue (Invoice::
 * settlesViaBillingByDefault()).
 */
return new class extends Migration
{
    private const LEASE_MORPH = 'lease';

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('settled_via_billing')->default(false)->after('disable_amount_cap');
        });

        DB::table('invoices')->where('costable_type', self::LEASE_MORPH)->update(['settled_via_billing' => true]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('settled_via_billing');
        });
    }
};
