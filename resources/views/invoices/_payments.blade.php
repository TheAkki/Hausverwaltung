{{--
    Zahlungen einer Rechnung (Konzept.md "#### Zahlungen"): wann, wie viel und – mit
    Kontensystem – von welchem Konto bezahlt wurde. Getrennt von der Zuordnung (Kosten).
--}}
@php
    $terms = \App\Services\Payments\InvoiceTerms::class;
    $recurring = $invoice->periodicity !== \App\Models\Invoice::PERIODICITY_ONCE;
    // Auch bei einem Mietvertrag: bezahlt wird vom Konto, angerechnet dem Mieter.
    $paymentGroup = $invoice->costable
        ? \App\Services\InvoiceSeries\CostableManagementGroup::of($invoice->costable)
        : null;
    $paymentAccounts = $paymentGroup?->kontosystemEnabled() ? $paymentGroup->accounts()->orderBy('name')->get() : collect();
    $defaultAccountId = $paymentGroup?->kontosystemEnabled() ? $paymentGroup->defaultAccount()?->id : null;
    $termDates = $invoice->costs->map(fn ($cost) => $cost->period_date?->toDateString())->filter()->unique()->sort()->values();
    $openTerms = $terms::openByTerm($invoice);
    $defaultTerm = $terms::oldestOpenTermDate($invoice);
    $defaultAmount = $openTerms[$terms::key($invoice, $defaultTerm)] ?? null;
    $totalOpen = array_sum($openTerms);
    $unassignedPayments = $terms::unassignedPayments($invoice);
    // Ein Viewer (Konzept.md "### Benutzergruppen") sieht die Zahlungen nur.
    $canEdit = $canEdit ?? true;
    // Termine der Zahlungszeilen werden nachgeladen (lazy-select.js): einmal JSON statt in jeder Zeile.
    $termList = \App\Support\LazyOptions::list($termDates, fn ($date) => $date, fn ($date) => \Illuminate\Support\Carbon::parse($date)->format('d.m.Y'));
