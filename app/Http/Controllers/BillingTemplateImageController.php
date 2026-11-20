<?php

namespace App\Http\Controllers;

use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Services\BillingTemplateImages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Weitere Bilder einer Abrechnungsvorlage hochladen und entfernen (Konzept.md
 * "#### Template"); im Template als $images['name'] verfügbar.
 */
class BillingTemplateImageController extends Controller
{
    public function store(Request $request, BillingTemplate $billingTemplate, BillingTemplateImages $images): RedirectResponse
    {
        $this->authorize('update', $billingTemplate);

        $validated = $request->validate(BillingTemplateImages::rules());
        $image = $images->put($billingTemplate, $request->file(BillingTemplateImages::FIELD_IMAGE), $validated[BillingTemplateImages::FIELD_NAME] ?? null);

        return redirect()->route('billing-templates.edit', $billingTemplate)
            ->with('image_status', __('Bild „:name“ gespeichert.', ['name' => $image->name]));
    }

    public function destroy(BillingTemplate $billingTemplate, BillingTemplateImage $image, BillingTemplateImages $images): RedirectResponse
    {
        $this->authorize('update', $billingTemplate);
        abort_unless($image->billing_template_id === $billingTemplate->id, 404);

        $images->remove($image);

        return redirect()->route('billing-templates.edit', $billingTemplate)
            ->with('image_status', __('Bild „:name“ entfernt.', ['name' => $image->name]));
    }
}
