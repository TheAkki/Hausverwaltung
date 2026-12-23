<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Anlagegut') }}: {{ $asset->description }}</h2>
            @if ($canEdit)
                <div class="flex items-center space-x-3">
                    <a href="{{ route('fixed-assets.edit', $asset) }}" class="text-sm text-gray-600 hover:underline">{{ __('Bearbeiten') }}</a>
                    <form method="POST" action="{{ route('fixed-assets.destroy', $asset) }}" onsubmit="return confirm('{{ __('Anlagegut wirklich löschen?') }}')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Löschen') }}</button>
                    </form>
                </div>
            @endif
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1100px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @unless ($canEdit)
                <x-read-only-notice />
            @endunless

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                    <div><dt class="text-gray-500">{{ __('Art') }}</dt><dd>{{ $asset->typeLabel() }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Anschaffungsdatum') }}</dt><dd>{{ $asset->acquisition_date->format('d.m.Y') }}</dd></div>
                    <div><dt class="text-gray-500">{{ __('Anschaffungskosten') }}</dt><dd>{{ euro($asset->acquisition_cost) }} €</dd></div>
                    <div>
                        <dt class="text-gray-500">{{ __('Nutzungsdauer / AfA-Satz') }}</dt>
                        <dd>
                            @if ($asset->useful_life_years !== null)
                                {{ $asset->useful_life_years }} {{ __('Jahre') }}
                            @else
                                {{ euro($asset->depreciation_rate) }} %
                            @endif
                        </dd>
                    </div>
                    @if ($asset->managementUnit)
                        <div><dt class="text-gray-500">{{ __('Verwaltungseinheit') }}</dt><dd>{{ $asset->managementUnit->street }}</dd></div>
                    @endif
                    @if ($asset->invoice)
                        <div>
                            <dt class="text-gray-500">{{ __('Rechnung (Beleg)') }}</dt>
                            <dd><a href="{{ route('invoices.show', $asset->invoice) }}" class="hover:underline">{{ __('Rechnung') }} {{ $asset->invoice->invoice_date?->format('d.m.Y') }}</a></dd>
                        </div>
                    @endif
                    @if ($asset->disposal_date)
                        <div><dt class="text-gray-500">{{ __('Abgang') }}</dt><dd>{{ $asset->disposal_date->format('d.m.Y') }} ({{ $asset->disposalTypeLabel() }})</dd></div>
                    @endif
                    @if ($asset->notes)
                        <div class="sm:col-span-2"><dt class="text-gray-500">{{ __('Notizen') }}</dt><dd class="whitespace-pre-line">{{ $asset->notes }}</dd></div>
                    @endif
                </dl>
                @if ($asset->isLowValue())
                    <p class="mt-4 text-sm text-amber-700" data-low-value-hint>{{ __('Geringwertiges Wirtschaftsgut: Die Anschaffungskosten dürfen sofort abgezogen werden.') }}</p>
                @endif
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <h3 id="{{ \App\Support\PageSection::FIXED_ASSET_PLAN }}" class="font-semibold mb-4">{{ __('Abschreibungsplan') }}</h3>
                <div class="border border-gray-200 rounded-lg overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wide">
                            <tr>
                                <th class="px-4 py-3">{{ __('Jahr') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Restbuchwert 1.1.') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('AfA des Jahres') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Restbuchwert beim Abgang') }}</th>
                                <th class="px-4 py-3 text-right whitespace-nowrap">{{ __('Restbuchwert 31.12.') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($plan as $row)
                                <tr data-plan-row>
                                    <td class="px-4 py-2"><a href="{{ route('management-groups.tax-overview', ['managementGroup' => $asset->managementGroup, 'year' => $row['year']]) }}#{{ \App\Support\PageSection::TAX_DEPRECIATION }}" class="hover:underline">{{ $row['year'] }}</a></td>
                                    <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($row['book_value_start']) }} €</td>
                                    <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($row['depreciation']) }} €</td>
                                    <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($row['disposal_write_off']) }} €</td>
                                    <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($row['book_value_end']) }} €</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
