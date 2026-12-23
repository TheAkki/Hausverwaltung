{{-- Felder eines Anlageguts (Anlegen und Bearbeiten). $asset: das Anlagegut (beim Anlegen neu, mit Vorbelegung), $invoice: verknüpfte bzw. vorgewählte Rechnung oder null. --}}
<div>
    <x-input-label for="type" :value="__('Art')" />
    <select id="type" name="type" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
        @foreach (\App\Models\FixedAsset::typeLabels() as $value => $label)
            <option value="{{ $value }}" @selected(old('type', $asset->type) === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <p class="text-xs text-gray-500 mt-1">{{ __('Beim Gebäude nur den Gebäudeanteil erfassen; Grund und Boden wird nicht abgeschrieben.') }}</p>
    <x-input-error :messages="$errors->get('type')" class="mt-2" />
</div>

<div>
    <x-input-label for="description" :value="__('Bezeichnung')" />
    <x-text-input id="description" name="description" type="text" class="mt-1 block w-full" maxlength="{{ \App\Services\Depreciation\FixedAssets::MAX_DESCRIPTION }}" :value="old('description', $asset->description)" required />
    <x-input-error :messages="$errors->get('description')" class="mt-2" />
</div>

<div>
    <x-input-label for="acquisition_date" :value="__('Anschaffungsdatum')" />
    <x-text-input id="acquisition_date" name="acquisition_date" type="date" class="mt-1 block w-full" :value="old('acquisition_date', $asset->acquisition_date?->toDateString())" required />
    <x-input-error :messages="$errors->get('acquisition_date')" class="mt-2" />
</div>

<div>
    <x-input-label for="acquisition_cost" :value="__('Anschaffungskosten')" />
    <x-money-input id="acquisition_cost" name="acquisition_cost" :value="old('acquisition_cost', $asset->acquisition_cost)" required />
    <p class="text-xs text-gray-500 mt-1">{{ __('Einschließlich Nebenkosten; ohne Vorsteuerabzug der Bruttobetrag.') }}</p>
    <x-input-error :messages="$errors->get('acquisition_cost')" class="mt-2" />
</div>

<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
    <div>
        <x-input-label for="useful_life_years" :value="__('Nutzungsdauer in Jahren')" />
        <x-text-input id="useful_life_years" name="useful_life_years" type="number" min="{{ \App\Services\Depreciation\FixedAssets::MIN_USEFUL_LIFE }}" max="{{ config('depreciation.max_useful_life_years') }}" step="1" class="mt-1 block w-full" :value="old('useful_life_years', $asset->useful_life_years)" />
        <x-input-error :messages="$errors->get('useful_life_years')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="depreciation_rate" :value="__('oder AfA-Satz in Prozent')" />
        <x-text-input id="depreciation_rate" name="depreciation_rate" type="text" inputmode="decimal" class="mt-1 block w-full" :value="old('depreciation_rate', $asset->depreciation_rate === null ? null : money_input($asset->depreciation_rate))" />
        <x-input-error :messages="$errors->get('depreciation_rate')" class="mt-2" />
    </div>
</div>
<p class="text-xs text-gray-500 -mt-2">{{ __('Genau eines von beiden angeben, z. B. 10 Jahre für eine Einbauküche oder 2 % für ein Wohngebäude.') }}</p>

@if ($managementUnits->isNotEmpty())
    <div>
        <x-input-label for="management_unit_id" :value="__('Verwaltungseinheit (optional)')" />
        <select id="management_unit_id" name="management_unit_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
            <option value="">{{ __('keine') }}</option>
            @foreach ($managementUnits as $unit)
                <option value="{{ $unit->id }}" @selected((int) old('management_unit_id', $asset->management_unit_id) === $unit->id)>{{ $unit->street }}, {{ $unit->city }}</option>
            @endforeach
        </select>
        <x-input-error :messages="$errors->get('management_unit_id')" class="mt-2" />
    </div>
@endif

@if ($invoice !== null)
    <div>
        <x-input-label for="invoice_id" :value="__('Rechnung (Beleg)')" />
        <select id="invoice_id" name="invoice_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
            <option value="">{{ __('keine') }}</option>
            <option value="{{ $invoice->id }}" @selected((int) old('invoice_id', $asset->invoice_id) === $invoice->id)>{{ __('Rechnung') }} {{ $invoice->invoice_date?->format('d.m.Y') }}{{ $invoice->invoice_number ? ' – ' . $invoice->invoice_number : '' }} ({{ euro($invoice->amount) }} €)</option>
        </select>
        <p class="text-xs text-gray-500 mt-1">{{ __('Die Anschaffung als Rechnung mit einer nicht steuerrelevanten Kategorie erfassen, sonst zählt sie zusätzlich als Werbungskosten.') }}</p>
        <x-input-error :messages="$errors->get('invoice_id')" class="mt-2" />
    </div>
@endif

<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
    <div>
        <x-input-label for="disposal_date" :value="__('Abgang (optional)')" />
        <x-text-input id="disposal_date" name="disposal_date" type="date" class="mt-1 block w-full" :value="old('disposal_date', $asset->disposal_date?->toDateString())" />
        <x-input-error :messages="$errors->get('disposal_date')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="disposal_type" :value="__('Abgangsart')" />
        <select id="disposal_type" name="disposal_type" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
            <option value="">–</option>
            @foreach (\App\Models\FixedAsset::disposalTypeLabels() as $value => $label)
                <option value="{{ $value }}" @selected(old('disposal_type', $asset->disposal_type) === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <x-input-error :messages="$errors->get('disposal_type')" class="mt-2" />
    </div>
</div>
<p class="text-xs text-gray-500 -mt-2">{{ __('Die AfA läuft bis einschließlich des Abgangsmonats. Bei einer Verschrottung wird der Restbuchwert im Abgangsjahr abgesetzt, bei einem Verkauf nicht.') }}</p>

<div>
    <x-input-label for="notes" :value="__('Notizen (optional)')" />
    <textarea id="notes" name="notes" rows="3" maxlength="{{ \App\Services\Depreciation\FixedAssets::MAX_NOTES }}" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">{{ old('notes', $asset->notes) }}</textarea>
    <x-input-error :messages="$errors->get('notes')" class="mt-2" />
</div>

<div class="flex items-center gap-4">
    <x-primary-button>{{ __('Save') }}</x-primary-button>
    <a href="{{ $asset->exists ? route('fixed-assets.show', $asset) : route('fixed-assets.index', $managementGroup) }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
</div>
