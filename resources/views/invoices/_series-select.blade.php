{{--
    "Gehört zu Serie" (Konzept.md "#### Serie"): nur für einmalige Rechnungen; angeboten
    werden die Serien des gewählten Rechnungsstellers. Die Rechnung bestimmt Betrag,
    Datum und Kategorien weiterhin selbst. $seriesOptions aus ProvidesInvoiceFormData.
--}}
@php
    $seriesField = \App\Models\InvoiceSeries::FIELD_SERIES;
    $selectedSeries = (string) old($seriesField, $invoice?->invoice_series_id);
@endphp
@if (! $invoice || $invoice->periodicity === \App\Models\Invoice::PERIODICITY_ONCE)
    <div id="{{ $seriesField }}_row">
        <x-input-label for="{{ $seriesField }}" :value="__('Gehört zu Serie (optional, nur einmalige Rechnungen)')" />
        <select id="{{ $seriesField }}" name="{{ $seriesField }}" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
            <option value="">{{ __('Keine Serie') }}</option>
            @foreach ($seriesOptions as $option)
                <option value="{{ $option['id'] }}" data-issuer="{{ $option['issuer_id'] }}" @selected($selectedSeries === (string) $option['id'])>{{ $option['label'] }}</option>
            @endforeach
        </select>
        <x-input-error :messages="$errors->get($seriesField)" class="mt-2" />
    </div>
    <script>
        (function () {
            const issuerSelect = document.getElementById('invoice_issuer_id');
            const seriesSelect = document.getElementById(@json($seriesField));
            if (! issuerSelect || ! seriesSelect) {
                return;
            }

            // Nur die Serien des gewählten Rechnungsstellers; eine unpassende Auswahl entfällt.
            function filterSeries() {
                for (const option of seriesSelect.options) {
                    if (option.value === '') {
                        continue;
                    }
                    option.hidden = option.dataset.issuer !== issuerSelect.value;
                    if (option.hidden && option.selected) {
                        seriesSelect.value = '';
                    }
                }
            }

            issuerSelect.addEventListener('change', filterSeries);
            filterSeries();
        })();
    </script>
@endif
