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
        </div>
    </div>
</x-app-layout>
