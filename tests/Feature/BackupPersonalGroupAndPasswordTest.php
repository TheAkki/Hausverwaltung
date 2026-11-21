<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup: Die persönliche Gruppe ("Gruppe von …") wird beim Import nicht doppelt
 * angelegt, und das Gesamt-Backup stellt Konten mit ihrem Passwort-Hash wieder her –
 * nie mit einem leeren Passwort.
 */
class BackupPersonalGroupAndPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'chefin@hausverwaltung.test';

    private const RESTORED_EMAIL = 'wieder@hausverwaltung.test';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        config(['app.admin_email' => self::ADMIN_EMAIL]);
    }

    /**
     * @param  array<string, mixed>  $data  Felder von backup.json außer format/version
     */
    private function backupFile(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hv-backup-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('backup.json', json_encode([
            'format' => BackupService::FORMAT, 'version' => BackupService::VERSION, 'profile' => [], ...$data,
        ]));
        $zip->close();

        return $path;
    }

    private function import(User $user, string $path): string
    {
        try {
            return app(BackupService::class)->import($user, $path);
        } finally {
            unlink($path);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function personalGroupData(string $ownerEmail, string $description = 'VG aus dem Backup'): array
    {
        return [
            'name' => 'Gruppe von Früher', 'owner_email' => $ownerEmail, 'personal' => true, 'members' => [],
            'management_groups' => [['ref' => 1, 'description' => $description]],
        ];
    }

    private function administrator(): User
    {
        return User::factory()->create(['email' => self::ADMIN_EMAIL]);
    }

    // KI-generiert
    public function test_the_export_marks_only_the_personal_group_of_its_owner(): void
    {
        $user = User::factory()->create();
        $shared = Group::create(['name' => 'GbR', 'owner_id' => $user->id]);
        $shared->users()->attach($user->id, ['role' => 'admin']);

        $path = app(BackupService::class)->export($user);
        $zip = new ZipArchive;
        $zip->open($path);
        $groups = collect(json_decode((string) $zip->getFromName('backup.json'), true)['groups']);
        $zip->close();
        unlink($path);

        $this->assertSame([true], $groups->where('name', $user->personalGroup()->name)->pluck('personal')->all());
        $this->assertSame([false], $groups->where('name', 'GbR')->pluck('personal')->all());
    }

    // KI-generiert
    public function test_an_own_backup_goes_into_the_existing_personal_group(): void
    {
        $user = User::factory()->create();
        $groupsBefore = Group::count();

        $this->import($user, $this->backupFile([
            'type' => 'user', 'exported_by' => strtoupper($user->email), 'groups' => [$this->personalGroupData($user->email)],
        ]));

        $this->assertSame($groupsBefore, Group::count());
        $this->assertSame($user->personalGroup()->id, ManagementGroup::where('description', 'VG aus dem Backup')->value('user_group_id'));
        $this->assertNotSame('Gruppe von Früher', $user->personalGroup()->name, 'der Name der vorhandenen Gruppe bleibt');
    }

    // KI-generiert
    public function test_the_personal_group_of_someone_else_becomes_a_new_group(): void
    {
        $user = User::factory()->create();

        $this->import($user, $this->backupFile([
            'type' => 'user', 'exported_by' => $user->email, 'groups' => [$this->personalGroupData('fremd@hausverwaltung.test')],
        ]));

        $group = Group::where('name', 'Gruppe von Früher')->sole();
        $this->assertSame($user->id, $group->owner_id);
        $this->assertSame($group->id, ManagementGroup::where('description', 'VG aus dem Backup')->value('user_group_id'));
    }

    // KI-generiert
    public function test_without_a_personal_group_one_is_created(): void
    {
        $user = User::factory()->create();
        $user->personalGroup()->delete();

        $this->import($user, $this->backupFile([
            'type' => 'user', 'exported_by' => $user->email, 'groups' => [$this->personalGroupData($user->email)],
        ]));

        $this->assertSame('Gruppe von Früher', $user->personalGroup()->name);
    }

    // KI-generiert
    public function test_a_group_without_the_flag_is_never_merged(): void
    {
        $user = User::factory()->create();
        $groupData = [...$this->personalGroupData($user->email), 'personal' => 'ja'];

        $this->import($user, $this->backupFile(['type' => 'user', 'exported_by' => $user->email, 'groups' => [$groupData]]));

        $this->assertSame(1, Group::where('name', 'Gruppe von Früher')->count());
    }

    // KI-generiert
    public function test_the_full_import_restores_the_password_and_uses_the_new_personal_group(): void
    {
        $hash = Hash::make('altes-passwort');

        $this->import($this->administrator(), $this->backupFile([
            'type' => 'full',
            'users' => [['name' => 'Wieder Da', 'email' => self::RESTORED_EMAIL, 'password_hash' => $hash, 'must_change_password' => false]],
            'groups' => [$this->personalGroupData(self::RESTORED_EMAIL)],
        ]));

        $restored = User::where('email', self::RESTORED_EMAIL)->sole();
        $this->assertTrue(Hash::check('altes-passwort', $restored->password));
        $this->assertFalse($restored->must_change_password);
        $this->assertSame(1, Group::where('owner_id', $restored->id)->count());
        $this->assertSame($restored->personalGroup()->id, ManagementGroup::where('description', 'VG aus dem Backup')->value('user_group_id'));
        $this->post(route('login'), ['email' => self::RESTORED_EMAIL, 'password' => 'altes-passwort'])->assertRedirect();
        $this->assertAuthenticatedAs($restored);
    }

    // KI-generiert
    public function test_a_forced_password_change_is_kept(): void
    {
        $this->import($this->administrator(), $this->backupFile([
            'type' => 'full', 'groups' => [],
            'users' => [['name' => 'Neu', 'email' => self::RESTORED_EMAIL, 'password_hash' => Hash::make('start'), 'must_change_password' => true]],
        ]));

        $this->assertTrue(User::where('email', self::RESTORED_EMAIL)->sole()->must_change_password);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableHashes(): array
    {
        return [
            'fehlt' => [null],
            'leer' => [''],
            'Klartext' => ['geheim'],
            'kein Text' => [['$2y$']],
            'anderes Verfahren' => ['$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG'],
        ];
    }

    // KI-generiert
    #[DataProvider('unusableHashes')]
    public function test_without_a_usable_hash_the_account_is_locked_not_open(mixed $hash): void
    {
        $this->import($this->administrator(), $this->backupFile([
            'type' => 'full', 'groups' => [],
            'users' => [['name' => 'Gesperrt', 'email' => self::RESTORED_EMAIL, 'password_hash' => $hash]],
        ]));

        $restored = User::where('email', self::RESTORED_EMAIL)->sole();
        $this->assertTrue($restored->must_change_password);
        $this->assertFalse(Hash::check('', $restored->password));
        $this->post(route('login'), ['email' => self::RESTORED_EMAIL, 'password' => '']);
        $this->assertGuest();
    }

    // KI-generiert
    public function test_a_member_only_listed_in_a_group_is_locked_too(): void
    {
        $this->import($this->administrator(), $this->backupFile([
            'type' => 'full',
            'groups' => [['name' => 'Team', 'members' => [['email' => self::RESTORED_EMAIL, 'role' => 'user']]]],
        ]));

        $this->assertFalse(Hash::check('', User::where('email', self::RESTORED_EMAIL)->sole()->password));
    }

    // KI-generiert
    public function test_only_the_full_backup_contains_password_hashes(): void
    {
        $administrator = $this->administrator();

        foreach (['user' => app(BackupService::class)->export($administrator), 'full' => app(BackupService::class)->exportFull($administrator)] as $type => $path) {
            $zip = new ZipArchive;
            $zip->open($path);
            $json = (string) $zip->getFromName('backup.json');
            $zip->close();
            unlink($path);

            $this->assertSame($type === 'full', str_contains($json, 'password_hash'), $type);
            $this->assertSame($type === 'full', str_contains($json, $administrator->password), $type);
        }
    }
}
