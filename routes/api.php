<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\ApiTokenController;
use App\Http\Controllers\Api\AuthTokenController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BackupRunController;
use App\Http\Controllers\Api\BillingIntervalController;
use App\Http\Controllers\Api\BillingTemplateController;
use App\Http\Controllers\Api\BillingTemplateImageController;
use App\Http\Controllers\Api\CostCategoryController;
use App\Http\Controllers\Api\CostController;
use App\Http\Controllers\Api\CurrentUserController;
use App\Http\Controllers\Api\FixedAssetController;
use App\Http\Controllers\Api\GroupAdministrationController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\GroupMembershipController;
use App\Http\Controllers\Api\InvoiceBookingController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceIssuerAccountController;
use App\Http\Controllers\Api\InvoiceIssuerController;
use App\Http\Controllers\Api\InvoicePaymentController;
use App\Http\Controllers\Api\InvoiceReceiptController;
use App\Http\Controllers\Api\InvoiceSeriesController;
use App\Http\Controllers\Api\LandlordController;
use App\Http\Controllers\Api\LeaseController;
use App\Http\Controllers\Api\LeaseDocumentController;
use App\Http\Controllers\Api\LeaseIntervalController;
use App\Http\Controllers\Api\MaintenanceContractController;
use App\Http\Controllers\Api\ManagementGroupController;
use App\Http\Controllers\Api\ManagementUnitController;
use App\Http\Controllers\Api\MissingDocumentController;
use App\Http\Controllers\Api\OpenBookingController;
use App\Http\Controllers\Api\RecordReceiptController;
use App\Http\Controllers\Api\RentalUnitController;
use App\Http\Controllers\Api\RentPaymentBookingController;
use App\Http\Controllers\Api\RentPaymentController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SettlementClaimController;
use App\Http\Controllers\Api\SpecialAdvancePaymentController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\TenantDocumentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VersionController;
use App\Http\Middleware\EnsureTokenAbility;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

/*
 * Alle Routennamen tragen das Präfix "api." – ohne dieses würden gleichnamige
 * apiResource()-Routen (z. B. "tenants.show") die gleichnamigen Web-Routen aus
 * routes/web.php überschreiben, sodass route()-Aufrufe in den Web-Controllern
 * (z. B. redirect()->route('tenants.show', $tenant)) auf den JSON-API-Endpunkt
 * statt auf die HTML-Seite verweisen würden.
 */
