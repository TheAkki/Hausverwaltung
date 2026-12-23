{{--
    Vorschau „Forderungen aus der Betriebskostenabrechnung“ (BillingStatementClaimController):
    je Verwaltungseinheit und abrechnungsrelevantem Mietvertrag der offene Saldo laut
    Abrechnung, die vorhandenen offenen Forderungen und was beim Anlegen geschieht.
    $plan: StatementClaimPlanItem je Mietvertrag, gruppiert nach Verwaltungseinheit.
--}}
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Forderungen aus der Betriebskostenabrechnung') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1200px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 space-y-2 text-sm text-gray-700">
                <p class="font-semibold">{{ $title }}</p>
                <p>{{ __('Abrechnungsintervall') }}: {{ $billingInterval->start_date->format('d.m.Y') }} &ndash; {{ $billingInterval->end_date->format('d.m.Y') }}</p>
                <p>{{ __('Je Mieter wird eine offene Forderung über den noch offenen Betrag der Abrechnung angelegt, mit dem heutigen Datum und der Abrechnung als PDF-Beleg. Bezahlte Forderungen bleiben unverändert, Leerstände werden nicht berücksichtigt.') }}</p>
            </div>

            @unless ($hasTemplate)
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm text-red-700" data-no-template>
                    {{ __('Kein Betriebskostenabrechnung-Template hinterlegt.') }}
                </div>
            @endunless

            @forelse ($plan as $items)
                @php $managementUnit = $items->first()->managementUnit; @endphp
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                    <h3 class="font-semibold mb-3">{{ $managementUnit->street }}, {{ $managementUnit->postal_code }} {{ $managementUnit->city }}</h3>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm text-left">
                            <thead class="text-gray-500">
                                <tr>
                                    <th class="py-1">{{ __('Mieter') }}</th>
                                    <th class="py-1">{{ __('Mieteinheit') }}</th>
                                    <th class="py-1 text-right">{{ __('Noch offen') }}</th>
                                    <th class="py-1 text-right">{{ __('Offene Forderungen') }}</th>
                                    <th class="py-1">{{ __('Aktion') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @foreach ($items as $item)
                                    <tr data-plan-lease="{{ $item->lease()->id }}" data-plan-action="{{ $item->action->value }}">
                                        <td class="py-1">{{ $item->tenantNames() }}</td>
                                        <td class="py-1">{{ $item->rentalUnit()->description ?: $item->rentalUnit()->type }}</td>
                                        <td class="py-1 text-right">{{ euro($item->balance) }} €</td>
                                        <td class="py-1 text-right">
                                            @if ($item->openClaims->isNotEmpty())
                                                {{ euro($item->openAmount()) }} € ({{ $item->openClaims->count() }})
                                            @else
                                                &ndash;
                                            @endif
                                        </td>
                                        <td class="py-1 {{ $item->action->changesData() ? '' : 'text-gray-500' }}">{{ $item->action->label() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @empty
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm text-gray-500">
                    {{ __('Keine abrechnungsrelevanten Mieter in diesem Zeitraum.') }}
                </div>
            @endforelse

            <div class="flex items-center gap-4">
                @if ($hasChanges && $hasTemplate)
                    <form method="POST" action="{{ $action }}">
                        @csrf
                        <x-primary-button>{{ __('Forderungen erstellen') }}</x-primary-button>
                    </form>
                @endif
                <a href="{{ $backUrl }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
            </div>
        </div>
    </div>
</x-app-layout>
