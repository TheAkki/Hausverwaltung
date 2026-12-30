<?php

namespace App\Services\PythonExport\Sections;

use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\LeaseDocumentCheck;
use App\Models\LeaseInterval;
use App\Models\ManagementGroup;
use App\Services\PythonExport\ExportFiles;
use App\Services\PythonExport\VariableRegistry;
use Illuminate\Support\Collection;

/**
 * Mietverträge mit Mietern bzw. gekoppeltem Vertrag, Mietintervallen, Dokumenten in den
 * Platzhaltern, weiteren Dokumenten und abgeschalteten Prüfungen. Gekoppelte
 * Mietverträge stehen nach dem Vertrag, an den sie gekoppelt sind.
 */
final class LeaseSection extends Section
{
    public const LEASE_TEXT_FIELDS = ['rent_adjustment_type', 'notice_period', 'notes'];

    public function write(): void
    {
        foreach ($this->context->managementGroups() as $managementGroup) {
            $leases = $this->leasesOf($managementGroup);

            if ($leases->isNotEmpty()) {
                $this->script()->section(__('Mietverträge: :name', ['name' => $managementGroup->description]));
            }

            foreach ($leases as $lease) {
                $this->lease($lease);
            }
        }
    }

    /**
     * @return Collection<int, Lease>
     */
    private function leasesOf(ManagementGroup $managementGroup): Collection
    {
        return Lease::whereHas('rentalUnit.managementUnit', fn ($query) => $query->where('management_group_id', $managementGroup->id))
            ->with('tenants')->orderBy('id')->get()
            ->sortBy(fn (Lease $lease) => [$lease->coupled_to_lease_id === null ? 0 : 1, $lease->id])->values();
    }

    private function lease(Lease $lease): void
    {
        $variable = $this->context->vars->assign(VariableRegistry::LEASE, $lease);
        $what = __('Mietvertrag');
        $assignment = $lease->coupled_to_lease_id !== null
            ? ['coupled_to' => $this->context->ref(Lease::find($lease->coupled_to_lease_id), $what)]
            : ['tenants' => $lease->tenants->sortBy('id')->map(fn ($tenant) => $this->context->ref($tenant, $what))->filter()->values()->all()];

        $this->script()->call($variable, 'lease', [$this->context->vars->of($lease->rentalUnit), self::date($lease, 'start_date')], [
            ...$assignment,
            'end_date' => self::date($lease, 'end_date'),
            'is_pre_contract' => self::flag($lease, 'is_pre_contract'),
            'cold_rent' => self::money($lease, 'cold_rent'),
            'deposit_amount' => self::money($lease, 'deposit_amount'),
            'min_term_months' => self::integer($lease, 'min_term_months'),
            ...self::texts($lease, self::LEASE_TEXT_FIELDS),
            'intervals' => $this->intervals($lease),
        ]);

        $this->documents($lease);
        $this->checks($lease);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function intervals(Lease $lease): array
    {
        return LeaseInterval::where('lease_id', $lease->id)->orderBy('start_date')->orderBy('id')->get()
            ->map(fn (LeaseInterval $interval) => [
                'start_date' => self::date($interval, 'start_date'),
                'end_date' => self::date($interval, 'end_date'),
                'rent_amount' => self::money($interval, 'rent_amount'),
                'occupant_count' => self::integer($interval, 'occupant_count'),
                'utility_advance_payment' => self::money($interval, 'utility_advance_payment'),
                'notes' => self::text($interval, 'notes'),
            ])->all();
    }

    private function documents(Lease $lease): void
    {
        $variable = $this->context->vars->of($lease);

        foreach (LeaseDocument::where('lease_id', $lease->id)->orderBy('id')->get() as $document) {
            $slot = self::text($document, 'slot');
            $path = $this->context->file(ExportFiles::DOCUMENTS, self::text($document, 'file_path'),
                self::text($document, 'original_name'), __('Mietvertragsdokument'));

            if ($path === null) {
                continue;
            }

            if ($slot !== null) {
                $this->script()->call(null, 'slot_document', [$variable, $slot, $path]);
            } else {
                $this->script()->call(null, 'lease_document', [$variable, $path], ['description' => self::text($document, 'description')]);
            }
        }
    }

    /**
     * Abgeschaltete Prüfungen; eingeschaltet ist der Standard und wird nicht gesendet.
     */
    private function checks(Lease $lease): void
    {
        $off = LeaseDocumentCheck::where('lease_id', $lease->id)->orderBy('id')->get()
            ->reject(fn (LeaseDocumentCheck $check) => self::flag($check, 'active'))
            ->mapWithKeys(fn (LeaseDocumentCheck $check) => [(string) self::raw($check, 'slot') => false])->all();

        if ($off !== []) {
            $this->script()->call(null, 'document_checks', [$this->context->vars->of($lease), $off]);
        }
    }
}
