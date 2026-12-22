<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Account;
use App\Models\CostCategory;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoiceSeries;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Services\Tags\RecordTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;

/**
 * Auswahllisten der Formulare für Rechnungen und Serien: Rechnungssteller und ihre
 * Kundenaccounts, Zuordnungen samt Abrechnungsintervallen und Kategorien –
 * Darlehenskonten (Kredite der Verwaltungsgruppe mit aktivem Kontensystem) –
 * jeweils nur, was der Benutzer sehen darf. Zuordnungen zum Anlegen und Bearbeiten
 * nur aus Gruppen, in denen er schreiben darf (ein Viewer liest nur).
 */
trait ProvidesInvoiceFormData
{
    /**
     * @return array<string, mixed>
     */
    protected function invoiceFormData(Request $request, bool $writableOnly = true): array
    {
        $user = $request->user();

        $managementGroups = ($writableOnly ? ManagementGroup::writableBy($user) : ManagementGroup::visibleTo($user))
            ->with('managementUnits.rentalUnits.leases.tenants')->get();

        $allCostCategories = CostCategory::visibleTo($user)->orderBy('name')->get()->map(fn ($c) => ['id' => $c->id, 'label' => $c->name])->values();

        $costables = [];
        $billingIntervalsByCostable = [];
        $costCategoriesByCostable = [];
        $loanAccountsByCostable = [];
        $loanAccountsByGroup = $this->loanAccountsByManagementGroup($managementGroups->filter->kontosystemEnabled()->pluck('id')->all());

        foreach ($managementGroups as $managementGroup) {
            $key = "management_group:{$managementGroup->id}";
            $costables[$key] = $managementGroup->description ?: "Verwaltungsgruppe #{$managementGroup->id}";
            $billingIntervalsByCostable[$key] = $managementGroup->billingIntervals()->orderBy('start_date')->get()
                ->map(fn ($bi) => ['id' => $bi->id, 'label' => $bi->start_date->format('d.m.Y').' – '.$bi->end_date->format('d.m.Y')]);
            $costCategoriesByCostable[$key] = $allCostCategories;
            $loanAccounts = $loanAccountsByGroup[$managementGroup->id] ?? [];
            $loanAccountsByCostable[$key] = $loanAccounts;

            // Kosten, die einem Mietvertrag direkt zugewiesen werden, zählen in der
            // Betriebskostenabrechnung nur, wenn ihre Kategorie für diese Verwaltungsgruppe
            // die Abrechnungsart "Individuell" hat (siehe BillingCostAllocationService: alle
            // anderen Abrechnungsarten werden auf Mietvertragsebene ignoriert). Andere
            // Kategorien würden sonst zwar gespeichert, aber lautlos nie in die Abrechnung
            // einfließen – deshalb hier von vornherein nur "Individuell"-Kategorien anbieten
            // (siehe auch CostCategoryAllowsLeaseCostable, das dies serverseitig erzwingt).
            $individualCostCategories = $managementGroup->costCategories()
                ->wherePivot('allocation_key', 'individual')
                ->orderBy('name')
                ->get()
                ->map(fn ($c) => ['id' => $c->id, 'label' => $c->name])
                ->values();

            foreach ($managementGroup->managementUnits as $managementUnit) {
                $key = "management_unit:{$managementUnit->id}";
                $costables[$key] = '– '.$managementUnit->street.', '.$managementUnit->city;
                $billingIntervalsByCostable[$key] = $billingIntervalsByCostable["management_group:{$managementGroup->id}"];
                $costCategoriesByCostable[$key] = $allCostCategories;
                $loanAccountsByCostable[$key] = $loanAccounts;

                foreach ($managementUnit->rentalUnits as $rentalUnit) {
                    $key = "rental_unit:{$rentalUnit->id}";
                    $costables[$key] = '–– '.$rentalUnit->label().' ('.$managementUnit->street.')';
                    $billingIntervalsByCostable[$key] = $billingIntervalsByCostable["management_group:{$managementGroup->id}"];
                    $costCategoriesByCostable[$key] = $allCostCategories;
                    $loanAccountsByCostable[$key] = $loanAccounts;

                    // Nur für Kategorien mit Abrechnungsart "Individuell" nutzbar (siehe
                    // CostCategoryAllowsLeaseCostable).
                    foreach ($rentalUnit->leases as $lease) {
                        $key = "lease:{$lease->id}";
                        $costables[$key] = '––– '.$lease->tenantNames().' ('.$rentalUnit->label().')';
                        $billingIntervalsByCostable[$key] = $billingIntervalsByCostable["management_group:{$managementGroup->id}"];
                        $costCategoriesByCostable[$key] = $individualCostCategories;
                        $loanAccountsByCostable[$key] = $loanAccounts;
                    }
                }
            }
        }

        // Nur Kundenkonten sichtbarer Rechnungssteller – die Kundennummern fremder
        // Gruppen gehen den Benutzer nichts an.
        $accountsByIssuer = InvoiceIssuerAccount::whereIn('invoice_issuer_id', InvoiceIssuer::visibleTo($user)->select('id'))
            ->orderBy('customer_number')->get()
            ->groupBy('invoice_issuer_id')
            ->map(fn ($accounts) => $accounts->map(fn (InvoiceIssuerAccount $a) => [
                'id' => $a->id,
                'label' => $a->label(),
            ])->values());

        return [
            'invoiceIssuers' => InvoiceIssuer::visibleTo($user)->orderBy('name')->get(),
            'costCategories' => CostCategory::visibleTo($user)->orderBy('name')->get(),
            'costables' => $costables,
            'billingIntervalsByCostable' => $billingIntervalsByCostable,
            'accountsByIssuer' => $accountsByIssuer,
            'costCategoriesByCostable' => $costCategoriesByCostable,
            'loanAccountsByCostable' => $loanAccountsByCostable,
            'tagSuggestions' => app(RecordTags::class)->suggestions($user),
            // "Gehört zu Serie" (Konzept.md "#### Serie"): nur sichtbare Serien; das
            // Formular zeigt je Rechnungssteller nur dessen Serien an.
            'seriesOptions' => InvoiceSeries::visibleTo($user)->with('invoiceIssuer')->get()
                ->sortBy(fn (InvoiceSeries $series) => mb_strtolower($series->label()))
                ->map(fn (InvoiceSeries $series) => [
                    'id' => $series->id,
                    'issuer_id' => $series->invoice_issuer_id,
                    'label' => $series->label(),
                ])->values(),
        ];
    }

