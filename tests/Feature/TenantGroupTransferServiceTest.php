<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\TenantGroupChangeAllowed;
use App\Services\AttachedDocuments;
use App\Services\GroupOwnership\TenantGroupTransfer;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Randfälle von TenantGroupTransfer, AttachedDocuments::copyAll() und
 * TenantGroupChangeAllowed – unabhängig von Oberfläche und API.
 */
class TenantGroupTransferServiceTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private Group $shared;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
        $this->shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->user->id]);
    }

    private function transfer(): TenantGroupTransfer
    {
        return app(TenantGroupTransfer::class);
    }

    public function test_moving_a_tenant_with_a_lease_is_refused_as_a_safety_net(): void
    {
        $tenant = $this->makeLease($this->user)->tenants()->sole();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(TenantGroupChangeAllowed::message());

        $this->transfer()->move($tenant, $this->shared->id);
    }

    public function test_moving_into_the_own_group_is_harmless_even_with_a_lease(): void
    {
        $tenant = $this->makeLease($this->user)->tenants()->sole();

        $this->assertSame($tenant->user_group_id, $this->transfer()->move($tenant, $tenant->user_group_id)->user_group_id);
    }

    public function test_copying_into_the_own_group_returns_the_tenant_itself_without_documents(): void
    {
        $tenant = $this->makeTenant($this->user);
        $tenant->documents()->create(['file_path' => 'x/a.pdf', 'original_name' => 'a.pdf']);

        $result = $this->transfer()->copy($tenant, $tenant->user_group_id, true);

        $this->assertTrue($result['tenant']->is($tenant));
        $this->assertSame([false, 0], [$result['created'], $result['documents']]);
        $this->assertSame(1, $tenant->documents()->count());
    }

    public function test_a_document_without_file_is_not_copied(): void
    {
        $from = $this->makeTenant($this->user);
        $to = $this->makeTenant($this->user, 'Ziel');
        $from->documents()->create(['file_path' => 'fehlt/a.pdf', 'original_name' => 'a.pdf']);
        FileStorage::disk()->put('da/b.pdf', 'b');
        $from->documents()->create(['file_path' => 'da/b.pdf', 'original_name' => 'b.pdf']);

        $this->assertSame(1, app(AttachedDocuments::class)->copyAll($from, $to));
        $this->assertSame(['b.pdf'], $to->documents()->pluck('original_name')->all());
    }

    public function test_two_documents_with_the_same_name_are_copied_once(): void
    {
        $from = $this->makeTenant($this->user);
        $to = $this->makeTenant($this->user, 'Ziel');
        foreach (['1', '2'] as $suffix) {
            FileStorage::disk()->put("da/{$suffix}.pdf", $suffix);
            $from->documents()->create(['file_path' => "da/{$suffix}.pdf", 'original_name' => 'gleich.pdf']);
        }

        $this->assertSame(1, app(AttachedDocuments::class)->copyAll($from, $to));
    }

    public function test_the_rule_ignores_values_that_are_no_group_id(): void
    {
        $tenant = $this->makeLease($this->user)->tenants()->sole();
        $rule = ['group' => [new TenantGroupChangeAllowed($tenant)]];

        $this->assertTrue(Validator::make(['group' => 'abc'], $rule)->passes());
        $this->assertTrue(Validator::make(['group' => $tenant->user_group_id], $rule)->passes());
        $this->assertFalse(Validator::make(['group' => $this->shared->id], $rule)->passes());
        $this->assertFalse(TenantGroupChangeAllowed::hasLeases(Tenant::create([
            'user_group_id' => $this->shared->id, 'last_name' => 'Ohne', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ])));
    }
}
