@php
    $canEdit = auth()->user()->can('update', $managementGroup);
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Saldenbuchungen') }}: {{ $managementGroup->description ?: __('Verwaltungsgruppe') . ' #' . $managementGroup->id }}
        </h2>
    </x-slot>

    @php($dateFormat = \App\Services\Accounts\AccountBookingRules::DATE_FORMAT)

    <div class="py-12">
        <div class="max-w-[1229px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <p class="text-sm text-gray-500 mb-4">{{ __('Eine Saldenbuchung legt den Kontostand zu Beginn oder am Ende eines Tages fest; die Buchungshöhe ergibt sich aus der Differenz zum berechneten Stand.') }}</p>

                <div class="overflow-x-auto">
                <table id="{{ \App\Support\PageSection::BALANCE_BOOKINGS }}" class="w-full text-sm text-left" data-balance-bookings>
                    <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wide">
                        <tr>
                            <x-sortable-th :sort="$sort" :column="\App\Http\Controllers\AccountBalanceBookingController::SORT_DATE" :label="__('Datum')" class="px-4 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Http\Controllers\AccountBalanceBookingController::SORT_POSITION" :label="__('Zeitpunkt')" class="px-4 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Http\Controllers\AccountBalanceBookingController::SORT_ACCOUNT" :label="__('Konto')" class="px-4 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Http\Controllers\AccountBalanceBookingController::SORT_TARGET" :label="__('Kontostand')" class="px-4 py-3 text-right" />
                            <x-sortable-th :sort="$sort" :column="\App\Http\Controllers\AccountBalanceBookingController::SORT_AMOUNT" :label="__('Buchungshöhe')" class="px-4 py-3 text-right" />
                            <x-sortable-th :sort="$sort" :column="\App\Http\Controllers\AccountBalanceBookingController::SORT_COMMENT" :label="__('Notiz')" class="px-4 py-3" />
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($rows as $row)
                            <tr>
                                <td class="px-4 py-2 whitespace-nowrap">
                                    @if (! $canEdit)
                                        {{ \Carbon\Carbon::parse($row['date'])->format($dateFormat) }}
                                    @elseif ($row['booking'])
                                        <a href="{{ route('balance-bookings.edit', $row['booking']) }}" class="hover:underline">{{ \Carbon\Carbon::parse($row['date'])->format($dateFormat) }}</a>
                                    @else
                                        <a href="{{ route('accounts.edit', $row['account']) }}" class="hover:underline">{{ \Carbon\Carbon::parse($row['date'])->format($dateFormat) }}</a>
                                    @endif
                                </td>
                                <td class="px-4 py-2">
                                    {{ $row['booking'] ? \App\Models\AccountBalanceBooking::positionLabel($row['position']) : __('Initialbuchung') }}
                                </td>
                                <td class="px-4 py-2"><a href="{{ route('accounts.show', $row['account']) }}" class="hover:underline">{{ $row['account']->name }}</a></td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">{{ euro($row['target']) }} €</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap {{ $row['amount'] < 0 ? 'text-red-600' : 'text-green-700' }}">{{ $row['amount'] >= 0 ? '+' : '' }}{{ euro($row['amount']) }} €</td>
                                <td class="px-4 py-2 text-gray-500">{{ $row['booking']?->comment }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-2 text-gray-500">{{ __('Noch keine Konten angelegt.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
                </div>
            </div>

            @if ($canEdit && $managementGroup->accounts->isNotEmpty())
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                    <h3 id="{{ \App\Support\PageSection::NEW_BALANCE_BOOKING }}" class="font-semibold mb-4">{{ __('Neue Saldenbuchung') }}</h3>
                    <form method="POST" action="{{ route('balance-bookings.store', $managementGroup) }}" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        @csrf
                        <x-return-section :name="\App\Support\PageSection::NEW_BALANCE_BOOKING" />
                        <div class="sm:col-span-2">
                            <x-input-label for="account_id" :value="__('Konto')" />
                            <select id="account_id" name="account_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
                                @foreach ($managementGroup->accounts as $account)
                                    <option value="{{ $account->id }}" @selected((int) old('account_id') === $account->id)>{{ $account->name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('account_id')" class="mt-2" />
                        </div>
                        @include('balance-bookings._fields', ['booking' => null])
                        <div class="sm:col-span-2">
                            <x-primary-button>{{ __('Save') }}</x-primary-button>
                        </div>
                    </form>
                </div>
            @endif

            <div class="flex gap-4 text-sm">
                <a href="{{ route('account-overview.show', $managementGroup) }}" class="text-gray-600 hover:underline">{{ __('Kontoübersicht') }}</a>
                <a href="{{ route('management-groups.show', $managementGroup) }}" class="text-gray-600 hover:underline">{{ __('Zurück zur Verwaltungsgruppe') }}</a>
            </div>
        </div>
    </div>
</x-app-layout>
