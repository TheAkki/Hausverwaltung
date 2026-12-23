<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingTemplate;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\Landlord;
use App\Models\ManagementGroup;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\DataReset\DataReset;
use App\Support\FileStorage;
use Database\Seeders\BillingTemplateSeeder;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * "php artisan hv:reset-data": löscht alle Fachdaten und gemeinsamen Gruppen, behält
 * Benutzer mit Passwort, Anmeldungen, API-Tokens, Themes und persönliche Gruppen. Ohne
 * --seed wird nichts geseedet; mit --seed laufen die Seeder von DatabaseSeeder außer
 * AdminUserSeeder. Danach entfernt files:prune die unbenutzten Dateien.
 */
class ResetDataCommandTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const COMMAND = 'hv:reset-data';

    private const OLD_PASSWORD = 'altes-geheimes-passwort';

    private const SEED_PASSWORD = 'passwort-aus-der-seed-datei';

    private const USER_NAME = 'Erika Beispiel';

    /** Spalten, über die Fachdaten an einer Benutzergruppe hängen. */
    private const GROUP_COLUMNS = ['user_group_id', 'group_id'];

    private const RECEIPT_PATH = 'invoices/beleg.pdf';

    /** Alter der Belegdatei: jünger als files:prune sonst stehen ließe. */
    private const RECEIPT_AGE_MINUTES = 5;

    private User $user;

    private string $seedDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed([CostCategorySeeder::class, BillingTemplateSeeder::class, ThemeSeeder::class]);
        $this->user = User::factory()->create(['name' => self::USER_NAME, 'password' => self::OLD_PASSWORD]);

        $this->seedDirectory = sys_get_temp_dir().'/hv-reset-test-'.bin2hex(random_bytes(6));
        mkdir($this->seedDirectory);
        config(['seeding.data_file' => $this->seedDirectory.'/seeddata.yaml']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->seedDirectory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->seedDirectory);

        parent::tearDown();
    }

    /** Fachdaten in der persönlichen Gruppe: Mietvertrag mit Mieter und Rechnung mit Beleg. */
    private function makeBusinessData(): Invoice
    {
        $this->makeLease($this->user);
        $managementGroup = $this->makeManagementGroup($this->user);
        FileStorage::disk()->put(self::RECEIPT_PATH, 'Inhalt');
        touch(FileStorage::disk()->path(self::RECEIPT_PATH), now()->subMinutes(self::RECEIPT_AGE_MINUTES)->getTimestamp());

        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        $invoice->receipts()->create(['file_path' => self::RECEIPT_PATH, 'original_name' => 'beleg.pdf']);

        return $invoice;
    }

    private function makeSharedGroup(User ...$members): Group
    {
        $group = Group::create(['name' => 'Gemeinsames Haus', 'owner_id' => $this->user->id]);

        foreach ([$this->user, ...$members] as $member) {
            $group->users()->attach($member->id, ['role' => 'user']);
        }

        return $group;
    }

    private function writeSeedFile(string $password = self::SEED_PASSWORD): void
    {
        $name = self::USER_NAME;

        file_put_contents((string) config('seeding.data_file'), <<<YAML
        lang: "de"

        Account-1:
            Name: "{$name}"
            Passwort: "{$password}"

            Verwaltungsgruppe-1:
                Beschreibung: "Seed-Gruppe"
        YAML);
    }

    // KI-generiert
    public function test_it_deletes_business_data_and_keeps_users_passwords_tokens_and_sessions(): void
    {
        $this->makeBusinessData();
        $personalGroup = $this->user->personalGroup();
        $this->user->createToken('Skript');
        DB::table('sessions')->insert(['id' => 'sitzung', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        $passwordHash = $this->user->password;
        $themes = Theme::count();

        $this->artisan(self::COMMAND, ['--force' => true])
            ->expectsOutputToContain('Benutzer, Passwörter und API-Tokens sind erhalten.')
            ->expectsOutputToContain('Nichts geseedet.')
            ->assertSuccessful();

        $this->assertSame(0, ManagementGroup::count());
        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, CostCategory::count(), 'Ohne --seed bleibt die Datenbank leer, auch ohne Referenzdaten.');
        $this->assertSame(0, BillingTemplate::count());

        $user = $this->user->fresh();
        $this->assertSame($passwordHash, $user->password);
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->password));
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertSame($themes, Theme::count());
        $this->assertSame($personalGroup->id, $user->personalGroup()?->id);
        $this->assertSame('admin', $user->groups()->first()->pivot->role);
    }

    // KI-generiert
    public function test_the_personal_group_is_kept_but_emptied(): void
    {
        $personalGroup = $this->user->personalGroup();
        $personalGroup->update(['description' => 'Meine Häuser']);
        $this->makeBusinessData();
        Tag::create(['group_id' => $personalGroup->id, 'name' => 'Heizung', 'name_key' => 'heizung']);
        Landlord::create(['user_group_id' => $personalGroup->id, 'name' => 'Vermieterin', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        CostCategory::create(['name' => 'Eigene Kategorie', 'user_group_id' => $personalGroup->id]);

        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        $kept = $personalGroup->fresh();
        $this->assertNotNull($kept);
        $this->assertSame($personalGroup->name, $kept->name);
        $this->assertSame([$this->user->id], $kept->users()->pluck('users.id')->all());

        foreach ((new DataReset)->wipedTables() as $table) {
            foreach (array_intersect(Schema::getColumnListing($table), self::GROUP_COLUMNS) as $column) {
                $this->assertSame(0, DB::table($table)->where($column, $personalGroup->id)->count(), "{$table}.{$column} verweist noch auf die persönliche Gruppe.");
            }
        }
    }

    // KI-generiert
    public function test_it_deletes_shared_groups_and_foreign_members_of_personal_groups(): void
    {
        $other = User::factory()->create();
        $shared = $this->makeSharedGroup($other);
        $this->user->personalGroup()->users()->attach($other->id, ['role' => 'viewer']);

        $this->artisan(self::COMMAND, ['--force' => true])
            ->expectsOutputToContain('1 gemeinsame Gruppen, 1 Mitgliedschaften')
            ->assertSuccessful();

        $this->assertModelMissing($shared);
        $this->assertSame(2, Group::count(), 'Je Benutzer bleibt die persönliche Gruppe.');
        $this->assertSame([$this->user->id], $this->user->personalGroup()->users()->pluck('users.id')->all());
        $this->assertSame([$other->id], $other->personalGroup()->users()->pluck('users.id')->all());
    }

    // KI-generiert
    public function test_pretend_lists_what_would_be_deleted_and_changes_nothing(): void
    {
        $this->makeBusinessData();
        $this->makeSharedGroup();

        $this->artisan(self::COMMAND, ['--pretend' => true])
            ->expectsOutputToContain('Zu löschen:')
            ->expectsOutputToContain('1 gemeinsame Gruppen')
            ->expectsOutputToContain('Nichts gelöscht (--pretend).')
            ->assertSuccessful();

        $this->assertSame(1, Invoice::count());
        $this->assertSame(2, Group::count(), 'Persönliche und gemeinsame Gruppe bleiben.');
        FileStorage::disk()->assertExists(self::RECEIPT_PATH);
    }

    // KI-generiert
    public function test_without_force_it_refuses_to_run_non_interactively(): void
    {
        $this->makeBusinessData();

        $this->artisan(self::COMMAND, ['--no-interaction' => true])
            ->expectsOutputToContain('Ohne Rückfrage nur mit --force')
            ->assertFailed();

        $this->assertSame(1, Invoice::count());
    }

    // KI-generiert
    public function test_declining_the_question_deletes_nothing(): void
    {
        $this->makeBusinessData();

        $this->artisan(self::COMMAND)
            ->expectsConfirmation($this->question(), 'no')
            ->expectsOutputToContain('Abgebrochen, nichts gelöscht.')
            ->assertSuccessful();

        $this->assertSame(1, Invoice::count());
    }

    // KI-generiert
    public function test_confirming_the_question_resets_the_data(): void
    {
        $this->makeBusinessData();

        $this->artisan(self::COMMAND)
            ->expectsConfirmation($this->question(), 'yes')
            ->assertSuccessful();

        $this->assertSame(0, Invoice::count());
    }

    private function question(): string
    {
        $database = config('database.connections.'.config('database.default').'.database');

        return "Alle Fachdaten in „{$database}“ (".app()->environment().') endgültig löschen? Benutzer bleiben.';
    }

    // KI-generiert
    public function test_it_prunes_the_files_of_the_deleted_records(): void
    {
        $this->makeBusinessData();

        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        FileStorage::disk()->assertMissing(self::RECEIPT_PATH);
    }

    // KI-generiert
    public function test_seed_reseeds_reference_and_seed_data_and_keeps_the_existing_password(): void
    {
        $this->makeBusinessData();
        $this->writeSeedFile();
        $personalGroupId = $this->user->personalGroup()->id;

        $this->artisan(self::COMMAND, ['--force' => true, '--seed' => true])->assertSuccessful();

        $this->assertSame(1, User::where('name', self::USER_NAME)->count(), 'Der vorhandene Benutzer wird übernommen.');
        $user = $this->user->fresh();
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $user->password));
        $this->assertFalse(Hash::check(self::SEED_PASSWORD, $user->password));
        $this->assertSame(['Seed-Gruppe'], ManagementGroup::where('user_group_id', $personalGroupId)->pluck('description')->all());
        $this->assertGreaterThan(0, CostCategory::whereNull('user_group_id')->count());
        $this->assertGreaterThan(0, BillingTemplate::count());
    }

    // KI-generiert
    public function test_seed_without_a_seed_file_deletes_nothing(): void
    {
        $this->makeBusinessData();

        $this->artisan(self::COMMAND, ['--force' => true, '--seed' => true])
            ->expectsOutputToContain('Seed-Datei nicht gefunden')
            ->assertFailed();

        $this->assertSame(1, Invoice::count());
    }

    // KI-generiert
    public function test_a_failing_seeder_fails_the_command_after_the_data_is_deleted(): void
    {
        $this->makeBusinessData();
        $this->writeSeedFile(password: '');

        $this->artisan(self::COMMAND, ['--force' => true, '--seed' => true])
            ->expectsOutputToContain('die Fachdaten sind trotzdem gelöscht')
            ->assertFailed();

        $this->assertSame(0, Invoice::count());
        FileStorage::disk()->assertMissing(self::RECEIPT_PATH);
    }

    // KI-generiert
    public function test_a_failing_reset_reports_the_error_and_deletes_nothing(): void
    {
        $this->makeBusinessData();
        $this->mock(DataReset::class, function ($mock) {
            $mock->shouldReceive('plan')->andReturn((new DataReset)->plan());
            $mock->shouldReceive('reset')->andThrow(new \RuntimeException('Datenbank weg'));
        });

        $this->artisan(self::COMMAND, ['--force' => true])
            ->expectsOutputToContain('Zurücksetzen fehlgeschlagen, nichts gelöscht: Datenbank weg')
            ->assertFailed();

        $this->assertSame(1, Invoice::count());
        FileStorage::disk()->assertExists(self::RECEIPT_PATH);
    }

    // KI-generiert
    public function test_an_empty_database_is_reported_as_such(): void
    {
        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        $this->artisan(self::COMMAND, ['--pretend' => true])
            ->expectsOutputToContain('Keine Fachdaten vorhanden.')
            ->assertSuccessful();
    }
}
