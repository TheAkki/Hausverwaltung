<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index für die Suche nach leeren Kundenaccounts (Gruppen-Administration): SQLite legt
 * für Fremdschlüssel keinen Index an, ohne ihn liest jede Prüfung alle Rechnungen.
 * MySQL hat ihn über den Fremdschlüssel schon – dann wird nichts angelegt.
 */
return new class extends Migration
{
    private const TABLE = 'invoices';

    private const COLUMN = 'invoice_issuer_account_id';

    private const INDEX = 'invoices_invoice_issuer_account_id_index';

    public function up(): void
    {
        if (Schema::hasIndex(self::TABLE, [self::COLUMN])) {
            return;
        }

        Schema::table(self::TABLE, fn (Blueprint $table) => $table->index(self::COLUMN, self::INDEX));
    }

    public function down(): void
    {
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
