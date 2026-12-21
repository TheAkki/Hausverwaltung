{{-- Aufklappbarer Statistik-Block, der beim ersten Aufklappen nachgeladen wird ($url). --}}
<details class="mt-3 ml-4" data-lazy-url="{{ $url }}" data-lazy-error="{{ __('Die Statistik konnte nicht geladen werden.') }}">
    <summary class="cursor-pointer text-gray-600">{{ __('Statistik') }}</summary>
    <div data-lazy-target class="mt-2 pl-4 text-gray-500">{{ __('Wird geladen …') }}</div>
</details>
