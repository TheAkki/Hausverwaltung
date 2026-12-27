<?php

// KI-generiert

namespace Tests\Feature\Viewer;

use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ViewerFixtures;
use Tests\TestCase;

/**
 * Sicherheitsnetz für die Rolle "viewer" (Konzept.md "### Benutzergruppen"): Ein Viewer
 * darf in seiner Gruppe nichts ändern – weder in der Weboberfläche noch über die API,
 * auch nicht mit einem Token, der alle Berechtigungen hat. Geprüft wird JEDE
 * schreibende Route: Kommt eine neue hinzu, deckt dieser Test sie automatisch ab.
 */
class ViewerWriteRoutesTest extends TestCase
{
    use RefreshDatabase;
    use ViewerFixtures;

    /**
     * Schreibende Routen, die nichts mit den Daten einer Benutzergruppe zu tun haben
     * (eigenes Konto, Anmeldung, Themes, Benutzerverwaltung, Backup-Export per POST, der
     * nur liest) oder bewusst nur in eine
     * eigene, schreibbare Gruppe schreiben (Kopieren/Duplizieren – eigene Tests unten).
     */
    private const UNRELATED_ROUTES = [
        'login', 'logout', 'register', 'forgot-password', 'reset-password', 'confirm-password',
        'email/verification-notification', 'password', 'profile', 'profile/theme', 'profile/api-tokens',
        'profile/api-tokens/{tokenId}', 'themes', 'themes/{theme}', 'users', 'users/{user}', 'groups',
        'backup/import', 'backup/export', 'backup/export-full', 'billing-templates/{billingTemplate}/duplicate', 'invoice-issuers/{invoiceIssuer}/copy',
        'tenants/{tenant}/copy',
        'api/login', 'api/logout', 'api/tokens', 'api/tokens/{tokenId}', 'api/users', 'api/users/{user}',
        'api/users/{user}/tokens', 'api/users/{user}/tokens/{tokenId}', 'api/groups', 'api/backup',
        'api/invoice-issuers/{invoiceIssuer}/copy', 'api/tenants/{tenant}/copy',
        // Backup-Läufe gehören dem Konto; der Import selbst überspringt Viewer-Gruppen und
        // ersetzt nur eigene (tests/Feature/Backup).
        'backup/exports', 'backup/exports/{backupRun}', 'backup/uploads', 'backup/uploads/{backupRun}',
        'backup/uploads/{backupRun}/chunks/{index}', 'backup/uploads/{backupRun}/complete',
        'api/backup/exports', 'api/backup/exports/{backupRun}', 'api/backup/uploads', 'api/backup/uploads/{backupRun}',
        'api/backup/uploads/{backupRun}/chunks/{index}', 'api/backup/uploads/{backupRun}/complete',
    ];

    /**
     * Anlegen, das schon die Validierung ablehnt, weil ein Verweis auf nicht schreibbare
     * Daten zeigt (Mieter einer Viewer-Gruppe) – Route => Feld mit dem Fehler.
     */
    private const REJECTED_BY_VALIDATION = [
        'leases' => 'tenant_ids.0', 'api/leases' => 'tenant_ids.0',
        'cost-categories' => 'user_group_id', 'api/cost-categories' => 'user_group_id',
        'billing-templates' => 'user_group_id', 'api/billing-templates' => 'user_group_id',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createViewerFixtures();
    }

    public function test_every_write_route_on_a_record_of_the_viewer_group_is_forbidden_and_changes_nothing(): void
    {
        $checked = 0;

        foreach ($this->writeRoutes() as $route) {
            if ($route->parameterNames() === []) {
                continue; // Anlegen ohne Datensatz in der URL: siehe Test mit Nutzdaten unten.
            }

            $before = $this->databaseFingerprint();
            $response = $this->callAsViewer($route, $this->uriFor($route), []);

            $this->assertContains($response->status(), [403, 404], $this->label($route).' antwortet mit '.$response->status());
            $this->assertSame($before, $this->databaseFingerprint(), $this->label($route).' hat Daten geändert.');
            $checked++;
        }

        $this->assertGreaterThan(100, $checked, 'Es wurden zu wenige Routen geprüft – stimmt die Routenliste?');
    }

