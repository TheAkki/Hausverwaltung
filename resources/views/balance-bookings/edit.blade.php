<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Saldenbuchung bearbeiten') }}: {{ $booking->account->name }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 space-y-6">
                <form method="POST" action="{{ route('balance-bookings.update', $booking) }}" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::BALANCE_BOOKINGS" />
                    @method('PUT')
                    @include('balance-bookings._fields', ['booking' => $booking])
                    <div class="sm:col-span-2 flex items-center gap-4">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <a href="{{ route('balance-bookings.index', $managementGroup) }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
                    </div>
                </form>

                <form method="POST" action="{{ route('balance-bookings.destroy', $booking) }}" onsubmit="return confirm('{{ __('Saldenbuchung wirklich löschen?') }}')" class="border-t pt-4">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::BALANCE_BOOKINGS" />
                    @method('DELETE')
                    <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Saldenbuchung löschen') }}</button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
