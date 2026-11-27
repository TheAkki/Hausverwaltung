<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Dashboard') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1536px] mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($missingDocumentCount > 0)
                <div class="bg-yellow-50 border border-yellow-200 text-yellow-900 rounded-lg p-4 text-sm" data-missing-documents-hint>
                    {{-- Kein trans_choice: es fiele ohne Eintrag in de.json auf die englische Übersetzung zurück. --}}
                    {{ $missingDocumentCount === 1 ? __('Bei einem Mietvertrag fehlt ein Dokument.') : __('Bei Mietverträgen fehlen :count Dokumente.', ['count' => $missingDocumentCount]) }}
                    <a href="{{ route('missing-documents.index') }}" class="font-semibold hover:underline">{{ __('Fehlende Dokumente anzeigen') }}</a>
                </div>
            @endif
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900">
                    {{ __("You're logged in!") }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
