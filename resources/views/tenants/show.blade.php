@php
    $canEdit = auth()->user()->can('update', $tenant);
@endphp
<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                {{ $tenant->fullName() }}
                @if ($tenant->company_name)
                    <span class="text-base font-normal text-gray-500">({{ $tenant->company_name }})</span>
                @endif
            </h2>
            @if ($canEdit)
                <a href="{{ route('tenants.edit', $tenant) }}" class="text-sm text-gray-600 hover:underline">{{ __('Bearbeiten') }}</a>
            @endif
        </div>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session(\App\Http\Controllers\TenantController::TRANSFER_STATUS))
                <div class="bg-green-50 border border-green-200 text-green-900 rounded-lg p-4 text-sm" data-transfer-status>
                    {{ session(\App\Http\Controllers\TenantController::TRANSFER_STATUS) }}
                </div>
            @endif

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                @if ($tenant->salutation)
                    <p class="text-sm text-gray-500">{{ $tenant->salutation }}</p>
                @endif
                <p class="text-sm text-gray-700">{{ $tenant->street }}, {{ $tenant->postal_code }} {{ $tenant->city }}</p>
                @if ($tenant->email || $tenant->mobile_phone)
                    <p class="text-sm text-gray-500 mt-2">
                        @if ($tenant->email) {{ $tenant->email }} @endif
                        @if ($tenant->mobile_phone) &middot; {{ $tenant->mobile_phone }} @endif
                    </p>
                @endif
                @if ($tenant->iban || $tenant->bic)
                    <p class="text-sm text-gray-500 mt-2">
                        @if ($tenant->iban) IBAN: {{ \App\Support\IbanFormatter::format($tenant->iban) }} @endif
                        @if ($tenant->bic) &middot; BIC: {{ $tenant->bic }} @endif
                    </p>
                @endif
            </div>

            @if ($tenant->notes)
                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                    <h3 class="font-semibold mb-3">{{ __('Notizen') }}</h3>
                    <p class="text-sm text-gray-700 whitespace-pre-line">{{ $tenant->notes }}</p>
                </div>
            @endif

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold mb-3">{{ __('Mietverträge') }}</h3>
                <ul class="text-sm divide-y">
                    @forelse ($tenant->leases as $lease)
                        <li class="py-2 {{ $lease->isExpired() ? 'text-gray-400' : '' }}" @if ($lease->isExpired()) data-expired-lease @endif>
                            <a href="{{ route('leases.show', $lease) }}" class="hover:underline">
                                {{ $lease->rentalUnit->managementUnit->street }} &mdash; {{ $lease->rentalUnit->label() }}
                            </a>
                        </li>
                    @empty
                        <li class="py-2 text-gray-500">{{ __('Keine Mietverträge vorhanden.') }}</li>
                    @endforelse
                </ul>
            </div>

            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <h3 id="{{ \App\Support\PageSection::TENANT_DOCUMENTS }}" class="font-semibold mb-4">{{ __('Dokumente') }}</h3>
                <ul class="text-sm divide-y mb-4">
                    @forelse ($tenant->documents as $document)
                        <li class="py-2 flex justify-between items-center">
                            <a href="{{ route('files.tenant-document', $document) }}" class="hover:underline">{{ $document->original_name }}</a>
                            @if ($canEdit)
                            <form method="POST" action="{{ route('tenant-documents.destroy', $document) }}" onsubmit="return confirm('{{ __('Dokument wirklich löschen?') }}')">
                                @csrf
                                <x-return-section :name="\App\Support\PageSection::TENANT_DOCUMENTS" />
                                @method('DELETE')
                                <button type="submit" class="text-red-600 hover:underline">{{ __('Entfernen') }}</button>
                            </form>
                            @endif
                        </li>
                    @empty
                        <li class="py-2 text-gray-500">{{ __('Keine Dokumente vorhanden.') }}</li>
                    @endforelse
                </ul>

                @if ($canEdit)
                <form method="POST" action="{{ route('tenants.documents.store', $tenant) }}" enctype="multipart/form-data" class="flex items-end gap-3">
                    @csrf
                    <x-return-section :name="\App\Support\PageSection::TENANT_DOCUMENTS" />
                    <div class="flex-1">
                        <x-input-label for="tenant_document" :value="__('Datei hochladen (PDF, Word, Bild)')" />
                        <input id="tenant_document" name="{{ \App\Services\AttachedDocuments::FIELD_FILE }}" type="file" accept=".{{ implode(',.', \App\Support\FileStorage::ALLOWED_EXTENSIONS) }}" required class="mt-1 block w-full text-sm">
                        <x-input-error :messages="$errors->get(\App\Services\AttachedDocuments::FIELD_FILE)" class="mt-2" />
                    </div>
                    <x-primary-button>{{ __('Hochladen') }}</x-primary-button>
                </form>
                @endif
            </div>

            @if ($targetGroups->isNotEmpty())
                @php
                    $moveErrors = $errors->getBag(\App\Http\Requests\MoveTenantRequest::ERROR_BAG);
                    $copyErrors = $errors->getBag(\App\Http\Requests\CopyTenantRequest::ERROR_BAG);
                @endphp

                @if ($canEdit)
                    <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-move-form>
                        <h3 class="font-semibold mb-1">{{ __('In andere Gruppe verschieben') }}</h3>
                        @if ($canMove)
                            <p class="text-sm text-gray-500 mb-3">{{ __('Der Mieter wechselt mit seinen Dokumenten in die gewählte Gruppe und ist in dieser Gruppe nicht mehr vorhanden.') }}</p>
                            <form method="POST" action="{{ route('tenants.move', $tenant) }}" class="flex items-end gap-3" onsubmit="return confirm('{{ __('Mieter wirklich in die gewählte Gruppe verschieben?') }}')">
                                @csrf
                                <div class="flex-1">
                                    <x-input-label for="move_user_group_id" :value="__('Gruppe')" />
                                    <select id="move_user_group_id" name="{{ \App\Http\Requests\MoveTenantRequest::FIELD_GROUP }}" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
                                        @foreach ($targetGroups as $group)
                                            <option value="{{ $group->id }}">{{ $group->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <x-primary-button>{{ __('Verschieben') }}</x-primary-button>
                            </form>
                        @else
                            <p class="text-sm text-gray-500" data-move-blocked>{{ __('Verschieben geht nur, solange der Mieter keinem Mietvertrag zugeordnet ist. Kopiere ihn stattdessen.') }}</p>
                        @endif
                        <x-input-error :messages="$moveErrors->get(\App\Http\Requests\MoveTenantRequest::FIELD_GROUP)" class="mt-2" />
                    </div>
                @endif

                <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-copy-form>
                    <h3 class="font-semibold mb-1">{{ __('In andere Gruppe kopieren') }}</h3>
                    <p class="text-sm text-gray-500 mb-3">{{ __('Legt eine Kopie des Mieters in der gewählten Gruppe an; das Original bleibt unverändert. Gibt es dort schon einen Mieter mit gleichem Namen und gleicher Anschrift, wird dieser verwendet.') }}</p>
                    <form method="POST" action="{{ route('tenants.copy', $tenant) }}" class="space-y-3">
                        @csrf
                        <div class="flex items-end gap-3">
                            <div class="flex-1">
                                <x-input-label for="copy_user_group_id" :value="__('Gruppe')" />
                                <select id="copy_user_group_id" name="{{ \App\Http\Requests\CopyTenantRequest::FIELD_GROUP }}" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm" required>
                                    @foreach ($targetGroups as $group)
                                        <option value="{{ $group->id }}">{{ $group->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <x-primary-button>{{ __('Kopieren') }}</x-primary-button>
                        </div>
                        @if ($tenant->documents->isNotEmpty())
                            <label for="copy_with_documents" class="inline-flex items-center">
                                <input type="hidden" name="{{ \App\Http\Requests\CopyTenantRequest::FIELD_DOCUMENTS }}" value="0">
                                <input type="checkbox" id="copy_with_documents" name="{{ \App\Http\Requests\CopyTenantRequest::FIELD_DOCUMENTS }}" value="1" class="rounded border-gray-300 text-indigo-600 shadow-sm">
                                <span class="ms-2 text-sm text-gray-700">{{ __('Dokumente mitkopieren') }}</span>
                            </label>
                        @endif
                    </form>
                    <x-input-error :messages="$copyErrors->get(\App\Http\Requests\CopyTenantRequest::FIELD_GROUP)" class="mt-2" />
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
