{{--
    Externe Sondertilgungen eines Kreditkontos (Feinübersicht, $account, $canEdit):
    Liste mit Beleg und – mit Schreibrecht – Formular zum Anlegen.
--}}
@php($repayments = $account->externalRepayments)
<div id="{{ \App\Support\PageSection::EXTERNAL_REPAYMENTS }}" class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 text-sm" data-external-repayments>
    <h3 class="font-semibold mb-1">{{ __('Externe Sondertilgungen') }}</h3>
    <p class="text-gray-500 mb-4">{{ __('Mindern die Restschuld des Kredits, ohne dass ein anderes Konto belastet wird – z. B. ein Tilgungszuschuss.') }}</p>

    @if ($repayments->isNotEmpty())
        <div class="overflow-x-auto">
        <table class="w-full text-left mb-4">
            <thead class="text-gray-600">
                <tr>
                    <th class="py-2">{{ __('Datum') }}</th>
                    <th class="py-2 text-right">{{ __('Betrag') }}</th>
                    <th class="py-2 pl-4">{{ __('Kommentar') }}</th>
                    <th class="py-2">{{ __('Beleg') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @foreach ($repayments as $repayment)
                    <tr>
                        <td class="py-2 whitespace-nowrap">
                            @if ($canEdit)
                                <a href="{{ route('external-repayments.edit', $repayment) }}" class="hover:underline">{{ $repayment->repayment_date->format($dateFormat) }}</a>
                            @else
                                {{ $repayment->repayment_date->format($dateFormat) }}
                            @endif
                        </td>
                        <td class="py-2 text-right whitespace-nowrap">{{ euro($repayment->amount) }} €</td>
                        <td class="py-2 pl-4 text-gray-500">{{ $repayment->comment }}</td>
                        <td class="py-2">
                            @if ($repayment->file_path)
                                <div class="flex items-center gap-3">
                                    <x-receipt-link :record="$repayment" route="files.external-repayment" />
                                    @if ($canEdit)
                                        <form method="POST" action="{{ route('external-repayments.file.destroy', $repayment) }}" onsubmit="return confirm('{{ __('Beleg wirklich entfernen?') }}')">
                                            @csrf
                                            <x-return-section :name="\App\Support\PageSection::EXTERNAL_REPAYMENTS" />
                                            @method('DELETE')
                                            <button type="submit" class="text-red-600 hover:underline">{{ __('Entfernen') }}</button>
                                        </form>
                                    @endif
                                </div>
                            @elseif ($canEdit)
                                <form method="POST" action="{{ route('external-repayments.file.store', $repayment) }}" enctype="multipart/form-data" class="flex items-center gap-2">
                                    @csrf
                                    <x-return-section :name="\App\Support\PageSection::EXTERNAL_REPAYMENTS" />
                                    <input type="file" name="{{ \App\Services\RecordReceipt::FIELD_FILE }}" accept=".{{ implode(',.', \App\Support\FileStorage::ALLOWED_EXTENSIONS) }}" class="text-xs" required>
                                    <button type="submit" class="text-gray-600 hover:underline">{{ __('Hochladen') }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @else
        <p class="text-gray-500 mb-4">{{ __('Noch keine externen Sondertilgungen.') }}</p>
    @endif

    @if ($canEdit)
        <form method="POST" action="{{ route('external-repayments.store', $account) }}" class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-end" enctype="multipart/form-data">
            @csrf
            <x-return-section :name="\App\Support\PageSection::EXTERNAL_REPAYMENTS" />
            <div>
                <x-input-label for="repayment_date" :value="__('Datum')" />
                <x-text-input id="repayment_date" name="repayment_date" type="date" class="mt-1 block w-full" :value="old('repayment_date', now()->toDateString())" required />
                <x-input-error :messages="$errors->get('repayment_date')" class="mt-2" />
            </div>
            <div>
                <x-input-label for="repayment_amount" :value="__('Betrag')" />
                <x-money-input id="repayment_amount" name="amount" :value="old('amount')" required />
                <x-input-error :messages="$errors->get('amount')" class="mt-2" />
            </div>
            <div class="sm:col-span-2">
                <x-input-label for="repayment_comment" :value="__('Kommentar (optional)')" />
                <x-text-input id="repayment_comment" name="comment" type="text" class="mt-1 block w-full" :value="old('comment')" />
                <x-input-error :messages="$errors->get('comment')" class="mt-2" />
            </div>
            <x-receipt-input id="repayment_file" class="sm:col-span-2" route="files.external-repayment" />
            <div class="sm:col-span-2">
                <x-input-error :messages="$errors->get('account_id')" class="mt-2" />
                <x-primary-button>{{ __('Sondertilgung erfassen') }}</x-primary-button>
            </div>
        </form>
    @endif
</div>
