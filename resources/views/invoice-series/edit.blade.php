<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Serie bearbeiten') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <form method="POST" action="{{ route('invoice-series.update', $invoiceSeries) }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    @include('invoice-series._form')

                    <div class="flex items-center gap-4">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <a href="{{ route('invoice-series.show', $invoiceSeries) }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
                    </div>
                </form>
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <form method="POST" action="{{ route('invoice-series.destroy', $invoiceSeries) }}" onsubmit="return confirm(@js(__('Serie wirklich löschen? Ihre Prognose entfällt, die Rechnungen bleiben erhalten.')))">
                    @csrf
                    @method('DELETE')
                    <x-danger-button>{{ __('Serie löschen') }}</x-danger-button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
