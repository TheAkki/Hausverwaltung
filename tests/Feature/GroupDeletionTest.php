<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\ManagementGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Gruppen löschen (Konzept.md "## API" → Gruppen), gleich in Web und API: der
 * Besitzer nur ohne weitere Mitglieder, der Administrator immer, die persönliche Gruppe
 * nie. Die Gruppenseite zeigt, warum nicht gelöscht werden kann.
 */
class GroupDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    private User $owner;

    private Group $shared;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->owner = User::factory()->create();
        $this->shared = Group::create(['name' => 'Gemeinsam', 'owner_id' => $this->owner->id]);
        $this->shared->users()->attach($this->owner->id, ['role' => 'admin']);
    }

    private function addMember(Group $group, string $role = 'user'): User
    {
        $member = User::factory()->create();
        $group->users()->attach($member->id, ['role' => $role]);

        return $member;
    }

    private function administrator(): User
    {
        return User::factory()->create(['email' => self::ADMIN_EMAIL]);
    }

    public function test_the_owner_deletes_a_group_without_other_members(): void
    {
        $this->actingAs($this->owner)->delete(route('groups.destroy', $this->shared))->assertRedirect(route('groups.index'));

        $this->assertModelMissing($this->shared);
    }

    public function test_the_owner_cannot_delete_a_group_with_members_and_learns_why(): void
    {
        $this->addMember($this->shared);

        Sanctum::actingAs($this->owner, ['*']);
        $this->deleteJson(route('api.groups.destroy', $this->shared))
            ->assertForbidden()
            ->assertJsonPath('message', __('Die Gruppe hat noch weitere Mitglieder. Entferne sie zuerst, dann kannst du die Gruppe löschen.'));
        $this->assertModelExists($this->shared);
    }

    public function test_the_personal_group_is_never_deleted_not_even_by_the_administrator(): void
    {
        $personal = $this->owner->personalGroup();
        $this->assertTrue($personal->isPersonal());
        $this->assertFalse($this->shared->isPersonal());

        foreach ([$this->owner, $this->administrator()] as $user) {
            Sanctum::actingAs($user, ['*']);
            $this->deleteJson(route('api.groups.destroy', $personal))
                ->assertForbidden()
                ->assertJsonPath('message', __('Die persönliche Gruppe kann nicht gelöscht werden.'));
        }
        $this->assertModelExists($personal);
    }

    public function test_the_administrator_deletes_any_group_even_with_members_and_data(): void
    {
        $this->addMember($this->shared, 'admin');
        $managementGroup = ManagementGroup::create(['description' => 'Haus', 'user_group_id' => $this->shared->id]);

        Sanctum::actingAs($this->administrator(), ['*']);
        $this->deleteJson(route('api.groups.destroy', $this->shared))->assertNoContent();

        $this->assertModelMissing($this->shared);
        $this->assertModelMissing($managementGroup);
    }

    public function test_other_admins_and_members_cannot_delete(): void
    {
        $admin = $this->addMember($this->shared, 'admin');

        Sanctum::actingAs($admin, ['*']);
        $this->deleteJson(route('api.groups.destroy', $this->shared))
            ->assertForbidden()
            ->assertJsonPath('message', __('Nur der Besitzer kann die Gruppe löschen.'));
        $this->actingAs(User::factory()->create())->delete(route('groups.destroy', $this->shared))->assertForbidden();
        $this->assertModelExists($this->shared);
    }

    public function test_the_group_page_shows_the_button_or_the_reason(): void
    {
        $this->actingAs($this->owner)->get(route('groups.show', $this->shared))
            ->assertSee('data-group-delete-form', false)
            ->assertDontSee('data-group-deletion-denied', false);

        $this->addMember($this->shared);
        $this->actingAs($this->owner)->get(route('groups.show', $this->shared))
            ->assertDontSee('data-group-delete-form', false)
            ->assertSee(__('Die Gruppe hat noch weitere Mitglieder. Entferne sie zuerst, dann kannst du die Gruppe löschen.'));

        $this->actingAs($this->owner)->get(route('groups.show', $this->owner->personalGroup()))
            ->assertSee(__('Die persönliche Gruppe kann nicht gelöscht werden.'));
    }

    public function test_the_administrator_sees_the_delete_button_and_members_do_not_see_the_section(): void
    {
        $member = $this->addMember($this->shared);

        $this->actingAs($this->administrator())->get(route('groups.show', $this->shared))->assertSee('data-group-delete-form', false);
        $this->actingAs($member)->get(route('groups.show', $this->shared))->assertDontSee('data-group-deletion', false);
    }

    public function test_the_reason_is_translated(): void
    {
        $this->addMember($this->shared);

        $this->actingAs($this->owner)->withSession(['locale' => 'en'])->get(route('groups.show', $this->shared))
            ->assertSee('The group still has other members.');
    }
}
