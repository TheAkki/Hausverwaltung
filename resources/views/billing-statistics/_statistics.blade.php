{{--
    Statistik der Betriebskostenabrechnung (Konzept.md "### Statistik") für einen
    Abrechnungszeitraum. $statistics = BillingStatistics::forManagementUnit() bzw.
    ::forManagementGroup(); $showManagementUnit zeigt je Mieter die Verwaltungseinheit
    (Übersicht der ganzen Verwaltungsgruppe). Nachgeladen über lazy-details.js.
--}}
@php
    $income = $statistics['income'];
    $tenantLabel = fn (array $row) => $showManagementUnit ? $row['managementUnit'].': '.$row['label'] : $row['label'];
@endphp
<div class="mt-2 pl-4 space-y-4" data-billing-statistics>
    <div class="grid gap-6 md:grid-cols-2">
        <section>
            <h4 class="font-medium mb-1">{{ __('Alle betriebskostenrelevanten Ausgaben') }}</h4>
            <table class="w-full">
                <tbody>
                    @forelse ($statistics['expenses']['categories'] as $category)
                        <tr>
                            <td class="py-0.5 pl-2">{{ $category['name'] }}</td>
                            <td class="py-0.5 text-right whitespace-nowrap">{{ euro($category['amount']) }} €</td>
                        </tr>
                    @empty
                        <tr><td colspan="2" class="py-0.5 pl-2 text-gray-500">{{ __('Keine abrechnungsrelevanten Ausgaben.') }}</td></tr>
                    @endforelse
                    <tr class="font-medium border-t">
                        <td class="py-0.5">{{ __('Summe') }}</td>
                        <td class="py-0.5 text-right whitespace-nowrap">{{ euro($statistics['expenses']['total']) }} €</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section>
            <h4 class="font-medium mb-1">{{ __('Alle betriebskostenrelevanten Einnahmen') }}</h4>
            <table class="w-full">
                <thead class="text-xs text-gray-500">
                    <tr>
                        <th class="text-left font-normal">{{ __('Gebuchte Forderungen') }}</th>
                        <th class="text-right font-normal">{{ __('Vorauszahlungen') }}</th>
                        <th class="text-right font-normal">{{ __('Nach-/Rückzahlung') }}</th>
                        <th class="text-right font-normal">{{ __('Summe') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($income['booked'] as $row)
                        <tr>
                            <td class="py-0.5 pl-2">{{ $tenantLabel($row) }}</td>
                            <td class="py-0.5 text-right whitespace-nowrap">{{ euro($row['advances']) }} €</td>
                            <td class="py-0.5 text-right whitespace-nowrap">{{ euro($row['claims']) }} €</td>
                            <td class="py-0.5 text-right whitespace-nowrap">{{ euro($row['amount']) }} €</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-0.5 pl-2 text-gray-500">{{ __('Keine gebuchten Forderungen.') }}</td></tr>
                    @endforelse
                    <tr class="font-medium border-t">
                        <td colspan="3" class="py-0.5">{{ __('Summe') }}</td>
                        <td class="py-0.5 text-right whitespace-nowrap">{{ euro($income['bookedTotal']) }} €</td>
                    </tr>
                </tbody>
            </table>

            <table class="w-full mt-3">
                <thead class="text-xs text-gray-500">
                    <tr><th colspan="2" class="text-left font-normal">{{ __('Offene Forderungen') }}</th></tr>
                </thead>
                <tbody>
                    @forelse ($income['open'] as $row)
                        <tr>
                            <td class="py-0.5 pl-2">
                                {{ $tenantLabel($row) }}
                                @if ($row['calculated'])
                                    <span class="text-xs text-gray-400">({{ __('berechnet, noch keine Forderung erfasst') }})</span>
                                @endif
                            </td>
                            <td class="py-0.5 text-right whitespace-nowrap">{{ euro($row['amount']) }} €</td>
                        </tr>
                    @empty
                        <tr><td colspan="2" class="py-0.5 pl-2 text-gray-500">{{ __('Keine offenen Forderungen.') }}</td></tr>
                    @endforelse
                    <tr class="font-medium border-t">
                        <td class="py-0.5">{{ __('Summe') }}</td>
                        <td class="py-0.5 text-right whitespace-nowrap">{{ euro($income['openTotal']) }} €</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </div>

    <div class="grid gap-6 md:grid-cols-2 font-semibold border-t pt-2">
        <div class="flex justify-between"><span>{{ __('Summe Ausgaben') }}</span><span>{{ euro($statistics['expenses']['total']) }} €</span></div>
        <div class="flex justify-between"><span>{{ __('Summe Einnahmen') }}</span><span>{{ euro($income['total']) }} €</span></div>
    </div>
    <div class="flex justify-between font-semibold md:w-1/2 md:mx-auto">
        <span>{{ __('Differenz') }}</span>
        <span>{{ euro($statistics['difference']) }} €</span>
    </div>
    <p class="text-xs text-gray-500">{{ __('Die Differenz bleibt beim Vermieter, z. B. Leerstand, nicht umgelegte Kosten oder fehlende Vorauszahlungen.') }}</p>

    <p>
        {{ __('Durchschnittliche Betriebskosten') }}:
        @if ($statistics['costPerSquareMeterMonth'] === null)
            <span class="text-gray-500">{{ __('keine Wohnfläche hinterlegt') }}</span>
        @else
            <span class="font-medium">{{ euro($statistics['costPerSquareMeterMonth']) }} € / m² / {{ __('Monat') }}</span>
            <span class="text-gray-500">({{ euro($statistics['livingArea']) }} m², {{ euro($statistics['months']) }} {{ __('Monate') }})</span>
        @endif
    </p>
</div>
