<div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
    <h3 id="{{ \App\Support\PageSection::INVOICE_COSTS }}" class="font-semibold mb-4">{{ __('Kosten') }}</h3>
    @php
        // Zahlungsstand je Termin (Konzept.md "#### Zahlungen"): eine Kostenzeile ist reine
        // Zuordnung, bezahlt wird ihr Termin.
        $openTerms = \App\Services\Payments\InvoiceTerms::openByTerm($invoice);
        $paidTerms = \App\Services\Payments\InvoiceTerms::paidByTerm($invoice);
        // Ein Viewer (Konzept.md "### Benutzergruppen") sieht die Kosten nur.
        $canEdit = $canEdit ?? true;
        // Auswahllisten der Zeilen werden nachgeladen (lazy-select.js): je Liste einmal JSON
        // auf der Seite statt derselben Optionen in jeder Zeile.
        $lazyLists = ['categories' => \App\Support\LazyOptions::list($costCategories, fn ($category) => $category->id, fn ($category) => $category->name)];
    @endphp
    <div class="overflow-x-auto mb-4">
    <table class="w-full text-sm text-left">
        <thead class="text-gray-600">
            <tr>
                <th class="py-2">{{ __('Zuordnung') }}</th>
                <th class="py-2">{{ __('Abrechnungsintervall') }}</th>
                <th class="py-2">{{ __('Periode') }}</th>
                <th class="py-2">{{ __('Kategorie') }}</th>
                <th class="py-2">{{ __('Betrag') }}</th>
                <th class="py-2">{{ __('Termin') }}</th>
                <th class="py-2"></th>
                <th class="py-2"></th>
            </tr>
        </thead>
        <tbody class="divide-y">
            @foreach ($invoice->costs as $cost)
                @php
                    $costableIsLease = $cost->costable instanceof \App\Models\Lease;
                    // Am Mietvertrag nur Kategorien mit Abrechnungsart "Individuell" – je
                    // Verwaltungsgruppe einmal geladen. Die gewählte Kategorie wird immer
                    // vorgerendert: Eine bestehende, nicht-individuelle (z. B. aus einem
                    // Import) bleibt so ausgewählt sichtbar und wird beim Speichern eines
                    // anderen Feldes nicht still auf die erste Option umgestellt.
                    $categoryList = 'categories';
                    if ($costableIsLease) {
                        $costManagementGroup = $cost->managementGroup();
                        $categoryList = 'categories:'.($costManagementGroup?->id ?? 0);
                        $lazyLists[$categoryList] ??= \App\Support\LazyOptions::list(
                            $costManagementGroup?->costCategories()->wherePivot('allocation_key', 'individual')->orderBy('name')->get() ?? [],
                            fn ($category) => $category->id,
                            fn ($category) => $category->name,
                        );
                    }
                @endphp
                <tr>
                    <td class="py-2">{{ $cost->costableLabel() }}</td>
                    <td class="py-2">{{ $cost->billingInterval->start_date->format('d.m.Y') }}&ndash;{{ $cost->billingInterval->end_date->format('d.m.Y') }}</td>
                    <td class="py-2">
                        @if (! $canEdit)
                            {{ optional($cost->period_date)->format('d.m.Y') }}
                        @else
                        <form method="POST" action="{{ route('costs.update', $cost) }}" class="flex items-center gap-2">
                            @csrf
                            <x-return-section :name="\App\Support\PageSection::INVOICE_COSTS" />
                            @method('PUT')
                            <input type="hidden" name="billing_interval_id" value="{{ $cost->billing_interval_id }}">
                            <input type="date" name="period_date" value="{{ optional($cost->period_date)->toDateString() }}" class="w-36 border-gray-300 rounded-md shadow-sm text-sm" onchange="this.form.submit()">
                        @endif
                    </td>
                    <td class="py-2">
                        @if (! $canEdit)
                            {{ $cost->costCategory?->name }}
                        @else
                            <select name="cost_category_id" class="border-gray-300 rounded-md shadow-sm text-sm" onchange="this.form.submit()" data-lazy-options="{{ $categoryList }}">
                                @if ($cost->costCategory)
                                    <option value="{{ $cost->costCategory->id }}" selected>{{ $cost->costCategory->name }}</option>
                                @endif
                                <x-lazy-placeholder :label="\App\Support\LazyOptions::longestLabel($lazyLists[$categoryList])" />
                            </select>
                            @if ($costableIsLease)
                                <p class="text-xs text-gray-500 mt-1">{{ __('Nur Kategorien mit Abrechnungsart "Individuell".') }}</p>
                            @endif
                        @endif
                    </td>
                    <td class="py-2">
                        @if (! $canEdit)
                            <span class="whitespace-nowrap">{{ euro($cost->amount) }} €</span>
                        @else
                            <x-money-input name="amount" :value="$cost->amount" wrapper="w-32" class="text-sm" aria-label="{{ __('Betrag') }}" onblur="this.form.submit()" />
                        </form>
                        @endif
                    </td>
                    <td class="py-2 whitespace-nowrap">
                        @php
                            $termKey = \App\Services\Payments\InvoiceTerms::key($invoice, $cost->period_date);
                        @endphp
                        @if (! array_key_exists($termKey, $openTerms))
                            <span class="text-green-700">{{ __('Bezahlt') }}</span>
                        @elseif (($paidTerms[$termKey] ?? 0) != 0)
                            <span class="text-amber-700">{{ __('Teilweise bezahlt') }}</span>
                        @else
                            <span class="text-red-600">{{ __('Offen') }}</span>
                        @endif
                    </td>
                    <td class="py-2">
                        @php
                            $costableKey = $cost->costable_type.':'.$cost->costable_id;
                            $otherIntervals = ($billingIntervalsByCostable[$costableKey] ?? collect())
                                ->reject(fn ($bi) => $bi['id'] === $cost->billing_interval_id);
                            $intervalList = 'intervals:'.$costableKey;
                            if ($canEdit && $otherIntervals->isNotEmpty()) {
                                $lazyLists[$intervalList] ??= \App\Support\LazyOptions::list($billingIntervalsByCostable[$costableKey], fn ($bi) => $bi['id'], fn ($bi) => $bi['label']);
                            }
                        @endphp
                        @if ($canEdit && $otherIntervals->isNotEmpty())
                            <details>
                                <summary class="text-indigo-600 hover:underline cursor-pointer">{{ __('Teilen') }}</summary>
                                <form method="POST" action="{{ route('costs.split', $cost) }}" class="mt-2 flex flex-col gap-2 w-48">
                                    @csrf
                                    <x-return-section :name="\App\Support\PageSection::INVOICE_COSTS" />
                                    <label class="text-xs text-gray-500">
                                        {{ __('Betrag (abzuspalten)') }}
                                        <x-money-input name="amount" class="text-sm" required />
                                        <span class="mt-1 block">{{ __('Zwischen 0 und :amount € (beide ausgeschlossen)', ['amount' => euro($cost->amount)]) }}</span>
                                    </label>
                                    <label class="text-xs text-gray-500">
                                        {{ __('Ziel-Abrechnungsintervall') }}
                                        {{-- Gefüllt beim Aufklappen von "Teilen" (lazy-select.js), ohne das eigene Intervall. --}}
                                        <select name="billing_interval_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" required
                                            data-lazy-options="{{ $intervalList }}" data-lazy-exclude="{{ $cost->billing_interval_id }}">
                                            <x-lazy-placeholder :label="\App\Support\LazyOptions::longestLabel($lazyLists[$intervalList])" />
                                        </select>
                                    </label>
                                    <button type="submit" class="self-start text-indigo-600 hover:underline">{{ __('Aufteilen') }}</button>
                                </form>
                            </details>
                        @endif
                    </td>
                    <td class="py-2">
                        @if ($canEdit)
                        <form method="POST" action="{{ route('costs.destroy', $cost) }}" onsubmit="return confirm('{{ __('Kostenzeile wirklich löschen?') }}')">
                            @csrf
                            <x-return-section :name="\App\Support\PageSection::INVOICE_COSTS" />
                            @method('DELETE')
                            <button type="submit" class="text-red-600 hover:underline">{{ __('Entfernen') }}</button>
                        </form>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    </div>
    @if ($canEdit)
        <x-lazy-option-lists :lists="$lazyLists" />
    @endif

    @if ($canEdit && $invoice->costable && in_array($invoice->periodicity, ['weekly', 'biweekly', 'monthly', 'quarterly', 'yearly'], true))
        <div class="mb-6 p-4 bg-gray-50 rounded-lg">
            <h4 class="font-medium text-sm mb-2">{{ __('Serie vervollständigen') }}</h4>
            <p class="text-xs text-gray-500 mb-2">{{ __('Erzeugt die fehlenden Kostenzeilen für alle Perioden seit Beginn dieser wiederkehrenden Rechnung bis zum gewählten Datum (bereits vorhandene Perioden werden übersprungen).') }}</p>
            <form method="POST" action="{{ route('invoices.complete-series', $invoice) }}" class="grid grid-cols-3 gap-3 items-end">
                @csrf
                <x-return-section :name="\App\Support\PageSection::INVOICE_COSTS" />
                <div>
                    <x-input-label for="complete_series_cost_category_id" :value="__('Kategorie')" />
                    <select id="complete_series_cost_category_id" name="cost_category_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
                        @foreach ($costCategories as $category)
                            <option value="{{ $category->id }}" @selected($invoice->costs->first() && $category->id === $invoice->costs->first()->cost_category_id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="complete_series_until" :value="__('Bis (Standard: heute)')" />
                    <x-text-input id="complete_series_until" name="until" type="date" class="mt-1 block w-full" value="{{ now()->toDateString() }}" />
                </div>
                <div>
                    <x-primary-button>{{ __('Serie vervollständigen') }}</x-primary-button>
                </div>
            </form>
        </div>
    @endif

    @if ($canEdit)
    <h4 class="font-medium text-sm mb-2">{{ __('Kostenzeile hinzufügen') }}</h4>
    <form method="POST" action="{{ route('costs.store') }}" class="grid grid-cols-2 gap-3 items-end">
        @csrf
        <x-return-section :name="\App\Support\PageSection::INVOICE_COSTS" />
        <input type="hidden" name="invoice_id" value="{{ $invoice->id }}">

        @php
            $invoiceCostableKey = $invoice->costable
                ? $invoice->costable->getMorphClass().':'.$invoice->costable->getKey()
                : null;
        @endphp

        <div>
            <x-input-label for="new_costable" :value="__('Zuordnung')" />
            <select id="new_costable" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                @foreach ($costables as $key => $label)
                    <option value="{{ $key }}" @selected($key === $invoiceCostableKey)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <x-input-label for="new_billing_interval_id" :value="__('Abrechnungsintervall')" />
            <select id="new_billing_interval_id" name="billing_interval_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required></select>
        </div>

        <div>
            <x-input-label for="new_cost_category_id" :value="__('Kategorie')" />
            <select id="new_cost_category_id" name="cost_category_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required></select>
            <p id="new_cost_category_id_hint" class="text-xs text-gray-500 mt-1 hidden">{{ __('Einem Mietvertrag direkt zugewiesene Kosten zählen in der Betriebskostenabrechnung nur, wenn die Kategorie für diese Verwaltungsgruppe die Abrechnungsart "Individuell" hat – daher stehen hier nur diese Kategorien zur Auswahl.') }}</p>
        </div>

        <div>
            <x-input-label for="new_amount" :value="__('Betrag')" />
            <x-money-input id="new_amount" name="amount" :value="$invoice->effectiveAmount()" required />
        </div>

        <div>
            <x-input-label for="new_period_date" :value="__('Periode (Monat/Jahr der Abbuchung)')" />
            <x-text-input id="new_period_date" name="period_date" type="date" class="mt-1 block w-full" value="{{ optional($invoice->booking_date ?? $invoice->invoice_date)->toDateString() }}" required />
        </div>

        <input type="hidden" name="costable_type" id="new_costable_type">
        <input type="hidden" name="costable_id" id="new_costable_id">

        <div class="col-span-2">
            <x-input-error :messages="$errors->get('amount')" class="mt-2" />
            <x-primary-button>{{ __('Hinzufügen') }}</x-primary-button>
        </div>
    </form>

    <script>
        (function () {
            const billingIntervalsByCostable = @json($billingIntervalsByCostable);
            const costCategoriesByCostable = @json($costCategoriesByCostable);
            const costableSelect = document.getElementById('new_costable');
            const billingIntervalSelect = document.getElementById('new_billing_interval_id');
            const costCategorySelect = document.getElementById('new_cost_category_id');
            const costCategoryHint = document.getElementById('new_cost_category_id_hint');
            const costableTypeInput = document.getElementById('new_costable_type');
            const costableIdInput = document.getElementById('new_costable_id');

            // Optionen per DOM statt innerHTML: Bezeichnungen (Kundenaccounts, Kategorien,
            // Konten) sind Benutzereingaben und dürfen nicht als HTML ausgewertet werden.
            function setOptions(select, options, placeholder = null) {
                select.replaceChildren();
                if (placeholder !== null) {
                    select.add(new Option(placeholder, ''));
                }
                for (const o of options) {
                    select.add(new Option(o.label, o.id));
                }
            }

            function refresh() {
                const [type, id] = costableSelect.value.split(':');
                costableTypeInput.value = type;
                costableIdInput.value = id;
                setOptions(billingIntervalSelect, billingIntervalsByCostable[costableSelect.value] ?? []);
                setOptions(costCategorySelect, costCategoriesByCostable[costableSelect.value] ?? []);
                costCategoryHint.classList.toggle('hidden', type !== 'lease');
            }

            costableSelect.addEventListener('change', refresh);
            refresh();
        })();
    </script>
    @endif
</div>
