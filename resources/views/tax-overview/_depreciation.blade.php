{{-- Absetzung für Abnutzung (Konzept.md "#### Abschreibungen (AfA)"): $depreciation aus DepreciationOverview, $totalExpenses = Werbungskosten einschließlich AfA. --}}
<div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" id="{{ \App\Support\PageSection::TAX_DEPRECIATION }}" data-depreciation>
    <div class="flex justify-between items-center mb-4">
        <h3 class="font-semibold">{{ __('Absetzung für Abnutzung') }}</h3>
        <a href="{{ route('fixed-assets.index', $managementGroup) }}" class="text-sm text-gray-600 hover:underline">{{ __('Anlageverzeichnis') }}</a>
    </div>

    <div class="border border-gray-200 rounded-lg overflow-x-auto">
        <table class="w-full text-sm text-left">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wide">
                <tr>
                    <th class="px-4 py-3">{{ __('Anlagegut') }}</th>
                    <th class="px-4 py-3">{{ __('Anschaffung') }}</th>
                    <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Anschaffungskosten') }}</th>
                    <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Nutzungsdauer / AfA-Satz') }}</th>
                    <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('AfA des Jahres') }}</th>
                    <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Restbuchwert beim Abgang') }}</th>
                    <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Restbuchwert 31.12.') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                <tr class="font-semibold bg-gray-50">
                    <td class="px-4 py-3" colspan="4">{{ __('Summe') }}</td>
                    <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($depreciation['total_depreciation']) }} €</td>
                    <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($depreciation['total_write_off']) }} €</td>
                    <td class="px-4 py-3"></td>
                </tr>
                @forelse ($depreciation['assets'] as $asset)
                    <tr data-depreciation-row>
                        <td class="px-4 py-3">
                            <a href="{{ route('fixed-assets.show', $asset['id']) }}" class="hover:underline">{{ $asset['description'] }}</a>
                            <span class="text-xs text-gray-500">({{ $asset['type_label'] }}{{ $asset['management_unit'] ? ', ' . $asset['management_unit'] : '' }})</span>
                            @if ($asset['disposal_date'])
                                <div class="text-xs text-gray-500">{{ __('Abgang') }}: {{ \Illuminate\Support\Carbon::parse($asset['disposal_date'])->format('d.m.Y') }} ({{ $asset['disposal_type_label'] }})</div>
                            @endif
                            @if ($asset['is_low_value'])
                                <div class="text-xs text-amber-700" data-low-value-hint>{{ __('Geringwertiges Wirtschaftsgut: Die Anschaffungskosten dürfen sofort abgezogen werden.') }}</div>
                            @endif
                            @if ($asset['invoice_counted_as_expense'])
                                <div class="text-xs text-red-700" data-double-count-hint>{{ __('Die Rechnung hat steuerrelevante Kostenzeilen und zählt zusätzlich als Werbungskosten.') }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($asset['acquisition_date'])->format('d.m.Y') }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($asset['acquisition_cost']) }} €</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            @if ($asset['useful_life_years'] !== null)
                                {{ $asset['useful_life_years'] }} {{ __('Jahre') }}
                            @else
                                {{ euro($asset['depreciation_rate']) }} %
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($asset['depreciation']) }} €</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($asset['disposal_write_off']) }} €</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($asset['book_value_end']) }} €</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-3 text-gray-500">{{ __('Keine Abschreibungen in diesem Jahr.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="mt-4 text-sm font-semibold" data-total-expenses>
        {{ __('Werbungskosten einschließlich AfA') }}: {{ euro($totalExpenses) }} €
    </p>
</div>
