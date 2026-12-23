{{-- Anlagegüter mit dieser Rechnung als Beleg (Konzept.md "#### Abschreibungen (AfA)"); nur für Rechnungen einer Verwaltungsgruppe. --}}
@php($assetGroup = $invoice->managementGroup())
@if ($assetGroup !== null && ($invoice->fixedAssets->isNotEmpty() || $canEdit))
    <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-invoice-fixed-assets>
        <div class="flex justify-between items-center mb-3">
            <h3 class="font-semibold">{{ __('Anlagegüter') }}</h3>
            @if ($canEdit)
                <a href="{{ route('fixed-assets.create', ['management_group_id' => $assetGroup->id, 'invoice_id' => $invoice->id]) }}" class="text-sm text-gray-600 hover:underline">{{ __('Anlagegut anlegen') }}</a>
            @endif
        </div>
        @if ($invoice->fixedAssets->isEmpty())
            <p class="text-sm text-gray-500">{{ __('Wird die Anschaffung über mehrere Jahre abgeschrieben, hier ein Anlagegut anlegen.') }}</p>
        @else
            <ul class="text-sm divide-y">
                @foreach ($invoice->fixedAssets as $fixedAsset)
                    <li class="py-2 flex justify-between">
                        <a href="{{ route('fixed-assets.show', $fixedAsset) }}" class="hover:underline">{{ $fixedAsset->description }}</a>
                        <span>{{ euro($fixedAsset->acquisition_cost) }} €</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
