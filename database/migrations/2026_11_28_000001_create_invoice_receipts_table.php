<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Eine Rechnung kann mehrere Belege haben (z. B. Rechnung und Korrektur bzw.
 * Gutschrift): eigene Tabelle invoice_receipts statt der Spalten file_path und
 * file_original_name an der Rechnung. Vorhandene Belege werden übernommen; beim
 * Zurückrollen bleibt je Rechnung nur der erste Beleg an der Rechnung.
 */
return new class extends Migration
{
    private const TABLE = 'invoice_receipts';

    private const INVOICES = 'invoices';

    /** Zeilen je Schreibvorgang beim Übernehmen. */
    private const CHUNK = 500;

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('file_path');
            $table->string('original_name')->nullable();
            $table->timestamps();
        });

        $this->moveColumnsToTable();

        Schema::table(self::INVOICES, fn (Blueprint $table) => $table->dropColumn(['file_path', 'file_original_name']));
    }

    public function down(): void
    {
        Schema::table(self::INVOICES, function (Blueprint $table) {
            $table->string('file_path')->nullable();
            $table->string('file_original_name')->nullable();
        });

        $this->moveFirstReceiptToColumns();

        Schema::dropIfExists(self::TABLE);
    }

    private function moveColumnsToTable(): void
    {
        DB::table(self::INVOICES)->whereNotNull('file_path')->orderBy('id')
            ->select(['id', 'file_path', 'file_original_name', 'updated_at'])
            ->chunk(self::CHUNK, function ($invoices) {
                DB::table(self::TABLE)->insert($invoices->map(fn ($invoice) => [
                    'invoice_id' => $invoice->id,
                    'file_path' => $invoice->file_path,
                    'original_name' => $invoice->file_original_name,
                    'created_at' => $invoice->updated_at,
                    'updated_at' => $invoice->updated_at,
                ])->all());
            });
    }

    private function moveFirstReceiptToColumns(): void
    {
        $first = DB::table(self::TABLE)->selectRaw('MIN(id) as id')->groupBy('invoice_id')->pluck('id');

        DB::table(self::TABLE)->whereIn('id', $first)->orderBy('id')->each(function ($receipt) {
            DB::table(self::INVOICES)->where('id', $receipt->invoice_id)->update([
                'file_path' => $receipt->file_path,
                'file_original_name' => $receipt->original_name,
            ]);
        });
    }
};
