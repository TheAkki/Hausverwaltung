<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\SpecialAdvancePayment;
use App\Services\RecordReceipt;
use App\Services\SpecialAdvancePayments;
use App\Support\PageSection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Sondervorauszahlungen (SpecialAdvancePayment) eines Mietvertrags anlegen, bearbeiten
 * und löschen – auf derselben Ebene wie die Forderungen (SettlementClaimController).
 * Validierung und Konto: SpecialAdvancePayments (eine Logik für Web und API).
 */
class SpecialAdvancePaymentController extends Controller
{
    public function __construct(private readonly SpecialAdvancePayments $payments) {}

    public function create(Request $request): View
    {
        $lease = Lease::findOrFail($request->query('lease_id'));
        $this->authorize('update', $lease);
        $managementGroup = $this->managementGroupOf($lease);

        return view('special-advance-payments.create', [
            'lease' => $lease,
            'billingIntervals' => $managementGroup->billingIntervals()->orderByDesc('start_date')->get(),
            'accounts' => $this->accountsOf($managementGroup),
            'defaultAccountId' => $managementGroup->kontosystemEnabled() ? $managementGroup->defaultAccount()?->id : null,
        ]);
    }

    public function store(Request $request, RecordReceipt $receipt): RedirectResponse
    {
        $lease = Lease::findOrFail($request->input('lease_id'));
        $this->authorize('update', $lease);

        $validated = $request->validate([
            ...$this->payments->rules($this->managementGroupOf($lease)),
            ...RecordReceipt::rules(),
        ]);
        $payment = $this->payments->create($lease, collect($validated)->except(array_keys(RecordReceipt::rules()))->all());
        $receipt->applyUpload($payment, $request->file(RecordReceipt::FIELD_FILE), false);

        return $this->redirectTo($payment);
    }

    public function edit(SpecialAdvancePayment $specialAdvancePayment): View
    {
        $this->authorize('update', $specialAdvancePayment);
        $managementGroup = $specialAdvancePayment->managementGroup();

        return view('special-advance-payments.edit', [
            'specialAdvancePayment' => $specialAdvancePayment,
            'lease' => $specialAdvancePayment->lease,
            'billingIntervals' => $managementGroup->billingIntervals()->orderByDesc('start_date')->get(),
            'accounts' => $this->accountsOf($managementGroup),
            'defaultAccountId' => $specialAdvancePayment->account_id ?? ($managementGroup->kontosystemEnabled() ? $managementGroup->defaultAccount()?->id : null),
        ]);
    }

    public function update(Request $request, SpecialAdvancePayment $specialAdvancePayment, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorize('update', $specialAdvancePayment);

        $validated = $request->validate([
            ...$this->payments->rules($specialAdvancePayment->managementGroup()),
            ...RecordReceipt::rules(),
        ]);
        $this->payments->update($specialAdvancePayment, collect($validated)->except(array_keys(RecordReceipt::rules()))->all());
        $receipt->applyUpload($specialAdvancePayment, $request->file(RecordReceipt::FIELD_FILE), $request->boolean(RecordReceipt::FIELD_REMOVE));

        return $this->redirectTo($specialAdvancePayment);
    }

    public function destroy(SpecialAdvancePayment $specialAdvancePayment, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorize('update', $specialAdvancePayment);

        $receipt->forget($specialAdvancePayment);
        $specialAdvancePayment->delete();

        return $this->redirectTo($specialAdvancePayment);
    }

    private function managementGroupOf(Lease $lease): ManagementGroup
    {
        return $lease->rentalUnit->managementUnit->managementGroup;
    }

    /**
     * Konten zur Auswahl: nur mit aktivem Kontensystem.
     *
     * @return Collection<int, Account>
     */
    private function accountsOf(ManagementGroup $managementGroup): Collection
    {
        return $managementGroup->kontosystemEnabled() ? $managementGroup->accounts()->orderBy('name')->get() : collect();
    }

    private function redirectTo(SpecialAdvancePayment $payment): RedirectResponse
    {
        return redirect()->route('leases.show', $payment->lease_id)->withFragment(PageSection::LEASE_SPECIAL_ADVANCES);
    }
}
