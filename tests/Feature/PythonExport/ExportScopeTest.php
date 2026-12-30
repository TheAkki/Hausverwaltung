<?php

// KI-generiert

namespace Tests\Feature\PythonExport;

use App\Enums\GroupRole;
use App\Models\Group;
use App\Models\User;
use App\Services\PythonExport\ExportScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ExportScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Group $adminGroup;

    private Group $memberGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $owner = User::factory()->create();
        $this->memberGroup = $this->sharedGroup($owner, 'Mitglied', GroupRole::Viewer);
        $this->adminGroup = $this->sharedGroup($owner, 'Verwaltung', GroupRole::Admin);
        $this->sharedGroup($owner, 'Fremd', null);
    }

    private function sharedGroup(User $owner, string $name, ?GroupRole $role): Group
    {
        $group = Group::create(['name' => $name, 'owner_id' => $owner->id]);

        if ($role !== null) {
            $group->users()->attach($this->user->id, ['role' => $role->value]);
        }

        return $group;
    }

    /**
     * @return list<int>
     */
    private function ids(string $scope): array
    {
        return ExportScope::groupsOf($this->user, $scope)->pluck('id')->all();
    }

    public function test_all_takes_the_personal_group_first_and_every_membership(): void
    {
        $personal = $this->user->personalGroup()->id;

        $this->assertSame([$personal, $this->memberGroup->id, $this->adminGroup->id], $this->ids(ExportScope::ALL));
    }

    public function test_admin_takes_only_groups_the_user_administers(): void
    {
        $this->assertSame([$this->user->personalGroup()->id, $this->adminGroup->id], $this->ids(ExportScope::ADMIN));
    }

    public function test_personal_takes_only_the_personal_group(): void
    {
        $this->assertSame([$this->user->personalGroup()->id], $this->ids(ExportScope::PERSONAL));
    }

    public function test_an_unknown_scope_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('all, admin, personal');

        ExportScope::groupsOf($this->user, 'alles');
    }
}
