<?php

namespace App\Services\BillingStatementClaims;

use App\Enums\StatementClaimAction;
use App\Models\BillingInterval;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\SettlementClaim;
use App\Services\BillingStatementLeaseResolver;
use App\Services\BillingStatementPdf;
use App\Services\RecordReceipt;
use Illuminate\Support\Collection;

/**
 * Legt aus der Betriebskostenabrechnung je abrechnungsrelevantem Mietvertrag (einer
 * Verwaltungseinheit, einer ganzen Verwaltungsgruppe oder nur einem Mieter) eine
 * Forderung an: Betrag ist der offene Saldo der Abrechnung (BillingBalance::outstanding()),
 * Datum der Tag der Erstellung, die Einzelabrechnung als PDF hängt als Beleg an.
 *
 * - Bezahlte (gebuchte) Forderungen bleiben unberührt; sie sind im offenen Saldo schon
 *   abgezogen. Ist danach nichts mehr offen, entsteht keine neue Forderung, sonst eine
 *   über den Restbetrag.
 * - Offene (ungebuchte) Forderungen des Abrechnungsintervalls werden ersetzt: Die älteste
 *   bekommt Betrag, Datum und PDF (Tags, Notiz und Konto bleiben), weitere werden
 *   gelöscht. Ist nichts mehr offen, werden alle offenen gelöscht.
 * - Leerstände bekommen keine Forderung – die Kosten trägt der Vermieter selbst.
 *
 * planForUnit()/planForGroup()/planForLease() berechnen nur (Vorschau), apply() führt
 * einen Plan aus. Der Aufrufer prüft die
 * Berechtigung und sorgt für die Transaktion (TransactionPerRequest).
 */
final class BillingStatementClaims
{
    /** Notiz einer neu angelegten Forderung. */
    public const NOTE = 'Aus der Betriebskostenabrechnung erstellt';

    public function __construct(
        private readonly BillingStatementLeaseResolver $resolver,
        private readonly BillingStatementPdf $statement,
        private readonly RecordReceipt $receipt,
    ) {}

    /**
     * Plan für alle abrechnungsrelevanten Mietverträge der Verwaltungseinheit.
     *
     * @return Collection<int, StatementClaimPlanItem>
     */
    public function planForUnit(ManagementUnit $managementUnit, BillingInterval $billingInterval): Collection
    {
        return $this->planFor($managementUnit, $billingInterval, $this->resolver->forInterval($managementUnit, $billingInterval));
    }

