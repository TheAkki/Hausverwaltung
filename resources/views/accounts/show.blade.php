@php
    $canEdit = auth()->user()->can('update', $account->managementGroup);
@endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Feinübersicht') }}: {{ $account->name }}</h2>
            @if ($canEdit)
                <a href="{{ route('accounts.edit', $account) }}" class="text-sm text-gray-600 hover:underline">{{ __('Bearbeiten') }}</a>
            @endif
        </div>
    </x-slot>

    @php
        $dateFormat = \App\Services\Accounts\AccountBookingRules::DATE_FORMAT;
        $signed = fn (float $amount) => ($amount >= 0 ? '+' : '') . euro($amount) . ' €';
    @endphp

    <div class="py-12">
        <div class="max-w-[1229px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                @if ($account->description)
                    <p class="text-sm text-gray-500 mb-2">{{ $account->description }}</p>
                @endif
                <p class="text-sm text-gray-500 mb-2" data-account-type>{{ __('Kontoart') }}: {{ \App\Models\Account::typeLabel($account->type) }}</p>
                @if ($account->start_date)
                    <p class="text-sm text-gray-500 mb-4">{{ __('Startdatum') }}: {{ $account->start_date->format($dateFormat) }} &middot; {{ __('Startsaldo') }}: {{ euro($account->initial_balance) }} €</p>
                @endif

                <form method="GET" action="{{ route('accounts.show', $account) }}" class="flex flex-wrap items-end gap-3 mb-4">
                    <div>
                        <x-input-label for="from" :value="__('Von')" />
                        <x-text-input id="from" name="from" type="date" class="mt-1" :value="$from" />
                    </div>
                    <div>
                        <x-input-label for="to" :value="__('Bis')" />
                        <x-text-input id="to" name="to" type="date" class="mt-1" :value="$to" />
                    </div>
                    <x-primary-button>{{ __('Anzeigen') }}</x-primary-button>
                    <x-input-error :messages="$errors->get('to')" class="w-full" />
                </form>

                <div class="overflow-x-auto">
                <table class="w-full text-sm text-left" data-account-ledger>
                    <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wide">
                        <tr>
                            <th class="px-4 py-3">{{ __('Datum') }}</th>
                            <th class="px-4 py-3">{{ __('Buchung') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Betrag') }}</th>
                            <th class="px-4 py-3 text-right">{{ $account->name }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        <tr class="font-semibold bg-gray-50">
                            <td class="px-4 py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($from)->format($dateFormat) }}</td>
                            <td class="px-4 py-2">{{ __('Saldo (Startdatum)') }}</td>
                            <td class="px-4 py-2"></td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($opening) }} €</td>
                        </tr>
                        @foreach ($entries as $entry)
                            @php($label = $entryLabels[\App\Services\Accounts\AccountLedgerLabels::key($entry)])
                            <tr>
                                <td class="px-4 py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($entry['date'])->format($dateFormat) }}</td>
                                <td class="px-4 py-2">
                                    @if ($label['url'] && ($canEdit || ! $label['edits']))
                                        <a href="{{ $label['url'] }}" class="hover:underline">{{ $label['label'] }}</a>
                                    @else
                                        {{ $label['label'] }}
                                    @endif
                                    @if ($label['detail'])
                                        <span class="block text-xs text-gray-500">{{ $label['detail'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-right whitespace-nowrap {{ $entry['amount'] < 0 ? 'text-red-600' : 'text-green-700' }}">{{ $signed($entry['amount']) }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($entry['balance']) }} €</td>
                            </tr>
                        @endforeach
                        <tr class="font-semibold bg-gray-50 border-t-2 border-gray-300">
                            <td class="px-4 py-2 whitespace-nowrap">{{ \Carbon\Carbon::parse($to)->format($dateFormat) }}</td>
                            <td class="px-4 py-2">{{ __('Saldo (Enddatum)') }}</td>
                            <td class="px-4 py-2"></td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($closing) }} €</td>
                        </tr>
                    </tbody>
                </table>
                </div>

                @if ($entries === [])
                    <p class="text-sm text-gray-500 mt-4">{{ __('Keine Buchungen in diesem Zeitraum.') }}</p>
                @endif

                <div class="flex gap-4 mt-4 text-sm">
                    <a href="{{ route('account-overview.show', $managementGroup) }}" class="text-gray-600 hover:underline">{{ __('Kontoübersicht') }}</a>
                    <a href="{{ route('balance-bookings.index', $managementGroup) }}" class="text-gray-600 hover:underline">{{ __('Saldenbuchungen') }}</a>
                    <a href="{{ route('management-groups.show', $managementGroup) }}" class="text-gray-600 hover:underline">{{ __('Zurück zur Verwaltungsgruppe') }}</a>
                </div>
            </div>

            @if ($account->isLoan())
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-loan-history>
                    <h3 class="font-semibold mb-1">{{ __('Kreditverlauf') }}</h3>
                    <p class="text-sm text-gray-500 mb-4">{{ __('Restschuld über die ganze Laufzeit; die gestrichelte Linie zeigt den Höchststand der Schuld ohne Tilgungen.') }}</p>
                    @include('loan-history._chart', ['history' => $loanHistory, 'chart' => $loanChart])
                </div>

                @include('external-repayments._section')
            @endif
        </div>
    </div>
</x-app-layout>
