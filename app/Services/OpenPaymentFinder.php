<?php

namespace App\Services;

use App\Models\Cost;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\User;
use App\Services\Payments\InvoiceTerms;
use Illuminate\Database\Eloquent\Collection;

/**
 * "Offene Zahlungen"/"offene Buchungen": every Cost (Ausgabe) of a not yet fully paid
 * Termin and every RentPayment (Einnahme) that is still unbooked, whose period has already
 * started, across all management groups visible to the given user. Shared by the web
 * overview (OpenPaymentController) and the REST API.
 */
class OpenPaymentFinder
{
    /** Attribut der Kostenzeilen mit ihrem offenen Anteil. */
    public const OPEN_AMOUNT = 'open_amount';

    /**
     * Kostenzeilen der Termine bis heute, die noch nicht vollständig bezahlt sind
     * (Konzept.md "#### Zahlungen"). "open_amount" ist der offene Rest des Termins,
     * im Verhältnis der Kostenzeilen auf sie verteilt.
     *
     * @return Collection<int, Cost>
     */
    public function costs(User $user): Collection
    {
        [$managementGroupIds, $managementUnitIds, $rentalUnitIds] = $this->visibleIds($user);

        $costs = Cost::query()
            ->whereNotNull('invoice_id')
            // Die Prognose einer Serie wird nie gebucht (Konzept.md "#### Serie").
            ->whereNull('invoice_series_id')
            ->whereDate('period_date', '<=', now())
            // Kostenzeilen an einem Mietvertrag fehlen hier bewusst – nur sie können über die
            // Betriebskostenabrechnung verrechnet werden (Invoice::allowsSettlingViaBilling()).
            ->where(function ($query) use ($managementGroupIds, $managementUnitIds, $rentalUnitIds) {
                $query->where(fn ($q) => $q->where('costable_type', 'management_group')->whereIn('costable_id', $managementGroupIds))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'management_unit')->whereIn('costable_id', $managementUnitIds))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'rental_unit')->whereIn('costable_id', $rentalUnitIds));
            })
            ->whereHas('invoice', fn ($invoices) => InvoiceTerms::whereHasOpenTerm($invoices))
            ->with('invoice.invoiceIssuer', 'invoice.costs', 'invoice.payments', 'costCategory', 'costable')
            ->orderBy('period_date')
            ->orderBy('id')
            ->get();

        // Termin-Summen einmal je Rechnung: eine Rechnung hat oft viele offene Zeilen, und
        // jede Berechnung läuft über alle Zeilen und Zahlungen der Rechnung.
        $terms = [];
        $open = $costs->filter(function (Cost $cost) use (&$terms) {
            return $this->withOpenAmount($cost, $terms[$cost->invoice_id] ??= $this->termSums($cost->invoice));
        })->values();

        // Kostenzeilen und Zahlungen der Rechnung wurden nur zum Rechnen gebraucht.
        $open->each(fn (Cost $cost) => $cost->invoice->unsetRelation('costs')->unsetRelation('payments'));

        return $open;
    }

    /**
     * Offene Reste und fällige Beträge je Termin der Rechnung.
     *
     * @return array{open: array<string, float>, due: array<string, float>}
     */
    private function termSums(Invoice $invoice): array
    {
        return ['open' => InvoiceTerms::openByTerm($invoice), 'due' => InvoiceTerms::dueByTerm($invoice)];
    }

    /**
     * Setzt "open_amount" (Anteil der Zeile am offenen Rest ihres Termins); false, wenn
     * der Termin bezahlt ist.
     *
     * @param  array{open: array<string, float>, due: array<string, float>}  $termSums  Ergebnis von termSums()
     */
    private function withOpenAmount(Cost $cost, array $termSums): bool
    {
        $key = InvoiceTerms::key($cost->invoice, $cost->period_date);
        $open = $termSums['open'][$key] ?? null;

        if ($open === null) {
            return false;
        }

        $due = $termSums['due'][$key];
        $cost->setAttribute(self::OPEN_AMOUNT, round((float) $cost->amount * $open / $due, InvoiceTerms::DECIMALS));

        return true;
    }

    /**
     * @return Collection<int, RentPayment>
     */
    public function rentPayments(User $user): Collection
    {
        [, , $rentalUnitIds] = $this->visibleIds($user);

        return RentPayment::query()
            ->whereNull('booking_date')
            ->whereDate('period_date', '<=', now())
            ->whereHas(
                'leaseInterval.lease.rentalUnit',
                fn ($q) => $q->whereIn('id', $rentalUnitIds)
            )
            // Konzept.md "### Mietvertrag": a referenzierender (gekoppelter) Mietvertrag
            // (z. B. ein Stellplatz gekoppelt an die Wohnung desselben Mieters) is never
            // booked on its own – its Mietzahlungen stay "offen" forever by design
            // (NotBookableOnCoupledLease), so they must not clutter "offene Zahlungen".
            ->whereHas('leaseInterval.lease', fn ($q) => $q->whereNull('coupled_to_lease_id'))
            ->with('leaseInterval.lease.tenants', 'leaseInterval.lease.rentalUnit.managementUnit')
            ->orderBy('period_date')
            ->get();
    }

    /**
     * @return array{0: \Illuminate\Support\Collection<int, int>, 1: \Illuminate\Support\Collection<int, int>, 2: \Illuminate\Support\Collection<int, int>}
     */
    private function visibleIds(User $user): array
    {
        $managementGroupIds = ManagementGroup::visibleTo($user)->pluck('id');
        $managementUnitIds = ManagementUnit::whereIn('management_group_id', $managementGroupIds)->pluck('id');
        $rentalUnitIds = RentalUnit::whereIn('management_unit_id', $managementUnitIds)->pluck('id');

        return [$managementGroupIds, $managementUnitIds, $rentalUnitIds];
    }
}
