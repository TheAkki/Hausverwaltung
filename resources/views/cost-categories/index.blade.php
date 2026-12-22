<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Kostenkategorien') }}</h2>
            <a href="{{ route('cost-categories.create') }}" class="px-4 py-2 bg-gray-900 text-white rounded-md text-sm font-medium hover:bg-gray-700">
                {{ __('Neue Kostenkategorie') }}
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[922px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <table class="w-full text-sm text-left">
                    <thead class="bg-gray-50 text-gray-600">
                        <tr>
                            <th class="px-6 py-3">{{ __('Name') }}</th>
                            <th class="px-6 py-3">{{ __('Abrechnungsrelevant') }}</th>
                            <th class="px-6 py-3">{{ __('Steuerrelevant') }}</th>
                            <th class="px-6 py-3" title="{{ __('Der Anteil dieser Kategorie an einer Rechnung mit Darlehenskonto mindert die Restschuld des Kredits.') }}">{{ __('Tilgung') }}</th>
                        </tr>
                    </thead>
                    @foreach ($sections as $section)
                    <tbody class="divide-y border-t" data-origin="{{ $section['label'] }}">
                        <tr class="bg-gray-50">
                            <th colspan="4" scope="rowgroup" class="px-6 py-2 text-xs font-semibold uppercase tracking-wide text-gray-600">
                                {{ __('Herkunft') }}: {{ $section['label'] }}
                                <span class="font-normal normal-case text-gray-400">({{ $section['categories']->count() }})</span>
                            </th>
                        </tr>
                        @foreach ($section['categories'] as $costCategory)
                            @php
                                // Steht die Überkategorie in einem anderen Abschnitt, zeigt die
                                // Zeile den vollen Namen statt eingerückt nur den letzten Teil.
                                $nested = $costCategory->isSubcategory() && in_array($costCategory->parentName(), $section['names'], true);
                            @endphp
                            <tr id="{{ \App\Support\PageSection::costCategory($costCategory->id) }}">
                                <td class="px-6 py-3" style="padding-left: {{ 1.5 + ($nested ? $costCategory->depth() : 0) * 1.25 }}rem">
                                    @if ($nested)
                                        <span class="text-gray-400">└</span>
                                        {{ $costCategory->displayName() }}
                                    @else
                                        {{ $costCategory->name }}
                                    @endif
                                </td>
                                <td class="px-6 py-3">
                                    @if ($costCategory->isSubcategory())
                                        {{-- Abrechnungs-/Steuerrelevanz einer Unterkategorie werden immer von
                                             der Hauptkategorie übernommen (CostCategoryObserver) – hier also
                                             nur les- statt bearbeitbar, unabhängig davon, wem sie gehört. --}}
                                        <input type="checkbox" disabled title="{{ __('Von der Hauptkategorie übernommen') }}" @checked($costCategory->is_relevant_for_billing)>
                                    @elseif (Auth::user()->can('update', $costCategory))
                                        {{-- Each toggle submits both flags (the other one pinned to its current
                                             value as a hidden field), so flipping one never resets the other. --}}
                                        <form method="POST" action="{{ route('cost-categories.update', $costCategory) }}">
                                            @csrf
                                            <x-return-section :name="\App\Support\PageSection::costCategory($costCategory->id)" />
                                            @method('PATCH')
                                            <input type="hidden" name="is_relevant_for_billing" value="0">
                                            <input type="checkbox" name="is_relevant_for_billing" value="1" onchange="this.form.submit()" @checked($costCategory->is_relevant_for_billing)>
                                            <input type="hidden" name="is_tax_relevant" value="{{ $costCategory->is_tax_relevant ? 1 : 0 }}">
                                        </form>
                                    @else
                                        <input type="checkbox" disabled @checked($costCategory->is_relevant_for_billing)>
                                    @endif
                                </td>
                                <td class="px-6 py-3">
                                    @if ($costCategory->isSubcategory())
                                        <input type="checkbox" disabled title="{{ __('Von der Hauptkategorie übernommen') }}" @checked($costCategory->is_tax_relevant)>
                                    @elseif (Auth::user()->can('update', $costCategory))
                                        <form method="POST" action="{{ route('cost-categories.update', $costCategory) }}">
                                            @csrf
                                            <x-return-section :name="\App\Support\PageSection::costCategory($costCategory->id)" />
                                            @method('PATCH')
                                            <input type="hidden" name="is_relevant_for_billing" value="{{ $costCategory->is_relevant_for_billing ? 1 : 0 }}">
                                            <input type="hidden" name="is_tax_relevant" value="0">
                                            <input type="checkbox" name="is_tax_relevant" value="1" onchange="this.form.submit()" @checked($costCategory->is_tax_relevant)>
                                        </form>
                                    @else
                                        <input type="checkbox" disabled @checked($costCategory->is_tax_relevant)>
                                    @endif
                                </td>
                                <td class="px-6 py-3" data-loan-repayment="{{ $costCategory->id }}">
                                    @if ($costCategory->isSubcategory())
                                        <input type="checkbox" disabled title="{{ __('Von der Hauptkategorie übernommen') }}" @checked($costCategory->is_loan_repayment)>
                                    @elseif (Auth::user()->can('update', $costCategory))
                                        <form method="POST" action="{{ route('cost-categories.update', $costCategory) }}">
                                            @csrf
                                            <x-return-section :name="\App\Support\PageSection::costCategory($costCategory->id)" />
                                            @method('PATCH')
                                            <input type="hidden" name="is_relevant_for_billing" value="{{ $costCategory->is_relevant_for_billing ? 1 : 0 }}">
                                            <input type="hidden" name="is_tax_relevant" value="{{ $costCategory->is_tax_relevant ? 1 : 0 }}">
                                            <input type="hidden" name="is_loan_repayment" value="0">
                                            <input type="checkbox" name="is_loan_repayment" value="1" onchange="this.form.submit()" @checked($costCategory->is_loan_repayment)>
                                        </form>
                                    @else
                                        <input type="checkbox" disabled @checked($costCategory->is_loan_repayment)>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    @endforeach
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
