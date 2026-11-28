<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Serien (Konzept.md "#### Serie"): eine wiederkehrende Ausgabe, deren Termine von
 * eigenen, echten Rechnungen erfüllt werden; nicht erfüllte Termine werden als offene
 * Kostenzeilen (Prognose) geführt.
 *
 * - invoice_series: die Serie selbst (keine Rechnung – kein Beleg, keine Buchung),
 * - invoice_series_allocations: ihre Aufteilung auf Kostenkategorien (Betrag je
 *   Kategorie; die Summe ist der Startwert der Prognose),
 * - invoices.invoice_series_id: "gehört zu Serie" einer einmaligen Rechnung; beim
 *   Löschen der Serie bleibt die Rechnung erhalten,
 * - costs.invoice_series_id: Prognosezeile einer Serie; entfällt mit der Serie.
 */
return new class extends Migration
{
    private const SERIES = 'invoice_series';

    private const ALLOCATIONS = 'invoice_series_allocations';

    private const COLUMN = 'invoice_series_id';

    public function up(): void
    {
        Schema::create(self::SERIES, function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_issuer_id')->constrained()->cascadeOnDelete();
            // Index ausdrücklich: SQLite indiziert Fremdschlüssel nicht (Suche nach leeren
            // Kundenaccounts, Rechnungen bzw. Prognosezeilen einer Serie).
            $table->foreignId('invoice_issuer_account_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->morphs('costable');
            $table->text('description')->nullable();
            $table->string('periodicity');
            $table->date('recurrence_start');
            $table->date('recurrence_end')->nullable();
            $table->timestamps();
        });

        Schema::create(self::ALLOCATIONS, function (Blueprint $table) {
            $table->id();
            $table->foreignId(self::COLUMN)->constrained()->cascadeOnDelete();
            $table->foreignId('cost_category_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
            $table->unique([self::COLUMN, 'cost_category_id'], 'invoice_series_allocations_category_unique');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId(self::COLUMN)->nullable()->index()->constrained()->nullOnDelete();
        });

        Schema::table('costs', function (Blueprint $table) {
            $table->foreignId(self::COLUMN)->nullable()->index()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('costs', fn (Blueprint $table) => $table->dropConstrainedForeignId(self::COLUMN));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropConstrainedForeignId(self::COLUMN));
        Schema::dropIfExists(self::ALLOCATIONS);
        Schema::dropIfExists(self::SERIES);
    }
};
