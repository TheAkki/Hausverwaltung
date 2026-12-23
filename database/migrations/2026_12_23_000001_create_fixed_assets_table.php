<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anlagegüter (Konzept.md "#### Abschreibungen (AfA)"): Gegenstände und Gebäude einer
 * Verwaltungsgruppe, die über ihre Nutzungsdauer (Jahre) oder einen AfA-Satz (Prozent)
 * abgeschrieben werden. Optional gehören sie zu einer Verwaltungseinheit und einer
 * Rechnung (Beleg); wird diese gelöscht, bleibt das Anlagegut ohne sie erhalten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('management_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('management_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->string('description');
            $table->date('acquisition_date');
            $table->decimal('acquisition_cost', 12, 2);
            $table->unsignedSmallInteger('useful_life_years')->nullable();
            $table->decimal('depreciation_rate', 5, 2)->nullable();
            $table->date('disposal_date')->nullable();
            $table->string('disposal_type')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            // SQLite indiziert Fremdschlüssel nicht selbst (siehe add_foreign_key_indexes).
            $table->index(['management_group_id', 'acquisition_date']);
            $table->index('management_unit_id');
            $table->index('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_assets');
    }
};
