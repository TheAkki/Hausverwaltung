<?php

namespace App\Rules;

use App\Models\Tenant;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Ein Mieter wechselt die Benutzergruppe nur, solange er keinem Mietvertrag zugeordnet
 * ist (Konzept.md "### Mieter") – gezählt werden alle Mietverträge, auch solche, die der
 * Benutzer nicht sieht. Bleibt die Gruppe gleich, ist nichts zu prüfen.
 *
 * Verschiebt jemand eine ganze Verwaltungsgruppe, ziehen ihre Mieter samt Mietverträgen
 * mit um; das geschieht nicht über diese Regel, sondern über GroupOwnership.
 */
class TenantGroupChangeAllowed implements ValidationRule
{
    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value) || (int) $value === $this->tenant->user_group_id) {
            return;
        }

        if (self::hasLeases($this->tenant)) {
            $fail(self::message());
        }
    }

    public static function message(): string
    {
        return __('Der Mieter ist einem Mietvertrag zugeordnet und kann deshalb nicht in eine andere Gruppe verschoben werden. Kopiere ihn stattdessen.');
    }

    public static function hasLeases(Tenant $tenant): bool
    {
        return $tenant->leases()->exists();
    }
}
