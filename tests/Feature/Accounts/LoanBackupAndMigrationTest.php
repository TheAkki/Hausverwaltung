<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Services\BackupService;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BackupJson;
use Tests\TestCase;
use ZipArchive;

/**
 * Kredite im Backup (Kontoart, Darlehenskonto, Merkmal "Tilgung", externe Sondertilgungen
 * mit Beleg) und die Migration, die vorhandene Konten zu Bankkonten und die mitgelieferte
 * Kategorie "Tilgung" zur Tilgungskategorie macht.
 */
class LoanBackupAndMigrationTest extends TestCase
{
    use AccountFixtures, LoanFixtures, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_22_000001_add_loan_accounts.php';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->makeKontosystem();
    }

    /**
     * Exportiert, ändert backup.json optional und importiert für denselben Benutzer.
     *
     * @param  (\Closure(array<mixed>): array<mixed>)|null  $change
     */
    private function roundTrip(?\Closure $change = null): void
    {
        $service = app(BackupService::class);
        $zipPath = $service->export($this->owner);

        if ($change !== null) {
            $zip = new ZipArchive;
            $zip->open($zipPath);
            $zip->addFromString('backup.json', json_encode($change(BackupJson::decode($zip))));
            $zip->close();
        }

        $service->import($this->owner, $zipPath);
        unlink($zipPath);
    }

    private function restoredLoan(): Account
    {
        return Account::where('name', 'Darlehen')->orderByDesc('id')->firstOrFail();
    }

    public function test_loan_accounts_survive_export_and_import(): void
    {
        $giro = $this->makeAccount('Giro');
        $loan = $this->makeLoan();
        $this->loanInvoice($giro, $loan, 10.0, 90.0, [['2026-02-01', 100.0]]);
        $repayment = $loan->externalRepayments()->create(['repayment_date' => '2026-03-01', 'amount' => 250, 'comment' => 'Zuschuss']);
        app(RecordReceipt::class)->attach($repayment, UploadedFile::fake()->create('zuschuss.pdf', 1, 'application/pdf'), 'zuschuss.pdf');

        $this->roundTrip();

        $restoredLoan = $this->restoredLoan();
        $this->assertNotSame($loan->id, $restoredLoan->id);
        $this->assertSame(Account::TYPE_LOAN, $restoredLoan->type);
        $this->assertSame($restoredLoan->id, Invoice::orderByDesc('id')->first()->loan_account_id);

        $restored = AccountExternalRepayment::where('account_id', $restoredLoan->id)->sole();
        $this->assertSame(['2026-03-01', '250.00', 'Zuschuss', 'zuschuss.pdf'], [
            $restored->repayment_date->toDateString(), $restored->amount, $restored->comment, $restored->file_original_name,
        ]);
        Storage::disk(FileStorage::diskName())->assertExists($restored->file_path);
        $this->assertNotSame($repayment->file_path, $restored->file_path);
    }

    public function test_a_group_category_keeps_its_loan_repayment_flag(): void
    {
        $category = CostCategory::create([
            'user_group_id' => $this->managementGroup->user_group_id, 'name' => 'Eigene Tilgung',
            'is_relevant_for_billing' => false, 'is_tax_relevant' => false, 'is_loan_repayment' => true,
        ]);

        $this->roundTrip(function (array $backup) use ($category): array {
            // Die Kategorie gibt es nach dem Löschen nur noch im Backup.
            $category->delete();

            return $backup;
        });

        $this->assertTrue(CostCategory::where('name', 'Eigene Tilgung')->sole()->is_loan_repayment);
    }

    public function test_an_older_backup_restores_bank_accounts_and_skips_unknown_references(): void
    {
        $this->makeLoan();

        $this->roundTrip(function (array $backup): array {
            foreach ($backup['groups'] as &$group) {
                foreach ($group['management_groups'] as &$managementGroup) {
                    $managementGroup['accounts'] = array_map(fn (array $a) => array_diff_key($a, ['type' => true]), $managementGroup['accounts']);
                    $managementGroup['account_external_repayments'] = [['account_ref' => 999999, 'repayment_date' => '2026-03-01', 'amount' => 1]];
                }
            }

            return $backup;
        });

        $this->assertSame(Account::TYPE_BANK, $this->restoredLoan()->type);
        $this->assertSame(0, AccountExternalRepayment::count());
    }

    public function test_the_migration_makes_existing_accounts_bank_accounts_and_flags_the_repayment_category(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        DB::table('accounts')->insert(['management_group_id' => $this->managementGroup->id, 'name' => 'Alt', 'initial_balance' => 0, 'is_default' => false]);
        DB::table('cost_categories')->insert([
            ['name' => 'Tilgung', 'user_group_id' => null, 'is_relevant_for_billing' => false, 'is_tax_relevant' => false],
            ['name' => 'Tilgung', 'user_group_id' => $this->managementGroup->user_group_id, 'is_relevant_for_billing' => false, 'is_tax_relevant' => false],
        ]);

        $migration->up();

        $this->assertSame(Account::TYPE_BANK, DB::table('accounts')->where('name', 'Alt')->value('type'));
        $this->assertSame([1, 0], DB::table('cost_categories')->where('name', 'Tilgung')->orderByRaw('user_group_id IS NOT NULL')
            ->pluck('is_loan_repayment')->map(fn ($flag) => (int) $flag)->all());
    }
}
