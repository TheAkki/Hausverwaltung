<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Administration') }}: {{ $group->name }}</h2>
            <a href="{{ route('groups.show', $group) }}" class="text-sm text-gray-600 hover:underline">{{ __('Zurück zur Gruppe') }}</a>
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[922px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session(\App\Http\Controllers\GroupAdministrationController::STATUS))
                <div class="bg-green-50 border border-green-200 text-green-900 rounded-lg p-4 text-sm" data-administration-status>
                    {{ session(\App\Http\Controllers\GroupAdministrationController::STATUS) }}
                </div>
            @endif
            <x-input-error :messages="$errors->get(\App\Services\GroupAdministration\UnusedIssuerAccounts::FIELD)" />

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-unused-issuer-accounts>
                <div class="flex justify-between items-center mb-2">
                    <h3 id="{{ \App\Support\PageSection::UNUSED_ISSUER_ACCOUNTS }}" class="font-semibold">{{ __('Leere Kundenaccounts') }}</h3>
                    @if ($unusedAccounts->isNotEmpty())
                        <form method="POST" action="{{ route('groups.unused-issuer-accounts.destroy-all', $group) }}"
                              onsubmit="return confirm('{{ __('Alle leeren Kundenaccounts dieser Gruppe löschen?') }}')">
                            @csrf
                            <x-return-section :name="\App\Support\PageSection::UNUSED_ISSUER_ACCOUNTS" />
                            @method('DELETE')
                            <x-danger-button>{{ __('Alle löschen') }} ({{ $unusedAccounts->count() }})</x-danger-button>
                        </form>
                    @endif
                </div>
                <p class="text-sm text-gray-600 mb-4">
                    {{ __('Kundenaccounts der Rechnungssteller dieser Gruppe, die in keiner Rechnung verwendet werden.') }}
                </p>

                @if ($unusedAccounts->isEmpty())
                    <p class="text-sm text-gray-500">{{ __('Es gibt keine leeren Kundenaccounts.') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm text-left">
                            <thead class="text-gray-600">
                                <tr>
                                    <th class="py-2">{{ __('Rechnungssteller') }}</th>
                                    <th class="py-2">{{ __('Kundennummer') }}</th>
                                    <th class="py-2">{{ __('Beschreibung') }}</th>
                                    <th class="py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @foreach ($unusedAccounts as $account)
                                    <tr>
                                        <td class="py-2">
                                            <a href="{{ route('invoice-issuers.show', $account->invoiceIssuer) }}" class="hover:underline">{{ $account->invoiceIssuer->fullName() }}</a>
                                        </td>
                                        <td class="py-2">{{ $account->customer_number }}</td>
                                        <td class="py-2">{{ $account->description }}</td>
                                        <td class="py-2 text-right">
                                            <form method="POST" action="{{ route('groups.unused-issuer-accounts.destroy', [$group, $account]) }}" class="inline"
                                                  onsubmit="return confirm('{{ __('Diesen Kundenaccount löschen?') }}')">
                                                @csrf
                                                <x-return-section :name="\App\Support\PageSection::UNUSED_ISSUER_ACCOUNTS" />
                                                @method('DELETE')
                                                <button type="submit" class="text-red-600 hover:underline">{{ __('Löschen') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" id="{{ \App\Support\PageSection::GROUP_DOCUMENT_WARNINGS }}" data-document-warnings>
                <h3 class="font-semibold mb-2">{{ __('Dokumenten-Warnung') }}</h3>
                <p class="text-sm text-gray-600 mb-4">
                    {{ __('Welche Dokumente jedes Mietvertrags dieser Gruppe geprüft werden und ab wann ein Fehlen unter „Fehlende Dokumente“ erscheint. Im Mietvertrag lässt sich die Prüfung je Dokument zusätzlich abschalten.') }}
                </p>
                <x-input-error :messages="collect($errors->getMessages())->filter(fn ($messages, $key) => str_starts_with($key, \App\Services\LeaseDocuments\DocumentWarningSettings::FIELD))->flatten()->all()" class="mb-2" />

                <form method="POST" action="{{ route('groups.document-warnings.update', $group) }}">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::GROUP_DOCUMENT_WARNINGS" />
                    @method('PUT')
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm text-left">
                            <thead class="text-gray-600">
                                <tr>
                                    <th class="py-2">{{ __('Platzhalter') }}</th>
                                    <th class="py-2">{{ __('Prüfen') }}</th>
                                    <th class="py-2">{{ __('Warnung ab') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @foreach ($documentWarnings as $rule)
                                    <tr data-document-warning="{{ $rule->slot->value }}">
                                        <td class="py-2">{{ $rule->slot->label() }}</td>
                                        <td class="py-2">
                                            <input type="hidden" name="warnings[{{ $rule->slot->value }}][active]" value="0">
                                            <input type="checkbox" name="warnings[{{ $rule->slot->value }}][active]" value="1" @checked($rule->active)
                                                   aria-label="{{ __('Prüfen') }}: {{ $rule->slot->label() }}">
                                        </td>
                                        <td class="py-2">
                                            <select name="warnings[{{ $rule->slot->value }}][warning_start]" class="border-gray-300 rounded-md shadow-sm text-sm"
                                                    aria-label="{{ __('Warnung ab') }}: {{ $rule->slot->label() }}">
                                                @foreach ($warningStarts as $start)
                                                    <option value="{{ $start->value }}" @selected($rule->start === $start)>{{ $start->label() }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="flex justify-end mt-4">
                        <x-primary-button>{{ __('Speichern') }}</x-primary-button>
                    </div>
                </form>
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" id="tags" data-group-tags>
                <h3 class="font-semibold mb-2">{{ __('Tags') }}</h3>
                <p class="text-sm text-gray-600 mb-4">
                    {{ __('Tags der Rechnungen und Forderungen dieser Gruppe. Ein gelöschtes Tag verschwindet von allen Rechnungen und Forderungen.') }}
                </p>

                @if ($tags->isEmpty())
                    <p class="text-sm text-gray-500">{{ __('Die Gruppe hat noch keine Tags.') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm text-left">
                            <thead class="text-gray-600">
                                <tr>
                                    <th class="py-2">{{ __('Tag') }}</th>
                                    <th class="py-2">{{ __('Rechnungen') }}</th>
                                    <th class="py-2">{{ __('Forderungen') }}</th>
                                    <th class="py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                @foreach ($tags as $tag)
                                    <tr>
                                        <td class="py-2">
                                            <a href="{{ route('invoices.index', ['tag' => $tag->name, 'show_completed' => 1]) }}" class="hover:underline">{{ $tag->name }}</a>
                                        </td>
                                        <td class="py-2">{{ $tag->invoices_count }}</td>
                                        <td class="py-2">{{ $tag->settlement_claims_count }}</td>
                                        <td class="py-2 text-right">
                                            <form method="POST" action="{{ route('groups.tags.destroy', [$group, $tag]) }}" class="inline"
                                                  onsubmit="return confirm('{{ __('Dieses Tag von allen Rechnungen und Forderungen entfernen und löschen?') }}')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="text-red-600 hover:underline">{{ __('Löschen') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
