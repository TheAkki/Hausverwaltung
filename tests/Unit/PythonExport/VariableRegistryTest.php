<?php

// KI-generiert

namespace Tests\Unit\PythonExport;

use App\Models\Lease;
use App\Models\Tenant;
use App\Services\PythonExport\VariableRegistry;
use Tests\TestCase;

class VariableRegistryTest extends TestCase
{
    private function model(string $class, int $id): mixed
    {
        $model = new $class;
        $model->id = $id;

        return $model;
    }

    public function test_names_count_per_prefix_and_ignore_database_ids(): void
    {
        $vars = new VariableRegistry;

        $this->assertSame('mv1', $vars->assign(VariableRegistry::LEASE, $this->model(Lease::class, 40)));
        $this->assertSame('mv2', $vars->assign(VariableRegistry::LEASE, $this->model(Lease::class, 7)));
        $this->assertSame('t1', $vars->assign(VariableRegistry::TENANT, $this->model(Tenant::class, 40)));
    }

    public function test_variables_are_found_by_model_id_and_morph_type(): void
    {
        $vars = new VariableRegistry;
        $lease = $this->model(Lease::class, 40);
        $vars->assign(VariableRegistry::LEASE, $lease);
        $vars->assign(VariableRegistry::TENANT, $this->model(Tenant::class, 40));

        $this->assertSame('mv1', $vars->of($lease)?->code);
        $this->assertSame('mv1', $vars->ofId(Lease::class, 40)?->code);
        $this->assertSame('mv1', $vars->ofMorph('lease', '40')?->code);
        $this->assertSame('t1', $vars->ofId(Tenant::class, 40)?->code);
    }

    public function test_unknown_records_have_no_variable(): void
    {
        $vars = new VariableRegistry;

        $this->assertNull($vars->of(null));
        $this->assertNull($vars->of($this->model(Lease::class, 1)));
        $this->assertNull($vars->ofId(Lease::class, null));
        $this->assertNull($vars->ofId(Lease::class, ''));
        $this->assertNull($vars->ofMorph(null, 1));
        $this->assertNull($vars->ofMorph('lease', null));
        $this->assertNull($vars->ofMorph('unbekannt', 1));
    }
}
