<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Models\User;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Weboberfläche des Kontensystems: Konto mit Initialbuchung, Feinübersicht,
 * Saldenbuchungen und das Bearbeiten/Löschen von Umbuchungen.
 */
class AccountPagesTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->makeKontosystem();
    }

    public function test_an_account_is_created_with_its_initial_booking(): void
    {
        $this->actingAs($this->owner)->post(route('accounts.store'), [
            'management_group_id' => $this->managementGroup->id, 'name' => 'Giro', 'initial_balance' => '1234.50', 'start_date' => '2025-07-01',
        ])->assertRedirect(route('management-groups.show', $this->managementGroup));

        $account = $this->managementGroup->accounts()->sole();
        $this->assertSame('2025-07-01', $account->start_date->toDateString());
        $this->assertSame('1234.50', $account->initial_balance);
    }

    public function test_the_create_form_has_start_date_and_opening_balance(): void
    {
        $this->actingAs($this->owner)->get(route('accounts.create', ['management_group_id' => $this->managementGroup->id]))
            ->assertOk()->assertSee('name="start_date"', false)->assertSee(__('Startsaldo'));
    }

    public function test_moving_the_start_date_after_a_booking_is_a_validation_error(): void
    {
        $account = $this->makeAccount('Giro');
        $this->bookedCost($account, 10.0, '2026-02-01');

        $this->actingAs($this->owner)->put(route('accounts.update', $account), ['name' => 'Giro', 'start_date' => '2026-03-01'])
            ->assertSessionHasErrors('start_date');
        $this->assertSame(self::START, $account->fresh()->start_date->toDateString());
    }

    public function test_the_detailed_overview_lists_every_booking_with_running_balance(): void
    {
        $account = $this->makeAccount('Giro', 100.0);
        $this->bookedCost($account, 30.0, '2026-03-10');
        $this->bookedCost($account, 5.0, '2026-01-05');
        $this->bookedRent($account, 500.0, '2026-02-03');
        $account->balanceBookings()->create(['booking_date' => '2026-03-31', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 600, 'comment' => 'Auszug März']);

        $response = $this->actingAs($this->owner)->get(route('accounts.show', ['account' => $account, 'from' => '2026-02-01', 'to' => '2026-03-31']));

        $response->assertOk()
            ->assertViewHas('opening', 95.0)
            ->assertViewHas('closing', 600.0)
            ->assertViewHas('entries', fn (array $entries) => array_column($entries, 'balance') === [595.0, 565.0, 600.0])
            ->assertSeeInOrder(['Muster', 'Miete 02.2026', __('Saldenbuchung (:position)', ['position' => __('Tagesende')]), 'Auszug März']);
    }

    public function test_the_detailed_overview_defaults_to_the_current_year_and_validates_the_range(): void
    {
        $account = $this->makeAccount('Giro');

        $this->actingAs($this->owner)->get(route('accounts.show', $account))
            ->assertOk()->assertViewHas('from', now()->startOfYear()->toDateString())->assertViewHas('to', now()->endOfYear()->toDateString());
        $this->actingAs($this->owner)->get(route('accounts.show', ['account' => $account, 'from' => '2026-05-01', 'to' => '2026-04-01']))
            ->assertSessionHasErrors('to');
        $this->actingAs($this->owner)->get(route('accounts.show', ['account' => $account, 'from' => 'kein-datum']))
            ->assertSessionHasErrors('from');
    }

    public function test_account_pages_are_hidden_without_kontosystem_and_for_strangers(): void
    {
        $account = $this->makeAccount('Giro');
        $booking = $account->balanceBookings()->create(['booking_date' => '2026-02-01', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 1]);
        $stranger = User::factory()->create();

        foreach ([route('accounts.show', $account), route('balance-bookings.index', $this->managementGroup), route('balance-bookings.edit', $booking)] as $url) {
            $this->actingAs($stranger)->get($url)->assertForbidden();
        }
        $this->actingAs($stranger)->delete(route('balance-bookings.destroy', $booking))->assertForbidden();

        $this->managementGroup->update(['kontosystem_enabled' => false]);
        foreach ([route('accounts.show', $account), route('balance-bookings.index', $this->managementGroup), route('accounts.edit', $account)] as $url) {
            $this->actingAs($this->owner)->get($url)->assertNotFound();
        }
        $this->assertSame(1, AccountBalanceBooking::count());
    }

    public function test_the_balance_overview_shows_initial_and_balance_bookings_with_their_amount(): void
    {
        $account = $this->makeAccount('Giro', 100.0);
        $this->bookedCost($account, 40.0, '2026-02-01');
        $account->balanceBookings()->create(['booking_date' => '2026-02-28', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 50]);

        $this->actingAs($this->owner)->get(route('balance-bookings.index', $this->managementGroup))
            ->assertOk()
            ->assertViewHas('rows', fn (array $rows) => array_column($rows, 'amount') === [100.0, -10.0]
                && array_column($rows, 'type') === ['initial', 'balance'])
            ->assertSee(__('Initialbuchung'))->assertSee('-10,00 €');
    }

    public function test_balance_bookings_can_be_created_updated_and_deleted(): void
    {
        $account = $this->makeAccount('Giro');

        $this->actingAs($this->owner)->post(route('balance-bookings.store', $this->managementGroup), [
            'account_id' => $account->id, 'booking_date' => '2026-03-31', 'position' => 'end', 'balance' => '812.40', 'comment' => 'Auszug',
        ])->assertRedirect(route('balance-bookings.index', $this->managementGroup));
        $booking = AccountBalanceBooking::sole();
        $this->assertSame('812.40', $booking->balance);

        $this->actingAs($this->owner)->get(route('balance-bookings.edit', $booking))->assertOk()->assertSee('value="812,40"', false); // KI-generiert: deutsches Betragsfeld
        $this->actingAs($this->owner)->put(route('balance-bookings.update', $booking), [
            'booking_date' => '2026-04-01', 'position' => 'start', 'balance' => '800',
        ])->assertRedirect(route('balance-bookings.index', $this->managementGroup));
        $this->assertSame(['2026-04-01', 'start', '800.00', null], [
            $booking->fresh()->booking_date->toDateString(), $booking->fresh()->position, $booking->fresh()->balance, $booking->fresh()->comment,
        ]);

        $this->actingAs($this->owner)->delete(route('balance-bookings.destroy', $booking))->assertRedirect();
        $this->assertSame(0, AccountBalanceBooking::count());
    }

    public function test_invalid_balance_bookings_are_rejected(): void
    {
        $account = $this->makeAccount('Giro');
        $foreign = $this->makeAccount('Fremd', managementGroup: $this->foreignManagementGroup());
        $post = fn (array $data) => $this->actingAs($this->owner)
            ->post(route('balance-bookings.store', $account->managementGroup), [
                'account_id' => $account->id, 'booking_date' => '2026-03-31', 'position' => 'end', 'balance' => '1', ...$data,
            ]);

        $post(['position' => 'mittag'])->assertSessionHasErrors('position');
        $post(['balance' => 'viel'])->assertSessionHasErrors('balance');
        $post(['booking_date' => '2025-12-31'])->assertSessionHasErrors('booking_date');
        $post(['booking_date' => self::START, 'position' => 'start'])->assertSessionHasErrors('position');
        $post(['account_id' => $foreign->id])->assertSessionHasErrors('account_id');
        $this->actingAs($this->owner)->post(route('balance-bookings.store', $foreign->managementGroup), [
            'account_id' => $foreign->id, 'booking_date' => '2026-03-31', 'position' => 'end', 'balance' => '1',
        ])->assertForbidden();
        $this->assertSame(0, AccountBalanceBooking::count());
    }

    public function test_an_account_of_another_management_group_is_no_balance_target(): void
    {
        $account = $this->makeAccount('Giro');
        $otherGroup = $this->managementGroup->replicate();
        $otherGroup->save();

        $this->actingAs($this->owner)->post(route('balance-bookings.store', $otherGroup), [
            'account_id' => $account->id, 'booking_date' => '2026-03-31', 'position' => 'end', 'balance' => '1',
        ])->assertSessionHasErrors('account_id');
    }

    public function test_a_transfer_can_be_edited_with_the_same_rules(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 50, 'transfer_date' => '2026-02-01']);
        $put = fn (array $data) => $this->actingAs($this->owner)->put(route('account-transfers.update', $transfer), [
            'from_account_id' => $reserve->id, 'to_account_id' => $giro->id, 'amount' => '75.5', 'transfer_date' => '2026-03-01', ...$data,
        ]);

        $this->actingAs($this->owner)->get(route('account-transfers.edit', $transfer))->assertOk()->assertSee('2026-02-01');
        $put(['amount' => '-5'])->assertSessionHasErrors('amount');
        $put(['amount' => '0'])->assertSessionHasErrors('amount');
        $put(['to_account_id' => $reserve->id])->assertSessionHasErrors('to_account_id');
        $put(['transfer_date' => '2025-06-01'])->assertSessionHasErrors('transfer_date');
        $put(['comment' => 'getauscht'])->assertRedirect(route('management-groups.show', $this->managementGroup));

        $transfer->refresh();
        $this->assertSame([$reserve->id, $giro->id, '75.50', '2026-03-01', 'getauscht'], [
            $transfer->from_account_id, $transfer->to_account_id, $transfer->amount, $transfer->transfer_date->toDateString(), $transfer->comment,
        ]);
    }

    public function test_a_transfer_to_an_account_of_another_group_is_rejected(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 50, 'transfer_date' => '2026-02-01']);
        $foreign = $this->makeAccount('Fremd', managementGroup: $this->foreignManagementGroup());

        $this->actingAs($this->owner)->put(route('account-transfers.update', $transfer), [
            'from_account_id' => $giro->id, 'to_account_id' => $foreign->id, 'amount' => '1', 'transfer_date' => '2026-03-01',
        ])->assertSessionHasErrors('to_account_id');
        $this->assertSame($reserve->id, $transfer->fresh()->to_account_id);
    }

    public function test_deleting_a_transfer_removes_its_receipt(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 50, 'transfer_date' => '2026-02-01']);
        app(RecordReceipt::class)->attach($transfer, UploadedFile::fake()->create('beleg.pdf', 1, 'application/pdf'), 'beleg.pdf');
        $path = $transfer->fresh()->file_path;
        Storage::disk(FileStorage::diskName())->assertExists($path);

        $this->actingAs($this->owner)->delete(route('account-transfers.destroy', $transfer))
            ->assertRedirect(route('management-groups.show', $this->managementGroup));

        $this->assertSame(0, AccountTransfer::count());
        Storage::disk(FileStorage::diskName())->assertMissing($path);
    }

    public function test_strangers_cannot_edit_or_delete_transfers(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 50, 'transfer_date' => '2026-02-01']);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('account-transfers.edit', $transfer))->assertForbidden();
        $this->actingAs($stranger)->delete(route('account-transfers.destroy', $transfer))->assertForbidden();
        $this->assertSame(1, AccountTransfer::count());
    }

    public function test_the_detailed_overview_names_both_sides_of_a_transfer(): void
    {
        $giro = $this->makeAccount('Giro', 100.0);
        $reserve = $this->makeAccount('Rücklage');
        $transfer = AccountTransfer::create([
            'from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 40, 'transfer_date' => '2026-02-01', 'comment' => 'Rücklage März',
        ]);
        AccountTransfer::create(['from_account_id' => $reserve->id, 'to_account_id' => $giro->id, 'amount' => 15, 'transfer_date' => '2026-02-02']);

        $this->actingAs($this->owner)->get(route('accounts.show', ['account' => $giro, 'from' => self::START, 'to' => '2026-12-31']))
            ->assertOk()
            ->assertSeeInOrder([__('Initialbuchung'), 'Umbuchung nach Rücklage', 'Rücklage März', 'Umbuchung von Rücklage'])
            ->assertSee(route('account-transfers.edit', $transfer))
            ->assertSee(route('accounts.edit', $giro))
            ->assertViewHas('closing', 75.0);
    }

    public function test_the_edit_form_shows_the_initial_booking(): void
    {
        $account = $this->makeAccount('Giro', 42.0, '2025-04-01');

        $this->actingAs($this->owner)->get(route('accounts.edit', $account))
            ->assertOk()->assertSee('value="2025-04-01"', false)->assertSee('value="42,00"', false); // KI-generiert: deutsches Betragsfeld
    }

    public function test_transfers_need_an_enabled_kontosystem(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $this->managementGroup->update(['kontosystem_enabled' => false]);

        $this->actingAs($this->owner)->post(route('account-transfers.store'), [
            'management_group_id' => $this->managementGroup->id, 'from_account_id' => $giro->id, 'to_account_id' => $reserve->id,
            'amount' => '5', 'transfer_date' => '2026-02-01',
        ])->assertNotFound();
        $this->assertSame(0, AccountTransfer::count());
    }

    public function test_the_management_group_page_links_the_new_account_pages(): void
    {
        $account = $this->makeAccount('Giro', 10.0);

        $this->actingAs($this->owner)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()
            ->assertSee(route('accounts.show', $account))
            ->assertSee(route('balance-bookings.index', $this->managementGroup))
            ->assertSee('01.01.2026');
    }
}