    /**
     * Plan für einen einzelnen Mietvertrag der Verwaltungseinheit; leer, wenn er in
     * diesem Abrechnungsintervall nicht abrechnungsrelevant ist (oder nicht zu ihr gehört).
     *
     * @return Collection<int, StatementClaimPlanItem>
     */
    public function planForLease(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease): Collection
    {
        $entries = $this->resolver->forInterval($managementUnit, $billingInterval)
            ->filter(fn (array $entry) => $entry['lease']->is($lease))
            ->values();

        return $this->planFor($managementUnit, $billingInterval, $entries);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $entries  aus BillingStatementLeaseResolver::forInterval()
     * @return Collection<int, StatementClaimPlanItem>
     */
    private function planFor(ManagementUnit $managementUnit, BillingInterval $billingInterval, Collection $entries): Collection
    {
        if ($entries->isEmpty()) {
            return collect();
        }

        $entries = $this->statement->withBalances($managementUnit, $billingInterval, $entries);
        $openClaims = $this->openClaimsByLease($entries, $billingInterval);

        return $entries->map(fn (array $entry) => $this->planItem($managementUnit, $entry, $openClaims))->values();
    }

    /**
     * Plan für alle Verwaltungseinheiten der Verwaltungsgruppe.
     *
     * @return Collection<int, StatementClaimPlanItem>
     */
    public function planForGroup(ManagementGroup $managementGroup, BillingInterval $billingInterval): Collection
    {
        return $managementGroup->managementUnits()->orderBy('id')->get()
            ->flatMap(fn (ManagementUnit $managementUnit) => $this->planForUnit($managementUnit, $billingInterval))
            ->values();
    }

    /**
     * Führt den Plan aus; liefert die Anzahl je Aktion (Schlüssel: StatementClaimAction::value).
     *
     * @param  Collection<int, StatementClaimPlanItem>  $plan
     * @return array<string, int>
     */
    public function apply(Collection $plan, BillingInterval $billingInterval): array
    {
        $counts = array_fill_keys(array_map(fn (StatementClaimAction $a) => $a->value, StatementClaimAction::cases()), 0);
        $today = now()->toDateString();

        foreach ($plan->groupBy(fn (StatementClaimPlanItem $item) => $item->managementUnit->id) as $items) {
            $managementUnit = $items->first()->managementUnit;
            // Einmal je Verwaltungseinheit statt einmal je PDF.
            $precomputed = $items->contains(fn (StatementClaimPlanItem $item) => $item->action->needsPdf())
                ? $this->statement->precompute($managementUnit, $billingInterval)
                : null;

            foreach ($items as $item) {
                $this->applyItem($item, $billingInterval, $today, $precomputed);
                $counts[$item->action->value]++;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>|null  $precomputed
     */
    private function applyItem(StatementClaimPlanItem $item, BillingInterval $billingInterval, string $today, ?array $precomputed): void
    {
        $kept = $item->action === StatementClaimAction::Replace ? $item->openClaims->first() : null;
        $item->openClaims->reject(fn (SettlementClaim $claim) => $claim->is($kept))->each(fn (SettlementClaim $claim) => $this->delete($claim));

        if (! $item->action->needsPdf()) {
            return;
        }

        $claim = $kept ?? new SettlementClaim(['notes' => self::NOTE]);
        // Die Forderung gehört an den eigentlichen Mietvertrag, auch wenn die ersetzte
        // an einem aufgenommenen Vorvertrag hing.
        $claim->fill([
            'lease_id' => $item->lease()->id,
            'rental_unit_id' => null,
            'billing_interval_id' => $billingInterval->id,
            'amount' => $item->balance,
            'date' => $today,
        ])->save();

        $pdf = $this->statement->renderPdf($item->managementUnit, $billingInterval, collect([$item->entry]), $precomputed);
        $this->receipt->attachContents($claim, $pdf, BillingStatementPdf::leaseFilename($billingInterval, $item->tenantNames()));
    }

    private function delete(SettlementClaim $claim): void
    {
        $this->receipt->forgetAfterCommit($claim);
        $claim->delete();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  Collection<int|string, Collection<int, SettlementClaim>>  $openClaimsByLease
     */
    private function planItem(ManagementUnit $managementUnit, array $entry, Collection $openClaimsByLease): StatementClaimPlanItem
    {
        $openClaims = $entry['absorbedLeases']
            ->flatMap(fn (Lease $lease) => $openClaimsByLease->get($lease->id, collect()))
            ->sortBy('id')
            ->values();
        $balance = round((float) $entry['balance'], MONEY_DECIMALS);

        return new StatementClaimPlanItem($managementUnit, $entry, $balance, $openClaims, self::actionFor($balance, $openClaims->isNotEmpty()));
    }

    /** Die Aktion zu offenem Saldo und vorhandenen offenen Forderungen. */
    public static function actionFor(float $balance, bool $hasOpenClaims): StatementClaimAction
    {
        $nothingOutstanding = round($balance, MONEY_DECIMALS) == 0.0;

        return match (true) {
            $hasOpenClaims && $nothingOutstanding => StatementClaimAction::Delete,
            $hasOpenClaims => StatementClaimAction::Replace,
            $nothingOutstanding => StatementClaimAction::None,
            default => StatementClaimAction::Create,
        };
    }

    /**
     * Offene (ungebuchte) Forderungen des Intervalls aller Mietverträge der Einträge,
     * samt aufgenommener Vorverträge – mit einer Abfrage.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return Collection<int|string, Collection<int, SettlementClaim>>
     */
    private function openClaimsByLease(Collection $entries, BillingInterval $billingInterval): Collection
    {
        $leaseIds = $entries->flatMap(fn (array $entry) => $entry['absorbedLeases']->pluck('id'))->unique()->values();

        return SettlementClaim::whereIn('lease_id', $leaseIds)
            ->where('billing_interval_id', $billingInterval->id)
            ->whereNull('booking_date')
            ->orderBy('id')
            ->get()
            ->groupBy('lease_id');
    }
}