Route::name('api.')->group(function () {
    Route::post('/login', [AuthTokenController::class, 'store'])->name('login');

    Route::middleware(['auth:sanctum', EnsureTokenAbility::class])->group(function () {
        Route::post('/logout', [AuthTokenController::class, 'destroy'])->name('logout');
        Route::get('/version', VersionController::class)->name('version');
        Route::get('/user', CurrentUserController::class)->name('user');

        Route::apiResource('tenants', TenantController::class);
        Route::apiResource('leases', LeaseController::class);
        Route::apiResource('rental-units', RentalUnitController::class)->parameters(['rental-units' => 'rentalUnit']);
        Route::apiResource('management-groups', ManagementGroupController::class)->parameters(['management-groups' => 'managementGroup']);
        Route::apiResource('management-units', ManagementUnitController::class)->parameters(['management-units' => 'managementUnit']);
        Route::apiResource('invoices', InvoiceController::class);
        Route::post('/invoices/{invoice}/receipts', [InvoiceReceiptController::class, 'store'])->name('invoices.receipts.store');
        Route::get('/invoice-receipts/{invoiceReceipt}', [InvoiceReceiptController::class, 'show'])->name('invoice-receipts.show');
        Route::delete('/invoice-receipts/{invoiceReceipt}', [InvoiceReceiptController::class, 'destroy'])->name('invoice-receipts.destroy');
        Route::post('/invoices/{invoice}/bookings', [InvoiceBookingController::class, 'store'])->name('invoices.bookings.store');
        Route::get('/invoices/{invoice}/payments', [InvoicePaymentController::class, 'index'])->name('invoices.payments.index');
        Route::post('/invoices/{invoice}/payments', [InvoicePaymentController::class, 'store'])->name('invoices.payments.store');
        Route::put('/invoice-payments/{invoicePayment}', [InvoicePaymentController::class, 'update'])->name('invoice-payments.update');
        Route::delete('/invoice-payments/{invoicePayment}', [InvoicePaymentController::class, 'destroy'])->name('invoice-payments.destroy');
        Route::post('/invoices/{invoice}/series', [InvoiceController::class, 'extendSeries'])->name('invoices.series.store');
        Route::put('/invoices/{invoice}/tags', [TagController::class, 'updateInvoice'])->name('invoices.tags.update');
        Route::apiResource('invoice-series', InvoiceSeriesController::class)->parameters(['invoice-series' => 'invoiceSeries']);

        Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
        Route::get('/tags/{tag}', [TagController::class, 'show'])->name('tags.show');
        Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->name('tags.destroy');
        Route::get('/tags/{tag}/invoices', [TagController::class, 'invoices'])->name('tags.invoices');
        Route::get('/tags/{tag}/settlement-claims', [TagController::class, 'settlementClaims'])->name('tags.settlement-claims');

        Route::get('/open-bookings', [OpenBookingController::class, 'index'])->name('open-bookings.index');
        Route::get('/missing-documents', [MissingDocumentController::class, 'index'])->name('missing-documents.index');

        Route::post('/costs', [CostController::class, 'store'])->name('costs.store');
        Route::put('/costs/{cost}', [CostController::class, 'update'])->name('costs.update');
        Route::delete('/costs/{cost}', [CostController::class, 'destroy'])->name('costs.destroy');

        Route::get('/backup', [BackupController::class, 'export'])->name('backup.export');
        Route::get('/backup/full', [BackupController::class, 'exportFull'])->name('backup.export-full');
        Route::post('/backup', [BackupController::class, 'import'])
            ->middleware('throttle:'.AppServiceProvider::BACKUP_IMPORT_LIMITER)->name('backup.import');
        // Große Backups im Hintergrund (Konzept.md "### Große Backups und Wiederherstellen").
        Route::get('/backup/runs', [BackupRunController::class, 'index'])->name('backup.runs.index');
        Route::get('/backup/runs/{backupRun}', [BackupRunController::class, 'show'])->whereUuid('backupRun')->name('backup.runs.show');
        Route::post('/backup/exports', [BackupRunController::class, 'storeExport'])->name('backup.exports.store');
        Route::get('/backup/exports/{backupRun}/download', [BackupRunController::class, 'download'])->whereUuid('backupRun')->name('backup.exports.download');
        Route::delete('/backup/exports/{backupRun}', [BackupRunController::class, 'destroyExport'])->whereUuid('backupRun')->name('backup.exports.destroy');
        Route::post('/backup/uploads', [BackupRunController::class, 'storeUpload'])
            ->middleware('throttle:'.AppServiceProvider::BACKUP_IMPORT_LIMITER)->name('backup.uploads.store');
        Route::put('/backup/uploads/{backupRun}/chunks/{index}', [BackupRunController::class, 'storeChunk'])
            ->whereUuid('backupRun')->whereNumber('index')->name('backup.uploads.chunk');
        Route::post('/backup/uploads/{backupRun}/complete', [BackupRunController::class, 'complete'])
            ->whereUuid('backupRun')->middleware('throttle:'.AppServiceProvider::BACKUP_IMPORT_LIMITER)->name('backup.uploads.complete');
        Route::delete('/backup/uploads/{backupRun}', [BackupRunController::class, 'destroyUpload'])->whereUuid('backupRun')->name('backup.uploads.destroy');

        Route::apiResource('users', UserController::class)->except(['destroy']);
        Route::post('/users/{user}/tokens', [ApiTokenController::class, 'storeForUser'])->name('users.tokens.store');
        Route::put('/users/{user}/tokens/{tokenId}', [ApiTokenController::class, 'updateForUser'])->whereNumber('tokenId')->name('users.tokens.update');
        Route::get('/tokens', [ApiTokenController::class, 'index'])->name('tokens.index');
        Route::post('/tokens', [ApiTokenController::class, 'store'])->name('tokens.store');
        Route::put('/tokens/{tokenId}', [ApiTokenController::class, 'update'])->whereNumber('tokenId')->name('tokens.update');
        Route::delete('/tokens/{tokenId}', [ApiTokenController::class, 'destroy'])->whereNumber('tokenId')->name('tokens.destroy');
        Route::apiResource('groups', GroupController::class);
        Route::post('/groups/{group}/members', [GroupMembershipController::class, 'store'])->name('groups.members.store');
        Route::patch('/groups/{group}/members/{user}', [GroupMembershipController::class, 'update'])->name('groups.members.update');
        Route::delete('/groups/{group}/members/{user}', [GroupMembershipController::class, 'destroy'])->name('groups.members.destroy');
        Route::get('/groups/{group}/document-warnings', [GroupAdministrationController::class, 'documentWarnings'])
            ->name('groups.document-warnings.index');
        Route::put('/groups/{group}/document-warnings', [GroupAdministrationController::class, 'updateDocumentWarnings'])
            ->name('groups.document-warnings.update');
        Route::get('/groups/{group}/unused-issuer-accounts', [GroupAdministrationController::class, 'index'])
            ->name('groups.unused-issuer-accounts.index');
        Route::delete('/groups/{group}/unused-issuer-accounts', [GroupAdministrationController::class, 'destroyAll'])
            ->name('groups.unused-issuer-accounts.destroy-all');
        Route::delete('/groups/{group}/unused-issuer-accounts/{invoiceIssuerAccount}', [GroupAdministrationController::class, 'destroy'])
            ->name('groups.unused-issuer-accounts.destroy');

        Route::apiResource('invoice-issuers', InvoiceIssuerController::class)->parameters(['invoice-issuers' => 'invoiceIssuer']);
        Route::post('/invoice-issuers/{invoiceIssuer}/copy', [InvoiceIssuerController::class, 'copy'])->name('invoice-issuers.copy');
        Route::post('/invoice-issuer-accounts', [InvoiceIssuerAccountController::class, 'store'])->name('invoice-issuer-accounts.store');
        Route::put('/invoice-issuer-accounts/{invoiceIssuerAccount}', [InvoiceIssuerAccountController::class, 'update'])->name('invoice-issuer-accounts.update');
        Route::delete('/invoice-issuer-accounts/{invoiceIssuerAccount}', [InvoiceIssuerAccountController::class, 'destroy'])->name('invoice-issuer-accounts.destroy');

        Route::get('/management-groups/{managementGroup}/billing-intervals', [BillingIntervalController::class, 'index'])->name('billing-intervals.index');
        Route::post('/billing-intervals', [BillingIntervalController::class, 'store'])->name('billing-intervals.store');
        Route::delete('/billing-intervals/{billingInterval}', [BillingIntervalController::class, 'destroy'])->name('billing-intervals.destroy');

        Route::get('/management-groups/{managementGroup}/landlord', [LandlordController::class, 'show'])->name('landlords.show');
        Route::put('/management-groups/{managementGroup}/landlord', [LandlordController::class, 'update'])->name('landlords.update');
        Route::put('/groups/{group}/landlord', [LandlordController::class, 'updateForGroup'])->name('groups.landlord.update');

        Route::apiResource('cost-categories', CostCategoryController::class)->except(['destroy'])->parameters(['cost-categories' => 'costCategory']);
        Route::put('/management-groups/{managementGroup}/cost-categories/{costCategory}', [CostCategoryController::class, 'allocationKey'])
            ->name('management-groups.cost-categories.update');

        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::post('/account-transfers', [AccountController::class, 'transfer'])->name('account-transfers.store');
        Route::put('/account-transfers/{accountTransfer}', [AccountController::class, 'updateTransfer'])->name('account-transfers.update');
        Route::delete('/account-transfers/{accountTransfer}', [AccountController::class, 'destroyTransfer'])->name('account-transfers.destroy');
        Route::post('/accounts/{account}/balance-bookings', [AccountController::class, 'storeBalance'])->name('balance-bookings.store');
        Route::put('/balance-bookings/{balanceBooking}', [AccountController::class, 'updateBalance'])->name('balance-bookings.update');
        Route::delete('/balance-bookings/{balanceBooking}', [AccountController::class, 'destroyBalance'])->name('balance-bookings.destroy');
        Route::post('/account-transfers/{accountTransfer}/file', [RecordReceiptController::class, 'storeTransfer'])->name('account-transfers.file.store');
        Route::get('/account-transfers/{accountTransfer}/file', [RecordReceiptController::class, 'showTransfer'])->name('account-transfers.file.show');
        Route::delete('/account-transfers/{accountTransfer}/file', [RecordReceiptController::class, 'destroyTransfer'])->name('account-transfers.file.destroy');
        Route::post('/accounts/{account}/external-repayments', [AccountController::class, 'storeExternalRepayment'])->name('external-repayments.store');
        Route::put('/external-repayments/{externalRepayment}', [AccountController::class, 'updateExternalRepayment'])->name('external-repayments.update');
        Route::delete('/external-repayments/{externalRepayment}', [AccountController::class, 'destroyExternalRepayment'])->name('external-repayments.destroy');
        Route::post('/external-repayments/{externalRepayment}/file', [RecordReceiptController::class, 'storeExternalRepayment'])->name('external-repayments.file.store');
        Route::get('/external-repayments/{externalRepayment}/file', [RecordReceiptController::class, 'showExternalRepayment'])->name('external-repayments.file.show');
        Route::delete('/external-repayments/{externalRepayment}/file', [RecordReceiptController::class, 'destroyExternalRepayment'])->name('external-repayments.file.destroy');

        Route::get('/management-groups/{managementGroup}/fixed-assets', [FixedAssetController::class, 'index'])->name('fixed-assets.index');
        Route::post('/fixed-assets', [FixedAssetController::class, 'store'])->name('fixed-assets.store');
        Route::get('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'show'])->name('fixed-assets.show');
        Route::put('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'update'])->name('fixed-assets.update');
        Route::delete('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'destroy'])->name('fixed-assets.destroy');
        Route::post('/maintenance-contracts', [MaintenanceContractController::class, 'store'])->name('maintenance-contracts.store');
        Route::put('/maintenance-contracts/{maintenanceContract}', [MaintenanceContractController::class, 'update'])->name('maintenance-contracts.update');
        Route::delete('/maintenance-contracts/{maintenanceContract}', [MaintenanceContractController::class, 'destroy'])->name('maintenance-contracts.destroy');

        Route::post('/lease-intervals', [LeaseIntervalController::class, 'store'])->name('lease-intervals.store');
        Route::put('/lease-intervals/{leaseInterval}', [LeaseIntervalController::class, 'update'])->name('lease-intervals.update');
        Route::delete('/lease-intervals/{leaseInterval}', [LeaseIntervalController::class, 'destroy'])->name('lease-intervals.destroy');
        Route::get('/lease-intervals/{leaseInterval}/rent-payments', [RentPaymentController::class, 'index'])->name('rent-payments.index');
        Route::put('/rent-payments/{rentPayment}', [RentPaymentController::class, 'update'])->name('rent-payments.update');
        Route::post('/leases/{lease}/rent-payments/book', [RentPaymentBookingController::class, 'store'])->name('leases.rent-payments.book');

        Route::post('/leases/{lease}/documents', [LeaseDocumentController::class, 'store'])->name('leases.documents.store');
        Route::get('/leases/{lease}/document-status', [LeaseDocumentController::class, 'status'])->name('leases.document-status');
        Route::put('/leases/{lease}/document-checks', [LeaseDocumentController::class, 'updateChecks'])->name('leases.document-checks.update');
        Route::get('/lease-documents/{leaseDocument}', [LeaseDocumentController::class, 'show'])->name('lease-documents.show');
        Route::delete('/lease-documents/{leaseDocument}', [LeaseDocumentController::class, 'destroy'])->name('lease-documents.destroy');

        Route::post('/tenants/{tenant}/documents', [TenantDocumentController::class, 'store'])->name('tenants.documents.store');
        Route::post('/tenants/{tenant}/copy', [TenantController::class, 'copy'])->name('tenants.copy');
        Route::post('/tenants/{tenant}/move', [TenantController::class, 'move'])->name('tenants.move');
        Route::get('/tenant-documents/{tenantDocument}', [TenantDocumentController::class, 'show'])->name('tenant-documents.show');
        Route::delete('/tenant-documents/{tenantDocument}', [TenantDocumentController::class, 'destroy'])->name('tenant-documents.destroy');

        Route::post('/settlement-claims', [SettlementClaimController::class, 'store'])->name('settlement-claims.store');
        Route::put('/settlement-claims/{settlementClaim}', [SettlementClaimController::class, 'update'])->name('settlement-claims.update');
        Route::delete('/settlement-claims/{settlementClaim}', [SettlementClaimController::class, 'destroy'])->name('settlement-claims.destroy');
        Route::put('/settlement-claims/{settlementClaim}/tags', [TagController::class, 'updateSettlementClaim'])->name('settlement-claims.tags.update');
        Route::post('/settlement-claims/{settlementClaim}/file', [RecordReceiptController::class, 'storeClaim'])->name('settlement-claims.file.store');
        Route::get('/settlement-claims/{settlementClaim}/file', [RecordReceiptController::class, 'showClaim'])->name('settlement-claims.file.show');
        Route::delete('/settlement-claims/{settlementClaim}/file', [RecordReceiptController::class, 'destroyClaim'])->name('settlement-claims.file.destroy');
        Route::post('/special-advance-payments', [SpecialAdvancePaymentController::class, 'store'])->name('special-advance-payments.store');
        Route::put('/special-advance-payments/{specialAdvancePayment}', [SpecialAdvancePaymentController::class, 'update'])->name('special-advance-payments.update');
        Route::delete('/special-advance-payments/{specialAdvancePayment}', [SpecialAdvancePaymentController::class, 'destroy'])->name('special-advance-payments.destroy');
        Route::post('/special-advance-payments/{specialAdvancePayment}/file', [RecordReceiptController::class, 'storeSpecialAdvance'])->name('special-advance-payments.file.store');
        Route::get('/special-advance-payments/{specialAdvancePayment}/file', [RecordReceiptController::class, 'showSpecialAdvance'])->name('special-advance-payments.file.show');
        Route::delete('/special-advance-payments/{specialAdvancePayment}/file', [RecordReceiptController::class, 'destroySpecialAdvance'])->name('special-advance-payments.file.destroy');

        Route::apiResource('billing-templates', BillingTemplateController::class)->parameters(['billing-templates' => 'billingTemplate']);
        Route::post('/billing-templates/{billingTemplate}/header-image', [BillingTemplateController::class, 'storeHeaderImage'])
            ->name('billing-templates.header-image.store');
        Route::post('/billing-templates/{billingTemplate}/footer-image', [BillingTemplateController::class, 'storeFooterImage'])
            ->name('billing-templates.footer-image.store');
        Route::post('/billing-templates/{billingTemplate}/images', [BillingTemplateImageController::class, 'store'])
            ->name('billing-templates.images.store');
        Route::get('/billing-templates/{billingTemplate}/images/{image}', [BillingTemplateImageController::class, 'show'])
            ->name('billing-templates.images.show');
        Route::delete('/billing-templates/{billingTemplate}/images/{image}', [BillingTemplateImageController::class, 'destroy'])
            ->name('billing-templates.images.destroy');

        Route::get('/management-groups/{managementGroup}/report', [ReportController::class, 'financialOverview'])
            ->name('reports.financial-overview');
        Route::get('/management-groups/{managementGroup}/tax-overview', [ReportController::class, 'taxOverview'])
            ->name('reports.tax-overview');
        Route::get('/management-groups/{managementGroup}/account-overview', [ReportController::class, 'accountOverview'])
            ->name('reports.account-overview');
        Route::get('/management-groups/{managementGroup}/annual-statement', [ReportController::class, 'annualStatement'])
            ->name('reports.annual-statement');
        Route::get('/groups/{group}/annual-statement', [ReportController::class, 'groupAnnualStatement'])
            ->name('reports.group-annual-statement');
        Route::get('/management-groups/{managementGroup}/billing-intervals/{billingInterval}/statistics', [ReportController::class, 'billingStatisticsForManagementGroup'])
            ->name('reports.billing-statistics.management-group');
        Route::get('/management-units/{managementUnit}/billing-intervals/{billingInterval}/statistics', [ReportController::class, 'billingStatisticsForManagementUnit'])
            ->name('reports.billing-statistics.management-unit');
        Route::get('/accounts/{account}/statement', [ReportController::class, 'accountStatement'])
            ->name('reports.account-statement');
        Route::get('/accounts/{account}/loan-history', [ReportController::class, 'accountLoanHistory'])
            ->name('reports.account-loan-history');
        Route::get('/management-groups/{managementGroup}/loan-history', [ReportController::class, 'managementGroupLoanHistory'])
            ->name('reports.management-group-loan-history');
        Route::get('/unassigned-bookings', [ReportController::class, 'unassignedBookings'])
            ->name('reports.unassigned-bookings');
        Route::get('/unassigned-payments', [ReportController::class, 'unassignedPayments'])
            ->name('reports.unassigned-payments');
        Route::get('/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement.pdf', [ReportController::class, 'statementPdf'])
            ->name('reports.statement-pdf');
        Route::get('/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement.zip', [ReportController::class, 'statementZip'])
            ->name('reports.statement-zip');
        Route::get('/management-units/{managementUnit}/billing-intervals/{billingInterval}/leases/{lease}/statement.pdf', [ReportController::class, 'leaseStatementPdf'])
            ->name('reports.lease-statement-pdf');
    });
});
