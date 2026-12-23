<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ __('Anlageverzeichnis') }} – {{ $managementGroup->description ?: __('Verwaltungsgruppe') . ' #' . $managementGroup->id }}
            </h2>
            <div class="space-x-3">
                <a href="{{ route('management-groups.tax-overview', $managementGroup) }}#{{ \App\Support\PageSection::TAX_DEPRECIATION }}" class="text-sm text-gray-600 hover:underline">{{ __('Steuerübersicht') }}</a>
                @if ($canEdit)
                    <a href="{{ route('fixed-assets.create', ['management_group_id' => $managementGroup->id]) }}" class="text-sm text-gray-600 hover:underline">{{ __('Neues Anlagegut') }}</a>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1475px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @unless ($canEdit)
                <x-read-only-notice />
            @endunless

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <h3 id="{{ \App\Support\PageSection::FIXED_ASSETS }}" class="font-semibold mb-4">{{ __('Anlagegüter') }}</h3>
                <div class="border border-gray-200 rounded-lg overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wide">
                            <tr>
                                <th class="px-4 py-3">{{ __('Anlagegut') }}</th>
                                <th class="px-4 py-3">{{ __('Art') }}</th>
                                <th class="px-4 py-3">{{ __('Anschaffung') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Anschaffungskosten') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Nutzungsdauer / AfA-Satz') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('AfA :year', ['year' => $year]) }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Restbuchwert 31.12.') }}</th>
                                <th class="px-4 py-3">{{ __('Abgang') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @forelse ($assets as $entry)
                                @php([$asset, $current] = [$entry['asset'], $entry['current']])
                                <tr data-fixed-asset-row>
                                    <td class="px-4 py-3">
                                        <a href="{{ route('fixed-assets.show', $asset) }}" class="hover:underline">{{ $asset->description }}</a>
                                        @if ($asset->managementUnit)
                                            <span class="text-xs text-gray-500">({{ $asset->managementUnit->street }})</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">{{ $asset->typeLabel() }}</td>
                                    <td class="px-4 py-3 whitespace-nowrap">{{ $asset->acquisition_date->format('d.m.Y') }}</td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($asset->acquisition_cost) }} €</td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">
                                        @if ($asset->useful_life_years !== null)
                                            {{ $asset->useful_life_years }} {{ __('Jahre') }}
                                        @else
                                            {{ euro($asset->depreciation_rate) }} %
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($current['depreciation'] + $current['disposal_write_off']) }} €</td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap">{{ euro($current['book_value_end']) }} €</td>
                                    <td class="px-4 py-3 whitespace-nowrap">{{ $asset->disposal_date ? $asset->disposal_date->format('d.m.Y') . ' (' . $asset->disposalTypeLabel() . ')' : '–' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="8" class="px-4 py-3 text-gray-500">{{ __('Noch keine Anlagegüter.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
