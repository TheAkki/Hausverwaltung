<?php

namespace App\Http\Controllers;

use App\Models\CostCategory;
use App\Services\CostCategoryCreator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Manages Kostenkategorien (cost categories): lists them and toggles their billing
 * relevance. The systemweiten Kategorien (CostCategorySeeder, user_group_id null) sind
 * für jeden sichtbar, aber nur eigene (dem Account des Nutzers zugeordnete) Kategorien
 * lassen sich bearbeiten – siehe CostCategoryPolicy.
 */
class CostCategoryController extends Controller
{
    /** Schlüssel des Abschnitts der systemweiten Kategorien (ohne Benutzergruppe). */
    private const SYSTEM_SECTION = 'system';

    public function __construct()
    {
        $this->authorizeResource(CostCategory::class, 'costCategory');
    }

    /**
     * Liste der Kategorien, gruppiert nach Herkunft: zuerst die systemweiten, dann je
     * Benutzergruppe (alphabetisch). Innerhalb eines Abschnitts nach Namen sortiert, so
     * stehen Unterkategorien unter ihrer Überkategorie.
     */
    public function index(Request $request): View
    {
        $costCategories = CostCategory::visibleTo($request->user())->with('userGroup')->orderBy('name')->get();

        return view('cost-categories.index', ['sections' => $this->sectionsByOrigin($costCategories)]);
    }

    /**
     * @param  Collection<int, CostCategory>  $costCategories  nach Namen sortiert
     * @return list<array{label: string, categories: Collection<int, CostCategory>, names: list<string>}>
     */
    private function sectionsByOrigin(Collection $costCategories): array
    {
        return $costCategories
            ->groupBy(fn (CostCategory $category) => $category->user_group_id ?? self::SYSTEM_SECTION)
            ->map(fn (Collection $categories) => [
                'label' => $categories->first()->userGroup?->name ?? __('Systemweit'),
                'system' => $categories->first()->user_group_id === null,
                'categories' => $categories->values(),
                'names' => $categories->pluck('name')->all(),
            ])
            ->sortBy([['system', 'desc'], fn (array $a, array $b) => strcasecmp($a['label'], $b['label'])])
            ->map(fn (array $section) => collect($section)->except('system')->all())
            ->values()
            ->all();
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request): View
    {
        $userGroups = $request->user()->writableGroups();
        // Every category the user can see is offered as a possible Überkategorie – not
        // just Hauptkategorien – since the Schachteltiefe is unbounded (Konzept.md
        // "### Kosten"): a subcategory may itself be nested under further.
        $parentOptions = CostCategory::visibleTo($request->user())->orderBy('name')->get();

        return view('cost-categories.create', compact('userGroups', 'parentOptions'));
    }

    /**
     * Store a newly created resource in storage. An optional "parent_id" turns this
     * into a subcategory: its full name becomes "<Überkategorie>::<name>" (unbounded
     * nesting), with is_relevant_for_billing/is_tax_relevant then derived from its
     * Hauptkategorie by CostCategoryObserver – whatever is submitted for those two
     * fields is ignored in that case.
     */
    public function store(Request $request, CostCategoryCreator $creator): RedirectResponse
    {
        $validated = $request->validate([
            'user_group_id' => ['required', 'integer', Rule::in($request->user()->writableGroupIds())],
            'parent_id' => ['nullable', 'integer', 'exists:cost_categories,id'],
            'name' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                if (str_contains($value, CostCategory::SEPARATOR)) {
                    $fail(__('Der Name darf ":separator" nicht enthalten – das ist das Trennzeichen für Unterkategorien.', ['separator' => CostCategory::SEPARATOR]));
                }
            }],
            'is_relevant_for_billing' => ['boolean'],
            'is_tax_relevant' => ['boolean'],
            CostCategory::FIELD_LOAN_REPAYMENT => ['boolean'],
        ]);

        $parent = null;
        if ($validated['parent_id'] ?? null) {
            $parent = CostCategory::findOrFail($validated['parent_id']);
            $this->authorize('view', $parent);
        }

        $creator->create($validated, $request->boolean('is_relevant_for_billing'), $request->boolean('is_tax_relevant'), $parent, $request->boolean(CostCategory::FIELD_LOAN_REPAYMENT));

        return redirect()->route('cost-categories.index');
    }

    /**
     * Update the specified resource in storage. For a subcategory, the submitted
     * is_relevant_for_billing/is_tax_relevant are silently overridden by
     * CostCategoryObserver (they always mirror its Hauptkategorie) – the index view
     * disables those toggles for subcategory rows so this never surprises a user.
     */
    public function update(Request $request, CostCategory $costCategory): RedirectResponse
    {
        $request->validate([
            'is_relevant_for_billing' => ['boolean'],
            'is_tax_relevant' => ['boolean'],
            CostCategory::FIELD_LOAN_REPAYMENT => ['boolean'],
        ]);

        $costCategory->update([
            'is_relevant_for_billing' => $request->boolean('is_relevant_for_billing'),
            'is_tax_relevant' => $request->boolean('is_tax_relevant'),
            // "Tilgung" nur mit Angabe – ältere Formulare und Clients senden es nicht.
            ...($request->has(CostCategory::FIELD_LOAN_REPAYMENT)
                ? [CostCategory::FIELD_LOAN_REPAYMENT => $request->boolean(CostCategory::FIELD_LOAN_REPAYMENT)]
                : []),
        ]);

        return redirect()->route('cost-categories.index');
    }
}
