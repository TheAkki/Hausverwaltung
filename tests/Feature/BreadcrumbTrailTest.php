<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BillingTemplate;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceSeries;
use App\Models\Lease;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\SettlementClaim;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Navigation\Breadcrumb;
use App\Services\Navigation\BreadcrumbTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Hierarchisches Zurück (BreadcrumbTrail): der Pfad folgt der Verwaltungsstruktur, was an
 * einem Objekt hängt steht darunter, Übersichten haben keinen Pfad, und Objekte aus der
 * Adresse erscheinen nur, wenn der Benutzer sie sehen darf.
 */
class BreadcrumbTrailTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    private User $user;

    private Group $group;

    private ManagementGroup $managementGroup;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->user = User::factory()->create(['name' => 'Anna']);
        $this->group = $this->user->groups()->first();
        $this->managementGroup = ManagementGroup::create(['description' => 'Musterhaus', 'user_group_id' => $this->group->id, 'kontosystem_enabled' => true]);
        $this->lease = $this->leaseIn($this->managementGroup);
        $this->actingAs($this->user);
    }

    private function leaseIn(ManagementGroup $managementGroup): Lease
    {
        $unit = $managementGroup->managementUnits()->create(['street' => 'Musterweg 1', 'postal_code' => '1', 'city' => 'C']);
        $rentalUnit = $unit->rentalUnits()->create(['type' => 'Wohnung', 'description' => 'EG', 'is_relevant_for_billing' => true]);
        $lease = Lease::create(['rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500]);
        $tenant = Tenant::create(['user_group_id' => $managementGroup->user_group_id, 'first_name' => 'Max', 'last_name' => 'Muster', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $lease->tenants()->attach($tenant->id);

        return $lease;
    }

    /**
     * Der Pfad einer Route mit gebundenen Objekten, ohne den Controller aufzurufen.
     *
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $query
     * @return list<array{0: string, 1: ?string}>
     */
    private function trail(string $name, array $parameters = [], array $query = []): array
    {
        $route = clone app('router')->getRoutes()->getByName($name);
        $request = Request::create(route($name, [...$parameters, ...$query]));
        $route->bind($request);
        foreach ($parameters as $key => $value) {
            $route->setParameter($key, $value);
        }
        $request->setRouteResolver(fn () => $route);

        return array_map(fn (Breadcrumb $crumb) => [$crumb->label, $crumb->url], app(BreadcrumbTrail::class)->forRequest($request));
    }

    /**
     * @return list<array{0: string, 1: ?string}>
     */
    private function leaseChain(): array
    {
        $rentalUnit = $this->lease->rentalUnit;

        return [
            ['Verwaltungsgruppen', route('management-groups.index')],
            ['Musterhaus', route('management-groups.show', $this->managementGroup)],
            ['Musterweg 1', route('management-units.show', $rentalUnit->managementUnit)],
            [$rentalUnit->label(), route('rental-units.show', $rentalUnit)],
            ['Mietvertrag: '.$this->lease->tenantNames(), route('leases.show', $this->lease)],
        ];
    }

    /**
     * @param  list<array{0: string, 1: ?string}>  $chain
     * @return list<array{0: string, 1: ?string}>
     */
    private function current(array $chain): array
    {
        $chain[count($chain) - 1][1] = null;

        return $chain;
    }

    public function test_the_lease_page_shows_the_structure_and_the_current_page_has_no_link(): void
    {
        $this->assertSame($this->current($this->leaseChain()), $this->trail('leases.show', ['lease' => $this->lease]));
        $this->assertSame([...$this->leaseChain(), ['Bearbeiten', null]], $this->trail('leases.edit', ['lease' => $this->lease]));
        $this->assertSame($this->current(array_slice($this->leaseChain(), 0, 4)), $this->trail('rental-units.show', ['rentalUnit' => $this->lease->rentalUnit]));
    }

    public function test_attached_records_stand_below_their_assignment(): void
    {
        $issuer = InvoiceIssuer::create(['user_group_id' => $this->group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $onLease = Invoice::create(['invoice_issuer_id' => $issuer->id, 'amount' => 10, 'invoice_date' => '2026-01-05', 'periodicity' => 'once',
            'costable_type' => $this->lease->getMorphClass(), 'costable_id' => $this->lease->id]);
        $onGroup = Invoice::create(['invoice_issuer_id' => $issuer->id, 'amount' => 10, 'invoice_date' => '2026-02-01', 'periodicity' => 'once',
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id]);
        $series = InvoiceSeries::create(['invoice_issuer_id' => $issuer->id, 'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id, 'description' => 'Abschlag', 'periodicity' => 'monthly', 'recurrence_start' => '2026-01-01']);
        $claim = SettlementClaim::create(['lease_id' => $this->lease->id, 'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => 5]);
        $vacancy = SettlementClaim::create(['rental_unit_id' => $this->lease->rental_unit_id, 'billing_interval_id' => $claim->billing_interval_id,
            'date' => '2026-04-01', 'amount' => 5]);
        $mg = array_slice($this->leaseChain(), 0, 2);

        $this->assertSame([...$this->leaseChain(), ['Rechnung 05.01.2026', null]], $this->trail('invoices.show', ['invoice' => $onLease]));
        $this->assertSame([...$mg, ['Rechnung 01.02.2026', route('invoices.show', $onGroup)], ['Bearbeiten', null]], $this->trail('invoices.edit', ['invoice' => $onGroup]));
        $this->assertSame([...$mg, ['Stadtwerke – Abschlag', null]], $this->trail('invoice-series.show', ['invoiceSeries' => $series]));
        $this->assertSame([...$this->leaseChain(), ['Forderung 01.03.2026', null], ['Bearbeiten', null]], $this->trail('settlement-claims.edit', ['settlementClaim' => $claim]));
        $this->assertSame([...array_slice($this->leaseChain(), 0, 4), ['Forderung 01.04.2026', null], ['Bearbeiten', null]], $this->trail('settlement-claims.edit', ['settlementClaim' => $vacancy]));
        $this->assertSame([...$this->leaseChain(), ['Mietintervall 01.01.2026', null], ['Bearbeiten', null]], $this->trail('lease-intervals.edit', ['leaseInterval' => $this->lease->leaseIntervals()->first()]));
    }

    public function test_accounts_and_their_bookings_stand_below_the_management_group(): void
    {
        $giro = Account::create(['management_group_id' => $this->managementGroup->id, 'name' => 'Giro', 'start_date' => '2020-01-01', 'is_default' => true]);
        $savings = Account::create(['management_group_id' => $this->managementGroup->id, 'name' => 'Rücklage', 'start_date' => '2020-01-01']);
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $savings->id, 'amount' => 1, 'transfer_date' => '2025-01-02']);
        $balance = AccountBalanceBooking::create(['account_id' => $giro->id, 'booking_date' => '2025-02-01', 'position' => 'end', 'balance' => 1]);
        $loan = Account::create(['management_group_id' => $this->managementGroup->id, 'name' => 'Kredit', 'type' => Account::TYPE_LOAN, 'start_date' => '2020-01-01']);
        $repayment = AccountExternalRepayment::create(['account_id' => $loan->id, 'repayment_date' => '2025-03-01', 'amount' => 1]);
        $contract = MaintenanceContract::create(['management_group_id' => $this->managementGroup->id, 'name' => 'Heizung', 'type' => 'Wartung', 'provider' => 'Firma', 'start_date' => '2025-01-01']);
        $mg = array_slice($this->leaseChain(), 0, 2);
        $loanCrumb = ['Kredit', route('accounts.show', $loan)];

        $this->assertSame([...$mg, ['Giro', null]], $this->trail('accounts.show', ['account' => $giro]));
        $this->assertSame([...$mg, ['Umbuchung 02.01.2025', null], ['Bearbeiten', null]], $this->trail('account-transfers.edit', ['accountTransfer' => $transfer]));
        $this->assertSame([...$mg, ['Saldenbuchungen', route('balance-bookings.index', $this->managementGroup)], ['Saldenbuchung 01.02.2025', null], ['Bearbeiten', null]],
            $this->trail('balance-bookings.edit', ['balanceBooking' => $balance]));
        $this->assertSame([...$mg, $loanCrumb, ['Rückzahlung', null], ['Bearbeiten', null]], $this->trail('external-repayments.edit', ['externalRepayment' => $repayment]));
        $this->assertSame([...$mg, ['Heizung', null], ['Bearbeiten', null]], $this->trail('maintenance-contracts.edit', ['maintenanceContract' => $contract]));
    }

    public function test_subpages_of_an_object(): void
    {
        $mg = array_slice($this->leaseChain(), 0, 2);
        $group = [['Gruppen', route('groups.index')], [$this->group->name, route('groups.show', $this->group)]];

        $this->assertSame([...$mg, ['Steuerübersicht', null]], $this->trail('management-groups.tax-overview', ['managementGroup' => $this->managementGroup]));
        $this->assertSame([...$mg, ['Kontoübersicht', null]], $this->trail('account-overview.show', ['managementGroup' => $this->managementGroup]));
        $this->assertSame([...$mg, ['Saldenbuchungen', null]], $this->trail('balance-bookings.index', ['managementGroup' => $this->managementGroup]));
        $this->assertSame([...$mg, ['Jahresabschluss', null]], $this->trail('management-groups.annual-statement', ['managementGroup' => $this->managementGroup]));
        $this->assertSame([...$mg, ['Vermieter', null]], $this->trail('management-groups.landlord.edit', ['managementGroup' => $this->managementGroup]));
        $this->assertSame([...$group, ['Administration', null]], $this->trail('groups.administration', ['group' => $this->group]));
        $this->assertSame([...$group, ['Jahresabschluss', null]], $this->trail('groups.annual-statement', ['group' => $this->group]));
        $this->assertSame([['Abrechnungs-Templates', route('billing-templates.index')], ['Hilfe: Templates schreiben', null]], $this->trail('billing-templates.help'));
    }

    public function test_create_pages_use_a_visible_parent_from_the_address_and_never_a_foreign_one(): void
    {
        $foreign = $this->leaseIn(ManagementGroup::create(['description' => 'Fremd', 'user_group_id' => User::factory()->create()->groups()->first()->id]));
        $rentalUnit = $this->lease->rentalUnit;

        $this->assertSame([...$this->leaseChain(), ['Neu', null]], $this->trail('invoices.create', query: ['lease_id' => $this->lease->id]));
        $this->assertSame([['Rechnungen', route('invoices.index')], ['Neu', null]], $this->trail('invoices.create', query: ['lease_id' => $foreign->id]));
        $this->assertSame([['Rechnungen', route('invoices.index')], ['Neu', null]], $this->trail('invoices.create', query: ['lease_id' => 'x']));
        $this->assertSame([...array_slice($this->leaseChain(), 0, 4), ['Neu', null]], $this->trail('settlement-claims.create', query: ['rental_unit_id' => $rentalUnit->id]));
        $this->assertSame([...array_slice($this->leaseChain(), 0, 2), ['Neu', null]], $this->trail('accounts.create', query: ['management_group_id' => $this->managementGroup->id]));
        $this->assertSame([], $this->trail('accounts.create', query: ['management_group_id' => $foreign->rentalUnit->managementUnit->management_group_id]));
        $this->assertSame([['Verwaltungsgruppen', route('management-groups.index')], ['Neu', null]], $this->trail('management-groups.create'));
        $this->assertSame([['Rechnungsserien', route('invoice-series.index')], ['Neu', null]], $this->trail('invoice-series.create'));
    }

    public function test_master_data_stands_below_its_list_and_lists_have_no_trail(): void
    {
        $issuer = InvoiceIssuer::create(['user_group_id' => $this->group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $account = $issuer->accounts()->create(['customer_number' => 'K-1']);
        $tenant = Tenant::sole();
        $template = BillingTemplate::create(['user_group_id' => $this->group->id, 'name' => 'Brief', 'content' => 'x']);
        $theme = Theme::create(['name' => 'Eigenes', 'slug' => 'eigenes', 'css' => '']);
        $issuerCrumbs = [['Rechnungssteller', route('invoice-issuers.index')], ['Stadtwerke', route('invoice-issuers.show', $issuer)]];

        $this->assertSame([...$issuerCrumbs, [$account->label(), null], ['Bearbeiten', null]], $this->trail('invoice-issuer-accounts.edit', ['invoiceIssuerAccount' => $account]));
        $this->assertSame([...$issuerCrumbs, ['Neu', null]], $this->trail('invoice-issuer-accounts.create', query: ['invoice_issuer_id' => $issuer->id]));
        $this->assertSame([['Mieter', route('tenants.index')], [$tenant->fullName(), null]], $this->trail('tenants.show', ['tenant' => $tenant]));
        $this->assertSame([['Abrechnungs-Templates', route('billing-templates.index')], ['Brief', route('billing-templates.show', $template)], ['Bearbeiten', null]],
            $this->trail('billing-templates.edit', ['billingTemplate' => $template]));
        $this->assertSame([['Themes', route('themes.index')], ['Eigenes', null], ['Bearbeiten', null]], $this->trail('themes.edit', ['theme' => $theme]));
        $this->assertSame([['Kostenkategorien', route('cost-categories.index')], ['Neu', null]], $this->trail('cost-categories.create'));
        foreach (['tenants.index', 'invoices.index', 'management-groups.index', 'dashboard', 'missing-documents.index'] as $list) {
            $this->assertSame([], $this->trail($list), $list);
        }
    }

    public function test_the_user_list_is_only_a_step_for_the_administrator(): void
    {
        $this->assertSame([], $this->trail('users.show', ['user' => $this->user]));

        $this->actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]));
        $this->assertSame([['Benutzer', route('users.index')], ['Anna', null]], $this->trail('users.show', ['user' => $this->user]));
    }

    public function test_requests_without_a_named_route_have_no_trail(): void
    {
        $this->assertSame([], app(BreadcrumbTrail::class)->forRequest(Request::create('/irgendwo')));
    }

    public function test_the_pages_render_the_trail_with_the_current_page_marked(): void
    {
        $this->get(route('leases.show', $this->lease))->assertOk()
            ->assertSee('data-breadcrumbs', false)
            ->assertSeeInOrder(['data-breadcrumbs', 'href="'.route('management-groups.index').'"', 'Musterhaus', 'Musterweg 1', 'aria-current="page"', 'Mietvertrag: '], false);
        $this->get(route('tenants.index'))->assertOk()->assertDontSee('data-breadcrumbs', false);
    }
}