    public function test_creating_records_inside_the_viewer_group_is_forbidden_even_with_valid_input(): void
    {
        $payloads = $this->createPayloads();
        $routes = collect($this->writeRoutes())->filter(fn (Route $route) => $route->parameterNames() === []);

        foreach ($routes as $route) {
            $this->assertArrayHasKey($route->uri(), $payloads, 'Für '.$this->label($route).' fehlen Testdaten.');

            $before = $this->databaseFingerprint();
            $response = $this->callAsViewer($route, '/'.$route->uri(), $payloads[$route->uri()]);

            if (isset(self::REJECTED_BY_VALIDATION[$route->uri()])) {
                $field = self::REJECTED_BY_VALIDATION[$route->uri()];
                str_starts_with($route->uri(), 'api/') ? $response->assertJsonValidationErrors($field) : $response->assertSessionHasErrors($field);
            } else {
                $this->assertSame(403, $response->status(), $this->label($route).' antwortet mit '.$response->status().': '.mb_substr($response->getContent(), 0, 300));
            }
            $this->assertSame($before, $this->databaseFingerprint(), $this->label($route).' hat Daten geändert.');
        }
    }

    public function test_the_api_refuses_writes_even_for_a_token_with_the_write_permission(): void
    {
        Sanctum::actingAs($this->viewer, ['read', 'write', 'export']);

        $this->putJson(route('api.tenants.update', $this->records['tenant']), ['last_name' => 'Geändert'])->assertForbidden();
        $this->deleteJson(route('api.invoices.destroy', $this->records['invoice']))->assertForbidden();

        $this->assertSame('Beispiel', $this->records['tenant']->fresh()->last_name);
        $this->assertNotNull(Invoice::find($this->records['invoice']->id));
    }

    public function test_the_owner_still_may_write_the_same_records(): void
    {
        Sanctum::actingAs($this->owner, ['*']);

        $this->putJson(route('api.tenants.update', $this->records['tenant']), [
            'user_group_id' => $this->sharedGroup->id, 'last_name' => 'Geändert', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ])->assertOk();

        $this->assertSame('Geändert', $this->records['tenant']->fresh()->last_name);
    }

