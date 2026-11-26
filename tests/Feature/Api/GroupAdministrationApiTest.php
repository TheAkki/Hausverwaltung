<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\GroupAdministrationController;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\GroupAdministration\UnusedIssuerAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * REST-API der Gruppen-Administration: leere Kundenaccounts auflisten und löschen, mit
 * denselben Regeln wie die Weboberfläche (dieselbe Logik in UnusedIssuerAccounts).
 */
class GroupAdministrationApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $owner;

    private Group $group;

    private InvoiceIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->apiUser();
        $this->group = $this->groupOf($this->owner);
        $this->issuer = $this->issuer($this->group, 'Stadtwerke Musterstadt');
    }

    private function issuer(Group $group, string $name): InvoiceIssuer
    {
        return InvoiceIssuer::create([
            'user_group_id' => $group->id, 'name' => $name, 'street' => 'Musterweg 1', 'postal_code' => '12345',
            'city' => 'Musterstadt', 'iban' => 'DE02120300000000202051',
        ]);
    }

    private function account(string $number, ?string $description = null, ?InvoiceIssuer $issuer = null): InvoiceIssuerAccount
    {
        return ($issuer ?? $this->issuer)->accounts()->create(['customer_number' => $number, 'description' => $description]);
    }

    private function useIn(InvoiceIssuerAccount $account): void
    {
        $managementGroup = ManagementGroup::create(['description' => 'MG', 'user_group_id' => $this->group->id]);
        Invoice::create([
            'invoice_issuer_id' => $account->invoice_issuer_id, 'invoice_issuer_account_id' => $account->id,
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'invoice_date' => '2026-01-01', 'amount' => 10,
        ]);
    }

    private function actAsMember(string $role): void
    {
        $user = User::factory()->create();
        $this->group->users()->attach($user->id, ['role' => $role]);
        Sanctum::actingAs($user, ['*']);
    }

    public function test_the_list_contains_unused_accounts_with_label_and_issuer_without_bank_data(): void
    {
        $empty = $this->account('13050', 'Baustrom');
        $this->useIn($this->account('1'));
        $this->account('2', null, $this->issuer(User::factory()->create()->groups()->first(), 'Fremdfirma'));

        $response = $this->getJson(route('api.groups.unused-issuer-accounts.index', $this->group))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $empty->id)
            ->assertJsonPath('0.customer_number', '13050')
            ->assertJsonPath('0.label', '13050 (Baustrom)')
            ->assertJsonPath('0.invoice_issuer.id', $this->issuer->id)
            ->assertJsonPath('0.invoice_issuer.full_name', $this->issuer->fullName());

        $this->assertArrayNotHasKey('iban', $response->json('0.invoice_issuer'));
        $this->assertArrayNotHasKey('street', $response->json('0.invoice_issuer'));
    }

    public function test_an_empty_group_gives_an_empty_list(): void
    {
        $this->getJson(route('api.groups.unused-issuer-accounts.index', $this->group))->assertOk()->assertExactJson([]);
    }

    public function test_members_without_admin_role_and_strangers_are_forbidden(): void
    {
        $account = $this->account('1');

        foreach (['user', null] as $role) {
            $role === null ? Sanctum::actingAs(User::factory()->create(), ['*']) : $this->actAsMember($role);

            $this->getJson(route('api.groups.unused-issuer-accounts.index', $this->group))->assertForbidden();
            $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy', [$this->group, $account]))->assertForbidden();
            $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy-all', $this->group))->assertForbidden();
        }
        $this->assertModelExists($account);
    }

    public function test_a_group_admin_may_use_it(): void
    {
        $this->actAsMember('admin');

        $this->getJson(route('api.groups.unused-issuer-accounts.index', $this->group))->assertOk();
    }

    public function test_a_single_unused_account_is_deleted(): void
    {
        $account = $this->account('1');

        $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy', [$this->group, $account]))->assertNoContent();

        $this->assertModelMissing($account);
    }

    public function test_used_or_foreign_accounts_are_refused_with_422(): void
    {
        $used = $this->account('1');
        $this->useIn($used);
        $foreign = $this->account('2', null, $this->issuer(User::factory()->create()->groups()->first(), 'Fremdfirma'));

        foreach ([$used, $foreign] as $account) {
            $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy', [$this->group, $account]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(UnusedIssuerAccounts::FIELD);
            $this->assertModelExists($account);
        }
    }

    public function test_an_unknown_account_gives_404(): void
    {
        $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy', [$this->group, 999]))->assertNotFound();
    }

    public function test_delete_all_returns_the_number_of_deleted_accounts(): void
    {
        $this->account('1');
        $this->account('2');
        $used = $this->account('3');
        $this->useIn($used);

        $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy-all', $this->group))
            ->assertOk()
            ->assertExactJson([GroupAdministrationController::DELETED_FIELD => 2]);
        $this->deleteJson(route('api.groups.unused-issuer-accounts.destroy-all', $this->group))
            ->assertExactJson([GroupAdministrationController::DELETED_FIELD => 0]);

        $this->assertSame([$used->id], InvoiceIssuerAccount::pluck('id')->all());
    }
}
