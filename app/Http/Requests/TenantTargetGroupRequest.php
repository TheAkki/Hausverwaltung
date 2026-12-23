<?php

namespace App\Http\Requests;

use App\Models\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Gemeinsame Prüfung für „Mieter in andere Gruppe kopieren/verschieben“ (Weboberfläche
 * und API): Ziel ist eine andere Gruppe, in der der Benutzer schreiben darf.
 */
abstract class TenantTargetGroupRequest extends FormRequest
{
    public const FIELD_GROUP = 'user_group_id';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            self::FIELD_GROUP => [
                'bail', 'required', 'integer',
                Rule::in($this->user()->writableGroupIds()),
                Rule::notIn([$this->tenant()->user_group_id]),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            self::FIELD_GROUP.'.in' => __('Wähle eine Gruppe, in der du Mitglied bist.'),
            self::FIELD_GROUP.'.not_in' => __('Der Mieter gehört bereits zu dieser Gruppe.'),
        ];
    }

    public function targetGroupId(): int
    {
        return (int) $this->validated(self::FIELD_GROUP);
    }

    protected function tenant(): Tenant
    {
        return $this->route('tenant');
    }
}
