<?php

use App\Http\Controllers\AccountBalanceBookingController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountExternalRepaymentController;
use App\Http\Controllers\AccountOverviewController;
use App\Http\Controllers\AccountTransferController;
use App\Http\Controllers\AnnualStatementController;
use App\Http\Controllers\ApiDocumentationController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BackupRunController;
use App\Http\Controllers\BillingIntervalController;
use App\Http\Controllers\BillingStatementClaimController;
use App\Http\Controllers\BillingStatementController;
use App\Http\Controllers\BillingStatisticsController;
use App\Http\Controllers\BillingTemplateController;
use App\Http\Controllers\BillingTemplateImageController;
use App\Http\Controllers\CostCategoryController;
use App\Http\Controllers\CostController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FileDownloadController;
use App\Http\Controllers\FixedAssetController;
use App\Http\Controllers\GroupAdministrationController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\GroupMembershipController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceIssuerAccountController;
use App\Http\Controllers\InvoiceIssuerController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\InvoiceSeriesController;
use App\Http\Controllers\LandlordController;
use App\Http\Controllers\LeaseController;
use App\Http\Controllers\LeaseDocumentController;
use App\Http\Controllers\LeaseIntervalController;
use App\Http\Controllers\LoanHistoryController;
use App\Http\Controllers\MaintenanceContractController;
use App\Http\Controllers\ManagementGroupController;
use App\Http\Controllers\ManagementGroupCostCategoryController;
use App\Http\Controllers\ManagementUnitController;
use App\Http\Controllers\MissingDocumentController;
use App\Http\Controllers\OpenPaymentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RentalUnitController;
use App\Http\Controllers\RentPaymentController;
use App\Http\Controllers\SettlementClaimController;
use App\Http\Controllers\SpecialAdvancePaymentController;
use App\Http\Controllers\TaxOverviewController;
use App\Http\Controllers\TemplateHelpController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\TenantDocumentController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\UnassignedBookingController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\SetLocale;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

Route::get('/locale/{locale}', function (string $locale) {
    abort_unless(in_array($locale, SetLocale::SUPPORTED_LOCALES, true), 404);

    session(['locale' => $locale]);

    return back();
})->name('locale.switch');

// Bedienungsanleitung samt Screenshots: öffentlich, auch ohne Anmeldung. Inhalt aus dem
// Repository (resources/docs), Screenshots nur mit erfundenen Beispieldaten.
Route::get('/help', [HelpController::class, 'show'])->name('help');
Route::get('/help/screenshots/{file}', [HelpController::class, 'screenshot'])->name('help.screenshot');

Route::get('/api-docs', [ApiDocumentationController::class, 'show'])->name('api-docs');
Route::get('/api-docs/openapi.yaml', [ApiDocumentationController::class, 'spec'])->name('api-docs.spec');

