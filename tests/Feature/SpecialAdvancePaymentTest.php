<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingInterval;
use App\Models\Lease;
use App\Models\SpecialAdvancePayment;
use App\Models\User;
use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\AccountLedger;
use App\Services\Accounts\AccountLedgerLabels;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\TestCase;

/**
 * Sondervorauszahlungen (Konzept.md "#### Sondervorauszahlung") in Weboberfläche und
 * REST-API: anlegen, bearbeiten, buchen, löschen, Beleg, Berechtigungen, Kontensystem.
 */
class SpecialAdvancePaymentTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private Lease $lease;

    private BillingInterval $interval;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->makeKontosystem();
        $this->lease = $this->makeLease();
        $this->interval = $this->managementGroup->billingIntervals()->first();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'lease_id' => $this->lease->id,
            'billing_interval_id' => $this->interval->id,
            'date' => '2026-06-15',
            'amount' => '150,00',
            'booking_date' => '2026-06-16',
            'notes' => 'Heizöl',
            ...$overrides,
        ];
    }

    private function payment(array $overrides = []): SpecialAdvancePayment
    {
        return SpecialAdvancePayment::create([
            'lease_id' => $this->lease->id,
            'billing_interval_id' => $this->interval->id,
            'date' => '2026-06-15',
            'amount' => 150,
            ...$overrides,
        ]);
    }

    // --- Weboberfläche -------------------------------------------------

    // KI-generiert
    public function test_the_create_form_renders_for_the_owner_and_is_forbidden_for_an_outsider(): void
    {
        $this->actingAs($this->owner)->get(route('special-advance-payments.create', ['lease_id' => $this->lease->id]))
            ->assertOk()->assertSee('Neue Sondervorauszahlung');

        $this->actingAs(User::factory()->create())->get(route('special-advance-payments.create', ['lease_id' => $this->lease->id]))
            ->assertForbidden();
    }

    // KI-generiert
    public function test_the_create_form_without_a_lease_is_not_found(): void
    {
        $this->actingAs($this->owner)->get(route('special-advance-payments.create'))->assertNotFound();
    }

    // KI-generiert: Ohne Konto bekommt sie das Defaultkonto (BooksOnAccount).
    public function test_storing_creates_the_payment_on_the_default_account(): void
    {
        $giro = $this->makeAccount('Giro');

        $this->actingAs($this->owner)->post(route('special-advance-payments.store'), $this->input())
            ->assertRedirect(route('leases.show', $this->lease).'#sondervorauszahlungen');

        $payment = SpecialAdvancePayment::sole();
        $this->assertSame(150.0, (float) $payment->amount);
        $this->assertSame('2026-06-16', $payment->booking_date->toDateString());
        $this->assertSame($giro->id, $payment->account_id);
        $this->assertSame('Heizöl', $payment->notes);
    }

    // KI-generiert
    public function test_storing_with_a_receipt_keeps_the_file_protected(): void
    {
        $this->makeAccount('Giro');

        $this->actingAs($this->owner)->post(route('special-advance-payments.store'), [
            ...$this->input(), 'file' => UploadedFile::fake()->create('beleg.pdf', 10, 'application/pdf'),
        ])->assertRedirect();

        $payment = SpecialAdvancePayment::sole();
        $this->assertSame('beleg.pdf', $payment->file_original_name);
        FileStorage::disk()->assertExists($payment->file_path);

        $this->actingAs($this->owner)->get(route('files.special-advance-payment', $payment))->assertOk();
        $this->actingAs(User::factory()->create())->get(route('files.special-advance-payment', $payment))->assertForbidden();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'negativer Betrag' => [['amount' => '-5'], 'amount'],
            'Betrag null' => [['amount' => '0'], 'amount'],
            'zu großer Betrag' => [['amount' => '100000000'], 'amount'],
            'Betrag fehlt' => [['amount' => ''], 'amount'],
            'kein Datum' => [['date' => 'kein Datum'], 'date'],
            'Buchungsdatum ungültig' => [['booking_date' => 'morgen'], 'booking_date'],
            'Intervall fehlt' => [['billing_interval_id' => null], 'billing_interval_id'],
        ];
    }

    /**
     * KI-generiert
     *
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected(array $overrides, string $field): void
    {
        $this->makeAccount('Giro');

        $this->actingAs($this->owner)->post(route('special-advance-payments.store'), $this->input($overrides))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, SpecialAdvancePayment::count());
    }

    // KI-generiert: Ein Intervall einer fremden Verwaltungsgruppe ist nicht wählbar.
    public function test_a_billing_interval_of_another_management_group_is_rejected(): void
    {
        $this->makeAccount('Giro');
        $foreignInterval = $this->foreignManagementGroup()->billingIntervals()->first();

        $this->actingAs($this->owner)->post(route('special-advance-payments.store'), $this->input(['billing_interval_id' => $foreignInterval->id]))
            ->assertSessionHasErrors('billing_interval_id');
    }

    // KI-generiert
    public function test_an_account_of_another_management_group_is_rejected(): void
    {
        $this->makeAccount('Giro');
        $foreignAccount = $this->makeAccount('Fremd', managementGroup: $this->foreignManagementGroup());

        $this->actingAs($this->owner)->post(route('special-advance-payments.store'), $this->input(['account_id' => $foreignAccount->id]))
            ->assertSessionHasErrors('account_id');

        $this->assertSame(0, SpecialAdvancePayment::count());
    }

    // KI-generiert
    public function test_an_outsider_cannot_store_update_or_delete(): void
    {
        $this->makeAccount('Giro');
        $payment = $this->payment();
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->post(route('special-advance-payments.store'), $this->input())->assertForbidden();
        $this->actingAs($outsider)->get(route('special-advance-payments.edit', $payment))->assertForbidden();
        $this->actingAs($outsider)->put(route('special-advance-payments.update', $payment), $this->input(['amount' => '1']))->assertForbidden();
        $this->actingAs($outsider)->delete(route('special-advance-payments.destroy', $payment))->assertForbidden();

        $this->assertSame(150.0, (float) $payment->fresh()->amount);
    }

    // KI-generiert: Ohne Konto beim Ändern bleibt das bisherige.
    public function test_updating_keeps_the_account_and_changes_the_values(): void
    {
        $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $payment = $this->payment(['account_id' => $reserve->id]);

        $this->actingAs($this->owner)->get(route('special-advance-payments.edit', $payment))->assertOk()->assertSee('Sondervorauszahlung bearbeiten');
        $this->actingAs($this->owner)->put(route('special-advance-payments.update', $payment), $this->input(['amount' => '200']))
            ->assertRedirect();

        $payment->refresh();
        $this->assertSame(200.0, (float) $payment->amount);
        $this->assertSame($reserve->id, $payment->account_id);
    }

    // KI-generiert: "Offen – Buchen" auf der Mietvertragsseite schickt keine Notiz – sie bleibt.
    public function test_booking_from_the_lease_page_keeps_the_notes(): void
    {
        $this->makeAccount('Giro');
        $payment = $this->payment(['notes' => 'Heizöl']);

        $this->actingAs($this->owner)->put(route('special-advance-payments.update', $payment), [
            'billing_interval_id' => $this->interval->id, 'date' => '2026-06-15', 'amount' => '150', 'booking_date' => '2026-06-20',
        ])->assertRedirect();

        $payment->refresh();
        $this->assertSame('2026-06-20', $payment->booking_date->toDateString());
        $this->assertSame('Heizöl', $payment->notes);
    }

    // KI-generiert
    public function test_deleting_removes_the_payment_and_its_receipt(): void
    {
        $this->makeAccount('Giro');
        FileStorage::disk()->put('special-advance-payments/beleg.pdf', '%PDF');
        $payment = $this->payment(['file_path' => 'special-advance-payments/beleg.pdf', 'file_original_name' => 'beleg.pdf']);

        $this->actingAs($this->owner)->delete(route('special-advance-payments.destroy', $payment))->assertRedirect();

        $this->assertNull(SpecialAdvancePayment::find($payment->id));
        FileStorage::disk()->assertMissing('special-advance-payments/beleg.pdf');
    }

    // KI-generiert
    public function test_the_lease_page_lists_the_payments_with_their_status(): void
    {
        $this->makeAccount('Giro');
        $this->payment(['notes' => 'Gebuchte Zahlung', 'booking_date' => '2026-06-16']);
        $this->payment(['date' => '2026-07-01', 'notes' => 'Offene Zahlung']);

        $this->actingAs($this->owner)->get(route('leases.show', $this->lease))
            ->assertOk()
            ->assertSee('Sondervorauszahlungen')
            ->assertSee('Gebuchte Zahlung')
            ->assertSee('Offene Zahlung')
            ->assertSee('Offen – Buchen');
    }

    // KI-generiert
    public function test_the_breadcrumb_shows_the_payment_under_its_lease(): void
    {
        $payment = $this->payment();

        $this->actingAs($this->owner)->get(route('special-advance-payments.edit', $payment))
            ->assertOk()->assertSee('Sondervorauszahlung 15.06.2026');
    }

    // --- Kontensystem ----------------------------------------------------

    // KI-generiert: Eine gebuchte Sondervorauszahlung ist ein Eingang, eine offene zählt nicht.
    public function test_booked_payments_count_as_income_on_their_account(): void
    {
        $giro = $this->makeAccount('Giro', 100.0);
        $this->payment(['booking_date' => '2026-06-16']);
        $this->payment(['date' => '2026-07-01', 'amount' => 999]);

        $entries = (new AccountLedger)->forAccounts(collect([$giro->fresh()]))[$giro->id]['entries'];

        $this->assertSame(
            [[AccountLedger::TYPE_INITIAL, 100.0, 100.0], [AccountLedger::TYPE_SPECIAL_ADVANCE, 150.0, 250.0]],
            array_map(fn (array $e) => [$e['type'], $e['amount'], $e['balance']], $entries),
        );

        $labels = app(AccountLedgerLabels::class)->for($entries, $giro);
        $label = collect($labels)->first(fn (array $l) => str_starts_with($l['label'], 'Sondervorauszahlung'));
        $this->assertSame('Sondervorauszahlung Erika Muster', $label['label']);
        $this->assertStringContainsString('/special-advance-payments/', $label['url']);
        $this->assertSame('2026-06-16', AccountBookingRules::earliestBookingDate($giro->id));
    }

    // KI-generiert: Vor dem Startdatum des Defaultkontos bleibt sie ohne Konto (z. B. älteres Backup).
    public function test_a_payment_booked_before_the_default_accounts_start_stays_without_account(): void
    {
        $this->makeAccount('Giro', start: '2026-06-01');

        $this->assertNull($this->payment(['booking_date' => '2026-05-01'])->account_id);
        $this->assertNotNull($this->payment(['date' => '2026-07-01', 'booking_date' => '2026-07-02'])->account_id);
    }

    // KI-generiert
    public function test_a_booking_before_the_account_start_is_rejected(): void
    {
        $giro = $this->makeAccount('Giro', start: '2026-06-01');

        $this->actingAs($this->owner)->post(route('special-advance-payments.store'), $this->input([
            'account_id' => $giro->id, 'booking_date' => '2026-05-01',
        ]))->assertSessionHasErrors('booking_date');
    }

    // --- REST-API --------------------------------------------------------

    // KI-generiert
    public function test_the_api_creates_updates_and_deletes_a_payment(): void
    {
        $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        Sanctum::actingAs($this->owner, ['*']);

        $created = $this->postJson(route('api.special-advance-payments.store'), [...$this->input(['amount' => 150]), 'account_id' => $reserve->id])
            ->assertCreated()->json();
        $this->assertSame($reserve->id, $created['account_id']);

        $this->getJson(route('api.leases.show', $this->lease))->assertOk()
            ->assertJsonPath('special_advance_payments.0.id', $created['id']);

        $this->putJson(route('api.special-advance-payments.update', $created['id']), $this->input(['amount' => 180]))
            ->assertOk()->assertJsonPath('account_id', $reserve->id);
        $this->assertSame(180.0, (float) SpecialAdvancePayment::find($created['id'])->amount);

        $this->deleteJson(route('api.special-advance-payments.destroy', $created['id']))->assertNoContent();
        $this->assertSame(0, SpecialAdvancePayment::count());
    }

    // KI-generiert
    public function test_the_api_validates_the_lease_and_the_amount(): void
    {
        $this->makeAccount('Giro');
        Sanctum::actingAs($this->owner, ['*']);

        $this->postJson(route('api.special-advance-payments.store'), $this->input(['lease_id' => null]))->assertJsonValidationErrors('lease_id');
        $this->postJson(route('api.special-advance-payments.store'), $this->input(['lease_id' => 'abc']))->assertJsonValidationErrors('lease_id');
        $this->postJson(route('api.special-advance-payments.store'), $this->input(['lease_id' => 999999]))->assertNotFound();
        $this->postJson(route('api.special-advance-payments.store'), $this->input(['amount' => -1]))->assertJsonValidationErrors('amount');
    }

    // KI-generiert
    public function test_the_api_forbids_an_outsider(): void
    {
        $payment = $this->payment();
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson(route('api.special-advance-payments.store'), $this->input(['amount' => 1]))->assertForbidden();
        $this->putJson(route('api.special-advance-payments.update', $payment), $this->input(['amount' => 1]))->assertForbidden();
        $this->deleteJson(route('api.special-advance-payments.destroy', $payment))->assertForbidden();
        $this->getJson(route('api.special-advance-payments.file.show', $payment))->assertForbidden();
    }

    // KI-generiert
    public function test_the_api_uploads_downloads_and_removes_the_receipt(): void
    {
        $payment = $this->payment();
        Sanctum::actingAs($this->owner, ['*']);

        $this->post(route('api.special-advance-payments.file.store', $payment), [
            'file' => UploadedFile::fake()->create('beleg.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('file_original_name', 'beleg.pdf');

        $this->get(route('api.special-advance-payments.file.show', $payment))->assertOk();

        $this->deleteJson(route('api.special-advance-payments.file.destroy', $payment))->assertOk()->assertJsonPath('file_path', null);
    }

    // KI-generiert: Ein Abrechnungsintervall mit Sondervorauszahlungen lässt sich nicht löschen.
    public function test_an_interval_in_use_by_a_payment_cannot_be_deleted(): void
    {
        $this->payment();
        Sanctum::actingAs($this->owner, ['*']);

        $this->deleteJson(route('api.billing-intervals.destroy', $this->interval))->assertJsonValidationErrors('billing_interval');
        $this->assertNotNull($this->interval->fresh());
    }
}
