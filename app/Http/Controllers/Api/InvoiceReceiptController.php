<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceReceipt;
use App\Services\InvoiceReceipts;
use App\Support\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST-API für Belege einer Rechnung: hinzufügen, herunterladen und entfernen –
 * dieselbe Logik wie Web und Seeder (InvoiceReceipts). Eine Rechnung kann beliebig
 * viele Belege haben.
 */
class InvoiceReceiptController extends Controller
{
    public function __construct(private readonly InvoiceReceipts $receipts) {}

    /**
     * Fügt einen weiteren Beleg hinzu – eigener POST-Endpunkt, da PHP
     * multipart/form-data bei PUT nicht auswertet.
     */
    public function store(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('update', $invoice);

        $file = $request->validate(InvoiceReceipts::singleRules())[InvoiceReceipts::FIELD_FILE];

        return response()->json($this->receipts->attach($invoice, $file, $file->getClientOriginalName()), 201);
    }

    public function show(InvoiceReceipt $invoiceReceipt): StreamedResponse
    {
        $this->authorize('view', $invoiceReceipt->invoice);

        return FileStorage::response($invoiceReceipt->file_path, $invoiceReceipt->original_name);
    }

    public function destroy(InvoiceReceipt $invoiceReceipt): JsonResponse
    {
        $this->authorize('update', $invoiceReceipt->invoice);

        $this->receipts->remove($invoiceReceipt);

        return response()->json(status: 204);
    }
}
