<?php

// KI-generiert

namespace Tests\Feature;

use App\Exceptions\SettlementNotAllowedException;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupService;
use App\Services\FinancialOverviewService;
use App\Services\OpenPaymentFinder;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Schalter "Wird über die Betriebskostenabrechnung verrechnet": nur an einem Mietvertrag
 * erlaubt und dort vorbelegt. Eine solche Rechnung gilt nie als offen, bleibt aber
 * buchbar – in Rechnungsübersicht, API und Backup.
 */
class InvoiceSettledViaBillingTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private Lease $lease;

    private ManagementGroup $managementGroup;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->lease = $this->makeLease($this->user);
        $this->managementGroup = $this->lease->rentalUnit->managementUnit->managementGroup;
        // Kosten an einem Mietvertrag brauchen eine "individuelle" Kategorie.
        $this->managementGroup->costCategories()->syncWithoutDetaching([CostCategory::first()->id => ['allocation_key' => 'individual']]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(object $costable, array $attributes = []): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 100, 'invoice_date' => '2026-01-10',
            'periodicity' => 'once', 'description' => 'Rechnung '.class_basename($costable),
            'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->getKey(), ...$attributes,
        ]);
        $invoice->costs()->create([
            'cost_category_id' => CostCategory::first()->id, 'amount' => 100, 'period_date' => '2026-01-10',
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->getKey(),
        ]);

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    private function webPayload(string $costable, array $extra = []): array
    {
        return [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'invoice_date' => '2026-01-01', 'amount' => 100,
            'periodicity' => 'once', 'costable' => $costable,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => CostCategory::first()->id, ...$extra,
        ];
    }

    // KI-generiert
    public function test_the_switch_defaults_to_on_only_for_lease_invoices(): void
    {
        $this->assertTrue($this->invoice($this->lease)->settled_via_billing);
        $this->assertFalse($this->invoice($this->managementGroup)->settled_via_billing);
        $this->assertFalse($this->invoice($this->lease, ['settled_via_billing' => false])->fresh()->settled_via_billing);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherAssignments(): array
    {
        return ['Verwaltungsgruppe' => ['managementGroup'], 'Verwaltungseinheit' => ['managementUnit'], 'Mieteinheit' => ['rentalUnit']];
    }

    // KI-generiert
    #[DataProvider('otherAssignments')]
    public function test_the_switch_is_rejected_for_any_other_assignment(string $level): void
    {
        $costable = match ($level) {
            'managementGroup' => $this->managementGroup,
            'managementUnit' => $this->lease->rentalUnit->managementUnit,
            'rentalUnit' => $this->lease->rentalUnit,
        };

        try {
            $this->invoice($costable, ['settled_via_billing' => true]);
            $this->fail('Der Schalter hätte abgelehnt werden müssen.');
        } catch (SettlementNotAllowedException $e) {
            $this->assertSame('settled_via_billing', $e->field);
        }

        $invoice = $this->invoice($costable);
        $this->expectException(SettlementNotAllowedException::class);
        $invoice->update(['settled_via_billing' => true]);
    }

    // KI-generiert
    public function test_a_settled_invoice_is_hidden_from_open_lists_but_listed_as_completed(): void
    {
        $settled = $this->invoice($this->lease);
        $paidDirectly = $this->invoice($this->lease, ['settled_via_billing' => false, 'description' => 'Selbst bezahlt']);
        $open = $this->invoice($this->managementGroup);

        $this->actingAs($this->user)->get(route('invoices.index'))
            ->assertOk()->assertSee($open->description)->assertSee('Selbst bezahlt')->assertDontSee($settled->description);
        $this->actingAs($this->user)->get(route('invoices.index', ['show_completed' => 1]))
            ->assertOk()->assertSee($settled->description)->assertSee(__('verrechnet'));

        $this->assertContains($open->id, app(OpenPaymentFinder::class)->costs($this->user)->pluck('invoice_id'));
        $this->assertTrue($settled->isSettled());
        $this->assertFalse($paidDirectly->isSettled());
        $this->assertFalse($open->isSettled());
    }

    // KI-generiert
    public function test_a_settled_invoice_can_still_be_booked(): void
    {
        $invoice = $this->invoice($this->lease);
        $cost = $invoice->costs()->first();

        $this->actingAs($this->user)->put(route('costs.update', $cost), [
            'cost_category_id' => $cost->cost_category_id, 'amount' => 100, 'period_date' => '2026-01-10', 'booking_date' => '2026-01-20',
            'billing_interval_id' => $cost->billing_interval_id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('2026-01-20', $cost->fresh()->booking_date->toDateString());
    }

    // KI-generiert
    public function test_the_bookings_overview_marks_settled_costs_instead_of_open(): void
    {
        $invoice = $this->invoice($this->lease);
        $cost = $invoice->costs()->first();
        $cost->update(['billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id]);

        $rows = app(FinancialOverviewService::class)
            ->bookingsByCategory(collect([$cost->fresh()->load('invoice', 'costCategory')]), $cost->billing_interval_id)['categories'][0]['rows'];

        $this->assertFalse($rows[0]['open']);
        $this->assertTrue($rows[0]['settled_via_billing']);
    }

    // KI-generiert
    public function test_the_web_form_switch_is_stored_and_its_absence_uses_the_default(): void
    {
        $this->actingAs($this->user)->post(route('invoices.store'), $this->webPayload("lease:{$this->lease->id}", ['settled_via_billing' => '0']));
        $this->assertFalse(Invoice::latest('id')->first()->settled_via_billing);

        $this->actingAs($this->user)->post(route('invoices.store'), $this->webPayload("lease:{$this->lease->id}"));
        $this->assertTrue(Invoice::latest('id')->first()->settled_via_billing);

        $invoice = Invoice::latest('id')->first();

        $update = ['invoice_issuer_id' => $invoice->invoice_issuer_id, 'amount' => 100, 'invoice_date' => '2026-01-01'];
        $this->actingAs($this->user)->put(route('invoices.update', $invoice), $update);
        $this->assertTrue($invoice->fresh()->settled_via_billing, 'ohne Feld unverändert');
        $this->actingAs($this->user)->put(route('invoices.update', $invoice), [...$update, 'settled_via_billing' => '0']);
        $this->assertFalse($invoice->fresh()->settled_via_billing);

        $count = Invoice::count();
        $this->actingAs($this->user)
            ->post(route('invoices.store'), $this->webPayload("management_group:{$this->managementGroup->id}", ['settled_via_billing' => '1']))
            ->assertSessionHasErrors('settled_via_billing');
        $this->assertSame($count, Invoice::count());
    }

    // KI-generiert
    public function test_the_create_form_preselects_the_switch_for_a_lease(): void
    {
        $checkbox = '/<input id="settled_via_billing"[^>]*checked/';

        $lease = $this->actingAs($this->user)->get(route('invoices.create', ['lease_id' => $this->lease->id]))->assertOk()->getContent();
        $group = $this->actingAs($this->user)->get(route('invoices.create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression($checkbox, $lease);
        $this->assertDoesNotMatchRegularExpression($checkbox, $group);
        $this->assertMatchesRegularExpression('/<div id="settled_via_billing_row"[^>]*hidden/', $group);
        $this->actingAs($this->user)->get(route('invoices.edit', $this->invoice($this->managementGroup)))
            ->assertOk()->assertDontSee('id="settled_via_billing"', false);
        $this->actingAs($this->user)->get(route('invoices.show', $this->invoice($this->lease)))
            ->assertSee(__('Wird über die Betriebskostenabrechnung verrechnet – gilt nicht als offen.'));
    }

    // KI-generiert
    public function test_the_api_accepts_the_switch_and_keeps_it_when_absent_on_update(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $payload = $this->webPayload("lease:{$this->lease->id}");

        $default = $this->postJson(route('api.invoices.store'), $payload)->assertCreated()->json();
        $explicit = $this->postJson(route('api.invoices.store'), [...$payload, 'settled_via_billing' => false])->assertCreated()->json();
        $this->assertTrue($default['settled_via_billing']);
        $this->assertFalse($explicit['settled_via_billing']);
        $this->postJson(route('api.invoices.store'), [...$payload, 'settled_via_billing' => 'vielleicht'])
            ->assertUnprocessable()->assertJsonValidationErrors('settled_via_billing');
        $this->postJson(route('api.invoices.store'), [...$this->webPayload("management_group:{$this->managementGroup->id}"), 'settled_via_billing' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('settled_via_billing');

        $update = ['invoice_issuer_id' => $default['invoice_issuer_id'], 'amount' => 100, 'invoice_date' => '2026-01-01'];
        $this->putJson(route('api.invoices.update', $default['id']), $update)->assertOk()->assertJsonPath('settled_via_billing', true);
        $this->putJson(route('api.invoices.update', $default['id']), [...$update, 'settled_via_billing' => false])->assertOk()->assertJsonPath('settled_via_billing', false);

        // Beide sind jetzt nicht verrechnet und noch ungebucht, also offen.
        $listed = collect($this->getJson(route('api.invoices.index'))->json('data'))->pluck('id');
        $this->assertContains($default['id'], $listed);
        $this->assertContains($explicit['id'], $listed);
    }

    // KI-generiert
    public function test_the_api_list_hides_settled_invoices_unless_completed_are_requested(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $settled = $this->invoice($this->lease);
        $open = $this->invoice($this->managementGroup);

        $ids = fn (array $query) => collect($this->getJson(route('api.invoices.index', $query))->json('data'))->pluck('id')->all();

        $this->assertSame([$open->id], $ids([]));
        $this->assertEqualsCanonicalizing([$open->id, $settled->id], $ids(['show_completed' => 1]));
        $openBookings = collect($this->getJson(route('api.open-bookings.index'))->assertOk()->json('costs'))->pluck('invoice_id')->all();
        $this->assertSame([$open->id], $openBookings);
    }

    // KI-generiert
    public function test_the_switch_survives_a_backup_and_old_backups_get_the_default(): void
    {
        $this->invoice($this->lease, ['settled_via_billing' => false, 'description' => 'Selbst bezahlt']);
        $this->invoice($this->lease, ['description' => 'Verrechnet']);

        $path = app(BackupService::class)->export($this->user);
        app(BackupService::class)->import($this->user, $path);
        unlink($path);

        $this->assertSame([false, false], Invoice::where('description', 'Selbst bezahlt')->pluck('settled_via_billing')->all());
        $this->assertSame([true, true], Invoice::where('description', 'Verrechnet')->pluck('settled_via_billing')->all());
    }

    // KI-generiert
    public function test_a_crafted_backup_with_the_switch_on_a_group_invoice_is_rejected(): void
    {
        $this->invoice($this->managementGroup, ['description' => 'VG-Rechnung']);
        $path = app(BackupService::class)->export($this->user);
        $zip = new \ZipArchive;
        $zip->open($path);
        $json = str_replace('"settled_via_billing": false', '"settled_via_billing": true', (string) $zip->getFromName('backup.json'));
        $zip->addFromString('backup.json', $json);
        $zip->close();
        $invoices = Invoice::count();

        try {
            app(BackupService::class)->import($this->user, $path);
            $this->fail('Der Import hätte abgelehnt werden müssen.');
        } catch (SettlementNotAllowedException) {
            $this->assertSame($invoices, Invoice::count(), 'nichts importiert');
        } finally {
            unlink($path);
        }
    }
}
