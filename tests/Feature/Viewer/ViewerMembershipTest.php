<?php

// KI-generiert

namespace Tests\Feature\Viewer;

use App\Enums\GroupRole;
use App\Models\Group;
use App\Models\ManagementGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rollen in der Mitgliederverwaltung (Konzept.md "### Benutzergruppen"): Admins vergeben
 * "admin", "user" oder "viewer" – beim Hinzufügen oder danach, in Web und API. Der
 * Besitzer bleibt schreibberechtigt. Dazu die Rechte-Methoden am Benutzer und der
 * Scope ManagementGroup::writableBy().
 */
class ViewerMembershipTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->group = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->owner->id]);
        $this->group->users()->attach($this->owner->id, ['role' => GroupRole::Admin->value]);
    }

    private function roleOf(User $user): ?string
    {
        return $this->group->users()->whereKey($user->id)->first()?->pivot->role;
    }

    private function member(GroupRole $role): User
    {
        $user = User::factory()->create();
        $this->group->users()->attach($user->id, ['role' => $role->value]);

        return $user;
    }

    public function test_a_member_can_be_added_as_viewer_in_the_web(): void
    {
        $reader = User::factory()->create(['email' => 'leser@example.com']);

        $this->actingAs($this->owner)->post(route('groups.members.store', $this->group), ['email' => 'leser@example.com', 'role' => 'viewer'])
            ->assertRedirect(route('groups.show', $this->group));

        $this->assertSame('viewer', $this->roleOf($reader));
    }

    public function test_without_role_a_new_member_becomes_user(): void
    {
        $member = User::factory()->create(['email' => 'mitglied@example.com']);

        $this->actingAs($this->owner)->post(route('groups.members.store', $this->group), ['email' => 'mitglied@example.com']);

        $this->assertSame('user', $this->roleOf($member));
    }

    public function test_adding_an_existing_member_keeps_the_role(): void
    {
        $reader = $this->member(GroupRole::Viewer);

        $this->actingAs($this->owner)->post(route('groups.members.store', $this->group), ['email' => $reader->email, 'role' => 'admin']);

        $this->assertSame('viewer', $this->roleOf($reader));
    }

    public function test_an_unknown_role_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'x@example.com']);

        $this->actingAs($this->owner)->post(route('groups.members.store', $this->group), ['email' => 'x@example.com', 'role' => 'owner'])
            ->assertSessionHasErrors('role');
        $this->actingAs($this->owner)->patch(route('groups.members.update', [$this->group, $this->owner]), ['role' => 'superuser'])
            ->assertSessionHasErrors('role');

        $this->assertNull($this->roleOf($user));
        $this->assertSame('admin', $this->roleOf($this->owner));
    }

    public function test_a_member_can_be_changed_to_viewer_and_back(): void
    {
        $member = $this->member(GroupRole::User);

        $this->actingAs($this->owner)->patch(route('groups.members.update', [$this->group, $member]), ['role' => 'viewer']);
        $this->assertSame('viewer', $this->roleOf($member));

        $this->actingAs($this->owner)->patch(route('groups.members.update', [$this->group, $member]), ['role' => 'admin']);
        $this->assertSame('admin', $this->roleOf($member));
    }

    public function test_the_owner_cannot_become_viewer(): void
    {
        $this->actingAs($this->owner)->patch(route('groups.members.update', [$this->group, $this->owner]), ['role' => 'viewer'])
            ->assertSessionHasErrors('role');

        $this->assertSame('admin', $this->roleOf($this->owner));
    }

    public function test_changing_the_role_of_a_non_member_is_rejected_and_does_not_add_him(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($this->owner)->patch(route('groups.members.update', [$this->group, $stranger]), ['role' => 'viewer'])
            ->assertSessionHasErrors('role');

        $this->assertNull($this->roleOf($stranger));
    }

    public function test_a_viewer_cannot_manage_members(): void
    {
        $reader = $this->member(GroupRole::Viewer);
        $other = User::factory()->create(['email' => 'neu@example.com']);

        $this->actingAs($reader)->post(route('groups.members.store', $this->group), ['email' => 'neu@example.com'])->assertForbidden();
        $this->actingAs($reader)->patch(route('groups.members.update', [$this->group, $reader]), ['role' => 'admin'])->assertForbidden();

        $this->assertNull($this->roleOf($other));
        $this->assertSame('viewer', $this->roleOf($reader));
    }

    public function test_the_api_adds_and_changes_viewers_with_the_same_rules(): void
    {
        $reader = User::factory()->create(['email' => 'api-leser@example.com']);
        Sanctum::actingAs($this->owner, ['*']);

        $this->postJson(route('api.groups.members.store', $this->group), ['email' => 'api-leser@example.com', 'role' => 'viewer'])->assertCreated();
        $this->assertSame('viewer', $this->roleOf($reader));

        $this->patchJson(route('api.groups.members.update', [$this->group, $reader]), ['role' => 'user'])->assertOk();
        $this->assertSame('user', $this->roleOf($reader));

        $this->patchJson(route('api.groups.members.update', [$this->group, $this->owner]), ['role' => 'viewer'])->assertJsonValidationErrors('role');
        $this->postJson(route('api.groups.members.store', $this->group), ['email' => 'api-leser@example.com', 'role' => 'gast'])->assertJsonValidationErrors('role');
        $this->assertSame('admin', $this->roleOf($this->owner));
    }

    public function test_the_user_methods_tell_roles_and_writable_groups_apart(): void
    {
        $reader = $this->member(GroupRole::Viewer);
        $personal = $reader->personalGroup();

        $this->assertSame(GroupRole::Viewer, $reader->roleIn($this->group->id));
        $this->assertSame(GroupRole::Admin, $reader->roleIn((string) $personal->id));
        $this->assertNull($reader->roleIn(null));
        $this->assertNull($reader->roleIn(999999));
        $this->assertFalse($reader->canWriteGroup($this->group->id));
        $this->assertTrue($reader->canWriteGroup($personal->id));
        $this->assertFalse($reader->canWriteGroup(null));
        $this->assertSame([$personal->id], $reader->writableGroupIds()->all());
        $this->assertTrue($reader->canWriteAnyGroup());
        $this->assertFalse($reader->isAdminOf($this->group));
        $this->assertTrue($this->owner->isAdminOf($this->group));
    }

    public function test_a_user_without_any_writable_group_can_write_nowhere(): void
    {
        $reader = $this->member(GroupRole::Viewer);
        $reader->personalGroup()->users()->updateExistingPivot($reader->id, ['role' => GroupRole::Viewer->value]);
        $reader->unsetRelation('groups');

        $this->assertFalse($reader->canWriteAnyGroup());
        $this->assertSame([], $reader->writableGroupIds()->all());
    }

    public function test_writable_by_lists_only_management_groups_the_user_may_change(): void
    {
        $reader = $this->member(GroupRole::Viewer);
        $shared = ManagementGroup::create(['description' => 'Geteilt', 'user_group_id' => $this->group->id]);
        $own = ManagementGroup::create(['description' => 'Eigen', 'user_group_id' => $reader->personalGroup()->id]);

        $this->assertEqualsCanonicalizing([$shared->id, $own->id], ManagementGroup::visibleTo($reader)->pluck('id')->all());
        $this->assertSame([$own->id], ManagementGroup::writableBy($reader)->pluck('id')->all());
        $this->assertSame([$shared->id], ManagementGroup::writableBy($this->owner)->pluck('id')->all());
    }
}
