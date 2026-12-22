{{-- Hierarchisches Zurück (BreadcrumbTrail): jedes Glied führt zur Seite darüber, das letzte ist die aktuelle Seite. --}}
@props(['items'])
<nav aria-label="{{ __('Pfad') }}" class="mb-2 text-sm text-gray-500" data-breadcrumbs>
    <ol class="flex flex-wrap items-center gap-x-1 gap-y-1">
        @foreach ($items as $item)
            <li class="flex items-center gap-1 min-w-0">
                @if (! $loop->first)
                    <span aria-hidden="true" class="text-gray-400">&rsaquo;</span>
                @endif
                @if ($item->url)
                    <a href="{{ $item->url }}" class="hover:underline hover:text-gray-700 truncate max-w-[16rem]" title="{{ $item->label }}">{{ $item->label }}</a>
                @else
                    <span aria-current="page" class="text-gray-700 truncate max-w-[16rem]" title="{{ $item->label }}">{{ $item->label }}</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>