    /**
     * @return list<Route>
     */
    private function writeRoutes(): array
    {
        return collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route) => array_diff($route->methods(), ['GET', 'HEAD']) !== [])
            ->filter(fn (Route $route) => str_starts_with($route->getActionName(), 'App\\'))
            ->reject(fn (Route $route) => in_array($route->uri(), self::UNRELATED_ROUTES, true))
            ->values()
            ->all();
    }

    private function uriFor(Route $route): string
    {
        return '/'.preg_replace_callback('/\{(\w+)\??\}/', function (array $match) use ($route) {
            $this->assertArrayHasKey($match[1], $this->records, 'Kein Testdatensatz für {'.$match[1].'} in '.$this->label($route));

            return (string) $this->records[$match[1]]->getKey();
        }, $route->uri());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function callAsViewer(Route $route, string $uri, array $data): TestResponse
    {
        $method = array_values(array_diff($route->methods(), ['GET', 'HEAD']))[0];
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        if (str_starts_with($route->uri(), 'api/')) {
            Sanctum::actingAs($this->viewer, ['*']);

            return $this->json($method, $uri, $data);
        }

        return $this->actingAs($this->viewer)->call($method, $uri, $data);
    }

    private function label(Route $route): string
    {
        return implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
    }

    /**
     * Gültige Eingaben für jedes Anlegen ohne Datensatz in der URL – alle zielen auf die
     * Gruppe, in der der Testbenutzer nur Viewer ist.
     *
     * @return array<string, array<string, mixed>>
     */
    private function createPayloads(): array
    {
        $r = $this->records;
        $start = $r['billingInterval']->start_date->toDateString();
        $contact = ['street' => 'A', 'postal_code' => '1', 'city' => 'B'];
        $groupTarget = ['user_group_id' => $this->sharedGroup->id];
        $invoice = [
            'invoice_issuer_id' => $r['invoiceIssuer']->id, 'invoice_date' => $start, 'periodicity' => 'once', 'amount' => 10,
            'costable' => 'management_group:'.$r['managementGroup']->id, 'billing_interval_id' => $r['billingInterval']->id,
            'cost_category_id' => $r['costCategory']->id,
        ];
        $series = [
            'invoice_issuer_id' => $r['invoiceIssuer']->id, 'costable' => 'management_group:'.$r['managementGroup']->id,
            'periodicity' => 'yearly', 'recurrence_start' => $start,
            'allocations' => [['cost_category_id' => $r['costCategory']->id, 'amount' => 5]],
        ];
        $cost = [
            'invoice_id' => $r['invoice']->id, 'costable_type' => 'management_group', 'costable_id' => $r['managementGroup']->id,
            'billing_interval_id' => $r['billingInterval']->id, 'cost_category_id' => $r['costCategory']->id, 'amount' => 1,
        ];
        $claim = ['lease_id' => $r['lease']->id, 'billing_interval_id' => $r['billingInterval']->id, 'date' => $start, 'amount' => 5];
        // KI-generiert
        $specialAdvance = ['lease_id' => $r['lease']->id, 'billing_interval_id' => $r['billingInterval']->id, 'date' => $start, 'amount' => 5];
        $lease = [
            'rental_unit_id' => $r['vacantUnit']->id, 'start_date' => $start, 'rent_adjustment_type' => 'fixed', 'cold_rent' => 300,
            'tenant_ids' => [$r['tenant']->id], 'assignment_mode' => 'tenants',
        ];
        $leaseInterval = [
            'lease_id' => $r['lease']->id, 'start_date' => $r['billingInterval']->start_date->copy()->addMonths(2)->toDateString(),
            'rent_amount' => 500, 'occupant_count' => 1, 'utility_advance_payment' => 50,
        ];
        $billingInterval = [
            'management_group_id' => $r['managementGroup']->id,
            'start_date' => $r['billingInterval']->end_date->copy()->addDay()->toDateString(),
        ];
        $account = ['management_group_id' => $r['managementGroup']->id, 'name' => 'Neu', 'start_date' => $start];
        $transfer = [
            'management_group_id' => $r['managementGroup']->id, 'from_account_id' => $r['account']->id,
            'to_account_id' => $r['secondAccount']->id, 'amount' => 1, 'transfer_date' => $start,
        ];
        $maintenance = ['management_group_id' => $r['managementGroup']->id, 'name' => 'Neu', 'type' => 'T', 'provider' => 'P', 'start_date' => $start];
        // KI-generiert
        $fixedAsset = [
            'management_group_id' => $r['managementGroup']->id, 'type' => 'movable', 'description' => 'Neu',
            'acquisition_date' => $start, 'acquisition_cost' => 100, 'useful_life_years' => 5,
        ];
        $unit = ['management_group_id' => $r['managementGroup']->id, ...$contact];
        $rentalUnit = ['management_unit_id' => $r['managementUnit']->id, 'type' => 'Garage', 'is_relevant_for_billing' => false];
        $managementGroup = [...$groupTarget, 'description' => 'Neu'];
        $tenant = [...$groupTarget, 'last_name' => 'Neu', ...$contact];
        $issuer = [...$groupTarget, 'name' => 'Neu', ...$contact];
        $issuerAccount = ['invoice_issuer_id' => $r['invoiceIssuer']->id, 'customer_number' => 'K-2'];
        $category = [...$groupTarget, 'name' => 'Neue Kategorie'];
        $template = [...$groupTarget, 'name' => 'Neue Vorlage', 'content' => '<p>x</p>'];

        return [
            'management-groups' => $managementGroup, 'api/management-groups' => $managementGroup,
            'management-units' => $unit, 'api/management-units' => $unit,
            'rental-units' => $rentalUnit, 'api/rental-units' => $rentalUnit,
            'tenants' => $tenant, 'api/tenants' => $tenant,
            'leases' => $lease, 'api/leases' => $lease,
            'lease-intervals' => $leaseInterval, 'api/lease-intervals' => $leaseInterval,
            'billing-intervals' => $billingInterval, 'api/billing-intervals' => $billingInterval,
            'settlement-claims' => $claim, 'api/settlement-claims' => $claim,
            'special-advance-payments' => $specialAdvance, 'api/special-advance-payments' => $specialAdvance,
            'invoice-issuers' => $issuer, 'api/invoice-issuers' => $issuer,
            'invoice-issuer-accounts' => $issuerAccount, 'api/invoice-issuer-accounts' => $issuerAccount,
            'invoices' => $invoice, 'api/invoices' => $invoice,
            'invoice-series' => $series, 'api/invoice-series' => $series,
            'costs' => $cost, 'api/costs' => $cost,
            'accounts' => $account, 'api/accounts' => $account,
            'account-transfers' => $transfer, 'api/account-transfers' => $transfer,
            'maintenance-contracts' => $maintenance, 'api/maintenance-contracts' => $maintenance,
            'fixed-assets' => $fixedAsset, 'api/fixed-assets' => $fixedAsset,
            'cost-categories' => $category, 'api/cost-categories' => $category,
            'billing-templates' => $template, 'api/billing-templates' => $template,
        ];
    }
}
