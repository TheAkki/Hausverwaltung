@php
    $canEdit = auth()->user()->can('update', $invoice);
    $canDelete = auth()->user()->can('delete', $invoice);
@endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ __('Rechnung') }}: {{ $invoice->invoiceIssuer->fullName() }}
            </h2>
            <div class="flex items-center space-x-3">
                @if ($canEdit)
                    <a href="{{ route('invoices.edit', $invoice) }}" class="text-sm text-gray-600 hover:underline">{{ __('Bearbeiten') }}</a>
                @endif
                @if ($canDelete)
                    {{-- Löscht die Rechnung samt Kostenzeilen, Zahlungen und Belegen; Anlagegüter bleiben ohne Beleg erhalten. --}}
                    <form method="POST" action="{{ route('invoices.destroy', $invoice) }}" data-invoice-delete onsubmit="return confirm('{{ __('Rechnung samt Zahlungen und Belegen wirklich löschen?') }}')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Rechnung löschen') }}</button>
                    </form>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1536px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session(\App\Http\Controllers\InvoiceController::COST_SYNC_FLASH) === \App\Services\InvoiceSeries\OnceInvoiceSync::MANUAL)
                <p class="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" data-cost-sync-manual>
                    {{ __('Betrag oder Termin wurden geändert. Die Kostenzeilen und Zahlungen wurden nicht angepasst, weil die Rechnung mehrere Kostenzeilen oder eigene Zahlungen hat – bitte prüfen.') }}
                </p>
            @endif
            @unless ($canEdit)
                <x-read-only-notice />
            @endunless
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt class="text-gray-500">{{ __('Rechnungsdatum') }}</dt>
                        <dd>{{ $invoice->invoice_date->format('d.m.Y') }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Betrag') }}</dt>
                        <dd>{{ euro($invoice->amount) }} € @if ($invoice->effective_amount) <span class="text-gray-500">({{ __('wirksam') }}: {{ euro($invoice->effective_amount) }} €)</span>@endif</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Periodizität') }}</dt>
                        <dd>{{ $invoice->periodicityLabel() }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Rechnungsnummer') }}</dt>
                        <dd>{{ $invoice->invoice_number }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">{{ __('Zugeordnet zu') }}</dt>
                        <dd>{{ $invoice->costableLabel() }}</dd>
                    </div>
                    @if ($invoice->series)
                        <div>
                            <dt class="text-gray-500">{{ __('Gehört zu Serie') }}</dt>
                            <dd><a href="{{ route('invoice-series.show', $invoice->series) }}" class="text-indigo-600 hover:underline">{{ $invoice->series->label() }}</a></dd>
                        </div>
                    @endif
                    @if ($invoice->settled_via_billing)
                        <div class="col-span-2">
                            <dt class="text-gray-500">{{ __('Begleichung') }}</dt>
                            <dd>{{ __('Wird über die Betriebskostenabrechnung verrechnet – gilt nicht als offen.') }}</dd>
                        </div>
                    @endif
                </dl>
                @if ($invoice->description)
                    <p class="text-sm text-gray-700 mt-4">{{ $invoice->description }}</p>
                @endif
                <x-tag-list :tags="$invoice->tags" class="mt-4" />
                @include('invoices._receipt')
            </div>

            @include('invoices._payments')

            @include('invoices._costs')

            @include('invoices._fixed-assets')

            @if ($invoice->periodicity === 'manual' && $invoice->occurrences->isNotEmpty())
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                    <h3 class="font-semibold mb-3">{{ __('Termine') }}</h3>
                    <ul class="text-sm divide-y">
                        @foreach ($invoice->occurrences as $occurrence)
                            <li class="py-2 flex justify-between">
                                <span>{{ $occurrence->occurrence_date->format('d.m.Y') }}</span>
                                <span>{{ euro($occurrence->amount) }} €</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
