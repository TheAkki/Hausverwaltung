@php
    $canEdit = auth()->user()->can('update', $invoiceSeries);
@endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ __('Serie') }}: {{ $invoiceSeries->label() }}
            </h2>
            @if ($canEdit)
                <a href="{{ route('invoice-series.edit', $invoiceSeries) }}" class="text-sm text-gray-600 hover:underline">{{ __('Bearbeiten') }}</a>
            @endif
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1536px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt class="text-gray-500">{{ __('Rechnungssteller') }}</dt>
                        <dd>{{ $invoiceSeries->invoiceIssuer->fullName() }}@if ($invoiceSeries->invoiceIssuerAccount) – {{ $invoiceSeries->invoiceIssuerAccount->label() }}@endif</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Zugeordnet zu') }}</dt>
                        <dd>{{ $invoiceSeries->costableLabel() }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Periodizität') }}</dt>
                        <dd>{{ $invoiceSeries->periodicityLabel() }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Zeitraum') }}</dt>
                        <dd>{{ $invoiceSeries->recurrence_start->format('d.m.Y') }} – {{ optional($invoiceSeries->recurrence_end)->format('d.m.Y') ?? __('unbefristet') }}</dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-gray-500">{{ __('Aufteilung (Startwert der Prognose)') }}</dt>
                        <dd>
                            @foreach ($invoiceSeries->allocations as $allocation)
                                <span class="mr-4">{{ $allocation->costCategory->name }}: {{ euro($allocation->amount) }} €</span>
                            @endforeach
                        </dd>
                    </div>
                </dl>
                @if ($invoiceSeries->description)
                    <p class="text-sm text-gray-700 mt-4">{{ $invoiceSeries->description }}</p>
                @endif
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-series-terms>
                <h3 class="font-semibold mb-3">{{ __('Termine') }}</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-gray-600">
                            <tr>
                                <th class="py-2 pr-4">{{ __('Termin') }}</th>
                                <th class="py-2 pr-4">{{ __('Erfüllt durch') }}</th>
                                <th class="py-2 pr-4 text-right">{{ __('Betrag') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            @forelse ($terms as $term)
                                <tr>
                                    <td class="py-2 pr-4">{{ \Carbon\Carbon::parse($term['date'])->format('d.m.Y') }}</td>
                                    <td class="py-2 pr-4">
                                        @if ($term['invoice'])
                                            <a href="{{ route('invoices.show', $term['invoice']) }}" class="text-indigo-600 hover:underline">
                                                {{ __('Rechnung vom :date', ['date' => $term['invoice']->invoice_date->format('d.m.Y')]) }}
                                            </a>
                                        @else
                                            <span class="text-gray-400">{{ __('Prognose') }}</span>
                                        @endif
                                    </td>
                                    <td class="py-2 pr-4 text-right whitespace-nowrap">
                                        @if ($term['invoice'])
                                            {{ euro($term['invoice']->effectiveAmount()) }} €
                                        @elseif ($term['forecast'] !== null)
                                            <span class="text-gray-500">{{ euro($term['forecast']) }} €</span>
                                        @else
                                            <span class="text-gray-400">–</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="py-2 text-gray-500">{{ __('Keine Termine.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="font-semibold">{{ __('Rechnungen der Serie') }}</h3>
                    @if ($canEdit)
                        <a href="{{ route('invoices.create') }}" class="text-sm text-gray-600 hover:underline">{{ __('Neue Rechnung') }}</a>
                    @endif
                </div>
                @if ($invoices->isEmpty())
                    <p class="text-sm text-gray-500">{{ __('Noch keine Rechnung gehört zu dieser Serie.') }}</p>
                @else
                    <ul class="text-sm divide-y">
                        @foreach ($invoices as $invoice)
                            <li class="py-2 flex justify-between">
                                <a href="{{ route('invoices.show', $invoice) }}" class="hover:underline">
                                    {{ $invoice->invoice_date->format('d.m.Y') }}
                                    @if ($invoice->invoice_number) – {{ $invoice->invoice_number }}@endif
                                    @if ($invoice->description) <span class="text-gray-500">({{ $invoice->description }})</span>@endif
                                </a>
                                <span>{{ euro($invoice->effectiveAmount()) }} €</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
