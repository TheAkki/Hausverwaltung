<?php

namespace App\Http\Requests;

use App\Rules\TenantGroupChangeAllowed;

/**
 * „Mieter in andere Gruppe verschieben“: braucht Schreibrecht am Mieter und geht nur,
 * solange er keinem Mietvertrag zugeordnet ist (TenantGroupChangeAllowed).
 */
class MoveTenantRequest extends TenantTargetGroupRequest
{
    /** Eigene Fehlerablage, damit die Meldung bei ihrem Formular auf der Detailseite steht. */
    public const ERROR_BAG = 'moveTenant';

    protected $errorBag = self::ERROR_BAG;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->tenant());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules[self::FIELD_GROUP][] = new TenantGroupChangeAllowed($this->tenant());

        return $rules;
    }
}
