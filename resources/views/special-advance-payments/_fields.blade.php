{{-- Felder einer Sondervorauszahlung (Anlegen und Bearbeiten); $payment ist beim Anlegen null. --}}
@php
    $payment = $payment ?? null;
@endphp
<div>
    <x-input-label for="billing_interval_id" :value="__('Abrechnungsintervall')" />
    <select id="billing_interval_id" name="billing_interval_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
        @foreach ($billingIntervals as $billingInterval)
            <option value="{{ $billingInterval->id }}" @selected((int) old('billing_interval_id', $payment?->billing_interval_id) === $billingInterval->id)>{{ $billingInterval->start_date->format('d.m.Y') }} &ndash; {{ $billingInterval->end_date->format('d.m.Y') }} @if ($billingInterval->description) ({{ $billingInterval->description }}) @endif</option>
        @endforeach
    </select>
    <x-input-error :messages="$errors->get('billing_interval_id')" class="mt-2" />
</div>

<div>
    <x-input-label for="date" :value="__('Datum')" />
    <x-text-input id="date" name="date" type="date" class="mt-1 block w-full" :value="old('date', $payment?->date?->toDateString())" required />
    <x-input-error :messages="$errors->get('date')" class="mt-2" />
</div>

<div>
    <x-input-label for="amount" :value="__('Betrag')" />
    <x-money-input id="amount" name="amount" :value="old('amount', $payment?->amount)" required />
    <p class="text-xs text-gray-500 mt-1">{{ __('Immer positiv. Eine gebuchte Sondervorauszahlung mindert das Ergebnis der Betriebskostenabrechnung wie eine Vorauszahlung.') }}</p>
    <x-input-error :messages="$errors->get('amount')" class="mt-2" />
</div>

<div>
    <x-input-label for="booking_date" :value="__('Buchungsdatum (optional)')" />
    <x-text-input id="booking_date" name="booking_date" type="date" class="mt-1 block w-full" :value="old('booking_date', $payment?->booking_date?->toDateString())" />
    <x-input-error :messages="$errors->get('booking_date')" class="mt-2" />
</div>

@if ($accounts->isNotEmpty())
    <div>
        <x-input-label for="account_id" :value="__('Konto')" />
        <select id="account_id" name="account_id" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}" @selected($account->id === (int) old('account_id', $defaultAccountId))>{{ $account->name }}</option>
            @endforeach
        </select>
        <p class="text-xs text-gray-500 mt-1">{{ __('Eine gebuchte Sondervorauszahlung zählt an ihrem Buchungsdatum im Kontostand dieses Kontos.') }}</p>
        <x-input-error :messages="$errors->get('account_id')" class="mt-2" />
    </div>
@endif

<div>
    <x-input-label for="notes" :value="__('Notizen (optional)')" />
    <textarea id="notes" name="notes" rows="3" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">{{ old('notes', $payment?->notes) }}</textarea>
    <x-input-error :messages="$errors->get('notes')" class="mt-2" />
</div>

<x-receipt-input :record="$payment" route="files.special-advance-payment" />

<div class="flex items-center gap-4">
    <x-primary-button>{{ __('Save') }}</x-primary-button>
    <a href="{{ route('leases.show', $lease) }}#{{ \App\Support\PageSection::LEASE_SPECIAL_ADVANCES }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
</div>
