<?php

// KI-generiert

namespace Tests\Feature\Viewer;

use App\Enums\GroupRole;
use App\Models\Group;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup und Viewer (Konzept.md "## API": "Alle sichtbaren Daten sichern und alle
 * schreibbaren Daten wieder einspielen"): Der Export enthält auch Gruppen, in denen der
 * Benutzer nur Viewer ist, ein Benutzer-Import spielt sie aber nicht ein. Ein
 * Gesamt-Import stellt die Rolle "viewer" wieder her.
 */
class ViewerBackupTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     */
    private function backupFile(array $groups, string $exportedBy, string $type = 'user'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hv-viewer-backup-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('backup.json', json_encode([
            'format' => BackupService::FORMAT, 'version' => BackupService::VERSION, 'type' => $type,
            'exported_by' => $exportedBy, 'profile' => [], 'groups' => $groups,
        ]));
        $zip->close();

        return $path;
    }

    private function importAs(User $user, string $path): string
    {
        try {
            return app(BackupService::class)->import($user, $path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  list<array{email: string, role: string}>  $members
     * @return array<string, mixed>
     */
    private function group(string $name, array $members): array
    {
        return [
            'name' => $name, 'members' => $members,
            'management_groups' => [['ref' => 1, 'description' => $name.' VG']],
        ];
    }

    public function test_a_user_import_skips_groups_the_importer_could_only_read(): void
    {
        $reader = User::factory()->create(['email' => 'leser@example.com']);
        $path = $this->backupFile([
            $this->group('Nur gelesen', [['email' => 'leser@example.com', 'role' => 'viewer']]),
            $this->group('Mitgearbeitet', [['email' => 'leser@example.com', 'role' => 'user']]),
        ], 'leser@example.com');

        $summary = $this->importAs($reader, $path);

        $this->assertStringContainsString(__(':groups Gruppe(n) mit Rolle „Nur Lesen“ nicht eingespielt.', ['groups' => 1]), $summary);
        $this->assertFalse(Group::where('name', 'Nur gelesen')->exists());
        $this->assertFalse(ManagementGroup::where('description', 'Nur gelesen VG')->exists());
        $this->assertTrue(ManagementGroup::where('description', 'Mitgearbeitet VG')->exists());
    }

    public function test_without_own_entry_the_role_of_the_exporter_decides(): void
    {
        $importer = User::factory()->create(['email' => 'neu@example.com']);
        $path = $this->backupFile([
            $this->group('Vom Viewer exportiert', [['email' => 'alt@example.com', 'role' => 'viewer']]),
        ], 'alt@example.com');

        $this->importAs($importer, $path);

        $this->assertFalse(Group::where('name', 'Vom Viewer exportiert')->exists());
    }

    public function test_a_group_without_any_known_member_is_still_imported(): void
    {
        $importer = User::factory()->create(['email' => 'neu@example.com']);
        $path = $this->backupFile([$this->group('Unbekannt', [['email' => 'fremd@example.com', 'role' => 'viewer']])], 'anders@example.com');

        $summary = $this->importAs($importer, $path);

        $this->assertTrue(Group::where('name', 'Unbekannt')->exists());
        $this->assertStringNotContainsString('Nur Lesen', $summary);
    }

    public function test_the_export_keeps_the_viewer_role_and_a_full_import_restores_it(): void
    {
        $owner = User::factory()->create(['email' => 'besitz@example.com']);
        $reader = User::factory()->create(['email' => 'leser@example.com']);
        $group = Group::create(['name' => 'Gemeinsam', 'owner_id' => $owner->id]);
        $group->users()->attach([$owner->id => ['role' => GroupRole::Admin->value], $reader->id => ['role' => GroupRole::Viewer->value]]);

        $path = app(BackupService::class)->exportFull(User::factory()->create(['email' => self::ADMIN_EMAIL]));
        $zip = new ZipArchive;
        $zip->open($path);
        $data = json_decode((string) $zip->getFromName('backup.json'), true);
        $zip->close();

        $members = collect($data['groups'])->firstWhere('name', 'Gemeinsam')['members'];
        $this->assertSame('viewer', collect($members)->firstWhere('email', 'leser@example.com')['role']);

        $group->delete();
        $this->importAs(User::where('email', self::ADMIN_EMAIL)->firstOrFail(), $path);

        $restored = Group::where('name', 'Gemeinsam')->firstOrFail();
        $this->assertSame('viewer', $restored->users()->whereKey($reader->id)->first()->pivot->role);
    }
}
