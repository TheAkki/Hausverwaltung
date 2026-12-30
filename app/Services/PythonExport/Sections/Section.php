<?php

namespace App\Services\PythonExport\Sections;

use App\Services\PythonExport\ExportContext;
use App\Services\PythonExport\PythonLiteral;
use App\Services\PythonExport\PythonScript;
use Illuminate\Database\Eloquent\Model;

/**
 * Ein Abschnitt der Datendatei (z. B. Stammdaten oder Rechnungen). Die Werte kommen
 * roh aus der Datenbank (getRawOriginal), damit Casts wie Enums oder Datumsobjekte das
 * Ergebnis nicht verändern; die Helfer wandeln sie in die Form der API.
 */
abstract class Section
{
    public function __construct(protected readonly ExportContext $context) {}

    abstract public function write(): void;

    protected function script(): PythonScript
    {
        return $this->context->script;
    }

    protected static function raw(Model $model, string $field): mixed
    {
        return $model->getRawOriginal($field);
    }

    protected static function text(Model $model, string $field): ?string
    {
        $value = self::raw($model, $field);

        return $value === null ? null : (string) $value;
    }

    protected static function flag(Model $model, string $field): bool
    {
        return (bool) self::raw($model, $field);
    }

    protected static function date(Model $model, string $field): ?string
    {
        return PythonLiteral::date(self::raw($model, $field));
    }

    protected static function money(Model $model, string $field): ?float
    {
        return PythonLiteral::money(self::raw($model, $field));
    }

    protected static function integer(Model $model, string $field): ?int
    {
        $value = self::raw($model, $field);

        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Textfelder eines Datensatzes als benannte Argumente (leere entfallen).
     *
     * @param  list<string>  $fields
     * @return array<string, ?string>
     */
    protected static function texts(Model $model, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = self::text($model, $field);
        }

        return $values;
    }
}
