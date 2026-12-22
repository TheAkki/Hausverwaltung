{{--
    Jahresabschluss (Konzept.md "#### Jahresabschluss") einer Verwaltungsgruppe
    ($managementGroup) oder zusammengefasst einer Benutzergruppe ($group).
    $statement = AnnualStatement::for() bzw. ::forGroup().
--}}
@php
    $title = isset($group)
        ? $group->name
        : ($managementGroup->description ?: __('Verwaltungsgruppe').' #'.$managementGroup->id);
    $accounts = $statement['accounts'];
    $repayments = $statement['repayments'];
    // Gruppiert nach Kontoart nur, wenn es mehr als eine Kontoart gibt.
    $groupedByType = $accounts !== null && count($accounts['types']) > 1;
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Jahresabschluss') }} – {{ $title }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1475px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm">
                @include('financials._year-switcher')
                <p class="text-gray-500">{{ __('Grundlage sind die Zahlungen und Buchungen mit Datum in diesem Jahr; Rechnungszahlungen werden im Verhältnis ihrer Kostenzeilen auf die Kategorien umgelegt.') }}</p>
                @isset($group)
                    <p class="text-gray-500 mt-1">{{ __('Zusammengefasst über alle Verwaltungsgruppen dieser Benutzergruppe, die du sehen darfst.') }}</p>
                @endisset
            </div>

            @if ($accounts !== null)
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm" data-annual-accounts>
                    <h3 class="font-semibold mb-4">{{ __('Kontostände') }}</h3>
                    <table class="w-full">
                        <thead class="text-xs text-gray-500 uppercase tracking-wide">
                            <tr>
                                <th class="text-left py-1">{{ __('Konto') }}</th>
                                <th class="text-right py-1">{{ __('Jahresbeginn') }}</th>
                                <th class="text-right py-1">{{ __('Jahresende') }}</th>
                                <th class="text-right py-1">{{ __('Veränderung') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @foreach ($accounts['types'] as $typeTotal)
                                @if ($groupedByType)
                                    <tr><td colspan="4" class="pt-3 pb-1 text-xs text-gray-500 uppercase tracking-wide">{{ $typeTotal['label'] }}</td></tr>
                                @endif
                                @foreach ($accounts['rows'] as $row)
                                    @continue($row['type'] !== $typeTotal['type'])
                                    <tr>
                                        <td class="py-1 {{ $groupedByType ? 'pl-2' : '' }}">
                                            {{ $row['name'] }}
                                            @isset($group)
                                                <span class="text-gray-500">({{ $row['managementGroup'] }})</span>
                                            @endisset
                                        </td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($row['opening']) }} €</td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($row['closing']) }} €</td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($row['change']) }} €</td>
                                    </tr>
                                @endforeach
                                @if ($groupedByType)
                                    <tr class="font-medium" data-annual-account-type="{{ $typeTotal['type'] }}">
                                        <td class="py-1 pl-2">{{ __('Summe :type', ['type' => $typeTotal['label']]) }}</td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($typeTotal['opening']) }} €</td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($typeTotal['closing']) }} €</td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($typeTotal['change']) }} €</td>
                                    </tr>
                                @endif
                            @endforeach
                            <tr class="font-semibold">
                                <td class="py-1">{{ __('Summe') }}</td>
                                <td class="py-1 text-right whitespace-nowrap">{{ euro($accounts['openingTotal']) }} €</td>
                                <td class="py-1 text-right whitespace-nowrap">{{ euro($accounts['closingTotal']) }} €</td>
                                <td class="py-1 text-right whitespace-nowrap">{{ euro($accounts['change']) }} €</td>
                            </tr>
                        </tbody>
                    </table>

                    <dl class="mt-4 grid grid-cols-[auto_auto] gap-x-6 gap-y-1 w-fit">
                        <dt>{{ __('Veränderung der Kontostände (Jahresende − Jahresbeginn)') }}</dt>
                        <dd class="text-right" data-annual-change>{{ euro($accounts['change']) }} €</dd>
                        <dt>{{ __('Differenz der Summen (Einnahmen − Ausgaben)') }}</dt>
                        <dd class="text-right">{{ euro($accounts['difference']) }} €</dd>
                        @if (abs($accounts['externalRepayments']) >= 0.01)
                            <dt>{{ __('Externe Sondertilgungen') }}</dt>
                            <dd class="text-right" data-annual-external>{{ euro($accounts['externalRepayments']) }} €</dd>
                        @endif
                        <dt>{{ __('Abweichung') }}</dt>
                        <dd class="text-right font-medium">{{ euro($accounts['deviation']) }} €</dd>
                    </dl>
                    @if (abs($accounts['deviation']) >= 0.01)
                        <p class="text-xs text-gray-500 mt-2">{{ __('Eine Abweichung entsteht z. B. durch Salden- oder Initialbuchungen, Zahlungen ohne Kategorie oder Buchungen ohne Konto.') }}</p>
                    @endif
                </div>
            @endif

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm">
                <div class="grid gap-8 lg:grid-cols-2">
                    <section data-annual-income>
                        <h3 class="font-semibold mb-4">{{ __('Alle Einnahmenkategorien') }}</h3>
                        <table class="w-full">
                            <tbody class="divide-y">
                                @foreach ($statement['income']['rows'] as $row)
                                    <tr>
                                        <td class="py-1 pl-2">{{ $row['label'] }}</td>
                                        <td class="py-1 text-right whitespace-nowrap">{{ euro($row['amount']) }} €</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </section>

                    <section data-annual-expenses>
                        <h3 class="font-semibold mb-4">{{ __('Alle Ausgabenkategorien') }}</h3>
                        <table class="w-full">
                            <thead class="text-xs text-gray-500">
                                <tr>
                                    <th></th>
                                    <th class="text-right font-normal">{{ __('nur diese Kategorie') }}</th>
                                    <th class="text-right font-normal">{{ __('mit Unterkategorien') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @forelse ($statement['expenses']['categories'] as $node)
                                    @include('annual-statement._category-rows', ['nodes' => [$node], 'depth' => 0])
                                @empty
                                    <tr><td colspan="3" class="py-1 pl-2 text-gray-500">{{ __('Keine Ausgaben in diesem Jahr.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </section>
                </div>

                <div class="grid gap-8 lg:grid-cols-2 font-semibold border-t mt-4 pt-2">
                    <div class="flex justify-between"><span>{{ __('Summe aller Einnahmen') }}</span><span>{{ euro($statement['income']['total']) }} €</span></div>
                    <div class="flex justify-between"><span>{{ __('Summe aller Ausgaben') }}</span><span>{{ euro($statement['expenses']['total']) }} €</span></div>
                </div>
                <div class="flex justify-between font-semibold lg:w-1/2 lg:mx-auto mt-2" data-annual-difference>
                    <span>{{ __('Differenz der Summen') }}</span>
                    <span>{{ euro($statement['difference']) }} €</span>
                </div>
            </div>

            @if (abs($repayments['total']) >= 0.01)
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm" data-annual-repayments>
                    <h3 class="font-semibold mb-1">{{ __('Tilgungen') }}</h3>
                    <p class="text-gray-500 mb-4">{{ __('Tilgungsanteile von Rechnungen mit Darlehenskonto mindern die Restschuld des Kredits und zählen nicht als Ausgabe.') }}</p>
                    <table class="w-full lg:w-1/2">
                        <tbody class="divide-y">
                            @foreach ($repayments['rows'] as $row)
                                <tr>
                                    <td class="py-1 pl-2">{{ $row['label'] }}</td>
                                    <td class="py-1 text-right whitespace-nowrap">{{ euro($row['amount']) }} €</td>
                                </tr>
                            @endforeach
                            <tr class="font-semibold">
                                <td class="py-1">{{ __('Summe Tilgungen') }}</td>
                                <td class="py-1 text-right whitespace-nowrap">{{ euro($repayments['total']) }} €</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