    /**
     * Kredite je Verwaltungsgruppe in einer Abfrage.
     *
     * @param  list<int>  $managementGroupIds  nur Verwaltungsgruppen mit aktivem Kontensystem
     * @return array<int, list<array{id: int, label: string}>>
     */
    private function loanAccountsByManagementGroup(array $managementGroupIds): array
    {
        if ($managementGroupIds === []) {
            return [];
        }

        return Account::whereIn('management_group_id', $managementGroupIds)
            ->where(Account::FIELD_TYPE, Account::TYPE_LOAN)
            ->orderBy('name')
            ->get()
            ->groupBy('management_group_id')
            ->map(fn ($accounts) => $accounts->map(fn (Account $account) => ['id' => $account->id, 'label' => $account->name])->values()->all())
            ->all();
    }

    /**
     * Zuordnung aus dem Formularwert "typ:id" (z. B. "management_unit:3"); 404, wenn es
     * sie nicht gibt. Die Berechtigung prüft der Aufrufer.
     */
    protected function costableFromFormValue(string $value): Model
    {
        [$type, $id] = array_pad(explode(':', $value, 2), 2, null);
        $class = $type === null ? null : Relation::getMorphedModel($type);

        abort_unless(in_array($class, [ManagementGroup::class, ManagementUnit::class, RentalUnit::class, Lease::class], true), 404);

        return $class::findOrFail($id);
    }
}
