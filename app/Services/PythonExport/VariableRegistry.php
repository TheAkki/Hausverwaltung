<?php

namespace App\Services\PythonExport;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Variablennamen der Datendatei je Datensatz: "rs1" für den ersten Rechnungssteller,
 * "mv3" für den dritten Mietvertrag. Die Namen hängen nur von der Reihenfolge im Export
 * ab, nie von IDs der Datenbank – so passt die Datei auf jeden anderen Server.
 */
final class VariableRegistry
{
    public const PERSONAL_GROUP = 'gp';

    public const SHARED_GROUP = 'gs';

    public const TENANT = 't';

    public const ISSUER = 'rs';

    public const ISSUER_ACCOUNT = 'ka';

    public const TEMPLATE = 'tp';

    public const MANAGEMENT_GROUP = 'vg';

    public const BILLING_INTERVAL = 'bi';

    public const ACCOUNT = 'ko';

    public const MANAGEMENT_UNIT = 've';

    public const RENTAL_UNIT = 'me';

    public const LEASE = 'mv';

    public const SERIES = 's';

    public const INVOICE = 'r';

    /** @var array<string, int> */
    private array $counters = [];

    /** @var array<string, string> */
    private array $names = [];

    public function assign(string $prefix, Model $model): string
    {
        $this->counters[$prefix] = ($this->counters[$prefix] ?? 0) + 1;

        return $this->names[$this->key($model)] = $prefix.$this->counters[$prefix];
    }

    /**
     * Die Variable eines schon exportierten Datensatzes, sonst null (z. B. ein Verweis
     * in eine Gruppe außerhalb des Umfangs).
     */
    public function of(?Model $model): ?PythonCode
    {
        $name = $model === null ? null : ($this->names[$this->key($model)] ?? null);

        return $name === null ? null : new PythonCode($name);
    }

    /**
     * Die Variable eines Datensatzes nach Klasse und ID – ohne ihn erst zu laden.
     *
     * @param  class-string<Model>  $class
     */
    public function ofId(string $class, int|string|null $id): ?PythonCode
    {
        $name = $id === null || $id === '' ? null : ($this->names[$class.':'.$id] ?? null);

        return $name === null ? null : new PythonCode($name);
    }

    /**
     * Die Variable zu einer Zuordnung wie "lease" und ihrer ID (costable_type/costable_id).
     */
    public function ofMorph(?string $type, int|string|null $id): ?PythonCode
    {
        $class = $type === null ? null : Relation::getMorphedModel($type);
        $name = $class === null || $id === null ? null : ($this->names[$class.':'.$id] ?? null);

        return $name === null ? null : new PythonCode($name);
    }

    private function key(Model $model): string
    {
        // Klassenname statt Morph-Alias: nicht jedes Modell steht in der Morph-Map.
        return $model::class.':'.$model->getKey();
    }
}
