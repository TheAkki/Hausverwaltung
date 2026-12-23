<?php

namespace App\Http\Controllers;

use App\Models\BillingInterval;
use App\Models\Lease;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Services\BillingCostAllocationService;
use App\Services\BillingStatementLeaseResolver;
use App\Services\BillingStatementPdf;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * Renders the Betriebskostenabrechnung (operating cost billing statement) for a
 * ManagementUnit/BillingInterval as an HTML preview or a downloadable PDF – either
 * combined for all abrechnungsrelevant Mieter at once, or for a single Mietvertrag.
 * Berechnung und Rendern liegen in BillingStatementPdf.
 */
class BillingStatementController extends Controller
{
    /**
     * Preview the combined rendered billing statement (all relevant Mieter) as HTML.
     */
    public function show(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatementLeaseResolver $resolver, BillingStatementPdf $statement, BillingCostAllocationService $costAllocation): Response
    {
        $this->authorizeStatement($managementUnit, $billingInterval);

        $leases = $this->leasesWithVacancies($managementUnit, $billingInterval, $resolver, $costAllocation);

        return response($statement->renderHtml($managementUnit, $billingInterval, $leases));
    }

    /**
     * Export the combined rendered billing statement (all relevant Mieter) as a single
     * PDF download.
     */
    public function pdf(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatementLeaseResolver $resolver, BillingStatementPdf $statement, BillingCostAllocationService $costAllocation): Response
    {
        $this->authorizeStatement($managementUnit, $billingInterval);

        $leases = $this->leasesWithVacancies($managementUnit, $billingInterval, $resolver, $costAllocation);
        $pdf = $statement->renderPdf($managementUnit, $billingInterval, $leases);

        return $this->pdfDownloadResponse($pdf, "betriebskostenabrechnung-{$managementUnit->id}-{$billingInterval->id}.pdf");
    }

    /**
     * Konzept.md "##### Leerstände": leerstehende, abrechnungsrelevante Mieteinheiten
     * werden "wie ein Mieter gehandhabt" und erscheinen mit in der Betriebskosten
     * abrechnung – nur in der KOMBINIERTEN Abrechnung (show()/pdf()), nicht auf der
     * Einzelabrechnung eines Mietvertrags (showLease()/pdfLease()) oder im ZIP (dort
     * gibt es je Datei genau einen echten Mieter als Empfänger).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function leasesWithVacancies(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatementLeaseResolver $resolver, BillingCostAllocationService $costAllocation): Collection
    {
        return $resolver->forInterval($managementUnit, $billingInterval)
            ->concat($costAllocation->vacancyLeaseEntries($managementUnit, $billingInterval));
    }

    /**
     * Preview the billing statement of a single Mietvertrag as HTML.
     */
    public function showLease(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease, BillingStatementLeaseResolver $resolver, BillingStatementPdf $statement): Response
    {
        $this->authorizeStatement($managementUnit, $billingInterval);

        $entry = $this->findLeaseEntry($managementUnit, $billingInterval, $lease, $resolver);

        return response($statement->renderHtml($managementUnit, $billingInterval, collect([$entry])));
    }

    /**
     * Export a single Mietvertrag's billing statement as a PDF download, named
     * "{Abrechnungsjahr}__Betriebskostenabrechnung__{Mietername}.pdf".
     */
    public function pdfLease(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease, BillingStatementLeaseResolver $resolver, BillingStatementPdf $statement): Response
    {
        $this->authorizeStatement($managementUnit, $billingInterval);

        $entry = $this->findLeaseEntry($managementUnit, $billingInterval, $lease, $resolver);
        $pdf = $statement->renderPdf($managementUnit, $billingInterval, collect([$entry]));

        return $this->pdfDownloadResponse($pdf, BillingStatementPdf::leaseFilename($billingInterval, $entry['tenantNames']));
    }

    /**
     * Downloads a ZIP archive containing one PDF per relevant Mietvertrag, each named
     * "{Abrechnungsjahr}__Betriebskostenabrechnung__{Mietername}.pdf".
     */
    public function zip(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatementLeaseResolver $resolver, BillingStatementPdf $statement): BinaryFileResponse
    {
        $this->authorizeStatement($managementUnit, $billingInterval);

        $entries = $resolver->forInterval($managementUnit, $billingInterval);
        // Einmal je Verwaltungseinheit statt einmal je PDF (siehe BillingStatementPdf::precompute()).
        $precomputed = $statement->precompute($managementUnit, $billingInterval);

        $zipPath = tempnam(sys_get_temp_dir(), 'betriebskostenabrechnungen-');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::OVERWRITE);

        foreach ($entries as $entry) {
            $pdf = $statement->renderPdf($managementUnit, $billingInterval, collect([$entry]), $precomputed);
            $zip->addFromString(BillingStatementPdf::leaseFilename($billingInterval, $entry['tenantNames']), $pdf);
        }

        $zip->close();

        $year = $billingInterval->start_date->year;

        return response()->download($zipPath, "{$year}_Betriebskostenabrechnungen.zip")->deleteFileAfterSend();
    }

    /**
     * Zugriff auf die Verwaltungseinheit (403) und Zugehörigkeit des Abrechnungsintervalls
     * zu deren Verwaltungsgruppe (404 statt 403, damit fremde IDs nichts verraten). Ohne
     * die zweite Prüfung zeigte die Abrechnung mit der ID eines fremden Intervalls dessen
     * Zeitraum an. Die API (Api\ReportController) delegiert hierher und erbt die Prüfung.
     */
    private function authorizeStatement(ManagementUnit $managementUnit, BillingInterval $billingInterval): void
    {
        $this->authorize('view', $managementUnit);
        abort_unless($billingInterval->belongsToManagementGroup($managementUnit->management_group_id), 404);
    }

    private function pdfDownloadResponse(string $pdf, string $filename): Response
    {
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array{lease: Lease, tenants: Collection, tenantNames: string, rentalUnit: RentalUnit, periodStart: Carbon, periodEnd: Carbon, days: int}
     */
    private function findLeaseEntry(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease, BillingStatementLeaseResolver $resolver): array
    {
        $entry = $resolver->forInterval($managementUnit, $billingInterval)->first(fn ($e) => $e['lease']->is($lease));

        abort_if($entry === null, 404, 'Dieser Mietvertrag ist in diesem Abrechnungsintervall nicht abrechnungsrelevant.');

        return $entry;
    }
}
