<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Models\BillingTemplate;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PageSection;
use Database\Seeders\DocumentationDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Nach dem Absenden eines Formulars bleibt die Seite beim Rahmen des Formulars
 * (Middleware KeepPageSection, Feld PageSection::FIELD) – nach dem Speichern wie nach
 * einem Eingabefehler. Dazu: Jeder Abschnitt, den ein Formular nennt, steht als id auf
 * den Seiten.
 */
class PageSectionTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_URI = '/_test/page-section';

    private const TARGET = '/_test/ziel';

    private function defineRoutes(): void
    {
        Route::middleware('web')->group(function () {
            Route::post(self::TEST_URI, fn (Request $request) => redirect(self::TARGET)->with('keys', array_keys($request->all())));
            Route::post(self::TEST_URI.'/fehler', function (Request $request) {
                $request->validate(['pflicht' => ['required']]);

                return redirect(self::TARGET);
            });
            Route::post(self::TEST_URI.'/anker', fn () => redirect(self::TARGET.'#vorhanden'));
            Route::post(self::TEST_URI.'/seite', fn () => response('ok'));
        });
    }

    public function test_a_redirect_gets_the_section_and_the_field_does_not_reach_the_controller(): void
    {
        $this->defineRoutes();

        $this->post(self::TEST_URI, [PageSection::FIELD => PageSection::INVOICE_COSTS, 'wert' => 1])
            ->assertRedirect(self::TARGET.'#'.PageSection::INVOICE_COSTS)
            ->assertSessionHas('keys', ['wert']);
        $this->post(self::TEST_URI.'?'.PageSection::FIELD.'=x', ['wert' => 1])->assertSessionHas('keys', ['wert']);
    }

    public function test_a_validation_error_returns_to_the_section_too(): void
    {
        $this->defineRoutes();

        $this->from('/formular')->post(self::TEST_URI.'/fehler', [PageSection::FIELD => PageSection::GROUP_MEMBERS])
            ->assertRedirect('/formular#'.PageSection::GROUP_MEMBERS)
            ->assertSessionHasErrors('pflicht');
    }

    public function test_existing_anchors_invalid_names_and_other_responses_stay_unchanged(): void
    {
        $this->defineRoutes();

        $this->post(self::TEST_URI.'/anker', [PageSection::FIELD => PageSection::INVOICE_COSTS])->assertRedirect(self::TARGET.'#vorhanden');
        foreach (['x y', '"><script>', str_repeat('a', 65), ['kosten']] as $invalid) {
            $this->post(self::TEST_URI, [PageSection::FIELD => $invalid])->assertRedirect(self::TARGET);
        }
        $this->post(self::TEST_URI)->assertRedirect(self::TARGET);
        $this->post(self::TEST_URI.'/seite', [PageSection::FIELD => PageSection::INVOICE_COSTS])->assertOk()->assertSee('ok');
    }

    public function test_a_real_form_returns_to_its_section(): void
    {
        $owner = User::factory()->create();
        $group = Group::create(['name' => 'GbR', 'owner_id' => $owner->id]);
        $group->users()->syncWithoutDetaching([$owner->id => ['role' => 'admin']]);
        $member = User::factory()->create();

        $this->actingAs($owner)->post(route('groups.members.store', $group), [
            'email' => $member->email, 'role' => 'user', PageSection::FIELD => PageSection::GROUP_MEMBERS,
        ])->assertRedirect(route('groups.show', $group).'#'.PageSection::GROUP_MEMBERS);
        $this->from(route('groups.show', $group))->post(route('groups.members.store', $group), [
            'email' => '', PageSection::FIELD => PageSection::GROUP_MEMBERS,
        ])->assertRedirect(route('groups.show', $group).'#'.PageSection::GROUP_MEMBERS)->assertSessionHasErrors('email');
    }

    /**
     * Alle Seiten mit Formularen: Jeder Abschnitt, den ein Formular mitschickt, ist als id
     * auf einer der Zielseiten vorhanden – sonst bliebe die Seite doch am Anfang.
     */
    public function test_every_section_named_by_a_form_exists_as_an_anchor(): void
    {
        $this->seed(DocumentationDemoSeeder::class);
        $user = User::where('email', DocumentationDemoSeeder::EMAIL)->sole();
        $managementGroup = ManagementGroup::where('description', DocumentationDemoSeeder::MANAGEMENT_GROUP)->sole();
        $managementGroup->update(['kontosystem_enabled' => true]);
        $group = $managementGroup->userGroup;
        $giro = Account::create(['management_group_id' => $managementGroup->id, 'name' => 'Giro', 'start_date' => '2020-01-01', 'is_default' => true]);
        $savings = Account::create(['management_group_id' => $managementGroup->id, 'name' => 'Rücklage', 'start_date' => '2020-01-01']);
        $transfer = AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $savings->id, 'amount' => 10, 'transfer_date' => '2025-01-02']);
        $balance = AccountBalanceBooking::create(['account_id' => $giro->id, 'booking_date' => '2025-02-01', 'position' => 'end', 'balance' => 100]);
        $contract = MaintenanceContract::create(['management_group_id' => $managementGroup->id, 'name' => 'Heizung', 'type' => 'Wartung', 'provider' => 'Firma', 'start_date' => '2025-01-01']);
        CostCategory::create(['user_group_id' => $group->id, 'name' => 'Eigene Kategorie', 'is_relevant_for_billing' => true]);
        $template = BillingTemplate::create(['user_group_id' => $group->id, 'name' => 'Eigenes', 'content' => 'x']);
        $lease = Lease::whereNull('coupled_to_lease_id')->whereHas('rentalUnit.managementUnit', fn ($q) => $q->where('management_group_id', $managementGroup->id))->firstOrFail();
        $issuer = InvoiceIssuer::where('user_group_id', $group->id)->whereHas('accounts')->firstOrFail();

        $targets = [
            route('management-groups.show', $managementGroup), route('invoices.show', Invoice::firstOrFail()),
            route('leases.show', $lease), route('groups.show', $group), route('groups.administration', $group),
            route('tenants.show', Tenant::where('user_group_id', $group->id)->firstOrFail()), route('invoice-issuers.show', $issuer),
            route('balance-bookings.index', $managementGroup), route('cost-categories.index'), route('profile.edit'),
            route('billing-templates.edit', $template),
        ];
        // Die Rechnungssteller-Seite ist nur Ziel; ihr eigenes Formular kopiert in eine andere Gruppe.
        $forms = [
            ...array_filter($targets, fn (string $url) => $url !== route('invoice-issuers.show', $issuer)),
            route('accounts.create', ['management_group_id' => $managementGroup->id]), route('accounts.edit', $giro),
            route('account-transfers.edit', $transfer), route('billing-intervals.create', ['management_group_id' => $managementGroup->id]),
            route('maintenance-contracts.create', ['management_group_id' => $managementGroup->id]), route('maintenance-contracts.edit', $contract),
            route('lease-intervals.edit', $lease->leaseIntervals()->firstOrFail()),
            route('invoice-issuer-accounts.create', ['invoice_issuer_id' => $issuer->id]), route('invoice-issuer-accounts.edit', $issuer->accounts()->firstOrFail()),
            route('balance-bookings.edit', $balance),
        ];

        $this->actingAs($user);
        $anchors = [];
        foreach ($targets as $url) {
            preg_match_all('/\sid="([a-z0-9-]+)"/', $this->get($url)->assertOk()->getContent(), $found);
            $anchors = [...$anchors, ...$found[1]];
        }
        $named = [];
        foreach ($forms as $url) {
            preg_match_all('/name="'.PageSection::FIELD.'" value="([^"]+)"/', $this->get($url)->assertOk()->getContent(), $found);
            $this->assertNotEmpty($found[1], "Keine Formulare mit Abschnitt auf {$url}.");
            $named = [...$named, ...$found[1]];
        }

        $this->assertSame([], array_values(array_diff(array_unique($named), $anchors)), 'Abschnitte ohne Anker.');
        foreach ([PageSection::INVOICE_COSTS, PageSection::ACCOUNTS, PageSection::NEW_ACCOUNT_TRANSFER, PageSection::ACCOUNT_TRANSFERS,
            PageSection::LEASE_DOCUMENTS, PageSection::PROFILE_PASSWORD, PageSection::TEMPLATE_CHECK, PageSection::TEMPLATE_IMAGES] as $section) {
            $this->assertContains($section, $named);
        }
    }
}
