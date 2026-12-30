<?php

namespace App\Services\PythonExport\Sections;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BillingInterval;
use App\Models\BillingTemplate;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Services\PythonExport\ExportFiles;
use App\Services\PythonExport\PythonCode;
use App\Services\PythonExport\PythonTuple;
use Illuminate\Support\Collection;

/**
 * Buchungen je Verwaltungsgruppe: eingegangene Mieten, Forderungen und
 * Sondervorauszahlungen aus der Betriebskostenabrechnung, Umbuchungen, externe
 * Sondertilgungen und Saldenbuchungen. Zum Schluss die Standardvorlage jeder
 * Verwaltungsgruppe (die Vorlage gibt es dann schon).
 */
final class LedgerSection extends Section
{
    /** Monat einer Mietzahlung, wie die API ihn erwartet. */
    private const MONTH_FORMAT_LENGTH = 7;

    public function write(): void
    {
        foreach ($this->context->managementGroups() as $managementGroup) {
            $leases = Lease::whereHas('rentalUnit.managementUnit', fn ($query) => $query->where('management_group_id', $managementGroup->id))
                ->orderBy('id')->get();
            $accounts = Account::where('management_group_id', $managementGroup->id)->orderBy('id')->pluck('id')->all();

            $this->script()->section(__('Buchungen: :name', ['name' => $managementGroup->description]));
            $this->rentPayments($leases);
            $this->claims($managementGroup, $leases);
            $this->specialAdvances($leases);
            $this->transfers($managementGroup, $accounts);
            $this->externalRepayments($managementGroup, $accounts);
            $this->balances($managementGroup, $accounts);
        }

        $this->defaultTemplates();
    }

    /**
     * Gebuchte Mieten je Mietvertrag mit ihrem Monat – so landet jede genau dort, wo sie
     * war. Offene Monate entstehen beim Import von selbst.
     *
     * @param  Collection<int, Lease>  $leases
     */
    private function rentPayments(Collection $leases): void
    {
        foreach ($leases as $lease) {
            $payments = RentPayment::whereHas('leaseInterval', fn ($query) => $query->where('lease_id', $lease->id))
                ->whereNotNull('booking_date')->orderBy('booking_date')->orderBy('period_date')->orderBy('id')->get()
                ->map(fn (RentPayment $payment) => new PythonTuple([
                    self::date($payment, 'booking_date'), substr((string) self::date($payment, 'period_date'), 0, self::MONTH_FORMAT_LENGTH),
                ]))->all();

            if ($payments !== []) {
                $this->script()->call(null, 'rent_payments', [$this->context->vars->of($lease), $payments]);
            }
        }
    }

    /**
     * @param  Collection<int, Lease>  $leases
     */
    private function claims(ManagementGroup $managementGroup, Collection $leases): void
    {
        $rentalUnits = RentalUnit::whereHas('managementUnit', fn ($query) => $query->where('management_group_id', $managementGroup->id))->pluck('id');
        $claims = SettlementClaim::with('tags')
            ->where(fn ($query) => $query->whereIn('lease_id', $leases->pluck('id'))
                ->orWhere(fn ($vacant) => $vacant->whereNull('lease_id')->whereIn('rental_unit_id', $rentalUnits)))
            ->orderBy('date')->orderBy('id')->get();

        foreach ($claims as $claim) {
            $owner = $claim->lease_id !== null
                ? $this->context->vars->ofId(Lease::class, $claim->lease_id)
                : $this->context->vars->ofId(RentalUnit::class, $claim->rental_unit_id);

            $this->script()->call(null, 'settlement_claim', [
                $owner, $this->interval($claim), self::date($claim, 'date'), self::money($claim, 'amount'),
            ], [
                'booking_date' => self::date($claim, 'booking_date'),
                'notes' => self::text($claim, 'notes'),
                'account' => $this->context->vars->ofId(Account::class, self::integer($claim, 'account_id')),
                'tags' => $claim->tags->sortBy('name')->pluck('name')->map(fn ($name) => (string) $name)->values()->all() ?: null,
                'file' => $this->attachment($claim, __('Forderung')),
            ]);
        }
    }

