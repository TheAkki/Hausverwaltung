<?php

namespace App\Services\PythonExport\Sections;

use App\Models\Account;
use App\Models\BillingInterval;
use App\Models\Landlord;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Services\PythonExport\PythonCode;
use App\Services\PythonExport\VariableRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Verwaltungsstruktur: Verwaltungsgruppen mit abweichendem Vermieter,
 * Abrechnungsintervallen, Konten, Abrechnungsschlüsseln und Wartungsverträgen, dazu
 * Verwaltungs- und Mieteinheiten.
 */
final class StructureSection extends Section
{
    private const ALLOCATION_KEYS_TABLE = 'management_group_cost_category';

    public function write(): void
    {
        foreach ($this->context->managementGroups() as $managementGroup) {
            $this->script()->section(__('Verwaltungsgruppe: :name', ['name' => $managementGroup->description]));
            $this->managementGroup($managementGroup);
            $this->billingIntervals($managementGroup);
            $this->accounts($managementGroup);
            $this->allocationKeys($managementGroup);
            $this->maintenanceContracts($managementGroup);
            $this->units($managementGroup);
        }
    }

    private function managementGroup(ManagementGroup $managementGroup): void
    {
        $mode = self::text($managementGroup, 'variable_cost_forecast_mode');
        $variable = $this->context->vars->assign(VariableRegistry::MANAGEMENT_GROUP, $managementGroup);
        $this->script()->call($variable, 'management_group', [
            $this->context->vars->of($managementGroup->userGroup), (string) self::text($managementGroup, 'description'),
        ], [
            'kontosystem_enabled' => self::flag($managementGroup, 'kontosystem_enabled'),
            'variable_cost_forecast_mode' => $mode === ManagementGroup::VARIABLE_FORECAST_LAST_BOOKING ? null : $mode,
            'billing_start' => self::date($managementGroup, 'billing_start'),
        ]);

        $landlord = Landlord::where('management_group_id', $managementGroup->id)->first();
        if ($landlord !== null) {
            $this->script()->call(null, 'management_group_landlord', [new PythonCode($variable)],
                self::texts($landlord, GroupSection::LANDLORD_FIELDS));
        }
    }

    private function billingIntervals(ManagementGroup $managementGroup): void
    {
        foreach (BillingInterval::where('management_group_id', $managementGroup->id)->orderBy('start_date')->orderBy('id')->get() as $interval) {
            $this->script()->call($this->context->vars->assign(VariableRegistry::BILLING_INTERVAL, $interval), 'billing_interval',
                [$this->context->vars->of($managementGroup), self::date($interval, 'start_date'), self::date($interval, 'end_date')],
                ['description' => self::text($interval, 'description')]);
        }
    }

    private function accounts(ManagementGroup $managementGroup): void
    {
        foreach (Account::where('management_group_id', $managementGroup->id)->orderBy('id')->get() as $account) {
            $this->script()->call($this->context->vars->assign(VariableRegistry::ACCOUNT, $account), 'account',
                [$this->context->vars->of($managementGroup), (string) $account->name, self::date($account, 'start_date')], [
                    'initial_balance' => self::money($account, 'initial_balance') ?? 0.0,
                    'account_type' => self::text($account, 'type'),
                    'description' => self::text($account, 'description'),
                    'is_default' => self::flag($account, 'is_default'),
                ]);
        }
    }

    private function allocationKeys(ManagementGroup $managementGroup): void
    {
        $rows = DB::table(self::ALLOCATION_KEYS_TABLE)->where('management_group_id', $managementGroup->id)->orderBy('id')->get();

        foreach ($rows as $row) {
            $name = $this->context->categoryName($row->cost_category_id);

            if ($name !== null) {
                $this->script()->call(null, 'allocation_key', [$this->context->vars->of($managementGroup), $name, (string) $row->allocation_key]);
            }
        }
    }

    private function maintenanceContracts(ManagementGroup $managementGroup): void
    {
        foreach (MaintenanceContract::where('management_group_id', $managementGroup->id)->orderBy('id')->get() as $contract) {
            $this->script()->call(null, 'maintenance_contract', [
                $this->context->vars->of($managementGroup), (string) $contract->name, (string) self::text($contract, 'type'),
                (string) self::text($contract, 'provider'), self::date($contract, 'start_date'),
            ], ['end_date' => self::date($contract, 'end_date')]);
        }
    }

    private function units(ManagementGroup $managementGroup): void
    {
        foreach (ManagementUnit::where('management_group_id', $managementGroup->id)->orderBy('id')->get() as $unit) {
            $this->script()->call($this->context->vars->assign(VariableRegistry::MANAGEMENT_UNIT, $unit), 'management_unit', [
                $this->context->vars->of($managementGroup), (string) $unit->street, (string) $unit->postal_code, (string) $unit->city,
            ], ['description' => self::text($unit, 'description')]);

            foreach (RentalUnit::where('management_unit_id', $unit->id)->orderBy('id')->get() as $rentalUnit) {
                $size = self::raw($rentalUnit, 'size');
                $this->script()->call($this->context->vars->assign(VariableRegistry::RENTAL_UNIT, $rentalUnit), 'rental_unit', [
                    $this->context->vars->of($unit), (string) self::text($rentalUnit, 'type'), self::text($rentalUnit, 'description'),
                ], [
                    'size' => $size === null || $size === '' ? null : (float) $size,
                    'floor' => self::text($rentalUnit, 'floor'),
                    'is_relevant_for_billing' => self::flag($rentalUnit, 'is_relevant_for_billing'),
                ]);
            }
        }
    }
}
