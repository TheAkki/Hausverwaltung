<?php

// KI-generiert

namespace Tests\Feature;

use App\Http\Controllers\TenantController;
use App\Http\Requests\CopyTenantRequest;
use App\Http\Requests\MoveTenantRequest;
use App\Models\Group;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\TenantGroupChangeAllowed;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * „Mieter in andere Gruppe kopieren/verschieben“ (Konzept.md "### Mieter") in
 * Weboberfläche und API, dazu das gesperrte Gruppenfeld im Bearbeiten-Formular.
 */
class TenantGroupTransferTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const DOCUMENT = 'ausweis.pdf';

    private User $user;

    private Group $shared;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());

        $this->user = User::factory()->create();
        $this->shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->user->id]);
        $this->shared->users()->attach($this->user->id, ['role' => 'admin']);
        $this->tenant = $this->makeTenant($this->user);
    }

    private function addDocument(Tenant $tenant, string $name = self::DOCUMENT, string $content = 'inhalt'): string
    {
        $path = FileStorage::directory(FileStorage::TENANT_DOCUMENTS).'/'.$tenant->id.'-'.$name;
        FileStorage::disk()->put($path, $content);
        $tenant->documents()->create(['file_path' => $path, 'original_name' => $name]);

        return $path;
    }

    private function giveLease(): void
    {
        $lease = $this->makeLease($this->user);
        $lease->tenants()->attach($this->tenant->id);
    }

    // --- Detailseite -------------------------------------------------------------

    public function test_the_page_offers_moving_and_copying_into_other_writable_groups(): void
    {
        $this->addDocument($this->tenant);

        $this->actingAs($this->user)->get(route('tenants.show', $this->tenant))->assertOk()
            ->assertSee('data-move-form', false)->assertSee('data-copy-form', false)
            ->assertSee(route('tenants.move', $this->tenant))->assertSee(route('tenants.copy', $this->tenant))
            ->assertSee('Gemeinsam')->assertSee('copy_with_documents', false)
            ->assertDontSee('data-move-blocked', false);
    }

    public function test_a_tenant_with_a_lease_shows_why_it_cannot_be_moved(): void
    {
        $this->giveLease();

        $this->actingAs($this->user)->get(route('tenants.show', $this->tenant))->assertOk()
            ->assertSee('data-move-blocked', false)->assertDontSee(route('tenants.move', $this->tenant))
            ->assertSee(route('tenants.copy', $this->tenant))->assertDontSee('copy_with_documents', false);
    }

    public function test_without_another_group_neither_form_is_shown(): void
    {
        $loner = User::factory()->create();

        $this->actingAs($loner)->get(route('tenants.show', $this->makeTenant($loner)))->assertOk()
            ->assertDontSee('data-move-form', false)->assertDontSee('data-copy-form', false);
    }

    // --- Verschieben ---------------------------------------------------------------

    public function test_a_tenant_without_lease_moves_with_its_documents(): void
    {
        $path = $this->addDocument($this->tenant);

        $this->actingAs($this->user)->post(route('tenants.move', $this->tenant), ['user_group_id' => $this->shared->id])
            ->assertRedirect(route('tenants.show', $this->tenant))
            ->assertSessionHas(TenantController::TRANSFER_STATUS, 'Der Mieter wurde in die Gruppe „Gemeinsam“ verschoben.');

        $this->assertSame($this->shared->id, $this->tenant->fresh()->user_group_id);
        $this->assertSame([$path], $this->tenant->documents()->pluck('file_path')->all());
        $this->assertSame(1, Tenant::count());

        $this->actingAs($this->user)->get(route('tenants.show', $this->tenant))->assertSee('data-transfer-status', false);
    }

    public function test_a_tenant_with_a_lease_cannot_be_moved(): void
    {
        $this->giveLease();

        $this->actingAs($this->user)->post(route('tenants.move', $this->tenant), ['user_group_id' => $this->shared->id])
            ->assertSessionHasErrorsIn(MoveTenantRequest::ERROR_BAG, ['user_group_id' => TenantGroupChangeAllowed::message()]);

        $this->assertSame($this->groupOf($this->user)->id, $this->tenant->fresh()->user_group_id);
    }

    public function test_moving_needs_another_writable_group_and_write_access(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($this->user)->post(route('tenants.move', $this->tenant), ['user_group_id' => $this->groupOf($this->user)->id])
            ->assertSessionHasErrorsIn(MoveTenantRequest::ERROR_BAG, ['user_group_id' => 'Der Mieter gehört bereits zu dieser Gruppe.']);
        $this->actingAs($this->user)->post(route('tenants.move', $this->tenant), ['user_group_id' => $this->groupOf($stranger)->id])
            ->assertSessionHasErrorsIn(MoveTenantRequest::ERROR_BAG, ['user_group_id' => 'Wähle eine Gruppe, in der du Mitglied bist.']);
        $this->actingAs($this->user)->post(route('tenants.move', $this->tenant), ['user_group_id' => 'abc'])
            ->assertSessionHasErrorsIn(MoveTenantRequest::ERROR_BAG, 'user_group_id');
        $this->actingAs($stranger)->post(route('tenants.move', $this->tenant), ['user_group_id' => $this->groupOf($stranger)->id])
            ->assertForbidden();

        $this->assertSame($this->groupOf($this->user)->id, $this->tenant->fresh()->user_group_id);
    }

    // --- Kopieren --------------------------------------------------------------------

    public function test_copying_without_documents_leaves_the_original_unchanged(): void
    {
        $this->addDocument($this->tenant);

        $response = $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), [
            'user_group_id' => $this->shared->id, 'with_documents' => '0',
        ]);

        $copy = Tenant::where('user_group_id', $this->shared->id)->sole();
        $response->assertRedirect(route('tenants.show', $copy))
            ->assertSessionHas(TenantController::TRANSFER_STATUS, 'Der Mieter wurde in diese Gruppe kopiert.');
        $this->assertSame([$this->tenant->last_name, $this->tenant->street], [$copy->last_name, $copy->street]);
        $this->assertSame(0, $copy->documents()->count());
        $this->assertSame($this->groupOf($this->user)->id, $this->tenant->fresh()->user_group_id);
        $this->assertSame(1, $this->tenant->documents()->count());
    }

    public function test_copying_with_documents_gives_the_copy_its_own_files(): void
    {
        $original = $this->addDocument($this->tenant);

        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id, 'with_documents' => '1'])
            ->assertSessionHas(TenantController::TRANSFER_STATUS, 'Der Mieter wurde mit seinen Dokumenten in diese Gruppe kopiert.');

        $copied = Tenant::where('user_group_id', $this->shared->id)->sole()->documents()->sole();
        $this->assertSame(self::DOCUMENT, $copied->original_name);
        $this->assertNotSame($original, $copied->file_path);
        $this->assertSame('inhalt', FileStorage::disk()->get($copied->file_path));
        FileStorage::disk()->assertExists($original);
    }

    public function test_copying_again_reuses_the_equal_tenant_and_adds_only_missing_documents(): void
    {
        $this->addDocument($this->tenant);
        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id, 'with_documents' => '1']);
        $this->addDocument($this->tenant, 'vertrag.pdf');

        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id, 'with_documents' => '1'])
            ->assertSessionHas(TenantController::TRANSFER_STATUS, 'Den Mieter gab es in dieser Gruppe schon; fehlende Dokumente wurden ergänzt.');
        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id])
            ->assertSessionHas(TenantController::TRANSFER_STATUS, 'Den Mieter gab es in dieser Gruppe schon.');

        $copy = Tenant::where('user_group_id', $this->shared->id)->sole();
        $this->assertEqualsCanonicalizing([self::DOCUMENT, 'vertrag.pdf'], $copy->documents()->pluck('original_name')->all());
    }

    public function test_a_tenant_with_a_lease_can_still_be_copied(): void
    {
        $this->giveLease();

        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Tenant::where('user_group_id', $this->shared->id)->count());
        $this->assertTrue(Tenant::where('user_group_id', $this->shared->id)->sole()->leases()->doesntExist());
    }

    public function test_copying_rejects_the_own_and_foreign_groups_and_invisible_tenants(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->groupOf($this->user)->id])
            ->assertSessionHasErrorsIn(CopyTenantRequest::ERROR_BAG, ['user_group_id' => 'Der Mieter gehört bereits zu dieser Gruppe.']);
        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->groupOf($stranger)->id])
            ->assertSessionHasErrorsIn(CopyTenantRequest::ERROR_BAG, ['user_group_id' => 'Wähle eine Gruppe, in der du Mitglied bist.']);
        $this->actingAs($this->user)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id, 'with_documents' => 'vielleicht'])
            ->assertSessionHasErrorsIn(CopyTenantRequest::ERROR_BAG, 'with_documents');
        $this->actingAs($stranger)->post(route('tenants.copy', $this->tenant), ['user_group_id' => $this->groupOf($stranger)->id])
            ->assertForbidden();

        $this->assertSame(1, Tenant::count());
    }

    // --- Bearbeiten ----------------------------------------------------------------

    public function test_the_edit_form_locks_the_group_of_a_tenant_with_a_lease(): void
    {
        $this->actingAs($this->user)->get(route('tenants.edit', $this->tenant))->assertOk()
            ->assertSee('data-group-locked="false"', false);

        $this->giveLease();

        $this->actingAs($this->user)->get(route('tenants.edit', $this->tenant))->assertOk()
            ->assertSee('data-group-locked="true"', false)
            ->assertSee('<input type="hidden" name="user_group_id" value="'.$this->tenant->user_group_id.'">', false);
    }

    public function test_updating_keeps_the_group_of_a_tenant_with_a_lease(): void
    {
        $this->giveLease();
        $fields = ['last_name' => 'Neu', 'street' => 'A', 'postal_code' => '1', 'city' => 'B'];

        $this->actingAs($this->user)->put(route('tenants.update', $this->tenant), [...$fields, 'user_group_id' => $this->shared->id])
            ->assertSessionHasErrors(['user_group_id' => TenantGroupChangeAllowed::message()]);
        $this->actingAs($this->user)->put(route('tenants.update', $this->tenant), [...$fields, 'user_group_id' => $this->tenant->user_group_id])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Neu', $this->groupOf($this->user)->id], [$this->tenant->fresh()->last_name, $this->tenant->fresh()->user_group_id]);
    }

    public function test_updating_may_change_the_group_of_a_tenant_without_lease(): void
    {
        $this->actingAs($this->user)->put(route('tenants.update', $this->tenant), [
            'user_group_id' => $this->shared->id, 'last_name' => 'Neu', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->shared->id, $this->tenant->fresh()->user_group_id);
    }

    // --- API -------------------------------------------------------------------------

    public function test_the_api_copies_with_201_and_answers_200_for_an_existing_tenant(): void
    {
        $this->addDocument($this->tenant);
        Sanctum::actingAs($this->user, ['*']);

        $created = $this->postJson(route('api.tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id, 'with_documents' => true])
            ->assertCreated()->assertJsonPath('user_group_id', $this->shared->id)
            ->assertJsonPath('documents.0.original_name', self::DOCUMENT);

        $this->postJson(route('api.tenants.copy', $this->tenant), ['user_group_id' => $this->shared->id])
            ->assertOk()->assertJsonPath('id', $created->json('id'))->assertJsonCount(1, 'documents');
        $this->postJson(route('api.tenants.copy', $this->tenant), [])
            ->assertUnprocessable()->assertJsonValidationErrors('user_group_id');
    }

    public function test_the_api_moves_a_tenant_without_lease_and_refuses_one_with_a_lease(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $withLease = $this->makeLease($this->user)->tenants()->sole();

        $this->postJson(route('api.tenants.move', $this->tenant), ['user_group_id' => $this->shared->id])
            ->assertOk()->assertJsonPath('user_group_id', $this->shared->id)->assertJsonPath('documents', []);
        $this->postJson(route('api.tenants.move', $withLease), ['user_group_id' => $this->shared->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['user_group_id' => TenantGroupChangeAllowed::message()]);

        $this->assertSame($this->groupOf($this->user)->id, $withLease->fresh()->user_group_id);
    }

    public function test_the_api_update_keeps_the_group_of_a_tenant_with_a_lease(): void
    {
        $this->giveLease();
        Sanctum::actingAs($this->user, ['*']);

        $this->putJson(route('api.tenants.update', $this->tenant), [
            'user_group_id' => $this->shared->id, 'last_name' => 'Neu', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ])->assertUnprocessable()->assertJsonValidationErrors(['user_group_id' => TenantGroupChangeAllowed::message()]);
    }
}
