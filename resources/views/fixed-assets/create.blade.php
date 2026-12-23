<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Neues Anlagegut') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <form method="POST" action="{{ route('fixed-assets.store') }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="management_group_id" value="{{ $managementGroup->id }}">
                    @include('fixed-assets._fields')
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
