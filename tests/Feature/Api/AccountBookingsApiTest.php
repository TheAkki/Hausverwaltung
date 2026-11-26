<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * REST-API des Kontensystems: Startdatum (Initialbuchung), Umbuchungen bearbeiten und
 * löschen, Saldenbuchungen – mit denselben Regeln wie die Weboberfläche.
 */
class AccountBookingsApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const START = '2026-01-01';

    private function account(string $name, ?User $user = null): Account
    {
        $managementGroup = $this->makeManagementGroup($user ?? $this->apiUser(), kontosystem: true);

        return $managementGroup->accounts()->create(['name' => $name, 'start_date' => self::START]);
    }

    public function test_an_account_needs_a_start_date_and_returns_it(): void
    {
        $managementGroup = $this->makeManagementGroup($this->apiUser(), kontosystem: true);
        $payload = ['management_group_id' => $managementGroup->id, 'name' => 'Giro'];

        $this->postJson(route('api.accounts.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->postJson(route('api.accounts.store'), [...$payload, 'start_date' => 'gestern'])->assertJsonValidationErrors('start_date');
        $id = $this->postJson(route('api.accounts.store'), [...$payload, 'start_date' => '2025-07-01', 'initial_balance' => 99.5])
            ->assertCreated()->json('id');

        $this->assertSame('2025-07-01', Account::find($id)->start_date->toDateString());
        $this->getJson(route('api.management-groups.show', $managementGroup))
            ->assertOk()->assertJsonPath('accounts.0.balance_bookings', []);
    }

    public function test_the_start_date_cannot_move_after_a_booking(): void
    {
        $account = $this->account('Giro');
        $account->balanceBookings()->create(['booking_date' => '2026-02-01', 'position' => 'end', 'balance' => 1]);

        $this->putJson(route('api.accounts.update', $account), ['name' => 'Giro', 'start_date' => '2026-03-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
    }

    public function test_a_transfer_can_be_updated_and_deleted(): void
    {
        $giro = $this->account('Giro');
        $reserve = $giro->managementGroup->accounts()->create(['name' => 'Rücklage', 'start_date' => self::START]);
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 10, 'transfer_date' => '2026-02-01']);
        $payload = ['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 20, 'transfer_date' => '2026-02-02'];

        $this->putJson(route('api.account-transfers.update', $transfer), [...$payload, 'amount' => -1])->assertJsonValidationErrors('amount');
        $this->putJson(route('api.account-transfers.update', $transfer), [...$payload, 'transfer_date' => '2025-01-01'])
            ->assertJsonValidationErrors('transfer_date');
        $this->putJson(route('api.account-transfers.update', $transfer), $payload)->assertOk()->assertJsonPath('amount', '20.00');

        $this->deleteJson(route('api.account-transfers.destroy', $transfer))->assertNoContent();
        $this->assertSame(0, AccountTransfer::count());
    }

    public function test_a_new_transfer_before_the_start_date_is_rejected(): void
    {
        $giro = $this->account('Giro');
        $reserve = $giro->managementGroup->accounts()->create(['name' => 'Rücklage', 'start_date' => self::START]);

        $this->postJson(route('api.account-transfers.store'), [
            'management_group_id' => $giro->management_group_id, 'from_account_id' => $giro->id, 'to_account_id' => $reserve->id,
            'amount' => 5, 'transfer_date' => '2025-12-31',
        ])->assertUnprocessable()->assertJsonValidationErrors('transfer_date');
    }

    public function test_balance_bookings_can_be_created_updated_and_deleted(): void
    {
        $account = $this->account('Giro');

        $id = $this->postJson(route('api.balance-bookings.store', $account), [
            'booking_date' => '2026-03-31', 'position' => 'end', 'balance' => 812.4, 'comment' => 'Auszug',
        ])->assertCreated()->json('id');
        $this->postJson(route('api.balance-bookings.store', $account), ['booking_date' => '2026-03-31', 'position' => 'end', 'balance' => 1])
            ->assertJsonValidationErrors('booking_date');
        $this->getJson(route('api.management-groups.show', $account->managementGroup))
            ->assertJsonPath('accounts.0.balance_bookings.0.balance', '812.40');

        $this->putJson(route('api.balance-bookings.update', $id), ['booking_date' => '2026-03-31', 'position' => 'start', 'balance' => 800])
            ->assertOk()->assertJsonPath('position', 'start');
        $this->deleteJson(route('api.balance-bookings.destroy', $id))->assertNoContent();
        $this->assertSame(0, AccountBalanceBooking::count());
    }

    public function test_invalid_balance_bookings_are_rejected(): void
    {
        $account = $this->account('Giro');
        $post = fn (array $data) => $this->postJson(route('api.balance-bookings.store', $account), [
            'booking_date' => '2026-03-31', 'position' => 'end', 'balance' => 1, ...$data,
        ]);

        $post(['position' => 'noon'])->assertJsonValidationErrors('position');
        $post(['balance' => null])->assertJsonValidationErrors('balance');
        $post(['booking_date' => '2025-12-31'])->assertJsonValidationErrors('booking_date');
        $post(['booking_date' => self::START, 'position' => 'start'])->assertJsonValidationErrors('position');
        $this->assertSame(0, AccountBalanceBooking::count());
    }

    public function test_foreign_and_disabled_accounts_are_inaccessible(): void
    {
        $foreign = $this->account('Fremd', User::factory()->create());
        $booking = $foreign->balanceBookings()->create(['booking_date' => '2026-02-01', 'position' => 'end', 'balance' => 1]);
        $own = $this->account('Eigen');

        $this->postJson(route('api.balance-bookings.store', $foreign), ['booking_date' => '2026-03-31', 'position' => 'end', 'balance' => 1])
            ->assertForbidden();
        $this->putJson(route('api.balance-bookings.update', $booking), ['booking_date' => '2026-03-31', 'position' => 'end', 'balance' => 1])
            ->assertForbidden();
        $this->deleteJson(route('api.balance-bookings.destroy', $booking))->assertForbidden();

        $own->managementGroup->update(['kontosystem_enabled' => false]);
        $this->postJson(route('api.balance-bookings.store', $own), ['booking_date' => '2026-03-31', 'position' => 'end', 'balance' => 1])
            ->assertNotFound();
        $this->assertSame(1, AccountBalanceBooking::count());
    }

    // KI-generiert
    public function test_a_disabled_kontosystem_is_named_in_the_error_message(): void
    {
        $managementGroup = $this->makeManagementGroup($this->apiUser(), kontosystem: false);

        $this->postJson(route('api.accounts.store'), [
            'management_group_id' => $managementGroup->id, 'name' => 'Giro', 'start_date' => self::START,
        ])->assertNotFound()->assertJsonPath('message', __(
            'In der Verwaltungsgruppe „:management_group“ ist das Kontensystem nicht aktiviert.',
            ['management_group' => $managementGroup->description],
        ));
        $this->assertSame(0, Account::count());
    }
}
