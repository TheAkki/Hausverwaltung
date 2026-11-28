<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Serien') }}</h2>
            <a href="{{ route('invoice-series.create') }}" class="px-4 py-2 bg-gray-900 text-white rounded-md text-sm font-medium hover:bg-gray-700">
                {{ __('Neue Serie') }}
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1536px] mx-auto sm:px-6 lg:px-8 space-y-4">
            <p class="text-sm text-gray-600">
                {{ __('Eine Serie ist keine Rechnung: Sie projiziert eine wiederkehrende Ausgabe in die Zukunft. Jede echte Rechnung dazu wird als einmalige Rechnung erfasst und der Serie zugeordnet.') }}
            </p>
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="bg-gray-50 text-gray-600">
                            <tr>
                                <th class="px-6 py-3">{{ __('Rechnungssteller') }}</th>
                                <th class="px-6 py-3">{{ __('Beschreibung') }}</th>
                                <th class="px-6 py-3">{{ __('Periodizität') }}</th>
                                <th class="px-6 py-3">{{ __('Beginn') }}</th>
                                <th class="px-6 py-3">{{ __('Ende') }}</th>
                                <th class="px-6 py-3">{{ __('Rechnungen') }}</th>
                                <th class="px-6 py-3">{{ __('Zugeordnet zu') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @forelse ($seriesList as $series)
                                <tr>
                                    <td class="px-6 py-3">
                                        <a href="{{ route('invoice-series.show', $series) }}" class="hover:underline">{{ $series->invoiceIssuer->fullName() }}</a>
                                    </td>
                                    <td class="px-6 py-3 text-gray-600">{{ $series->description }}</td>
                                    <td class="px-6 py-3">{{ $series->periodicityLabel() }}</td>
                                    <td class="px-6 py-3">{{ $series->recurrence_start->format('d.m.Y') }}</td>
                                    <td class="px-6 py-3">{{ optional($series->recurrence_end)->format('d.m.Y') ?? __('unbefristet') }}</td>
                                    <td class="px-6 py-3">{{ $series->invoices_count }}</td>
                                    <td class="px-6 py-3 text-gray-600">{{ $series->costableLabel() }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-6 py-3 text-gray-500">{{ __('Keine Serien vorhanden.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
