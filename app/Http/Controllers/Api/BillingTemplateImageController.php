<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Services\BillingTemplateImages;
use App\Support\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Weitere Bilder einer Abrechnungsvorlage über die API: hochladen (gleicher Name
 * ersetzt das Bild), abrufen und entfernen. Die Liste steht in der Vorlage (images).
 */
class BillingTemplateImageController extends Controller
{
    public function store(Request $request, BillingTemplate $billingTemplate, BillingTemplateImages $images): JsonResponse
    {
        $this->authorize('update', $billingTemplate);

        $validated = $request->validate(BillingTemplateImages::rules());
        $image = $images->put($billingTemplate, $request->file(BillingTemplateImages::FIELD_IMAGE), $validated[BillingTemplateImages::FIELD_NAME] ?? null);

        return response()->json($image, $image->wasRecentlyCreated ? 201 : 200);
    }

    public function show(BillingTemplate $billingTemplate, BillingTemplateImage $image): StreamedResponse
    {
        $this->authorize('view', $billingTemplate);
        $this->assertBelongsTo($image, $billingTemplate);

        return FileStorage::response($image->file_path, $image->original_name, inline: true);
    }

    public function destroy(BillingTemplate $billingTemplate, BillingTemplateImage $image, BillingTemplateImages $images): JsonResponse
    {
        $this->authorize('update', $billingTemplate);
        $this->assertBelongsTo($image, $billingTemplate);

        $images->remove($image);

        return response()->json(status: 204);
    }

    private function assertBelongsTo(BillingTemplateImage $image, BillingTemplate $billingTemplate): void
    {
        abort_unless($image->billing_template_id === $billingTemplate->id, 404);
    }
}
