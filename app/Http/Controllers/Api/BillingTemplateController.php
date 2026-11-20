<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingTemplate;
use App\Services\BillingTemplateImages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * REST-API-CRUD für Abrechnungsvorlagen, gespiegelt von BillingTemplateController
 * (ohne Vorschau/Prüfung/Duplizieren). Kopf- und Fußbild können beim Anlegen
 * mitgeschickt oder per eigenem POST-Endpunkt ersetzt werden, da PHP
 * multipart/form-data bei PUT nicht auswertet. Weitere Bilder:
 * BillingTemplateImageController. Antworten enthalten die weiteren Bilder (images).
 */
class BillingTemplateController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(BillingTemplate::class, 'billingTemplate', ['except' => ['storeHeaderImage', 'storeFooterImage']]);
    }

    public function index(Request $request): JsonResponse
    {
        $groupIds = $request->user()->groups->pluck('id');

        return response()->json(
            BillingTemplate::with('images')
                ->where(fn ($query) => $query->whereNull('user_group_id')->orWhereIn('user_group_id', $groupIds))
                ->orderBy('name')->get()
        );
    }

    public function store(Request $request, BillingTemplateImages $images): JsonResponse
    {
        $validated = $request->validate([...$this->rules($request), ...BillingTemplateImages::slotRules()]);

        $template = BillingTemplate::create([
            ...collect($validated)->except(array_keys(BillingTemplateImages::slotRules()))->all(),
            // Wie im Web: "Standard" ist der systemweiten Vorlage vorbehalten.
            'is_default' => false,
            ...$images->slotValues($request),
        ]);

        return response()->json($template->load('images'), 201);
    }

    public function show(BillingTemplate $billingTemplate): JsonResponse
    {
        return response()->json($billingTemplate->load('images'));
    }

    public function update(Request $request, BillingTemplate $billingTemplate, BillingTemplateImages $images): JsonResponse
    {
        $validated = $request->validate([...$this->rules($request), ...BillingTemplateImages::slotRules()]);

        $billingTemplate->update([
            ...collect($validated)->except(array_keys(BillingTemplateImages::slotRules()))->all(),
            'is_default' => false,
            ...$images->slotValues($request, $billingTemplate),
        ]);

        return response()->json($billingTemplate->load('images'));
    }

    public function destroy(BillingTemplate $billingTemplate): JsonResponse
    {
        // Die Bilddateien entfernt BillingTemplateObserver.
        $billingTemplate->delete();

        return response()->json(status: 204);
    }

    public function storeHeaderImage(Request $request, BillingTemplate $billingTemplate, BillingTemplateImages $images): JsonResponse
    {
        return $this->storeSlotImage($request, $billingTemplate, $images, 'header_image');
    }

    public function storeFooterImage(Request $request, BillingTemplate $billingTemplate, BillingTemplateImages $images): JsonResponse
    {
        return $this->storeSlotImage($request, $billingTemplate, $images, 'footer_image');
    }

    private function storeSlotImage(Request $request, BillingTemplate $billingTemplate, BillingTemplateImages $images, string $field): JsonResponse
    {
        $this->authorize('update', $billingTemplate);

        $request->validate([$field => ['required', ...BillingTemplateImages::imageRules()]]);
        $images->putSlot($billingTemplate, BillingTemplateImages::SLOTS[$field], $request->file($field));

        return response()->json($billingTemplate->load('images'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(Request $request): array
    {
        return [
            'user_group_id' => ['required', 'integer', Rule::in($request->user()->groups->pluck('id'))],
            'name' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'css_content' => ['nullable', 'string'],
            'header' => ['nullable', 'string'],
            'footer' => ['nullable', 'string'],
        ];
    }
}
