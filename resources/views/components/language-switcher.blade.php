{{--
    Sprachauswahl der Menüleiste: Knopf mit Flagge der aktuellen Sprache, aufklappende
    Liste aller Sprachen (SetLocale::SUPPORTED_LOCALES, Anzeige aus config/locales.php).
    Bedienbar mit Maus und Tastatur (Pfeiltasten, Escape). $fullWidth: Variante für das
    mobile Menü, die Liste klappt dort im Fluss auf statt darüber.
--}}
@props(['fullWidth' => false])

@php
    $current = app()->getLocale();
    $languages = collect(\App\Http\Middleware\SetLocale::SUPPORTED_LOCALES)
        ->mapWithKeys(fn (string $code) => [$code => config("locales.languages.{$code}")]);
    $currentLanguage = $languages->get($current);
@endphp

<div class="relative {{ $fullWidth ? 'w-full' : '' }}"
     data-language-switcher
     x-data="{
         open: false,
         toggle() { this.open = ! this.open; },
         close(focusButton = false) { this.open = false; if (focusButton) { this.$refs.button.focus(); } },
         focusOption(step) {
             const links = [...this.$refs.list.querySelectorAll('a')];
             const index = links.indexOf(document.activeElement);
             const start = index === -1 ? (step > 0 ? -1 : 0) : index;
             links[(start + step + links.length) % links.length].focus();
         },
         openAndFocus(step) { this.open = true; this.$nextTick(() => this.focusOption(step)); },
     }"
     @click.outside="close()"
     @keydown.escape="close(true)">
    <button type="button"
            x-ref="button"
            @click="toggle()"
            @keydown.arrow-down.prevent="openAndFocus(1)"
            @keydown.arrow-up.prevent="openAndFocus(-1)"
            aria-haspopup="true"
            :aria-expanded="open.toString()"
            aria-expanded="false"
            aria-controls="language-list-{{ $fullWidth ? 'mobile' : 'desktop' }}"
            title="{{ __('Sprache wählen') }}"
            class="inline-flex items-center gap-2 px-3 py-2 border border-gray-300 text-sm leading-4 font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 transition ease-in-out duration-150 {{ $fullWidth ? 'w-full justify-between' : '' }}">
        <span class="inline-flex items-center gap-2">
            <img src="{{ asset($currentLanguage['flag']) }}" alt="" class="h-3.5 w-5 rounded-sm object-cover ring-1 ring-black/10">
            @if ($fullWidth)
                <span>{{ $currentLanguage['name'] }}</span>
            @else
                <span aria-hidden="true">{{ strtoupper($current) }}</span>
                <span class="sr-only">{{ $currentLanguage['name'] }}</span>
            @endif
            <span class="sr-only">– {{ __('Sprache wählen') }}</span>
        </span>
        <svg class="fill-current h-4 w-4 text-gray-500" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" aria-hidden="true">
            <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
        </svg>
    </button>

    <ul x-ref="list"
        x-show="open"
        x-transition.opacity.duration.100ms
        id="language-list-{{ $fullWidth ? 'mobile' : 'desktop' }}"
        aria-label="{{ __('Sprache') }}"
        style="display: none;"
        class="{{ $fullWidth ? 'mt-1 w-full' : 'absolute end-0 z-50 mt-2 w-44' }} rounded-md bg-white py-1 shadow-lg ring-1 ring-black/5">
        @foreach ($languages as $code => $language)
            <li>
                <a href="{{ route('locale.switch', $code) }}"
                   lang="{{ $code }}"
                   hreflang="{{ $code }}"
                   @keydown.arrow-down.prevent="focusOption(1)"
                   @keydown.arrow-up.prevent="focusOption(-1)"
                   @if ($code === $current) aria-current="true" @endif
                   class="flex items-center gap-2 px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 focus:bg-gray-100 focus:outline-none {{ $code === $current ? 'font-semibold' : '' }}">
                    <img src="{{ asset($language['flag']) }}" alt="" class="h-3.5 w-5 rounded-sm object-cover ring-1 ring-black/10">
                    <span class="flex-1">{{ $language['name'] }}</span>
                    @if ($code === $current)
                        <svg class="h-4 w-4 text-indigo-600" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M16.704 5.29a1 1 0 010 1.42l-7.5 7.5a1 1 0 01-1.414 0l-3.5-3.5a1 1 0 111.414-1.42l2.793 2.794 6.793-6.794a1 1 0 011.414 0z" clip-rule="evenodd" />
                        </svg>
                    @endif
                </a>
            </li>
        @endforeach
    </ul>
</div>
