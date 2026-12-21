<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Berichtsjahr einer Anfrage (Parameter "year", Standard: laufendes Jahr), für Webseiten
 * und API gleich geprüft.
 */
final class ReportYear
{
    public const PARAMETER = 'year';

    public const MIN = 1900;

    public const MAX = 2200;

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::PARAMETER => ['nullable', 'integer', 'min:'.self::MIN, 'max:'.self::MAX]];
    }

    /**
     * @throws ValidationException bei einem Jahr außerhalb MIN–MAX
     */
    public static function fromRequest(Request $request): int
    {
        $validated = $request->validate(self::rules());

        return (int) ($validated[self::PARAMETER] ?? now()->year);
    }
}
