<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Group;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\TestDataSeeder;

/**
 * "Viewer" unter "Group-*" (Konzept.md "## Testdaten"): Die genannten Accounts werden
 * Mitglied mit der Rolle "viewer". Ein Account darf nicht zugleich Viewer und Admin,
 * User oder Ersteller der Gruppe sein.
 */
class TestDataSeederViewerTest extends TestDataSeederTestCase
{
    private function seedWith(string $members): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Leserin"
            Passwort: "geheim123"

        Account-2:
            Name: "Mitarbeiter"
            Passwort: "geheim123"

        Account-3:
            Name: "Besitzer"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Geteilte VG"

            Group-1:
                Name: "Familie"
        {$members}
                Groups:
                    - Verwaltungsgruppe-1
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function roleOf(string $name): ?string
    {
        $group = Group::where('name', 'Familie')->firstOrFail();

        return $group->users()->whereKey(User::where('name', $name)->value('id'))->first()?->pivot->role;
    }

    public function test_viewer_accounts_become_read_only_members(): void
    {
        $this->seedWith(<<<'YAML'
                Users:
                    - Account-2
                Viewer:
                    - Account-1
        YAML);

        $this->assertSame('viewer', $this->roleOf('Leserin'));
        $this->assertSame('user', $this->roleOf('Mitarbeiter'));
        $this->assertSame('admin', $this->roleOf('Besitzer'));

        $reader = User::where('name', 'Leserin')->firstOrFail();
        $shared = ManagementGroup::where('description', 'Geteilte VG')->firstOrFail();
        $this->assertTrue(ManagementGroup::visibleTo($reader)->whereKey($shared->id)->exists());
        $this->assertFalse(ManagementGroup::writableBy($reader)->whereKey($shared->id)->exists());
        $this->assertFalse($reader->can('update', $shared));
    }

    public function test_seeding_twice_keeps_the_viewer_role(): void
    {
        $members = <<<'YAML'
                Viewer:
                    - Account-1
        YAML;
        $this->seedWith($members);
        $this->seedWith($members);

        $this->assertSame('viewer', $this->roleOf('Leserin'));
        $this->assertSame(1, Group::where('name', 'Familie')->firstOrFail()->users()->whereKey(User::where('name', 'Leserin')->value('id'))->count());
    }

    public function test_an_account_listed_as_viewer_and_user_aborts_the_seed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"Account-2" steht unter Viewer, ist aber schon Admin, User oder Ersteller der Gruppe.');

        $this->seedWith(<<<'YAML'
                Users:
                    - Account-2
                Viewer:
                    - Account-2
        YAML);
    }

    public function test_an_account_listed_as_viewer_and_admin_aborts_the_seed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('steht unter Viewer');

        $this->seedWith(<<<'YAML'
                Admins:
                    - Account-1
                Viewer:
                    - Account-1
        YAML);
    }

    public function test_the_creator_cannot_be_a_viewer_of_his_group(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"Account-3" steht unter Viewer');

        $this->seedWith(<<<'YAML'
                Viewer:
                    - Account-3
        YAML);
    }

    public function test_an_unknown_viewer_account_aborts_the_seed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"Account-9" referenziert keinen bestehenden Account.');

        $this->seedWith(<<<'YAML'
                Viewer:
                    - Account-9
        YAML);
    }
}
