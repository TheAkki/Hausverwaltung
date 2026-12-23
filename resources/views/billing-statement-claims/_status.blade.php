{{-- Zusammenfassung nach „Forderungen erstellen“ (BillingStatementClaimController::STATUS). --}}
@if ($statusLines = session(\App\Http\Controllers\BillingStatementClaimController::STATUS))
    <div class="bg-green-50 border border-green-200 text-green-900 rounded-lg p-4 text-sm" data-billing-statement-claims-status>
        <p class="font-semibold">{{ __('Forderungen aus der Betriebskostenabrechnung') }}</p>
        <ul class="mt-1 list-disc ml-5">
            @foreach ((array) $statusLines as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    </div>
@endif