@endphp
<div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
    <h3 id="{{ \App\Support\PageSection::INVOICE_PAYMENTS }}" class="font-semibold mb-1">{{ __('Zahlungen') }}</h3>
    <p class="text-sm text-gray-600 mb-4">
        @if ($invoice->costs->isEmpty())
            {{ __('Noch keine Kostenzeile – eine Zahlung braucht einen Termin.') }}
        @elseif ($openTerms === [])
            <span class="text-green-700">{{ __('Vollständig bezahlt.') }}</span>
        @else
            {{ __('Offen: :amount €', ['amount' => euro($totalOpen)]) }}
        @endif
    </p>
    @if ($unassignedPayments->isNotEmpty())
        <p class="text-sm text-amber-700 mb-4" data-unassigned-payments-hint>
            {{ __('Zahlungen ohne Kategorie: :amount € – ihr Termin hat keine Kostenzeile. Sie fehlen in den Auswertungen nach Kategorie, bis er wieder Kostenzeilen hat.', ['amount' => euro($unassignedPayments->sum('amount'))]) }}
            <a href="{{ route('unassigned-bookings.index') }}#{{ \App\Support\PageSection::UNASSIGNED_PAYMENTS }}" class="underline">{{ __('Alle Zahlungen ohne Kategorie') }}</a>
        </p>
    @endif

    @if ($invoice->payments->isNotEmpty())
        <div class="overflow-x-auto mb-4">
            <table class="w-full text-sm text-left">
                <thead class="text-gray-600">
                    <tr>
                        @if ($recurring)
                            <th class="py-2">{{ __('Termin') }}</th>
                        @endif
                        <th class="py-2">{{ __('Zahlungsdatum') }}</th>
                        <th class="py-2">{{ __('Betrag') }}</th>
                        @if ($paymentAccounts->isNotEmpty())
                            <th class="py-2">{{ __('Konto') }}</th>
                        @endif
                        <th class="py-2"></th>
                        <th class="py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    @foreach ($invoice->payments as $payment)
                        @if (! $canEdit)
                            <tr data-payment-readonly>
                                @if ($recurring)
                                    <td class="py-2">{{ $payment->period_date->format('d.m.Y') }}</td>
                                @endif
                                <td class="py-2">{{ $payment->payment_date->format('d.m.Y') }}</td>
                                <td class="py-2 whitespace-nowrap">{{ euro($payment->amount) }} €</td>
                                @if ($paymentAccounts->isNotEmpty())
                                    <td class="py-2">{{ $paymentAccounts->firstWhere('id', $payment->account_id)?->name }}</td>
                                @endif
                                <td class="py-2"></td>
                                <td class="py-2"></td>
                            </tr>
                            @continue
                        @endif
                        <tr>
                            <td class="py-2" @unless ($recurring) hidden @endunless>
                                <form id="payment-{{ $payment->id }}" method="POST" action="{{ route('invoice-payments.update', $payment) }}">
                                    @csrf
                                    @method('PUT')
                                    <x-return-section :name="\App\Support\PageSection::INVOICE_PAYMENTS" />
                                </form>
                                @if ($recurring)
                                    {{-- Nur der gewählte Termin; die übrigen setzt lazy-select.js beim Anfassen ein. --}}
                                    <select name="period_date" form="payment-{{ $payment->id }}" aria-label="{{ __('Termin') }}" class="border-gray-300 rounded-md shadow-sm text-sm" data-lazy-options="terms">
                                        @if ($termDates->contains($payment->period_date->toDateString()))
                                            <option value="{{ $payment->period_date->toDateString() }}" selected>{{ $payment->period_date->format('d.m.Y') }}</option>
                                        @else
                                            {{-- Termin ohne Kostenzeile: bleibt wählbar, damit Speichern die Zahlung nicht still verschiebt. --}}
                                            <option value="{{ $payment->period_date->toDateString() }}" selected>{{ __(':date (ohne Kostenzeile)', ['date' => $payment->period_date->format('d.m.Y')]) }}</option>
                                        @endif
                                    </select>
                                @endif
                            </td>
                            <td class="py-2">
                                <input type="date" name="payment_date" form="payment-{{ $payment->id }}" value="{{ $payment->payment_date->toDateString() }}" aria-label="{{ __('Zahlungsdatum') }}" class="w-36 border-gray-300 rounded-md shadow-sm text-sm" required>
                            </td>
                            <td class="py-2">
                                <x-money-input name="amount" form="payment-{{ $payment->id }}" :value="$payment->amount" wrapper="w-32" class="text-sm" aria-label="{{ __('Betrag') }}" required />
                            </td>
                            @if ($paymentAccounts->isNotEmpty())
                                <td class="py-2">
                                    <select name="account_id" form="payment-{{ $payment->id }}" aria-label="{{ __('Konto') }}" class="border-gray-300 rounded-md shadow-sm text-sm">
                                        @foreach ($paymentAccounts as $account)
                                            <option value="{{ $account->id }}" @selected($account->id === $payment->account_id)>{{ $account->name }}</option>
                                        @endforeach
                                    </select>
                                </td>
                            @endif
                            <td class="py-2">
                                <button type="submit" form="payment-{{ $payment->id }}" class="text-indigo-600 hover:underline">{{ __('Speichern') }}</button>
                            </td>
                            <td class="py-2">
                                <form method="POST" action="{{ route('invoice-payments.destroy', $payment) }}" onsubmit="return confirm('{{ __('Zahlung wirklich löschen?') }}')">
                                    @csrf
                                    @method('DELETE')
                                    <x-return-section :name="\App\Support\PageSection::INVOICE_PAYMENTS" />
                                    <button type="submit" class="text-red-600 hover:underline">{{ __('Entfernen') }}</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($canEdit && $recurring)
            <x-lazy-option-lists :lists="['terms' => $termList]" />
        @endif
    @endif

    @if ($canEdit && $invoice->costs->isNotEmpty())
        <h4 class="font-medium text-sm mb-2">{{ __('Zahlung hinzufügen') }}</h4>
        <form method="POST" action="{{ route('invoices.payments.store', $invoice) }}" class="grid grid-cols-2 md:grid-cols-4 gap-3 items-end">
            @csrf
            <x-return-section :name="\App\Support\PageSection::INVOICE_PAYMENTS" />
            @if ($recurring)
                <div>
                    <x-input-label for="new_payment_period_date" :value="__('Termin')" />
                    <select id="new_payment_period_date" name="period_date" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                        @foreach ($termDates as $date)
                            <option value="{{ $date }}" @selected($date === old('period_date', $defaultTerm))>{{ \Illuminate\Support\Carbon::parse($date)->format('d.m.Y') }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div>
                <x-input-label for="new_payment_date" :value="__('Zahlungsdatum')" />
                <x-text-input id="new_payment_date" name="payment_date" type="date" class="mt-1 block w-full" value="{{ old('payment_date', now()->toDateString()) }}" required />
            </div>
            <div>
                <x-input-label for="new_payment_amount" :value="__('Betrag')" />
                <x-money-input id="new_payment_amount" name="amount" :value="old('amount', $defaultAmount)" required />
            </div>
            @if ($paymentAccounts->isNotEmpty())
                <div>
                    <x-input-label for="new_payment_account_id" :value="__('Konto')" />
                    <select id="new_payment_account_id" name="account_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
                        @foreach ($paymentAccounts as $account)
                            <option value="{{ $account->id }}" @selected($account->id === (int) old('account_id', $defaultAccountId))>{{ $account->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="col-span-2 md:col-span-4">
                {{-- Eigene Fehler-Bag; ein unzulässiges Konto (AccountBookingException) meldet die App global am Feld. --}}
                <x-input-error :messages="[...$errors->getBag(\App\Http\Controllers\InvoicePaymentController::ERROR_BAG)->all(), ...$errors->get('account_id'), ...$errors->get('payment_date')]" class="mt-2" />
                <x-primary-button>{{ __('Zahlung erfassen') }}</x-primary-button>
            </div>
        </form>
    @endif
</div>
