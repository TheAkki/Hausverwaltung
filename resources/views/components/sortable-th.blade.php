{{-- Spaltenkopf mit Sortierlink (App\Support\TableSort). Der Link behält Suche und Filter
     der Seite und beginnt wieder auf Seite 1. --}}
@props(['sort', 'column', 'label'])

@php
    $active = $sort->isActive($column);
    $indicator = $active ? ($sort->isAscending() ? '▲' : '▼') : '↕';
@endphp

<th {{ $attributes }} aria-sort="{{ $sort->ariaSort($column) }}" data-sort-column="{{ $column }}">
    <a href="{{ \App\Support\RelativeUrl::of(request()->fullUrlWithQuery($sort->queryFor($column))) }}"
       class="inline-flex items-center gap-1 hover:underline {{ $active ? 'text-gray-900' : '' }}"
       title="{{ __('Sortieren nach :column', ['column' => $label]) }}">
        <span>{{ $label }}</span>
        <span aria-hidden="true" class="{{ $active ? '' : 'text-gray-300' }}">{{ $indicator }}</span>
    </a>
</th>
