<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Umbuchung bearbeiten') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 space-y-6">
                <form method="POST" action="{{ route('account-transfers.update', $transfer) }}" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::ACCOUNT_TRANSFERS" />
                    @method('PUT')
                    @foreach (['from_account_id' => __('Von Konto'), 'to_account_id' => __('Zu Konto')] as $field => $label)
                        <div>
                            <x-input-label :for="$field" :value="$label" />
                            <select id="{{ $field }}" name="{{ $field }}" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
                                @foreach ($managementGroup->accounts as $account)
                                    <option value="{{ $account->id }}" @selected((int) old($field, $transfer->{$field}) === $account->id)>{{ $account->name }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get($field)" class="mt-2" />
                        </div>
                    @endforeach
                    <div>
                        <x-input-label for="amount" :value="__('Betrag')" />
                        <x-text-input id="amount" name="amount" type="number" step="0.01" min="{{ \App\Services\Accounts\AccountInput::MIN_TRANSFER_AMOUNT }}" data-money class="mt-1 block w-full" :value="old('amount', $transfer->amount)" required />
                        <x-input-error :messages="$errors->get('amount')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="transfer_date" :value="__('Datum')" />
                        <x-text-input id="transfer_date" name="transfer_date" type="date" class="mt-1 block w-full" :value="old('transfer_date', $transfer->transfer_date->toDateString())" required />
                        <x-input-error :messages="$errors->get('transfer_date')" class="mt-2" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="comment" :value="__('Kommentar (optional)')" />
                        <x-text-input id="comment" name="comment" type="text" class="mt-1 block w-full" :value="old('comment', $transfer->comment)" />
                        <x-input-error :messages="$errors->get('comment')" class="mt-2" />
                    </div>
                    <div class="sm:col-span-2 flex items-center gap-4">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <a href="{{ route('management-groups.show', $managementGroup) }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
                    </div>
                </form>

                <form method="POST" action="{{ route('account-transfers.destroy', $transfer) }}" onsubmit="return confirm('{{ __('Umbuchung wirklich löschen?') }}')" class="border-t pt-4">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::ACCOUNT_TRANSFERS" />
                    @method('DELETE')
                    <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Umbuchung löschen') }}</button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
