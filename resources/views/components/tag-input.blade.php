{{-- Tags eines Datensatzes als Textfeld ("Heizung, Wartung") mit Vorschlägen der
     sichtbaren Tags. Die Vorschläge gelten jeweils für den gerade getippten Namen. --}}
@props(['tags' => [], 'suggestions' => []])

@php
    $field = \App\Services\Tags\RecordTags::FIELD;
    $separator = \App\Services\Tags\RecordTags::SEPARATOR;
    $current = old($field, implode($separator.' ', collect($tags)->map(fn ($tag) => is_string($tag) ? $tag : $tag->name)->all()));
    $current = is_array($current) ? implode($separator.' ', $current) : $current;
@endphp

<div data-tag-input>
    <x-input-label for="{{ $field }}" :value="__('Tags (optional)')" />
    <x-text-input id="{{ $field }}" name="{{ $field }}" type="text" class="mt-1 block w-full" :value="$current"
                  list="{{ $field }}-suggestions" autocomplete="off" />
    <datalist id="{{ $field }}-suggestions">
        @foreach ($suggestions as $suggestion)
            <option value="{{ $suggestion }}"></option>
        @endforeach
    </datalist>
    <p class="text-xs text-gray-500 mt-1">{{ __('Mehrere Tags mit Komma trennen. Ein neuer Name legt das Tag in der Gruppe an.') }}</p>
    <x-input-error :messages="collect($errors->getMessages())->filter(fn ($messages, $key) => $key === $field || str_starts_with($key, $field.'.'))->flatten()->all()" class="mt-2" />
    <script>
        (function () {
            const input = document.getElementById(@json($field));
            const list = document.getElementById(@json($field.'-suggestions'));
            const names = @json(array_values($suggestions));
            const separator = @json($separator);
            // Die Vorschläge gelten für den letzten Namen: davor Getipptes bleibt erhalten.
            input.addEventListener('input', function () {
                const parts = input.value.split(separator);
                const prefix = parts.slice(0, -1).map(p => p.trim()).filter(Boolean);
                const lead = prefix.length ? prefix.join(separator + ' ') + separator + ' ' : '';
                const taken = new Set(prefix.map(p => p.toLowerCase()));
                list.innerHTML = '';
                for (const name of names) {
                    if (! taken.has(name.toLowerCase())) {
                        const option = document.createElement('option');
                        option.value = lead + name;
                        list.appendChild(option);
                    }
                }
            });
        })();
    </script>
</div>
