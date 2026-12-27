<?php

namespace Tests\Feature\Backup;

use App\Enums\GroupRole;
use App\Models\BackupRun;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\BackupJson;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;
use ZipArchive;

// KI-generiert
class BackupReplaceTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    private const ADDRESS = ['street' => 'Weg 1', 'postal_code' => '12345', 'city' => 'Ort'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupRuns();
        config(['app.admin_email' => self::ADMIN_EMAIL]);
    }

    private function service(): BackupService
    {
        return app(BackupService::class);
    }

    private function admin(): User
    {
        return User::factory()->create(['email' => self::ADMIN_EMAIL]);
    }

    /** Mieter und eine Rechnung mit Beleg in der persönlichen Gruppe von $user. */
    private function fill(User $user, string $tenant, string $invoice = 'Rechnung'): Group
    {
        $group = $user->personalGroup();
        ManagementGroup::create(['description' => 'VG '.$tenant, 'user_group_id' => $group->id]);
        Tenant::create(['user_group_id' => $group->id, 'first_name' => 'Max', 'last_name' => $tenant, ...self::ADDRESS]);
        $issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Steller '.$tenant, ...self::ADDRESS]);
        $record = Invoice::create(['invoice_issuer_id' => $issuer->id, 'amount' => 10, 'invoice_date' => '2026-02-01', 'description' => $invoice]);
        $record->receipts()->create([
            'file_path' => FileStorage::store(UploadedFile::fake()->createWithContent('beleg.pdf', '%PDF-beleg'), FileStorage::INVOICES),
            'original_name' => 'beleg.pdf',
        ]);

        return $group;
    }

    public function test_a_full_replace_restores_everything_and_removes_accounts_missing_from_the_backup(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create(['email' => 'besitzer@example.test', 'name' => 'Alt']);
        $this->fill($owner, 'Gesichert');
        $token = $owner->createToken('cron')->plainTextToken;
        $path = $this->service()->exportFull($admin);

        $owner->update(['name' => 'Umbenannt', 'password' => Hash::make('ein-neues-passwort')]);
        $this->fill($owner, 'Nach dem Backup', 'Neue Rechnung');
        $intruder = User::factory()->create(['email' => 'neu@example.test']);
        $oldReceipt = Invoice::where('description', 'Neue Rechnung')->first()->receipts()->first()->file_path;

        $summary = $this->service()->import($admin, $path, null, BackupRun::MODE_REPLACE);

        $this->assertStringContainsString('Gruppe(n) importiert', $summary);
        $this->assertModelMissing($intruder);
        $this->assertNotNull($admin->fresh());
        $this->assertSame('Alt', $owner->fresh()->name);
        $this->assertFalse(Hash::check('ein-neues-passwort', $owner->fresh()->password));
        $this->assertSame(['Gesichert'], Tenant::pluck('last_name')->all());
        $this->assertSame(['Rechnung'], Invoice::pluck('description')->all());
        $this->assertSame(1, $owner->fresh()->tokens()->count(), 'Der API-Token bleibt gültig.');
        $this->assertNotNull($token);
        $this->assertFalse(FileStorage::disk()->exists($oldReceipt), 'Dateien ersetzter Datensätze werden gelöscht.');
        $this->assertTrue(FileStorage::disk()->exists(Invoice::first()->receipts()->first()->file_path));
    }

    public function test_a_full_replace_keeps_the_password_of_the_executing_administrator(): void
    {
        $admin = $this->admin();
        $path = $this->service()->exportFull($admin);
        $admin->update(['password' => Hash::make('das-aktuelle-passwort')]);

        $this->service()->import($admin, $path, null, BackupRun::MODE_REPLACE);

        $this->assertTrue(Hash::check('das-aktuelle-passwort', $admin->fresh()->password));
    }

    public function test_a_full_replace_from_the_server_needs_no_account(): void
    {
        $owner = User::factory()->create(['email' => 'besitzer@example.test']);
        $this->fill($owner, 'Server');
        $path = $this->service()->exportFull(null);
        Tenant::query()->delete();

        $summary = $this->service()->import(null, $path, null, BackupRun::MODE_REPLACE);

        $this->assertStringContainsString('1 Gruppe(n) importiert', $summary);
        $this->assertSame(['Server'], Tenant::pluck('last_name')->all());
    }

    public function test_a_user_replace_leaves_groups_of_other_owners_alone(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $shared = $this->fill($other, 'Fremd');
        $shared->users()->attach($user->id, ['role' => GroupRole::Admin->value]);
        $this->fill($user, 'Eigen');
        $path = $this->service()->export($user);
        Tenant::where('last_name', 'Fremd')->update(['first_name' => 'geändert']);

        $summary = $this->service()->import($user, $path, null, BackupRun::MODE_REPLACE);

        $this->assertStringContainsString('Ersetzt: 1, neu: 0, unverändert gelassen: 1', $summary);
        $this->assertSame('geändert', Tenant::where('last_name', 'Fremd')->value('first_name'));
        $this->assertSame(1, Tenant::where('last_name', 'Fremd')->count());
        $this->assertSame(1, Tenant::where('last_name', 'Eigen')->count());
    }

    public function test_a_user_replace_creates_an_own_group_that_no_longer_exists(): void
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Zweite Gruppe', 'owner_id' => $user->id]);
        $group->users()->attach($user->id, ['role' => GroupRole::Admin->value]);
        $uuid = $group->uuid;
        $path = $this->service()->export($user);
        $group->delete();

        $summary = $this->service()->import($user, $path, null, BackupRun::MODE_REPLACE);

        $this->assertStringContainsString('neu: 1', $summary);
        $this->assertSame('Zweite Gruppe', Group::where('uuid', $uuid)->value('name'));
    }

    public function test_an_older_backup_without_group_identities_can_only_be_added(): void
    {
        $user = User::factory()->create();
        $path = $this->service()->export($user);
        $this->rewrite($path, function (array $data) {
            unset($data['groups'][0]['uuid']);

            return $data;
        });

        $this->expectExceptionMessage('kann nur hinzugefügt, nicht ersetzt werden');

        $this->service()->import($user, $path, null, BackupRun::MODE_REPLACE);
    }

    public function test_a_failing_replace_keeps_the_old_state_completely(): void
    {
        $user = User::factory()->create();
        $this->fill($user, 'Bleibt');
        $receipt = Invoice::first()->receipts()->first()->file_path;
        $path = $this->service()->export($user);
        $this->rewrite($path, function (array $data) {
            $data['groups'][0]['management_groups'][0]['fixed_assets'] = [['type' => 'unbekannt', 'description' => 'kaputt']];

            return $data;
        });

        try {
            $this->service()->import($user, $path, null, BackupRun::MODE_REPLACE);
            $this->fail('Der Import hätte scheitern müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Ungültiges Anlagegut', $exception->getMessage());
        }

        $this->assertSame(['Bleibt'], Tenant::pluck('last_name')->all());
        $this->assertTrue(FileStorage::disk()->exists($receipt));
        $this->assertCount(1, FileStorage::disk()->allFiles(), 'Keine Datei des gescheiterten Imports bleibt liegen.');
    }

    public function test_adding_keeps_the_identity_of_a_new_group_unless_it_is_taken(): void
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Mit Kennung', 'owner_id' => $user->id]);
        $group->users()->attach($user->id, ['role' => GroupRole::Admin->value]);
        $path = $this->service()->export($user);
        $uuid = $group->uuid;

        $this->service()->import($user, $path);
        $this->assertSame(1, Group::where('uuid', $uuid)->count(), 'Die Kennung ist vergeben – die Kopie bekommt eine neue.');
        $this->assertSame(2, Group::where('name', 'Mit Kennung')->count());

        $group->delete();
        Group::where('name', 'Mit Kennung')->delete();
        $this->service()->import($user, $path);
        $this->assertSame('Mit Kennung', Group::where('uuid', $uuid)->value('name'));
    }

    public function test_invalid_identities_in_the_backup_are_ignored(): void
    {
        $user = User::factory()->create();
        $group = Group::create(['name' => 'Kaputte Kennung', 'owner_id' => $user->id]);
        $group->users()->attach($user->id, ['role' => GroupRole::Admin->value]);
        $path = $this->service()->export($user);
        $this->rewrite($path, function (array $data) {
            $data['groups'][1]['uuid'] = 'keine-uuid';

            return $data;
        });
        $group->delete();

        $this->service()->import($user, $path);

        $this->assertTrue(Str::isUuid(Group::where('name', 'Kaputte Kennung')->value('uuid')));
    }

    /**
     * Schreibt backup.json eines Archivs neu (mit eingebetteten Verwaltungsgruppen).
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function rewrite(string $path, callable $change): void
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('backup.json', (string) json_encode($change(BackupJson::decode($zip))));
        $zip->close();
    }
}