Route::get('/dashboard', [DashboardController::class, 'show'])->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/theme', [ProfileController::class, 'updateTheme'])->name('profile.theme.update');
    Route::post('/profile/api-tokens', [ApiTokenController::class, 'store'])->name('profile.api-tokens.store');
    Route::put('/profile/api-tokens/{tokenId}', [ApiTokenController::class, 'update'])
        ->whereNumber('tokenId')->name('profile.api-tokens.update');
    Route::delete('/profile/api-tokens/{tokenId}', [ApiTokenController::class, 'destroy'])
        ->whereNumber('tokenId')->name('profile.api-tokens.destroy');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/backup/export', [BackupController::class, 'export'])->name('backup.export');
    Route::get('/backup/export-full', [BackupController::class, 'exportFull'])->name('backup.export-full');
    // POST: Export aus dem Formular, optional mit Passwort (verschlüsselt).
    Route::post('/backup/export', [BackupController::class, 'export'])->name('backup.export.submit');
    Route::post('/backup/export-full', [BackupController::class, 'exportFull'])->name('backup.export-full.submit');
    Route::post('/backup/import', [BackupController::class, 'import'])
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
    Route::get('/open-payments', [OpenPaymentController::class, 'index'])->name('open-payments.index');
    Route::get('/unassigned-bookings', [UnassignedBookingController::class, 'index'])->name('unassigned-bookings.index');
    Route::get('/missing-documents', [MissingDocumentController::class, 'index'])->name('missing-documents.index');

    Route::resource('users', UserController::class)->except(['destroy']);

    Route::resource('groups', GroupController::class);
    Route::post('/groups/{group}/members', [GroupMembershipController::class, 'store'])->name('groups.members.store');
    Route::patch('/groups/{group}/members/{user}', [GroupMembershipController::class, 'update'])->name('groups.members.update');
    Route::delete('/groups/{group}/members/{user}', [GroupMembershipController::class, 'destroy'])->name('groups.members.destroy');
    Route::get('/groups/{group}/administration', [GroupAdministrationController::class, 'show'])->name('groups.administration');
    Route::delete('/groups/{group}/unused-issuer-accounts', [GroupAdministrationController::class, 'destroyAllAccounts'])
        ->name('groups.unused-issuer-accounts.destroy-all');
    Route::delete('/groups/{group}/unused-issuer-accounts/{invoiceIssuerAccount}', [GroupAdministrationController::class, 'destroyAccount'])
        ->name('groups.unused-issuer-accounts.destroy');
    Route::delete('/groups/{group}/tags/{tag}', [GroupAdministrationController::class, 'destroyTag'])
        ->scopeBindings()->name('groups.tags.destroy');
    Route::put('/groups/{group}/document-warnings', [GroupAdministrationController::class, 'updateDocumentWarnings'])
        ->name('groups.document-warnings.update');

    Route::resource('management-groups', ManagementGroupController::class)
        ->parameters(['management-groups' => 'managementGroup']);
    Route::resource('management-units', ManagementUnitController::class)
        ->parameters(['management-units' => 'managementUnit']);
    Route::resource('rental-units', RentalUnitController::class)
        ->parameters(['rental-units' => 'rentalUnit']);
    Route::resource('tenants', TenantController::class);
    Route::resource('leases', LeaseController::class);
    Route::post('/leases/{lease}/documents', [LeaseDocumentController::class, 'store'])->name('leases.documents.store');
    Route::put('/leases/{lease}/document-checks', [LeaseDocumentController::class, 'updateChecks'])->name('leases.document-checks.update');
    Route::delete('/lease-documents/{leaseDocument}', [LeaseDocumentController::class, 'destroy'])->name('lease-documents.destroy');
    Route::post('/tenants/{tenant}/documents', [TenantDocumentController::class, 'store'])->name('tenants.documents.store');
    Route::post('/tenants/{tenant}/copy', [TenantController::class, 'copy'])->name('tenants.copy');
    Route::post('/tenants/{tenant}/move', [TenantController::class, 'move'])->name('tenants.move');
    Route::delete('/tenant-documents/{tenantDocument}', [TenantDocumentController::class, 'destroy'])->name('tenant-documents.destroy');

    // Hochgeladene Dateien nur mit Berechtigungsprüfung (nicht öffentliche Disk).
    Route::get('/files/invoice-receipts/{invoiceReceipt}', [FileDownloadController::class, 'invoiceReceipt'])->name('files.invoice-receipt');
    Route::get('/files/lease-documents/{leaseDocument}', [FileDownloadController::class, 'leaseDocument'])->name('files.lease-document');
    Route::get('/files/tenant-documents/{tenantDocument}', [FileDownloadController::class, 'tenantDocument'])->name('files.tenant-document');
    Route::get('/files/billing-templates/{billingTemplate}/header-image', [FileDownloadController::class, 'billingTemplateImage'])->name('files.billing-template-image');
    Route::get('/files/billing-templates/{billingTemplate}/footer-image', [FileDownloadController::class, 'billingTemplateFooterImage'])->name('files.billing-template-footer-image');
    Route::get('/files/billing-template-images/{billingTemplateImage}', [FileDownloadController::class, 'billingTemplateExtraImage'])->name('files.billing-template-extra-image');
    Route::get('/files/settlement-claims/{settlementClaim}', [FileDownloadController::class, 'settlementClaim'])->name('files.settlement-claim');
    Route::get('/files/special-advance-payments/{specialAdvancePayment}', [FileDownloadController::class, 'specialAdvancePayment'])->name('files.special-advance-payment');
    Route::get('/files/account-transfers/{accountTransfer}', [FileDownloadController::class, 'accountTransfer'])->name('files.account-transfer');
    Route::post('/account-transfers/{accountTransfer}/file', [AccountTransferController::class, 'storeFile'])->name('account-transfers.file.store');
    Route::delete('/account-transfers/{accountTransfer}/file', [AccountTransferController::class, 'destroyFile'])->name('account-transfers.file.destroy');
    Route::get('/files/external-repayments/{externalRepayment}', [FileDownloadController::class, 'externalRepayment'])->name('files.external-repayment');
    Route::post('/external-repayments/{externalRepayment}/file', [AccountExternalRepaymentController::class, 'storeFile'])->name('external-repayments.file.store');
    Route::delete('/external-repayments/{externalRepayment}/file', [AccountExternalRepaymentController::class, 'destroyFile'])->name('external-repayments.file.destroy');

    Route::get('/lease-intervals/create', [LeaseIntervalController::class, 'create'])->name('lease-intervals.create');
    Route::post('/lease-intervals', [LeaseIntervalController::class, 'store'])->name('lease-intervals.store');
    Route::get('/lease-intervals/{leaseInterval}/edit', [LeaseIntervalController::class, 'edit'])->name('lease-intervals.edit');
    Route::put('/lease-intervals/{leaseInterval}', [LeaseIntervalController::class, 'update'])->name('lease-intervals.update');
    Route::delete('/lease-intervals/{leaseInterval}', [LeaseIntervalController::class, 'destroy'])->name('lease-intervals.destroy');

    Route::put('/rent-payments/{rentPayment}', [RentPaymentController::class, 'update'])->name('rent-payments.update');

    Route::get('/settlement-claims/create', [SettlementClaimController::class, 'create'])->name('settlement-claims.create');
    Route::post('/settlement-claims', [SettlementClaimController::class, 'store'])->name('settlement-claims.store');
    Route::get('/settlement-claims/{settlementClaim}/edit', [SettlementClaimController::class, 'edit'])->name('settlement-claims.edit');
    Route::put('/settlement-claims/{settlementClaim}', [SettlementClaimController::class, 'update'])->name('settlement-claims.update');
    Route::delete('/settlement-claims/{settlementClaim}', [SettlementClaimController::class, 'destroy'])->name('settlement-claims.destroy');
    Route::get('/special-advance-payments/create', [SpecialAdvancePaymentController::class, 'create'])->name('special-advance-payments.create');
    Route::post('/special-advance-payments', [SpecialAdvancePaymentController::class, 'store'])->name('special-advance-payments.store');
    Route::get('/special-advance-payments/{specialAdvancePayment}/edit', [SpecialAdvancePaymentController::class, 'edit'])->name('special-advance-payments.edit');
    Route::put('/special-advance-payments/{specialAdvancePayment}', [SpecialAdvancePaymentController::class, 'update'])->name('special-advance-payments.update');
    Route::delete('/special-advance-payments/{specialAdvancePayment}', [SpecialAdvancePaymentController::class, 'destroy'])->name('special-advance-payments.destroy');

    Route::get('/billing-intervals/create', [BillingIntervalController::class, 'create'])->name('billing-intervals.create');
    Route::post('/billing-intervals', [BillingIntervalController::class, 'store'])->name('billing-intervals.store');

    Route::resource('invoice-issuers', InvoiceIssuerController::class)
        ->parameters(['invoice-issuers' => 'invoiceIssuer']);
    Route::post('/invoice-issuers/{invoiceIssuer}/copy', [InvoiceIssuerController::class, 'copy'])->name('invoice-issuers.copy');

    Route::get('/invoice-issuer-accounts/create', [InvoiceIssuerAccountController::class, 'create'])->name('invoice-issuer-accounts.create');
    Route::post('/invoice-issuer-accounts', [InvoiceIssuerAccountController::class, 'store'])->name('invoice-issuer-accounts.store');
    Route::get('/invoice-issuer-accounts/{invoiceIssuerAccount}/edit', [InvoiceIssuerAccountController::class, 'edit'])->name('invoice-issuer-accounts.edit');
    Route::put('/invoice-issuer-accounts/{invoiceIssuerAccount}', [InvoiceIssuerAccountController::class, 'update'])->name('invoice-issuer-accounts.update');
    Route::delete('/invoice-issuer-accounts/{invoiceIssuerAccount}', [InvoiceIssuerAccountController::class, 'destroy'])->name('invoice-issuer-accounts.destroy');

    Route::resource('invoices', InvoiceController::class);
    Route::post('/invoices/{invoice}/complete-series', [InvoiceController::class, 'completeSeries'])->name('invoices.complete-series');
    Route::resource('invoice-series', InvoiceSeriesController::class)->parameters(['invoice-series' => 'invoiceSeries']);

    Route::post('/invoices/{invoice}/payments', [InvoicePaymentController::class, 'store'])->name('invoices.payments.store');
    Route::put('/invoice-payments/{invoicePayment}', [InvoicePaymentController::class, 'update'])->name('invoice-payments.update');
    Route::delete('/invoice-payments/{invoicePayment}', [InvoicePaymentController::class, 'destroy'])->name('invoice-payments.destroy');
    Route::post('/costs', [CostController::class, 'store'])->name('costs.store');
    Route::put('/costs/{cost}', [CostController::class, 'update'])->name('costs.update');
    Route::delete('/costs/{cost}', [CostController::class, 'destroy'])->name('costs.destroy');
    Route::post('/costs/{cost}/split', [CostController::class, 'split'])->name('costs.split');

    Route::get('/cost-categories', [CostCategoryController::class, 'index'])->name('cost-categories.index');
    Route::get('/cost-categories/create', [CostCategoryController::class, 'create'])->name('cost-categories.create');
    Route::post('/cost-categories', [CostCategoryController::class, 'store'])->name('cost-categories.store');
    Route::patch('/cost-categories/{costCategory}', [CostCategoryController::class, 'update'])->name('cost-categories.update');

    Route::patch(
        '/management-groups/{managementGroup}/cost-categories/{costCategory}',
        [ManagementGroupCostCategoryController::class, 'update']
    )->name('management-groups.cost-categories.update');

    Route::get('/management-groups/{managementGroup}/landlord/edit', [LandlordController::class, 'edit'])
        ->name('management-groups.landlord.edit');
    Route::put('/management-groups/{managementGroup}/landlord', [LandlordController::class, 'update'])
        ->name('management-groups.landlord.update');

    Route::get('/management-groups/{managementGroup}/tax-overview', [TaxOverviewController::class, 'show'])
        ->name('management-groups.tax-overview');
    Route::get('/management-groups/{managementGroup}/annual-statement', [AnnualStatementController::class, 'show'])
        ->name('management-groups.annual-statement');
    Route::get('/groups/{group}/annual-statement', [AnnualStatementController::class, 'group'])
        ->name('groups.annual-statement');
    Route::get('/management-groups/{managementGroup}/loan-history', [LoanHistoryController::class, 'managementGroup'])
        ->name('loan-history.management-group');
    Route::get('/management-groups/{managementGroup}/billing-intervals/{billingInterval}/statistics', [BillingStatisticsController::class, 'managementGroup'])
        ->name('billing-statistics.management-group');
    Route::get('/management-units/{managementUnit}/billing-intervals/{billingInterval}/statistics', [BillingStatisticsController::class, 'managementUnit'])
        ->name('billing-statistics.management-unit');

    Route::get('/management-groups/{managementGroup}/fixed-assets', [FixedAssetController::class, 'index'])->name('fixed-assets.index');
    Route::get('/fixed-assets/create', [FixedAssetController::class, 'create'])->name('fixed-assets.create');
    Route::post('/fixed-assets', [FixedAssetController::class, 'store'])->name('fixed-assets.store');
    Route::get('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'show'])->name('fixed-assets.show');
    Route::get('/fixed-assets/{fixedAsset}/edit', [FixedAssetController::class, 'edit'])->name('fixed-assets.edit');
    Route::put('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'update'])->name('fixed-assets.update');
    Route::delete('/fixed-assets/{fixedAsset}', [FixedAssetController::class, 'destroy'])->name('fixed-assets.destroy');

    Route::get('/maintenance-contracts/create', [MaintenanceContractController::class, 'create'])->name('maintenance-contracts.create');
    Route::post('/maintenance-contracts', [MaintenanceContractController::class, 'store'])->name('maintenance-contracts.store');
    Route::get('/maintenance-contracts/{maintenanceContract}/edit', [MaintenanceContractController::class, 'edit'])->name('maintenance-contracts.edit');
    Route::put('/maintenance-contracts/{maintenanceContract}', [MaintenanceContractController::class, 'update'])->name('maintenance-contracts.update');
    Route::delete('/maintenance-contracts/{maintenanceContract}', [MaintenanceContractController::class, 'destroy'])->name('maintenance-contracts.destroy');

    Route::get('/accounts/create', [AccountController::class, 'create'])->name('accounts.create');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->name('accounts.show');
    Route::get('/accounts/{account}/edit', [AccountController::class, 'edit'])->name('accounts.edit');
    Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
    Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');
    Route::post('/account-transfers', [AccountTransferController::class, 'store'])->name('account-transfers.store');
    Route::get('/account-transfers/{accountTransfer}/edit', [AccountTransferController::class, 'edit'])->name('account-transfers.edit');
    Route::put('/account-transfers/{accountTransfer}', [AccountTransferController::class, 'update'])->name('account-transfers.update');
    Route::delete('/account-transfers/{accountTransfer}', [AccountTransferController::class, 'destroy'])->name('account-transfers.destroy');
    Route::post('/accounts/{account}/external-repayments', [AccountExternalRepaymentController::class, 'store'])->name('external-repayments.store');
    Route::get('/external-repayments/{externalRepayment}/edit', [AccountExternalRepaymentController::class, 'edit'])->name('external-repayments.edit');
    Route::put('/external-repayments/{externalRepayment}', [AccountExternalRepaymentController::class, 'update'])->name('external-repayments.update');
    Route::delete('/external-repayments/{externalRepayment}', [AccountExternalRepaymentController::class, 'destroy'])->name('external-repayments.destroy');
    Route::get('/management-groups/{managementGroup}/balance-bookings', [AccountBalanceBookingController::class, 'index'])->name('balance-bookings.index');
    Route::post('/management-groups/{managementGroup}/balance-bookings', [AccountBalanceBookingController::class, 'store'])->name('balance-bookings.store');
    Route::get('/balance-bookings/{balanceBooking}/edit', [AccountBalanceBookingController::class, 'edit'])->name('balance-bookings.edit');
    Route::put('/balance-bookings/{balanceBooking}', [AccountBalanceBookingController::class, 'update'])->name('balance-bookings.update');
    Route::delete('/balance-bookings/{balanceBooking}', [AccountBalanceBookingController::class, 'destroy'])->name('balance-bookings.destroy');
    Route::get('/management-groups/{managementGroup}/account-overview', [AccountOverviewController::class, 'show'])->name('account-overview.show');

    // Must be registered before the billing-templates resource below, otherwise
    // "/billing-templates/help" would be swallowed by the resource's "{billingTemplate}"
    // show route (tried as a route-model-binding lookup and 404ing) instead of reaching
    // these routes.
    Route::get('/billing-templates/help', [TemplateHelpController::class, 'show'])->name('billing-templates.help');
    Route::get('/billing-templates/help/preview', [TemplateHelpController::class, 'preview'])->name('billing-templates.help.preview');

    Route::resource('billing-templates', BillingTemplateController::class)
        ->parameters(['billing-templates' => 'billingTemplate']);
    Route::post('/billing-templates/{billingTemplate}/duplicate', [BillingTemplateController::class, 'duplicate'])
        ->name('billing-templates.duplicate');
    Route::post('/billing-templates/{billingTemplate}/images', [BillingTemplateImageController::class, 'store'])
        ->name('billing-templates.images.store');
    Route::delete('/billing-templates/{billingTemplate}/images/{image}', [BillingTemplateImageController::class, 'destroy'])
        ->name('billing-templates.images.destroy');
    // The edit form spoofs PUT (@method('PUT')), which applies to every button inside
    // it regardless of its own formaction – so this must accept PUT, not just POST.
    Route::match(['post', 'put'], '/billing-templates/{billingTemplate}/preview', [BillingTemplateController::class, 'preview'])
        ->name('billing-templates.preview');
    Route::match(['post', 'put'], '/billing-templates/{billingTemplate}/check', [BillingTemplateController::class, 'check'])
        ->name('billing-templates.check');

    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement',
        [BillingStatementController::class, 'show']
    )->name('billing-statements.show');
    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/pdf',
        [BillingStatementController::class, 'pdf']
    )->name('billing-statements.pdf');
    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/zip',
        [BillingStatementController::class, 'zip']
    )->name('billing-statements.zip');
    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/lease/{lease}',
        [BillingStatementController::class, 'showLease']
    )->name('billing-statements.show-lease');
    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/lease/{lease}/pdf',
        [BillingStatementController::class, 'pdfLease']
    )->name('billing-statements.pdf-lease');

    // Forderungen aus der Betriebskostenabrechnung: erst Vorschau (GET), dann anlegen (POST).
    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/claims',
        [BillingStatementClaimController::class, 'previewUnit']
    )->name('billing-statement-claims.unit.preview');
    Route::post(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/claims',
        [BillingStatementClaimController::class, 'storeUnit']
    )->name('billing-statement-claims.unit.store');
    Route::get(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/lease/{lease}/claims',
        [BillingStatementClaimController::class, 'previewLease']
    )->name('billing-statement-claims.lease.preview');
    Route::post(
        '/management-units/{managementUnit}/billing-intervals/{billingInterval}/statement/lease/{lease}/claims',
        [BillingStatementClaimController::class, 'storeLease']
    )->name('billing-statement-claims.lease.store');
    Route::get(
        '/management-groups/{managementGroup}/billing-intervals/{billingInterval}/statement/claims',
        [BillingStatementClaimController::class, 'previewGroup']
    )->name('billing-statement-claims.group.preview');
    Route::post(
        '/management-groups/{managementGroup}/billing-intervals/{billingInterval}/statement/claims',
        [BillingStatementClaimController::class, 'storeGroup']
    )->name('billing-statement-claims.group.store');

    Route::resource('themes', ThemeController::class)->except(['show']);
});

require __DIR__.'/auth.php';
