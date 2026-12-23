<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FixedAsset;
use App\Models\ManagementGroup;
use App\Services\Depreciation\DepreciationSchedule;
use App\Services\Depreciation\FixedAssets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REST-API für das Anlageverzeichnis einer Verwaltungsgruppe (Konzept.md "####
 * Abschreibungen (AfA)"), gespiegelt von FixedAssetController (Web). Ein einzelnes
 * Anlagegut enthält seinen Abschreibungsplan ("plan"); die AfA eines Jahres liefert die
 * Steuerübersicht im Block "depreciation".
 */
class FixedAssetController extends Controller
{
    public function __construct(
        private readonly FixedAssets $assets,
        private readonly DepreciationSchedule $schedule,
    ) {}

    public function index(ManagementGroup $managementGroup): JsonResponse
    {
        $this->authorize('view', $managementGroup);

        return response()->json($managementGroup->fixedAssets()->orderBy('acquisition_date')->orderBy('id')->get());
    }

    public function show(FixedAsset $fixedAsset): JsonResponse
    {
        $this->authorize('view', $fixedAsset);

        return response()->json($this->withPlan($fixedAsset));
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['management_group_id' => ['required', 'integer']]);
        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($request->input('management_group_id'));
        $this->authorize('update', $managementGroup);

        $asset = $this->assets->create($managementGroup, $request->validate($this->assets->rules($managementGroup, $request->input('acquisition_date'))));

        return response()->json($this->withPlan($asset), 201);
    }

    public function update(Request $request, FixedAsset $fixedAsset): JsonResponse
    {
        $this->authorize('update', $fixedAsset);

        $asset = $this->assets->update($fixedAsset, $request->validate($this->assets->rules($fixedAsset->managementGroup, $request->input('acquisition_date'))));

        return response()->json($this->withPlan($asset));
    }

    public function destroy(FixedAsset $fixedAsset): JsonResponse
    {
        $this->authorize('update', $fixedAsset);

        $fixedAsset->delete();

        return response()->json(status: 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function withPlan(FixedAsset $asset): array
    {
        return [...$asset->fresh()->toArray(), 'plan' => $this->schedule->plan($asset)];
    }
}
