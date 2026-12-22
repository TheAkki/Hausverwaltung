<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Externe Sondertilgung bearbeiten') }}: {{ $account->name }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 space-y-6">
                <form method="POST" action="{{ route('external-repayments.update', $repayment) }}" class="grid grid-cols-1 sm:grid-cols-2 gap-4" enctype="multipart/form-data">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::EXTERNAL_REPAYMENTS" />
                    @method('PUT')
                    <div>
                        <x-input-label for="repayment_date" :value="__('Datum')" />
                        <x-text-input id="repayment_date" name="repayment_date" type="date" class="mt-1 block w-full" :value="old('repayment_date', $repayment->repayment_date->toDateString())" required />
                        <x-input-error :messages="$errors->get('repayment_date')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="amount" :value="__('Betrag')" />
                        <x-money-input id="amount" name="amount" :value="old('amount', $repayment->amount)" required />
                        <x-input-error :messages="$errors->get('amount')" class="mt-2" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="comment" :value="__('Kommentar (optional)')" />
                        <x-text-input id="comment" name="comment" type="text" class="mt-1 block w-full" :value="old('comment', $repayment->comment)" />
                        <x-input-error :messages="$errors->get('comment')" class="mt-2" />
                    </div>
                    <x-receipt-input id="repayment_file" class="sm:col-span-2" :record="$repayment" route="files.external-repayment" />
                    <div class="sm:col-span-2 flex items-center gap-4">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <a href="{{ route('accounts.show', $account) }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
                    </div>
                </form>

                <form method="POST" action="{{ route('external-repayments.destroy', $repayment) }}" onsubmit="return confirm('{{ __('Sondertilgung wirklich löschen?') }}')" class="border-t pt-4">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::EXTERNAL_REPAYMENTS" />
                    @method('DELETE')
                    <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Sondertilgung löschen') }}</button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
