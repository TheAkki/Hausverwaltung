<?php

namespace App\Services\PythonExport\Sections;

use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Landlord;
use App\Services\PythonExport\VariableRegistry;

/**
 * Gruppen, ihr Vermieter und ihre Dokumenten-Warnung. Die persönliche Gruppe des
 * exportierten Benutzers wird beim Import zur persönlichen Gruppe dessen, der importiert;
 * jede andere Gruppe wird über ihren Namen gefunden oder angelegt – so hängt die Datei
 * nicht am exportierten Konto.
 */
final class GroupSection extends Section
{
    public const LANDLORD_FIELDS = ['salutation', 'first_name', 'name', 'company_name', 'street', 'postal_code', 'city',
        'email', 'phone', 'mobile_phone', 'iban', 'bic', 'notes'];

    public function write(): void
    {
        $this->script()->section(__('Gruppen'));

        foreach ($this->context->groups as $group) {
            $this->group($group);
            $this->landlord($group);
            $this->documentWarnings($group);
        }
    }

    private function group(Group $group): void
    {
        if ($group->id === $this->context->personalGroupId) {
            $this->script()->call($this->context->vars->assign(VariableRegistry::PERSONAL_GROUP, $group), 'personal_group');

            return;
        }

        $this->script()->call($this->context->vars->assign(VariableRegistry::SHARED_GROUP, $group), 'group',
            [(string) $group->name], ['create' => true, 'description' => self::text($group, 'description')]);
    }

    private function landlord(Group $group): void
    {
        $landlord = Landlord::where('user_group_id', $group->id)->whereNull('management_group_id')->first();

        if ($landlord !== null) {
            $this->script()->call(null, 'group_landlord', [$this->context->vars->of($group)], self::texts($landlord, self::LANDLORD_FIELDS));
        }
    }

    private function documentWarnings(Group $group): void
    {
        $warnings = GroupDocumentWarning::where('group_id', $group->id)->orderBy('id')->get();

        if ($warnings->isEmpty()) {
            return;
        }

        $settings = [];
        foreach ($warnings as $warning) {
            $settings[(string) self::raw($warning, 'slot')] = [
                'active' => self::flag($warning, 'active'),
                'warning_start' => (string) self::raw($warning, 'warning_start'),
            ];
        }

        $this->script()->call(null, 'document_warnings', [$this->context->vars->of($group), $settings]);
    }
}
