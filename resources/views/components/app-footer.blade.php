{{-- Versionszeile am Seitenende (nur im Layout für angemeldete Benutzer – öffentliche
     Seiten verraten die Version nicht, wie GET /api/version). Details im Profil. --}}
@auth
@php($about = app(\App\Support\AboutInfo::class))
<footer {{ $attributes->merge(['class' => 'max-w-[1536px] mx-auto py-6 px-4 sm:px-6 lg:px-8 text-xs text-gray-500']) }} data-app-version>
    <a href="{{ route('profile.edit') }}#{{ \App\Support\PageSection::PROFILE_ABOUT }}" class="hover:text-gray-700 hover:underline">
        {{ $about->product() }}
        @if ($about->version !== null)
            {{ $about->shortVersion() }}
        @else
            · {{ __('Version unbekannt') }}
        @endif
        @if ($about->formattedBuildTime() !== null)
            · {{ __('gebaut :time', ['time' => $about->formattedBuildTime()]) }}
        @endif
    </a>
    · {{ __('Lizenz') }}:
    @if ($about->licenseUrl() !== null)
        <a href="{{ $about->licenseUrl() }}" class="hover:text-gray-700 hover:underline" rel="noopener noreferrer" target="_blank">{{ $about->license() }}</a>
    @else
        {{ $about->license() }}
    @endif
</footer>
@endauth
