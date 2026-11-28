{{--
    Formular einer Serie (Konzept.md "#### Serie"): Rechnungssteller, Kundenaccount,
    Zuordnung, Beschreibung, Periodizität, Beginn/Ende und Aufteilung auf Kategorien
    (Beträge = Startwert der Prognose). Auswahllisten aus ProvidesInvoiceFormData.
--}}
@php
    $selectedCostable = old('costable', $invoiceSeries ? $invoiceSeries->costable_type.':'.$invoiceSeries->costable_id : null);
    $selectedAccount = (string) old('invoice_issuer_account_id', $invoiceSeries?->invoice_issuer_account_id);
    $periodicities = [
        \App\Models\Invoice::PERIODICITY_MONTHLY => __('Monatlich'),
        \App\Models\Invoice::PERIODICITY_QUARTERLY => __('Quartalsweise'),
        \App\Models\Invoice::PERIODICITY_YEARLY => __('Jährlich'),
    ];
@endphp

<div>
    <x-input-label for="invoice_issuer_id" :value="__('Rechnungssteller')" />
    <select id="invoice_issuer_id" name="invoice_issuer_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
        @foreach ($invoiceIssuers as $issuer)
            <option value="{{ $issuer->id }}" @selected(old('invoice_issuer_id', $invoiceSeries?->invoice_issuer_id) == $issuer->id)>{{ $issuer->fullName() }}</option>
        @endforeach
    </select>
    <x-input-error :messages="$errors->get('invoice_issuer_id')" class="mt-2" />
</div>

<div>
    <x-input-label for="invoice_issuer_account_id" :value="__('Kundenaccount (optional)')" />
    <select id="invoice_issuer_account_id" name="invoice_issuer_account_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
        <option value="">{{ __('Kein Kundenaccount') }}</option>
    </select>
    <x-input-error :messages="$errors->get('invoice_issuer_account_id')" class="mt-2" />
</div>

<script>
    (function () {
        const accountsByIssuer = @json($accountsByIssuer);
        const issuerSelect = document.getElementById('invoice_issuer_id');
        const accountSelect = document.getElementById('invoice_issuer_account_id');
        const selectedAccountId = @json($selectedAccount);

        // Optionen per DOM statt innerHTML: Beschreibungen der Accounts sind Benutzereingaben.
        function refreshAccounts() {
            accountSelect.length = 1;
            for (const account of accountsByIssuer[issuerSelect.value] ?? []) {
                const option = new Option(account.label, account.id);
                option.selected = String(account.id) === selectedAccountId;
                accountSelect.add(option);
            }
        }

        issuerSelect.addEventListener('change', refreshAccounts);
        refreshAccounts();
    })();
</script>

<div>
    <x-input-label for="costable" :value="__('Zugeordnet zu')" />
    <select id="costable" name="costable" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
        @foreach ($costables as $key => $label)
            <option value="{{ $key }}" @selected($selectedCostable === $key)>{{ $label }}</option>
        @endforeach
    </select>
    <x-input-error :messages="$errors->get('costable')" class="mt-2" />
</div>

<div>
    <x-input-label for="description" :value="__('Beschreibung')" />
    <x-text-input id="description" name="description" type="text" class="mt-1 block w-full" maxlength="{{ \App\Models\InvoiceSeries::DESCRIPTION_MAX_LENGTH }}" :value="old('description', $invoiceSeries?->description)" />
    <x-input-error :messages="$errors->get('description')" class="mt-2" />
</div>

<div class="grid grid-cols-3 gap-4">
    <div>
        <x-input-label for="periodicity" :value="__('Periodizität')" />
        <select id="periodicity" name="periodicity" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
            @foreach ($periodicities as $value => $label)
                <option value="{{ $value }}" @selected(old('periodicity', $invoiceSeries?->periodicity ?? \App\Models\Invoice::PERIODICITY_YEARLY) === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <x-input-error :messages="$errors->get('periodicity')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="recurrence_start" :value="__('Beginn')" />
        <x-text-input id="recurrence_start" name="recurrence_start" type="date" class="mt-1 block w-full" :value="old('recurrence_start', optional($invoiceSeries?->recurrence_start)->toDateString())" required />
        <x-input-error :messages="$errors->get('recurrence_start')" class="mt-2" />
    </div>
    <div>
        <x-input-label for="recurrence_end" :value="__('Ende (optional)')" />
        <x-text-input id="recurrence_end" name="recurrence_end" type="date" class="mt-1 block w-full" :value="old('recurrence_end', optional($invoiceSeries?->recurrence_end)->toDateString())" />
        <x-input-error :messages="$errors->get('recurrence_end')" class="mt-2" />
    </div>
</div>

<fieldset class="space-y-2">
    <legend class="font-medium text-sm text-gray-700">{{ __('Aufteilung auf Kategorien') }}</legend>
    <p class="text-xs text-gray-500">{{ __('Die Summe der Beträge ist der Startwert der Prognose, solange noch keine Rechnung zur Serie gehört. Leere Zeilen werden ignoriert.') }}</p>
    @foreach ($allocationRows as $i => $row)
        <div class="grid grid-cols-3 gap-4">
            <select name="allocations[{{ $i }}][cost_category_id]" aria-label="{{ __('Kategorie') }}" class="col-span-2 block w-full border-gray-300 rounded-md shadow-sm">
                <option value="">{{ __('Bitte wählen') }}</option>
                @foreach ($costCategories as $category)
                    <option value="{{ $category->id }}" @selected((string) old("allocations.$i.cost_category_id", $row['cost_category_id']) === (string) $category->id)>{{ $category->name }}</option>
                @endforeach
            </select>
            <x-text-input name="allocations[{{ $i }}][amount]" type="number" step="0.01" data-money aria-label="{{ __('Betrag') }}" class="block w-full" :value="old('allocations.'.$i.'.amount', $row['amount'])" />
        </div>
    @endforeach
    <x-input-error :messages="$errors->get('allocations')" class="mt-2" />
</fieldset>
