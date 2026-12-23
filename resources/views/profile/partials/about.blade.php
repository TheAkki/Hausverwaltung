{{-- Über die Anwendung: Version des Builds (Datei VERSION, im Docker-Image vom Build
     gesetzt), Bauzeitpunkt, Commit, Lizenz und Quellcode. Hilft bei Fehlerberichten. --}}
@php($about = app(\App\Support\AboutInfo::class))
<section id="{{ \App\Support\PageSection::PROFILE_ABOUT }}">
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Über :product', ['product' => $about->product()]) }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('Gib bei Fehlerberichten bitte die Version an.') }}
        </p>
    </header>

    <dl class="mt-6 grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
        <dt class="font-medium text-gray-700">{{ __('Version') }}</dt>
        <dd class="text-gray-900 break-all" data-about-version>
            @if ($about->version !== null)
                <code>{{ $about->version }}</code>
            @else
                {{ __('unbekannt') }}
            @endif
        </dd>

        @if ($about->formattedBuildTime() !== null)
            <dt class="font-medium text-gray-700">{{ __('Gebaut') }}</dt>
            <dd class="text-gray-900">{{ $about->formattedBuildTime() }}</dd>
        @endif

        @if ($about->commit !== null)
            <dt class="font-medium text-gray-700">{{ __('Commit') }}</dt>
            <dd class="text-gray-900">
                @if ($about->commitUrl() !== null)
                    <a href="{{ $about->commitUrl() }}" class="underline hover:text-gray-700" rel="noopener noreferrer" target="_blank"><code>{{ $about->commit }}</code></a>
                @else
                    <code>{{ $about->commit }}</code>
                @endif
            </dd>
        @endif

        <dt class="font-medium text-gray-700">{{ __('Lizenz') }}</dt>
        <dd class="text-gray-900">
            @if ($about->licenseUrl() !== null)
                <a href="{{ $about->licenseUrl() }}" class="underline hover:text-gray-700" rel="noopener noreferrer" target="_blank">{{ $about->license() }}</a>
            @else
                {{ $about->license() }}
            @endif
        </dd>

        @if ($about->sourceUrl !== null)
            <dt class="font-medium text-gray-700">{{ __('Quellcode') }}</dt>
            <dd class="text-gray-900 break-all">
                <a href="{{ $about->sourceUrl }}" class="underline hover:text-gray-700" rel="noopener noreferrer" target="_blank">{{ $about->sourceUrl }}</a>
            </dd>
        @endif
    </dl>
</section>
