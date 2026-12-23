<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Sondervorauszahlung bearbeiten') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-[691px] mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                <form method="POST" action="{{ route('special-advance-payments.update', $specialAdvancePayment) }}" class="space-y-4" enctype="multipart/form-data">
                    @csrf
                    @method('PUT')
                    @include('special-advance-payments._fields', ['payment' => $specialAdvancePayment])
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
