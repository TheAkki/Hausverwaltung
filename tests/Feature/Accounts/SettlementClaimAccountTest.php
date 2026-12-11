<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Exceptions\AccountBookingException;
use App\Exceptions\GroupMismatchException;
use App\Models\Account;
use App\Models\Lease;
use App\Models\SettlementClaim;
use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\AccountLedger;
use App\Services\Accounts\AccountLedgerLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Forderungen im Kontensystem (Konzept.md "### Kontosystem"): Eine gebuchte Forderung
 * zählt an ihrem Buchungsdatum im Kontostand ihres Kontos – ohne Angabe des
 * Defaultkontos.
 */
class SettlementClaimAccountTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();
        $this->lease = $this->makeLease();
    }

    private function claim(float $amount, ?string $bookingDate, ?Account $account = null): SettlementClaim
    {
        return SettlementClaim::create([
            'lease_id' => $this->lease->id,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01',
            'amount' => $amount,
            'booking_date' => $bookingDate,
            'account_id' => $account?->id,
        ]);
    }

    /**
     * @return list<array{0: string, 1: string, 2: float, 3: float}>
     */
    private function rows(Account $account): array
    {
        $ledger = (new AccountLedger)->forAccounts(collect([$account->fresh()]))[$account->id];

        return array_map(fn (array $e) => [$e['date'], $e['type'], $e['amount'], $e['balance']], $ledger['entries']);
    }

    // KI-generiert: Rückzahlung als Ausgang, Nachzahlung als Eingang, offene Forderung zählt nicht.
    public function test_booked_claims_count_on_their_booking_date(): void
    {
        $giro = $this->makeAccount('Giro', 100.0);
        $this->claim(-30.0, '2026-04-10');
        $this->claim(20.0, '2026-04-12');
        $this->claim(999.0, null);

        $this->assertSame([
            [self::START, AccountLedger::TYPE_INITIAL, 100.0, 100.0],
            ['2026-04-10', AccountLedger::TYPE_SETTLEMENT_CLAIM, -30.0, 70.0],
            ['2026-04-12', AccountLedger::TYPE_SETTLEMENT_CLAIM, 20.0, 90.0],
        ], $this->rows($giro));
    }

    // KI-generiert
    public function test_a_claim_without_account_gets_the_default_account(): void
    {
        $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $reserve->update(['is_default' => true]);

        $this->assertSame($reserve->id, $this->claim(-30.0, '2026-04-10')->account_id);
    }

    // KI-generiert
    public function test_a_claim_keeps_its_account_and_without_kontosystem_gets_none(): void
    {
        $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $claim = $this->claim(-30.0, '2026-04-10', $reserve);
        $claim->update(['amount' => -40.0]);

        $this->assertSame($reserve->id, $claim->fresh()->account_id);

        $this->managementGroup->update(['kontosystem_enabled' => false]);
        $this->assertNull($this->claim(-5.0, '2026-04-10')->account_id);
    }

    // KI-generiert: Ohne Mietvertrag und Mieteinheit gibt es keine Verwaltungsgruppe und damit kein Konto.
    public function test_a_claim_without_owner_gets_no_account(): void
    {
        $this->makeAccount('Giro');

        $claim = SettlementClaim::create([
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => -30, 'booking_date' => '2026-04-10',
        ]);

        $this->assertNull($claim->account_id);
    }

    // KI-generiert: Vor dem Startdatum des Defaultkontos bleibt die Forderung ohne Konto statt abzubrechen.
    public function test_the_default_account_is_skipped_before_its_start_date(): void
    {
        $this->makeAccount('Giro', 0.0, '2026-05-01');

        $this->assertNull($this->claim(-30.0, '2026-04-10')->account_id);
        $this->assertNotNull($this->claim(-30.0, '2026-05-01')->account_id);
    }

    // KI-generiert
    public function test_an_explicit_account_may_not_be_booked_before_its_start(): void
    {
        $giro = $this->makeAccount('Giro', 0.0, '2026-05-01');

        $this->expectException(AccountBookingException::class);
        $this->claim(-30.0, '2026-04-10', $giro);
    }

    // KI-generiert
    public function test_an_account_of_another_management_group_is_rejected(): void
    {
        $this->makeAccount('Giro');
        $foreign = $this->makeAccount('Fremd', 0.0, self::START, $this->foreignManagementGroup());

        $this->expectException(GroupMismatchException::class);
        $this->claim(-30.0, '2026-04-10', $foreign);
    }

    // KI-generiert: Startdatum darf nicht nach einer gebuchten Forderung liegen.
    public function test_a_booked_claim_counts_as_earliest_booking_of_the_account(): void
    {
        $giro = $this->makeAccount('Giro');
        $this->claim(-30.0, '2026-02-10');

        $this->assertSame('2026-02-10', AccountBookingRules::earliestBookingDate($giro->id));
    }

    // KI-generiert
    public function test_the_ledger_label_names_tenant_kind_and_note(): void
    {
        $giro = $this->makeAccount('Giro');
        $claim = $this->claim(-30.0, '2026-04-10');
        $claim->update(['notes' => 'BKA 2025']);
        $entry = ['type' => AccountLedger::TYPE_SETTLEMENT_CLAIM, 'id' => $claim->id];

        $label = app(AccountLedgerLabels::class)->for([$entry], $giro)[AccountLedgerLabels::key($entry)];

        $this->assertSame('Rückzahlung Erika Muster', $label['label']);
        $this->assertSame('BKA 2025', $label['detail']);
        $this->assertSame(route('settlement-claims.edit', $claim), $label['url']);
    }

    // KI-generiert
    public function test_the_ledger_label_of_a_missing_claim_is_generic(): void
    {
        $giro = $this->makeAccount('Giro');
        $entry = ['type' => AccountLedger::TYPE_SETTLEMENT_CLAIM, 'id' => 999];

        $label = app(AccountLedgerLabels::class)->for([$entry], $giro)[AccountLedgerLabels::key($entry)];

        $this->assertSame(['Forderung', null, null], [$label['label'], $label['detail'], $label['url']]);
    }

    // KI-generiert
    public function test_the_web_form_offers_the_accounts_and_stores_the_chosen_one(): void
    {
        $giro = $this->makeAccount('Giro');
        $giro->update(['is_default' => true]);
        $reserve = $this->makeAccount('Rücklage');
        $this->actingAs($this->owner);

        $this->get(route('settlement-claims.create', ['lease_id' => $this->lease->id]))
            ->assertOk()->assertSee('name="account_id"', false)->assertSee('Rücklage');

        $this->post(route('settlement-claims.store'), [
            'lease_id' => $this->lease->id, 'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => -30, 'booking_date' => '2026-04-10', 'account_id' => $reserve->id,
        ])->assertRedirect();

        $claim = SettlementClaim::sole();
        $this->assertSame($reserve->id, $claim->account_id);
        $this->get(route('settlement-claims.edit', $claim))->assertOk()->assertSee('Rücklage');
    }

    // KI-generiert
    public function test_the_web_form_without_kontosystem_has_no_account_and_rejects_one(): void
    {
        $giro = $this->makeAccount('Giro');
        $this->managementGroup->update(['kontosystem_enabled' => false]);
        $this->actingAs($this->owner);

        $this->get(route('settlement-claims.create', ['lease_id' => $this->lease->id]))
            ->assertOk()->assertDontSee('name="account_id"', false);

        $this->post(route('settlement-claims.store'), [
            'lease_id' => $this->lease->id, 'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => -30, 'account_id' => $giro->id,
        ])->assertSessionHasErrors('account_id');
        $this->assertSame(0, SettlementClaim::count());
    }

    // KI-generiert: API – anlegen mit Konto, ändern ohne Konto behält es, fremde/unbekannte Konten → 422.
    public function test_the_api_sets_and_keeps_the_account(): void
    {
        $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $foreign = $this->makeAccount('Fremd', 0.0, self::START, $this->foreignManagementGroup());
        Sanctum::actingAs($this->owner, ['*']);
        $body = [
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => -30, 'booking_date' => '2026-04-10',
        ];

        $id = $this->postJson(route('api.settlement-claims.store'), [...$body, 'lease_id' => $this->lease->id, 'account_id' => $reserve->id])
            ->assertCreated()->assertJsonPath('account_id', $reserve->id)->json('id');
        $this->putJson(route('api.settlement-claims.update', $id), [...$body, 'amount' => -40])
            ->assertOk()->assertJsonPath('account_id', $reserve->id);

        $this->putJson(route('api.settlement-claims.update', $id), [...$body, 'account_id' => $foreign->id])->assertJsonValidationErrors('account_id');
        $this->putJson(route('api.settlement-claims.update', $id), [...$body, 'account_id' => 999999])->assertJsonValidationErrors('account_id');
        $this->putJson(route('api.settlement-claims.update', $id), [...$body, 'account_id' => 'x'])->assertJsonValidationErrors('account_id');
        $this->assertSame($reserve->id, SettlementClaim::find($id)->account_id);
    }
}
