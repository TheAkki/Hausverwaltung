<?php

namespace App\Http\Requests;

/**
 * „Mieter in andere Gruppe kopieren“: Lesen am Original genügt (wie beim
 * Rechnungssteller); auf Wunsch kommen seine Dokumente mit.
 */
class CopyTenantRequest extends TenantTargetGroupRequest
{
    public const FIELD_DOCUMENTS = 'with_documents';

    /** Eigene Fehlerablage, damit die Meldung bei ihrem Formular auf der Detailseite steht. */
    public const ERROR_BAG = 'copyTenant';

    protected $errorBag = self::ERROR_BAG;

    public function authorize(): bool
    {
        return $this->user()->can('view', $this->tenant());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), self::FIELD_DOCUMENTS => ['sometimes', 'boolean']];
    }

    public function withDocuments(): bool
    {
        return (bool) ($this->validated()[self::FIELD_DOCUMENTS] ?? false);
    }
}
