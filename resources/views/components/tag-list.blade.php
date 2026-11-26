{{-- Die Tags eines Datensatzes als kleine Marken; ohne Tags nichts. --}}
@props(['tags'])

@if ($tags->isNotEmpty())
    <span {{ $attributes->merge(['class' => 'inline-flex flex-wrap gap-1']) }} data-tag-list>
        @foreach ($tags as $tag)
            <span class="px-2 py-0.5 rounded-full bg-gray-100 text-gray-700 text-xs whitespace-nowrap">{{ $tag->name }}</span>
        @endforeach
    </span>
@endif
