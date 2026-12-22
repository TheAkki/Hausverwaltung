<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kontoarten und Kredite (Konzept.md "### Kontosystem"):
 *
 * - Jedes Konto hat eine Art: Bankkonto (Standard, auch für alle vorhandenen Konten),
 *   Kredit oder Einlage.
 * - Eine Kategorie kann als Tilgung markiert sein; die mitgelieferte Kategorie "Tilgung"
 *   ist es.
 * - Eine Rechnung kann ein Darlehenskonto (ein Konto der Art Kredit) haben: Der
 *   Tilgungsanteil ihrer Zahlungen wird dort gutgeschrieben. Wird das Konto gelöscht,
 *   bleibt die Rechnung ohne Darlehenskonto erhalten.
 * - Externe Sondertilgungen (z. B. ein Tilgungszuschuss) werden einem Kreditkonto
 *   gutgeschrieben, ohne dass ein anderes Konto belastet wird.
 */
return new class extends Migration
{
    /** Name der mitgelieferten Tilgungskategorie (CostCategorySeeder). */
    private const REPAYMENT_CATEGORY = 'Tilgung';

    private const LOAN_ACCOUNT_INDEX = 'invoices_loan_account_id_index';

    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('type')->default('bank')->after('name');
        });

        Schema::table('cost_categories', function (Blueprint $table) {
            $table->boolean('is_loan_repayment')->default(false)->after('is_tax_relevant');
        });

        DB::table('cost_categories')
            ->whereNull('user_group_id')
            ->where('name', self::REPAYMENT_CATEGORY)
            ->update(['is_loan_repayment' => true]);

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('loan_account_id')->nullable()->after('invoice_issuer_account_id')->constrained('accounts')->nullOnDelete();
            // SQLite indiziert Fremdschlüssel nicht selbst (siehe add_foreign_key_indexes).
            $table->index('loan_account_id', self::LOAN_ACCOUNT_INDEX);
        });

        Schema::create('account_external_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->date('repayment_date');
            $table->decimal('amount', 10, 2);
            $table->text('comment')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_original_name')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'repayment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_external_repayments');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(self::LOAN_ACCOUNT_INDEX);
            $table->dropConstrainedForeignId('loan_account_id');
        });

        Schema::table('cost_categories', function (Blueprint $table) {
            $table->dropColumn('is_loan_repayment');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
