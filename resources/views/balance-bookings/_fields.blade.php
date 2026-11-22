{{-- Felder einer Saldenbuchung; $booking ist beim Anlegen null. --}}
<div>
    <x-input-label for="booking_date" :value="__('Datum')" />
    <x-text-input id="booking_date" name="booking_date" type="date" class="mt-1 block w-full" :value="old('booking_date', $booking?->booking_date->toDateString() ?? now()->toDateString())" required />
    <x-input-error :messages="$errors->get('booking_date')" class="mt-2" />
</div>
<div>
    <x-input-label for="position" :value="__('Zeitpunkt')" />
    <select id="position" name="position" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
        @foreach (\App\Models\AccountBalanceBooking::POSITIONS as $position)
            <option value="{{ $position }}" @selected(old('position', $booking?->position ?? \App\Models\AccountBalanceBooking::POSITION_END) === $position)>
                {{ \App\Models\AccountBalanceBooking::positionLabel($position) }}
            </option>
        @endforeach
    </select>
    <x-input-error :messages="$errors->get('position')" class="mt-2" />
</div>
<div>
    <x-input-label for="balance" :value="__('Kontostand')" />
    <x-text-input id="balance" name="balance" type="number" step="0.01" data-money class="mt-1 block w-full" :value="old('balance', $booking?->balance)" required />
    <x-input-error :messages="$errors->get('balance')" class="mt-2" />
</div>
<div>
    <x-input-label for="comment" :value="__('Notiz (optional)')" />
    <x-text-input id="comment" name="comment" type="text" class="mt-1 block w-full" :value="old('comment', $booking?->comment)" />
    <x-input-error :messages="$errors->get('comment')" class="mt-2" />
</div>
