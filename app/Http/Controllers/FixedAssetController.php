<?php

namespace App\Http\Controllers;

use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Services\Depreciation\DepreciationSchedule;
use App\Services\Depreciation\FixedAssets;
use App\Support\PageSection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Anlageverzeichnis einer Verwaltungsgruppe (Konzept.md "#### Abschreibungen (AfA)"):
 * Anlagegüter auflisten, mit Abschreibungsplan anzeigen, anlegen, bearbeiten, löschen.
 * Validierung: FixedAssets (eine Logik für Web, API und Seeder).
 */
class FixedAssetController extends Controller
{
    public function __construct(
        private readonly FixedAssets $assets,
        private readonly DepreciationSchedule $schedule,
    ) {}

    public function index(Request $request, ManagementGroup $managementGroup): View
    {
        $this->authorize('view', $managementGroup);
        $year = now()->year;

        $assets = $managementGroup->fixedAssets()->with('managementUnit', 'invoice')
            ->orderBy('acquisition_date')->orderBy('id')->get()
            ->map(fn (FixedAsset $asset) => ['asset' => $asset, 'current' => $this->schedule->forYear($asset, $year)]);

        return view('fixed-assets.index', [
            'managementGroup' => $managementGroup,
            'assets' => $assets,
            'year' => $year,
            'canEdit' => $request->user()->can('update', $managementGroup),
        ]);
    }

    public function show(Request $request, FixedAsset $fixedAsset): View
    {
        $this->authorize('view', $fixedAsset);

        return view('fixed-assets.show', [
            'asset' => $fixedAsset->load('managementGroup', 'managementUnit', 'invoice'),
            'plan' => $this->schedule->plan($fixedAsset),
            'canEdit' => $request->user()->can('update', $fixedAsset),
        ]);
    }

    public function create(Request $request): View
    {
        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($request->query('management_group_id'));
        $this->authorize('update', $managementGroup);
        $invoice = $this->requestedInvoice($request, $managementGroup);

        return view('fixed-assets.create', [
            'managementGroup' => $managementGroup,
            'invoice' => $invoice,
            'asset' => new FixedAsset($invoice === null
                ? ['type' => FixedAsset::TYPE_MOVABLE]
                : $this->assets->defaultsFromInvoice($invoice)),
            'managementUnits' => $managementGroup->managementUnits()->orderBy('street')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['management_group_id' => ['required', 'integer']]);
        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($request->input('management_group_id'));
        $this->authorize('update', $managementGroup);

        $asset = $this->assets->create($managementGroup, $request->validate($this->assets->rules($managementGroup, $request->input('acquisition_date'))));

        return redirect()->route('fixed-assets.show', $asset);
    }

    public function edit(FixedAsset $fixedAsset): View
    {
        $this->authorize('update', $fixedAsset);

        return view('fixed-assets.edit', [
            'managementGroup' => $fixedAsset->managementGroup,
            'invoice' => $fixedAsset->invoice,
            'asset' => $fixedAsset,
            'managementUnits' => $fixedAsset->managementGroup->managementUnits()->orderBy('street')->get(),
        ]);
    }

    public function update(Request $request, FixedAsset $fixedAsset): RedirectResponse
    {
        $this->authorize('update', $fixedAsset);

        $this->assets->update($fixedAsset, $request->validate($this->assets->rules($fixedAsset->managementGroup, $request->input('acquisition_date'))));

        return redirect()->route('fixed-assets.show', $fixedAsset);
    }

    public function destroy(FixedAsset $fixedAsset): RedirectResponse
    {
        $this->authorize('update', $fixedAsset);
        $managementGroup = $fixedAsset->managementGroup;

        $fixedAsset->delete();

        return redirect()->route('fixed-assets.index', $managementGroup)->withFragment(PageSection::FIXED_ASSETS);
    }

    /**
     * Rechnung aus der Adresse (?invoice_id=, Link auf der Rechnungsseite) – nur, wenn sie
     * zur Verwaltungsgruppe gehört.
     */
    private function requestedInvoice(Request $request, ManagementGroup $managementGroup): ?Invoice
    {
        $id = filter_var($request->query('invoice_id'), FILTER_VALIDATE_INT);
        $invoice = $id === false ? null : Invoice::find($id);

        return $invoice !== null && FixedAssets::invoiceBelongsTo($invoice, $managementGroup) ? $invoice : null;
    }
}
