<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Rechnungen') }}</h2>
            <a href="{{ route('invoices.create') }}" class="px-4 py-2 bg-gray-900 text-white rounded-md text-sm font-medium hover:bg-gray-700">
                {{ __('Neue Rechnung') }}
            </a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1536px] mx-auto sm:px-6 lg:px-8">
            <details class="mb-4 bg-white shadow-sm sm:rounded-lg p-4" {{ request()->hasAny(\App\Http\Controllers\InvoiceController::SEARCH_FIELDS) ? 'open' : '' }}>
                <summary class="cursor-pointer font-semibold">{{ __('Rechnungen finden') }}</summary>
                <form method="GET" action="{{ route('invoices.index') }}" class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4">
                    @if ($showCompleted)
                        <input type="hidden" name="show_completed" value="1">
                    @endif
                    {{-- Die gewählte Sortierung bleibt beim Suchen erhalten. --}}
                    @if (request()->has(\App\Support\TableSort::SORT_PARAM))
                        <input type="hidden" name="{{ \App\Support\TableSort::SORT_PARAM }}" value="{{ $sort->column }}">
                        <input type="hidden" name="{{ \App\Support\TableSort::DIRECTION_PARAM }}" value="{{ $sort->direction }}">
                    @endif
                    <div>
                        <x-input-label for="issuer_id" :value="__('Rechnungssteller')" />
                        <select id="issuer_id" name="issuer_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            <option value="">{{ __('Bitte wählen') }}</option>
                            @foreach ($invoiceIssuers as $issuer)
                                <option value="{{ $issuer->id }}" @selected((int) request('issuer_id') === $issuer->id)>{{ $issuer->fullName() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="issuer_account_id" :value="__('Account')" />
                        {{-- Nach Rechnungssteller gruppiert: Kundennummern wiederholen sich zwischen
                             Rechnungsstellern (z. B. Platzhalter "0"). Ist ein Rechnungssteller gewählt,
                             bleiben nur seine Accounts sichtbar. --}}
                        <select id="issuer_account_id" name="issuer_account_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            <option value="">{{ __('Bitte wählen') }}</option>
                            @foreach ($invoiceIssuers as $issuer)
                                @if ($accountsByIssuer->has($issuer->id))
                                    <optgroup label="{{ $issuer->fullName() }}" data-issuer="{{ $issuer->id }}">
                                        @foreach ($accountsByIssuer[$issuer->id] as $account)
                                            <option value="{{ $account->id }}" @selected((int) request('issuer_account_id') === $account->id)>{{ $account->label() }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                        </select>
                        <script>
                            (function () {
                                const issuer = document.getElementById('issuer_id');
                                const account = document.getElementById('issuer_account_id');
                                function refresh() {
                                    for (const group of account.querySelectorAll('optgroup')) {
                                        const visible = issuer.value === '' || group.dataset.issuer === issuer.value;
                                        group.hidden = ! visible;
                                        group.disabled = ! visible;
                                    }
                                    const selected = account.selectedOptions[0];
                                    if (selected && selected.parentElement.disabled) {
                                        account.value = '';
                                    }
                                }
                                issuer.addEventListener('change', refresh);
                                // Ein Account gehört zu genau einem Rechnungssteller: diesen gleich mit auswählen.
                                account.addEventListener('change', function () {
                                    const group = account.selectedOptions[0]?.parentElement;
                                    if (group && group.dataset.issuer && issuer.value !== group.dataset.issuer) {
                                        issuer.value = group.dataset.issuer;
                                        refresh();
                                    }
                                });
                                refresh();
                            })();
                        </script>
                    </div>
                    <div>
                        <x-input-label :value="__('Rechnungsdatum')" />
                        <div class="flex gap-2 mt-1">
                            <x-text-input type="date" name="date_from" :value="request('date_from')" class="w-full" />
                            <x-text-input type="date" name="date_to" :value="request('date_to')" class="w-full" />
                        </div>
                    </div>
                    <div>
                        <x-input-label :value="__('Betrag')" />
                        <div class="flex gap-2 mt-1">
                            <x-money-input name="amount_min" :value="request('amount_min')" wrapper="w-full" />
                            <x-money-input name="amount_max" :value="request('amount_max')" wrapper="w-full" />
                        </div>
                    </div>
                    <div>
                        <x-input-label for="cost_category_id" :value="__('Kategorie')" />
                        <select id="cost_category_id" name="cost_category_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            <option value="">{{ __('Bitte wählen') }}</option>
                            @foreach ($costCategories as $category)
                                <option value="{{ $category->id }}" @selected((int) request('cost_category_id') === $category->id)>{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="description" :value="__('Beschreibung')" />
                        <x-text-input id="description" name="description" :value="request('description')" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label for="invoice_number" :value="__('Rechnungsnummer')" />
                        <x-text-input id="invoice_number" name="invoice_number" :value="request('invoice_number')" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label :value="__('Buchungsdatum')" />
                        <div class="flex gap-2 mt-1">
                            <x-text-input type="date" name="booking_date_from" :value="request('booking_date_from')" class="w-full" />
                            <x-text-input type="date" name="booking_date_to" :value="request('booking_date_to')" class="w-full" />
                        </div>
                    </div>
                    <div>
                        <x-input-label for="tag" :value="__('Tag')" />
                        <select id="tag" name="tag" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            <option value="">{{ __('Bitte wählen') }}</option>
                            @foreach ($tagNames as $tagName)
                                <option value="{{ $tagName }}" @selected(is_string(request('tag')) && mb_strtolower(request('tag')) === mb_strtolower($tagName))>{{ $tagName }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <x-input-label for="has_file" :value="__('Beleg (Datei) vorhanden')" />
                        <select id="has_file" name="has_file" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                            <option value="">{{ __('Bitte wählen') }}</option>
                            <option value="yes" @selected(request('has_file') === 'yes')>{{ __('Ja') }}</option>
                            <option value="no" @selected(request('has_file') === 'no')>{{ __('Nein') }}</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label :value="__('Verknüpfung der Kriterien')" />
                        <div class="mt-2 flex gap-4 text-sm">
                            <label class="flex items-center gap-1"><input type="radio" name="match" value="all" @checked(request('match', 'all') !== 'any')> {{ __('UND') }}</label>
                            <label class="flex items-center gap-1"><input type="radio" name="match" value="any" @checked(request('match') === 'any')> {{ __('ODER') }}</label>
                        </div>
                    </div>
                    <div class="flex items-end gap-4">
                        <x-primary-button>{{ __('Suchen') }}</x-primary-button>
                        <a href="{{ route('invoices.index', $showCompleted ? ['show_completed' => 1] : []) }}" class="text-sm text-gray-600 hover:underline">{{ __('Zurücksetzen') }}</a>
                    </div>
                </form>
            </details>
            <div class="flex justify-end mb-3">
                @if ($searching)
                    {{-- Eine Suche umfasst immer auch erledigte Rechnungen. --}}
                    <span class="text-sm text-gray-600" data-search-includes-completed>{{ __('Die Suche umfasst auch erledigte Rechnungen.') }}</span>
                @else
                    <a href="{{ route('invoices.index', [...request()->except('show_completed'), ...($showCompleted ? [] : ['show_completed' => 1])]) }}" class="text-sm text-gray-600 hover:underline">
                        {{ $showCompleted ? __('Erledigte Rechnungen ausblenden') : __('Erledigte Rechnungen einblenden') }}
                    </a>
                @endif
            </div>
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="bg-gray-50 text-gray-600">
                        <tr>
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_INVOICE_DATE" :label="__('Rechnungsdatum')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_BOOKING_START" :label="__('Buchungsdatum oder Buchungsbeginn')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_BOOKING_END" :label="__('Buchungsende')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_ISSUER" :label="__('Rechnungssteller')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_DESCRIPTION" :label="__('Beschreibung')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_AMOUNT" :label="__('Betrag')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_PERIODICITY" :label="__('Periodizität')" class="px-6 py-3" />
                            <x-sortable-th :sort="$sort" :column="\App\Services\InvoiceListSort::COLUMN_COSTABLE" :label="__('Zugeordnet zu')" class="px-6 py-3" />
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @foreach ($invoices as $invoice)
                            <tr class="{{ $invoice->isSettled() ? 'text-gray-400' : '' }}">
                                <td class="px-6 py-3">
                                    <a href="{{ route('invoices.show', $invoice) }}" class="hover:underline">{{ $invoice->invoice_date->format('d.m.Y') }}</a>
                                </td>
                                <td class="px-6 py-3 text-gray-600">{{ optional($invoice->bookingRangeStart())->format('d.m.Y') }}</td>
                                <td class="px-6 py-3 text-gray-600">{{ optional($invoice->bookingRangeEnd())->format('d.m.Y') }}</td>
                                <td class="px-6 py-3">{{ $invoice->invoiceIssuer->fullName() }}</td>
                                <td class="px-6 py-3 text-gray-600">
                                    {{ $invoice->description }}
                                    @if ($invoice->settled_via_billing)
                                        <span class="text-xs text-gray-400 whitespace-nowrap">({{ __('verrechnet') }})</span>
                                    @endif
                                    <x-tag-list :tags="$invoice->tags" class="ml-1" />
                                </td>
                                <td class="px-6 py-3 whitespace-nowrap">{{ euro($invoice->amount) }} €</td>
                                <td class="px-6 py-3">{{ $invoice->periodicityLabel() }}</td>
                                <td class="px-6 py-3 text-gray-600">{{ $invoice->costableLabel() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            </div>
            <div class="mt-4">{{ $invoices->links() }}</div>

            @if ($searchedTag !== null)
                <div class="mt-6 bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-tagged-claims>
                    <h3 class="font-semibold mb-3">{{ __('Forderungen mit dem Tag „:tag“', ['tag' => $searchedTag]) }}</h3>
                    @if ($taggedClaims->isEmpty())
                        <p class="text-sm text-gray-500">{{ __('Keine Forderungen mit diesem Tag.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm text-left">
                                <thead class="text-gray-600">
                                    <tr>
                                        <th class="py-2">{{ __('Datum') }}</th>
                                        <th class="py-2">{{ __('Zugeordnet zu') }}</th>
                                        <th class="py-2">{{ __('Betrag') }}</th>
                                        <th class="py-2">{{ __('Status') }}</th>
                                        <th class="py-2">{{ __('Notiz') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    @foreach ($taggedClaims as $claim)
                                        <tr>
                                            <td class="py-2">
                                                @can('update', $claim)
                                                    <a href="{{ route('settlement-claims.edit', $claim) }}" class="hover:underline">{{ $claim->date->format('d.m.Y') }}</a>
                                                @else
                                                    {{ $claim->date->format('d.m.Y') }}
                                                @endcan
                                            </td>
                                            <td class="py-2 text-gray-600">
                                                {{ $claim->lease ? $claim->lease->tenantNames().' ('.$claim->lease->rentalUnit->label().')' : __('Leerstand').': '.$claim->rentalUnit->label() }}
                                            </td>
                                            <td class="py-2 whitespace-nowrap {{ $claim->amount < 0 ? 'text-red-600' : '' }}">{{ euro($claim->amount) }} €</td>
                                            <td class="py-2">{{ $claim->isOpen() ? __('Offen') : __('Gebucht') }}</td>
                                            <td class="py-2 text-gray-500">{{ $claim->notes }} <x-tag-list :tags="$claim->tags" /></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
