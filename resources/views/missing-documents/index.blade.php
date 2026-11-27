<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Fehlende Dokumente') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[1229px] mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6" data-missing-documents>
                <p class="text-sm text-gray-600 mb-4">
                    {{ __('Mietverträge, bei denen ein geprüftes Dokument ab seinem Zeitpunkt fehlt. Was geprüft wird, stellen Gruppen-Admins auf der Administrationsseite der Gruppe ein.') }}
                </p>
                <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="text-gray-600">
                        <tr>
                            <th class="py-2">{{ __('Fehlt seit') }}</th>
                            <th class="py-2">{{ __('Dokument') }}</th>
                            <th class="py-2">{{ __('Mieter') }}</th>
                            <th class="py-2">{{ __('Mieteinheit') }}</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($missing as $status)
                            <tr data-missing-document="{{ $status->slot->value }}">
                                <td class="py-2 whitespace-nowrap">{{ $status->dueFrom->format('d.m.Y') }}</td>
                                <td class="py-2">{{ $status->slot->label() }}</td>
                                <td class="py-2">{{ $status->lease->tenantNames() }}</td>
                                <td class="py-2 text-gray-600">{{ $status->lease->rentalUnit->managementUnit->street }} &mdash; {{ $status->lease->rentalUnit->label() }}</td>
                                <td class="py-2">
                                    <a href="{{ route('leases.show', $status->lease) }}#{{ \App\Http\Controllers\LeaseDocumentController::FRAGMENT }}" class="text-gray-600 hover:underline">{{ __('Zum Mietvertrag') }}</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-2 text-gray-500">{{ __('Es fehlen keine Dokumente.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
