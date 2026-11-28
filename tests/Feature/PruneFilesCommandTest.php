<?php

// KI-generiert

namespace Tests\Feature;

use App\Console\Commands\PruneFiles;
use App\Models\Invoice;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * "php artisan files:prune": löscht Dateien der Disk, auf die kein Datensatz verweist;
 * verwendete, versteckte und junge Dateien bleiben.
 */
class PruneFilesCommandTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const OLD_MINUTES = PruneFiles::DEFAULT_MIN_AGE_MINUTES + 1;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
    }

    /** Legt eine Datei an, die vor $minutes Minuten zuletzt geändert wurde. */
    private function file(string $path, int $minutes = self::OLD_MINUTES): string
    {
        FileStorage::disk()->put($path, 'Inhalt');
        touch(FileStorage::disk()->path($path), now()->subMinutes($minutes)->getTimestamp());

        return $path;
    }

    private function receipt(string $path): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ])->receipts()->create(['file_path' => $this->file($path), 'original_name' => basename($path)]);
    }

    // KI-generiert
    public function test_unreferenced_old_files_are_deleted_and_everything_else_is_kept(): void
    {
        $this->receipt('invoices/beleg.pdf');
        $lease = $this->makeLease($this->user);
        $lease->documents()->create(['file_path' => $this->file('lease-documents/vertrag.pdf'), 'original_name' => 'v.pdf']);
        $orphanA = $this->file('invoices/alt.pdf');
        $orphanB = $this->file('lease-documents/alt.pdf');
        $young = $this->file('invoices/gerade-hochgeladen.pdf', 1);
        $hidden = $this->file('invoices/.gitignore');

        $this->artisan('files:prune', ['--force' => true])
            ->expectsOutputToContain('2 unbenutzte Dateien')
            ->expectsOutputToContain('2 Dateien gelöscht.')
            ->assertSuccessful();

        FileStorage::disk()->assertMissing([$orphanA, $orphanB]);
        FileStorage::disk()->assertExists(['invoices/beleg.pdf', 'lease-documents/vertrag.pdf', $young, $hidden]);
    }

    // KI-generiert
    public function test_pretend_only_lists_and_verbose_shows_every_path(): void
    {
        $orphan = $this->file('invoices/alt.pdf');

        $this->artisan('files:prune', ['--pretend' => true, '-v' => true])
            ->expectsOutputToContain('1 unbenutzte Dateien')
            ->expectsOutputToContain('  '.$orphan)
            ->expectsOutput('Nichts gelöscht (--pretend).')
            ->assertSuccessful();

        FileStorage::disk()->assertExists($orphan);
    }

    // KI-generiert
    public function test_deleting_asks_first_and_declining_keeps_the_files(): void
    {
        $orphan = $this->file('invoices/alt.pdf');

        $this->artisan('files:prune')
            ->expectsConfirmation('1 Dateien endgültig löschen?', 'no')
            ->expectsOutputToContain('Abgebrochen, nichts gelöscht.')
            ->assertSuccessful();
        FileStorage::disk()->assertExists($orphan);

        $this->artisan('files:prune')
            ->expectsConfirmation('1 Dateien endgültig löschen?', 'yes')
            ->expectsOutput('1 Dateien gelöscht.')
            ->assertSuccessful();
        FileStorage::disk()->assertMissing($orphan);
    }

    // KI-generiert
    public function test_without_a_terminal_nothing_is_deleted_unless_forced(): void
    {
        $orphan = $this->file('invoices/alt.pdf');

        $this->artisan('files:prune', ['--no-interaction' => true])
            ->expectsOutputToContain('Mit --force ohne Rückfrage löschen.')
            ->assertSuccessful();

        FileStorage::disk()->assertExists($orphan);
    }

    // KI-generiert
    public function test_min_age_zero_also_deletes_young_files(): void
    {
        $young = $this->file('invoices/neu.pdf', 0);

        $this->artisan('files:prune', ['--force' => true])->expectsOutput('Keine unbenutzten Dateien gefunden.')->assertSuccessful();
        FileStorage::disk()->assertExists($young);

        touch(FileStorage::disk()->path($young), now()->subSecond()->getTimestamp());
        $this->artisan('files:prune', ['--force' => true, '--min-age' => '0'])->assertSuccessful();
        FileStorage::disk()->assertMissing($young);
    }

    // KI-generiert
    public function test_an_invalid_min_age_fails_without_deleting(): void
    {
        $orphan = $this->file('invoices/alt.pdf');

        foreach (['abc', '-1', '1.5', (string) (PruneFiles::MAX_MIN_AGE_MINUTES + 1)] as $value) {
            $this->artisan('files:prune', ['--force' => true, '--min-age' => $value])
                ->expectsOutputToContain('--min-age muss eine ganze Zahl')
                ->assertFailed();
        }

        FileStorage::disk()->assertExists($orphan);
    }

    // KI-generiert
    public function test_without_any_files_nothing_happens(): void
    {
        $this->artisan('files:prune', ['--force' => true])
            ->expectsOutput('Keine unbenutzten Dateien gefunden.')
            ->assertSuccessful();
    }
}