    /**
     * @param  Collection<int, Lease>  $leases
     */
    private function specialAdvances(Collection $leases): void
    {
        $payments = SpecialAdvancePayment::whereIn('lease_id', $leases->pluck('id'))->orderBy('date')->orderBy('id')->get();

        foreach ($payments as $payment) {
            $this->script()->call(null, 'special_advance_payment', [
                $this->context->vars->ofId(Lease::class, $payment->lease_id), $this->interval($payment),
                self::date($payment, 'date'), self::money($payment, 'amount'),
            ], [
                'booking_date' => self::date($payment, 'booking_date'),
                'notes' => self::text($payment, 'notes'),
                'account' => $this->context->vars->ofId(Account::class, self::integer($payment, 'account_id')),
                'file' => $this->attachment($payment, __('Sondervorauszahlung')),
            ]);
        }
    }

    /**
     * @param  list<int>  $accounts
     */
    private function transfers(ManagementGroup $managementGroup, array $accounts): void
    {
        foreach (AccountTransfer::whereIn('from_account_id', $accounts)->orderBy('transfer_date')->orderBy('id')->get() as $transfer) {
            $this->script()->call(null, 'transfer', [
                $this->context->vars->of($managementGroup),
                $this->context->vars->ofId(Account::class, $transfer->from_account_id),
                $this->context->vars->ofId(Account::class, $transfer->to_account_id),
                self::date($transfer, 'transfer_date'), self::money($transfer, 'amount'),
            ], ['comment' => self::text($transfer, 'comment'), 'file' => $this->attachment($transfer, __('Umbuchung'))]);
        }
    }

    /**
     * @param  list<int>  $accounts
     */
    private function externalRepayments(ManagementGroup $managementGroup, array $accounts): void
    {
        foreach (AccountExternalRepayment::whereIn('account_id', $accounts)->orderBy('repayment_date')->orderBy('id')->get() as $repayment) {
            $this->script()->call(null, 'external_repayment', [
                $this->context->vars->of($managementGroup), $this->context->vars->ofId(Account::class, $repayment->account_id),
                self::date($repayment, 'repayment_date'), self::money($repayment, 'amount'),
            ], ['comment' => self::text($repayment, 'comment'), 'file' => $this->attachment($repayment, __('Sondertilgung'))]);
        }
    }

    /**
     * @param  list<int>  $accounts
     */
    private function balances(ManagementGroup $managementGroup, array $accounts): void
    {
        foreach (AccountBalanceBooking::whereIn('account_id', $accounts)->orderBy('booking_date')->orderBy('id')->get() as $booking) {
            $this->script()->call(null, 'balance', [
                $this->context->vars->of($managementGroup), $this->context->vars->ofId(Account::class, $booking->account_id),
                self::date($booking, 'booking_date'), (string) self::text($booking, 'position'), self::money($booking, 'balance'),
            ], ['comment' => self::text($booking, 'comment')]);
        }
    }

    private function defaultTemplates(): void
    {
        foreach ($this->context->managementGroups() as $managementGroup) {
            $template = $this->context->vars->ofId(BillingTemplate::class, self::integer($managementGroup, 'default_billing_template_id'));

            if ($template !== null) {
                $this->script()->call(null, 'move_management_group', [
                    $this->context->vars->of($managementGroup), $this->context->vars->of($managementGroup->userGroup),
                ], ['default_billing_template' => $template]);
            }
        }
    }

    private function interval(SettlementClaim|SpecialAdvancePayment $record): ?PythonCode
    {
        return $this->context->vars->ofId(BillingInterval::class, self::integer($record, 'billing_interval_id'));
    }

    private function attachment(SettlementClaim|SpecialAdvancePayment|AccountTransfer|AccountExternalRepayment $record, string $what): ?string
    {
        return $this->context->file(ExportFiles::RECEIPTS, self::text($record, 'file_path'), self::text($record, 'file_original_name'), $what);
    }
}
