<?php

namespace App\Http\Controllers;

use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Models\InvoiceReceipt;
use App\Models\LeaseDocument;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Models\TenantDocument;
use App\Support\FileStorage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Liefert hochgeladene Dateien aus – nur an Benutzer, die den zugehörigen Datensatz
 * sehen dürfen. Die Dateien selbst liegen auf einer nicht öffentlichen Disk
 * (FileStorage); es gibt keinen Weg an dieser Prüfung vorbei.
 */
class FileDownloadController extends Controller
{
    /** Query-Parameter: Datei im Browser anzeigen statt herunterladen. */
    public const INLINE = 'inline';

    public function invoiceReceipt(Request $request, InvoiceReceipt $invoiceReceipt): StreamedResponse
    {
        $this->authorize('view', $invoiceReceipt->invoice);

        return FileStorage::response($invoiceReceipt->file_path, $invoiceReceipt->original_name, $request->boolean(self::INLINE));
    }

    public function leaseDocument(Request $request, LeaseDocument $leaseDocument): StreamedResponse
    {
        $this->authorize('view', $leaseDocument->lease);

        return FileStorage::response($leaseDocument->file_path, $leaseDocument->original_name, $request->boolean(self::INLINE));
    }

    public function tenantDocument(Request $request, TenantDocument $tenantDocument): StreamedResponse
    {
        $this->authorize('view', $tenantDocument->tenant);

        return FileStorage::response($tenantDocument->file_path, $tenantDocument->original_name, $request->boolean(self::INLINE));
    }

    public function billingTemplateImage(BillingTemplate $billingTemplate): StreamedResponse
    {
        $this->authorize('view', $billingTemplate);

        return FileStorage::response($billingTemplate->header_image_path, basename((string) $billingTemplate->header_image_path), inline: true);
    }

    public function billingTemplateFooterImage(BillingTemplate $billingTemplate): StreamedResponse
    {
        $this->authorize('view', $billingTemplate);

        return FileStorage::response($billingTemplate->footer_image_path, basename((string) $billingTemplate->footer_image_path), inline: true);
    }

    public function billingTemplateExtraImage(BillingTemplateImage $billingTemplateImage): StreamedResponse
    {
        $this->authorize('view', $billingTemplateImage->billingTemplate);

        return FileStorage::response($billingTemplateImage->file_path, $billingTemplateImage->original_name, inline: true);
    }

    public function settlementClaim(Request $request, SettlementClaim $settlementClaim): StreamedResponse
    {
        $this->authorize('view', $settlementClaim);

        return FileStorage::response($settlementClaim->file_path, $settlementClaim->file_original_name, $request->boolean(self::INLINE));
    }

    public function specialAdvancePayment(Request $request, SpecialAdvancePayment $specialAdvancePayment): StreamedResponse
    {
        $this->authorize('view', $specialAdvancePayment);

        return FileStorage::response($specialAdvancePayment->file_path, $specialAdvancePayment->file_original_name, $request->boolean(self::INLINE));
    }

    public function accountTransfer(Request $request, AccountTransfer $accountTransfer): StreamedResponse
    {
        $this->authorize('view', $accountTransfer);

        return FileStorage::response($accountTransfer->file_path, $accountTransfer->file_original_name, $request->boolean(self::INLINE));
    }

    public function externalRepayment(Request $request, AccountExternalRepayment $externalRepayment): StreamedResponse
    {
        $this->authorize('view', $externalRepayment);

        return FileStorage::response($externalRepayment->file_path, $externalRepayment->file_original_name, $request->boolean(self::INLINE));
    }
}
