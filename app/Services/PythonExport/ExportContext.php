<?php

namespace App\Services\PythonExport;

use App\Models\CostCategory;
use App\Models\Group;
use App\Models\ManagementGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Was alle Abschnitte des Exports teilen: das entstehende Skript, die Variablennamen,
 * die Dateien und die Hinweise (Datensätze, die nicht oder nur teilweise exportiert
 * werden konnten).
 */
final class ExportContext
{
    public readonly PythonScript $script;

    public readonly VariableRegistry $vars;

    public readonly ExportFiles $files;

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<int, string>|null */
    private ?array $categoryNames = null;

    /** @var Collection<int, ManagementGroup>|null */
    private ?Collection $managementGroups = null;

    /**
     * @param  Collection<int, Group>  $groups  persönliche Gruppe zuerst
     */
    public function __construct(public readonly Collection $groups, public readonly ?int $personalGroupId)
    {
        $this->script = new PythonScript;
        $this->vars = new VariableRegistry;
        $this->files = new ExportFiles;
    }

    /**
     * @return list<int>
     */
    public function groupIds(): array
    {
        return $this->groups->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Die Verwaltungsgruppen aller exportierten Gruppen, in der Reihenfolge der Gruppen.
     *
     * @return Collection<int, ManagementGroup>
     */
    public function managementGroups(): Collection
    {
        return $this->managementGroups ??= ManagementGroup::whereIn('user_group_id', $this->groupIds())
            ->orderBy('id')->get()
            ->sortBy(fn (ManagementGroup $group) => array_search((int) $group->user_group_id, $this->groupIds(), true))
            ->values();
    }

    public function categoryName(int|string|null $id): ?string
    {
        $this->categoryNames ??= CostCategory::pluck('name', 'id')->map(fn ($name) => (string) $name)->all();

        return $id === null ? null : ($this->categoryNames[(int) $id] ?? null);
    }

    /**
     * Variable eines Datensatzes; fehlt sie (Verweis außerhalb des Umfangs), wird ein
     * Hinweis vermerkt und null geliefert.
     */
    public function ref(?Model $model, string $what): ?PythonCode
    {
        if ($model === null) {
            return null;
        }

        $variable = $this->vars->of($model);

        if ($variable === null) {
            $this->warn(__(':what verweist auf einen Datensatz außerhalb des Exports (:type :id).', [
                'what' => $what, 'type' => class_basename($model), 'id' => $model->getKey(),
            ]));
        }

        return $variable;
    }

    /**
     * Legt eine Datei ab; fehlt sie im Speicher, wird ein Hinweis vermerkt.
     */
    public function file(string $folder, ?string $storagePath, ?string $originalName, string $what): ?string
    {
        if ($storagePath === null || $storagePath === '') {
            return null;
        }

        $path = $this->files->add($folder, $storagePath, $originalName);

        if ($path === null) {
            $this->warn(__(':what: Datei ":name" fehlt im Speicher und wurde nicht exportiert.', [
                'what' => $what, 'name' => ExportFiles::safeName((string) $originalName, $storagePath),
            ]));
        }

        return $path;
    }

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
        $this->script->comment(__('Hinweis: :message', ['message' => $message]));
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }
}
