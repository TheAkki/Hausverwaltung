<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Konto bearbeiten') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <form method="POST" action="{{ route('accounts.update', $account) }}" class="space-y-4">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::ACCOUNTS" />
                    @method('PUT')

                    <div>
                        <x-input-label for="name" :value="__('Name')" />
                        <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $account->name)" required autofocus />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>

                    @include('accounts._type-select', ['selected' => $account->type])

                    <div>
                        <x-input-label for="description" :value="__('Beschreibung')" />
                        <textarea id="description" name="description" rows="3" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm">{{ old('description', $account->description) }}</textarea>
                        <x-input-error :messages="$errors->get('description')" class="mt-2" />
                    </div>

                    <fieldset class="border border-gray-200 rounded-md p-4">
                        <legend class="text-sm font-medium text-gray-700 px-1">{{ __('Initialbuchung') }}</legend>
                        <p class="text-xs text-gray-500 mb-3">{{ __('Stand des Kontos zu Beginn des Startdatums. Davor steht das Konto auf 0,00 €, und es kann nichts früher gebucht werden.') }}</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <x-input-label for="start_date" :value="__('Startdatum')" />
                                <x-text-input id="start_date" name="start_date" type="date" class="mt-1 block w-full" :value="old('start_date', $account->start_date?->toDateString())" required />
                                <x-input-error :messages="$errors->get('start_date')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="initial_balance" :value="__('Startsaldo')" />
                                <x-money-input id="initial_balance" name="initial_balance" :value="old('initial_balance', $account->initial_balance)" />
                                <x-input-error :messages="$errors->get('initial_balance')" class="mt-2" />
                            </div>
                        </div>
                    </fieldset>

                    <div class="flex items-center gap-2">
                        <input id="is_default" name="is_default" type="checkbox" value="1" class="rounded border-gray-300 shadow-sm" {{ old('is_default', $account->is_default) ? 'checked' : '' }}>
                        <x-input-label for="is_default" :value="__('Als Defaultkonto markieren')" class="!mb-0" />
                    </div>

                    <div class="flex items-center gap-4">
                        <x-primary-button>{{ __('Save') }}</x-primary-button>
                        <a href="{{ route('management-groups.show', $account->managementGroup) }}" class="text-sm text-gray-600 hover:underline">{{ __('Abbrechen') }}</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
