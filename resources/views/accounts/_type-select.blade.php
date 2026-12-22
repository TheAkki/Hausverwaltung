{{-- Auswahl der Kontoart; $selected ist die aktuelle Kontoart. --}}
<div>
    <x-input-label for="type" :value="__('Kontoart')" />
    <select id="type" name="type" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
        @foreach (\App\Models\Account::typeOptions() as $value => $label)
            <option value="{{ $value }}" @selected(old('type', $selected) === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <p class="text-xs text-gray-500 mt-1">{{ __('Einem Kredit werden die Tilgungsanteile der Rechnungen gutgeschrieben, die ihn als Darlehenskonto haben, und externe Sondertilgungen.') }}</p>
    <x-input-error :messages="$errors->get('type')" class="mt-2" />
</div>
