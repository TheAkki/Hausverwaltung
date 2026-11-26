<?php

// KI-generiert

namespace Tests\Feature;

use App\Http\Controllers\GroupAdministrationController;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\GroupAdministration\UnusedIssuerAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Administrationsseite einer Benutzergruppe: leere Kundenaccounts (von keiner Rechnung
 * verwendet) auflisten und einzeln oder alle löschen – nur für Admins der Gruppe und den
 * Administrator, nie Accounts anderer Gruppen oder verwendete Accounts.
 */
class GroupAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    private const INVOICES = 'invoices';

    private const ACCOUNT_COLUMN = 'invoice_issuer_account_id';

    private User $owner;

    private Group $group;

    private InvoiceIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->group = $this->owner->groups()->first();
        $this->issuer = $this->issuer($this->group, 'Stadtwerke Musterstadt');
    }

    private function issuer(Group $group, string $name): InvoiceIssuer
    {
        return InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => $name, 'street' => 'Musterweg 1', 'postal_code' => '12345', 'city' => 'Musterstadt']);
    }

    private function account(InvoiceIssuer $issuer, string $number, ?string $description = null): InvoiceIssuerAccount
    {
        return $issuer->accounts()->create(['customer_number' => $number, 'description' => $description]);
    }

    private function useIn(InvoiceIssuerAccount $account, string $periodicity = 'once'): Invoice
    {
        $managementGroup = ManagementGroup::create(['description' => 'MG', 'user_group_id' => $this->group->id]);

        return Invoice::create([
            'invoice_issuer_id' => $account->invoice_issuer_id, 'invoice_issuer_account_id' => $account->id,
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'invoice_date' => '2026-01-01', 'amount' => 10, 'periodicity' => $periodicity,
        ]);
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $this->group->users()->attach($user->id, ['role' => $role]);

        return $user;
    }

    public function test_the_page_lists_only_unused_accounts_of_this_group_sorted(): void
    {
        $this->account($this->issuer, '200', 'Wasser');
        $this->account($this->issuer, '100', 'Strom');
        $this->useIn($this->account($this->issuer, '300', 'Gas'));
        $this->useIn($this->account($this->issuer, '400', 'Fernwärme'), 'monthly');
        $this->account($this->issuer($this->group, 'Abfallbetrieb'), '900');
        $this->account($this->issuer(User::factory()->create()->groups()->first(), 'Fremdfirma'), '555', 'Fremd');

        $this->actingAs($this->owner)->get(route('groups.administration', $this->group))
            ->assertOk()
            ->assertSeeInOrder(['Abfallbetrieb', '900', 'Stadtwerke Musterstadt', '100', 'Strom', '200', 'Wasser'])
            ->assertDontSee('Gas')
            ->assertDontSee('Fernwärme')
            ->assertDontSee('Fremdfirma')
            ->assertSee(__('Alle löschen').' (3)');
    }

    public function test_without_empty_accounts_the_page_says_so(): void
    {
        $this->useIn($this->account($this->issuer, '1'));

        $this->actingAs($this->owner)->get(route('groups.administration', $this->group))
            ->assertOk()
            ->assertSee(__('Es gibt keine leeren Kundenaccounts.'))
            ->assertDontSee(__('Alle löschen'));
    }

    public function test_only_group_admins_and_the_administrator_may_open_it(): void
    {
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $administrator = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $this->get(route('groups.administration', $this->group))->assertRedirect(route('login'));
        $this->actingAs($this->member('admin'))->get(route('groups.administration', $this->group))->assertOk();
        $this->actingAs($administrator)->get(route('groups.administration', $this->group))->assertOk();
        $this->actingAs($this->member('user'))->get(route('groups.administration', $this->group))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('groups.administration', $this->group))->assertForbidden();
    }

    public function test_the_group_page_links_to_the_administration_only_for_admins(): void
    {
        $this->actingAs($this->owner)->get(route('groups.show', $this->group))
            ->assertSee(route('groups.administration', $this->group));
        $this->actingAs($this->member('user'))->get(route('groups.show', $this->group))
            ->assertDontSee(route('groups.administration', $this->group));
    }

    public function test_members_without_admin_role_cannot_delete(): void
    {
        $account = $this->account($this->issuer, '1');
        $user = $this->member('user');

        $this->actingAs($user)->delete(route('groups.unused-issuer-accounts.destroy', [$this->group, $account]))->assertForbidden();
        $this->actingAs($user)->delete(route('groups.unused-issuer-accounts.destroy-all', $this->group))->assertForbidden();
        $this->assertModelExists($account);
    }

    public function test_a_single_unused_account_is_deleted(): void
    {
        $account = $this->account($this->issuer, '1');
        $other = $this->account($this->issuer, '2');

        $this->actingAs($this->owner)->delete(route('groups.unused-issuer-accounts.destroy', [$this->group, $account]))
            ->assertRedirect(route('groups.administration', $this->group))
            ->assertSessionHas(GroupAdministrationController::STATUS, trans_choice(
                '{0} Es gab keine leeren Kundenaccounts.|{1} Ein leerer Kundenaccount wurde gelöscht.|[2,*] :count leere Kundenaccounts wurden gelöscht.', 1));

        $this->assertModelMissing($account);
        $this->assertModelExists($other);
    }

    public function test_a_used_account_is_not_deleted_and_its_invoice_keeps_it(): void
    {
        $account = $this->account($this->issuer, '1', 'Strom');
        $invoice = $this->useIn($account);

        $this->actingAs($this->owner)->from(route('groups.administration', $this->group))
            ->delete(route('groups.unused-issuer-accounts.destroy', [$this->group, $account]))
            ->assertRedirect(route('groups.administration', $this->group))
            ->assertSessionHasErrors(UnusedIssuerAccounts::FIELD);

        $this->assertModelExists($account);
        $this->assertSame($account->id, $invoice->fresh()->invoice_issuer_account_id);
    }

    public function test_an_account_of_another_group_cannot_be_deleted_via_own_group(): void
    {
        $foreign = $this->account($this->issuer(User::factory()->create()->groups()->first(), 'Fremdfirma'), '1');

        $this->actingAs($this->owner)->delete(route('groups.unused-issuer-accounts.destroy', [$this->group, $foreign]))
            ->assertSessionHasErrors(UnusedIssuerAccounts::FIELD);
        $this->actingAs($this->owner)->delete(route('groups.unused-issuer-accounts.destroy-all', $this->group));

        $this->assertModelExists($foreign);
    }

    public function test_the_error_is_shown_on_the_page(): void
    {
        $account = $this->account($this->issuer, '4711', 'Strom');
        $this->useIn($account);

        $this->actingAs($this->owner)->followingRedirects()->from(route('groups.administration', $this->group))
            ->delete(route('groups.unused-issuer-accounts.destroy', [$this->group, $account]))
            ->assertSee(__('Der Kundenaccount „:account“ wird verwendet oder gehört nicht zu dieser Gruppe und wurde nicht gelöscht.', [
                'account' => '4711 (Strom)',
            ]));
    }

    public function test_deleting_all_removes_only_the_unused_accounts_of_this_group(): void
    {
        $unused = [$this->account($this->issuer, '1'), $this->account($this->issuer, '2'), $this->account($this->issuer($this->group, 'Abfall'), '3')];
        $used = $this->account($this->issuer, '4');
        $this->useIn($used);
        $foreign = $this->account($this->issuer(User::factory()->create()->groups()->first(), 'Fremdfirma'), '5');

        $this->actingAs($this->owner)->followingRedirects()
            ->delete(route('groups.unused-issuer-accounts.destroy-all', $this->group))
            ->assertSee(trans_choice(
                '{0} Es gab keine leeren Kundenaccounts.|{1} Ein leerer Kundenaccount wurde gelöscht.|[2,*] :count leere Kundenaccounts wurden gelöscht.', 3))
            ->assertSee(__('Es gibt keine leeren Kundenaccounts.'));

        foreach ($unused as $account) {
            $this->assertModelMissing($account);
        }
        $this->assertModelExists($used);
        $this->assertModelExists($foreign);
    }

    public function test_an_account_used_after_the_list_was_shown_survives_delete_all(): void
    {
        $account = $this->account($this->issuer, '1');
        $this->actingAs($this->owner)->get(route('groups.administration', $this->group))->assertSee(__('Alle löschen').' (1)');

        $this->useIn($account);
        $this->actingAs($this->owner)->delete(route('groups.unused-issuer-accounts.destroy-all', $this->group))
            ->assertSessionHas(GroupAdministrationController::STATUS, trans_choice(
                '{0} Es gab keine leeren Kundenaccounts.|{1} Ein leerer Kundenaccount wurde gelöscht.|[2,*] :count leere Kundenaccounts wurden gelöscht.', 0));

        $this->assertModelExists($account);
    }

    public function test_the_page_is_translated(): void
    {
        $this->account($this->issuer, '1');

        $this->actingAs($this->owner)->withSession(['locale' => 'en'])->get(route('groups.administration', $this->group))
            ->assertOk()
            ->assertSee('Empty customer accounts')
            ->assertSee('Delete all (1)');
    }

    public function test_the_lookup_uses_an_index_on_invoices(): void
    {
        $this->assertTrue(Schema::hasIndex(self::INVOICES, [self::ACCOUNT_COLUMN]));
    }

    public function test_the_index_migration_can_run_twice_and_be_rolled_back(): void
    {
        $migration = require database_path('migrations/2026_11_26_000001_add_issuer_account_index_to_invoices.php');

        $migration->up();
        $this->assertTrue(Schema::hasIndex(self::INVOICES, [self::ACCOUNT_COLUMN]));

        $migration->down();
        $this->assertFalse(Schema::hasIndex(self::INVOICES, [self::ACCOUNT_COLUMN]));
        $migration->down();

        $migration->up();
        $this->assertTrue(Schema::hasIndex(self::INVOICES, [self::ACCOUNT_COLUMN]));
    }
}
