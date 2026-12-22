{{--
    Kreditverlauf (Konzept.md "##### Kreditverlauf") als SVG: Restschuld und Schuld ohne
    Tilgungen über der Zeit, der Höchststand als gestrichelte Linie. Erwartet $history
    (LoanHistory) und $chart (LoanHistory::chart). Alle Farben kommen aus den Klassen
    loan-chart-* (resources/css/app.css), damit Themes sie überschreiben können.
--}}
@php
    $dateFormat = \App\Services\Accounts\AccountBookingRules::DATE_FORMAT;
    $width = \App\Support\StepChart::WIDTH;
    $height = \App\Support\StepChart::HEIGHT;
    $labelGap = \App\Support\StepChart::LABEL_GAP;
    $peak = $history['peak'];
@endphp
<figure data-loan-chart>
    @if ($chart === null)
        <p class="text-sm text-gray-500">{{ __('Noch keine Buchungen auf dem Kredit.') }}</p>
    @else
        @php($plot = $chart['plot'])
        <svg viewBox="0 0 {{ $width }} {{ $height }}" class="w-full h-auto" role="img" aria-label="{{ __('Kreditverlauf') }}">
            @foreach ($chart['valueTicks'] as $tick)
                <line class="loan-chart-grid" x1="{{ $plot['left'] }}" x2="{{ $plot['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" />
                <text class="loan-chart-label" x="{{ $plot['left'] - $labelGap }}" y="{{ $tick['y'] }}" text-anchor="end" dominant-baseline="middle">{{ euro($tick['value'], \App\Support\StepChart::AXIS_DECIMALS) }} €</text>
            @endforeach
            @foreach ($chart['timeTicks'] as $tick)
                <line class="loan-chart-grid" x1="{{ $tick['x'] }}" x2="{{ $tick['x'] }}" y1="{{ $plot['top'] }}" y2="{{ $plot['bottom'] }}" />
                <text class="loan-chart-label" x="{{ $tick['x'] }}" y="{{ $plot['bottom'] + $labelGap }}" text-anchor="middle" dominant-baseline="hanging">{{ $tick['label'] }}</text>
            @endforeach

            {{-- Reihenfolge: Höchststand-Linie unten, darüber die breite Linie ohne Tilgungen
                 (bis zum Höchststand steigend, danach waagerecht), oben die schmale Restschuld. --}}
            @if ($peak)
                @php($peakY = $chart['scaleY']($peak['amount']))
                <line class="loan-chart-peak" x1="{{ $plot['left'] }}" x2="{{ $plot['right'] }}" y1="{{ $peakY }}" y2="{{ $peakY }}" data-loan-peak />
            @endif
            <path class="loan-chart-gross" d="{{ $chart['paths'][\App\Services\Accounts\LoanHistory::SERIES_GROSS] }}" fill="none" data-loan-series="gross" />
            <path class="loan-chart-debt" d="{{ $chart['paths'][\App\Services\Accounts\LoanHistory::SERIES_DEBT] }}" fill="none" data-loan-series="debt" />

            @if ($peak)
                <circle class="loan-chart-peak-point" cx="{{ $chart['scaleX']($peak['date']) }}" cy="{{ $peakY }}" r="{{ \App\Support\StepChart::MARKER_RADIUS }}">
                    <title>{{ __('Höchststand ohne Tilgungen') }}: {{ euro($peak['amount']) }} € ({{ \Carbon\Carbon::parse($peak['date'])->format($dateFormat) }})</title>
                </circle>
                <text class="loan-chart-peak-label" x="{{ $plot['right'] }}" y="{{ $peakY - $labelGap }}" text-anchor="end">{{ __('Höchststand') }}: {{ euro($peak['amount']) }} €</text>
            @endif
        </svg>

        <figcaption class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-600 mt-2">
            <span class="inline-flex items-center gap-2"><svg width="24" height="8" aria-hidden="true"><line class="loan-chart-debt" x1="0" x2="24" y1="4" y2="4" /></svg>{{ __('Restschuld') }}</span>
            <span class="inline-flex items-center gap-2"><svg width="24" height="8" aria-hidden="true"><line class="loan-chart-gross" x1="0" x2="24" y1="4" y2="4" /></svg>{{ __('Schuld ohne Tilgungen') }}</span>
            @if ($peak)
                <span class="inline-flex items-center gap-2"><svg width="24" height="8" aria-hidden="true"><line class="loan-chart-peak" x1="0" x2="24" y1="4" y2="4" /></svg>{{ __('Höchststand') }}</span>
            @endif
        </figcaption>

        <dl class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-4 text-sm" data-loan-summary>
            <div>
                <dt class="text-gray-500">{{ __('Höchststand ohne Tilgungen') }}</dt>
                <dd class="font-semibold" data-loan-peak-amount>
                    @if ($peak)
                        {{ euro($peak['amount']) }} € <span class="font-normal text-gray-500">({{ \Carbon\Carbon::parse($peak['date'])->format($dateFormat) }})</span>
                    @else
                        –
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-gray-500">{{ __('Tilgungen gesamt') }}</dt>
                <dd class="font-semibold" data-loan-repaid>
                    {{ euro($history['repaid']) }} €
                    @if ($history['external'] != 0)
                        <span class="font-normal text-gray-500">({{ __('davon extern: :amount €', ['amount' => euro($history['external'])]) }})</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-gray-500">{{ __('Aktuelle Restschuld') }}</dt>
                <dd class="font-semibold" data-loan-current>{{ euro($history['current']) }} €</dd>
            </div>
        </dl>
    @endif
</figure>
