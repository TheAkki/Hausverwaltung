<?php

namespace App\Services;

use App\Enums\DocumentWarningStart;
use App\Enums\GroupRole;
use App\Enums\LeaseDocumentSlot;
use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\BackupRun;
use App\Models\BillingInterval;
use App\Models\BillingTemplate;
use App\Models\BillingTemplateImage;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\FixedAsset;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceipt;
use App\Models\InvoiceSeries;
use App\Models\Landlord;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\LeaseDocumentCheck;
use App\Models\LeaseInterval;
use App\Models\MaintenanceContract;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Models\Tenant;
use App\Models\TenantDocument;
use App\Models\Theme;
use App\Models\User;
use App\Rules\ValidIban;
use App\Services\Accounts\AccountBookingRules;
use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupReplacement;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\ConsistentSnapshot;
use App\Services\Depreciation\FixedAssets;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ManagementGroupCostables;
use App\Services\InvoiceSeries\SeriesForecast;
use App\Services\LeaseDocuments\DocumentWarningSettings;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use App\Services\Payments\InvoiceTerms;
use App\Services\Tags\RecordTags;
use App\Support\AppVersion;
use App\Support\FileStorage;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use ZipArchive;

/**
 * Implements the Backup-Konzept: every user can export/import their own data
 * as a ZIP archive; the Administrator account can export/import ALL settings,
 * with group permissions (memberships and roles) being restored on import.
 *
 * Benutzer-Backup (Konzept.md "## API"): Der Export enthält alle SICHTBAREN Daten,
 * also jede Gruppe, in der der Benutzer Mitglied ist – gleich mit welcher Rolle –
 * samt Verwaltungsstruktur und Dateien. Der Import spielt alle SCHREIBBAREN Daten
 * wieder ein (Mitglieder dürfen in ihren Gruppen arbeiten). Mitgliedschaften und
 * Rollen stellt er nur für Gruppen wieder her, in denen der Importierende laut
 * Backup Admin war, und dann nur für bereits vorhandene Konten. Ein Benutzer-Import
 * kann damit nichts, was der Benutzer nicht auch in der Oberfläche könnte: Er legt
 * keine Konten an und macht niemand anderen zum Besitzer einer Gruppe. Neue Konten
 * entstehen nur beim Gesamt-Import durch den Administrator.
 *
 * The ZIP contains a `backup.json` with the structured data plus a `files/`
 * directory holding the attached documents (invoice PDFs, lease documents,
 * billing template header images). Only the full backup of the Administrator
 * contains the password hashes (salted, never the passwords themselves), so
 * restored accounts keep their passwords; a user backup never contains any.
 * An account without a usable hash is restored locked (random password,
 * forced change) until the Administrator sets a new password.
 *
 * Die persönliche Gruppe ("Gruppe von …", entsteht mit dem Konto) wird nicht
 * doppelt angelegt: Ihre Daten kommen in die vorhandene persönliche Gruppe.
 *
 * Mit einem Passwort werden alle Einträge des ZIPs mit AES-256 verschlüsselt
 * (BackupEncryption); der Import braucht dann dasselbe Passwort.
 *
 * Große Backups (Konzept.md "### Große Backups und Wiederherstellen"): Der Export liest
 * in einem Schnappschuss (ConsistentSnapshot) und schreibt jede Verwaltungsgruppe in einen
 * eigenen Eintrag, das ZIP entsteht im Arbeitsverzeichnis (BackupStorage), nie im
 * Arbeitsspeicher. Der Import prüft das Archiv (BackupArchive), packt die Dateien als
 * Stream aus, bevor die Datenbank gesperrt wird, und schreibt die Datenbank dann in einer
 * Transaktion. Wahlweise ersetzt er den vorhandenen Stand (BackupReplacement).
 */
class BackupService
{
    public const FORMAT = BackupArchive::FORMAT;

    /** Eintrag mit den strukturierten Daten im ZIP. */
    public const DATA_ENTRY = BackupArchive::DATA_ENTRY;

    /**
     * Softwareversion, mit der das Backup erstellt wurde (AppVersion, im Docker-Image
     * die Version des Builds); null bei unbekannter Version. Nur zur Information und
     * für die Warnung beim Import – das Datenformat beschreibt VERSION.
     */
    public const APP_VERSION_KEY = 'app_version';

    /**
     * Version 2 ergänzt Vermieter, Forderungen, Mietvertrags-Kopplung/Vorvertrag,
     * gruppeneigene Kategorien und Vorlagen sowie Kosten/Rechnungen an
     * Mietverträgen. Version 3: Rechnungen haben eine Liste von Belegen ("files")
     * statt eines Belegs ("file"). Version 4: Zahlungen stehen an der Rechnung
     * ("payments": Termin, Zahlungsdatum, Betrag, Konto), Kostenzeilen haben kein
     * Buchungsdatum und keine Konten mehr (Konzept.md "#### Zahlungen"). Ältere Backups
     * bleiben importierbar (alle neuen Schlüssel sind optional, "file" wird weiter
     * gelesen, gebuchte Kostenzeilen werden zu Zahlungen). Version 5: Forderungen haben
     * ein Konto ("account_ref"); ältere bekommen beim Import das Defaultkonto.
     * Version 6: Konten haben eine Kontoart ("type"), Kategorien das Merkmal Tilgung
     * ("is_loan_repayment"), Rechnungen ein Darlehenskonto ("loan_account_ref"), und es
     * gibt externe Sondertilgungen ("account_external_repayments"); ältere Konten werden
     * Bankkonten. Version 7: Mietverträge haben Sondervorauszahlungen
     * ("special_advance_payments"); in älteren Backups fehlen sie. Version 8:
     * Verwaltungsgruppen haben Anlagegüter ("fixed_assets", Konzept.md "####
     * Abschreibungen (AfA)"); in älteren Backups fehlen sie. Version 9: Gruppen haben
     * eine dauerhafte Kennung ("uuid", nötig zum Ersetzen), und jede Verwaltungsgruppe
     * steht in einem eigenen Eintrag unter data/management-groups/ ("management_group_entries"
     * statt "management_groups"), damit nie alle zugleich im Arbeitsspeicher liegen.
     */
    public const VERSION = 9;

    private const LANDLORD_FIELDS = [
        'salutation', 'first_name', 'name', 'company_name', 'street', 'postal_code', 'city',
        'email', 'phone', 'mobile_phone', 'iban', 'bic', 'notes',
    ];

    private const TEMPLATE_FIELDS = ['name', 'content', 'css_content', 'header', 'footer', 'is_default'];

    /** Mitglieder ohne Konto, die ein Benutzer-Import übersprungen hat. */
    private int $skippedMembers = 0;

    /**
     * Gruppen, in denen der Importierende laut Backup nur Viewer war: Ein
     * Benutzer-Import spielt nur schreibbare Daten wieder ein (Konzept.md "## API").
     */
    private int $skippedViewerGroups = 0;

    /** Höchstzahl der Kontakte, die die Warnung zu ungültigen IBANs namentlich nennt. */
    private const MAX_LISTED_INVALID_IBANS = 5;

    private const RELATION_TAGS = 'tags';

    /** Felder eines Anlageguts, die unverändert gesichert werden (ohne Datumsfelder und Verweise). */
    private const FIXED_ASSET_FIELDS = [
        'type', 'description', 'acquisition_cost', FixedAsset::FIELD_USEFUL_LIFE, FixedAsset::FIELD_RATE, 'disposal_type', 'notes',
    ];

    /** Ordner der Dateien im Archiv. */
    private const FILES_FOLDER = BackupArchive::FILES_FOLDER;

    /** Dateiname eines Eintrags je Verwaltungsgruppe: laufende Nummer, sechsstellig. */
    private const MANAGEMENT_GROUP_ENTRY = '%06d.json';

    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Schritt, in dem libzip beim Schreiben des Archivs den Fortschritt meldet (Anteil). */
    private const ZIP_PROGRESS_STEP = 0.01;

    /** Endung der Datei, in die ein Export geschrieben wird, bis er fertig ist. */
    private const PART_SUFFIX = '.part';

    private const RELATION_OCCURRENCES = 'occurrences';

    /**
     * Kontakte, deren IBAN Format oder Prüfsumme nicht erfüllt (ValidIban). Ein Backup
     * stellt den gesicherten Zustand wieder her – sie werden unverändert übernommen und
     * nur in der Zusammenfassung als Warnung gemeldet.
     *
     * @var list<string>
     */
    private array $invalidIbans = [];

    /** @var array<int|string, int> */
    private array $leaseMap = [];

    /** @var array<int, array{lease: int, ref: int|string}> */
    private array $pendingCouplings = [];

    /** @var array<int|string, int> */
    private array $tenantMap = [];

    /** @var array<int|string, int> */
    private array $issuerMap = [];

    /** @var array<int|string, int> */
    private array $issuerAccountMap = [];

    /** @var array<int|string, int> */
    private array $managementGroupMap = [];

    /** @var array<int|string, int> */
    private array $managementUnitMap = [];

    /** @var array<int|string, int> */
    private array $rentalUnitMap = [];

    /** @var array<int|string, int> */
    private array $billingIntervalMap = [];

    /** @var array<int|string, int> */
    private array $accountMap = [];

    /** @var array<int|string, int> */
    private array $invoiceMap = [];

    /** @var array<int|string, int> Serien (Konzept.md "#### Serie") */
    private array $seriesMap = [];

    /** @var array<int, string> */
    private array $importedFiles = [];

    /** Das Archiv des laufenden Imports. */
    private ?BackupArchive $archive = null;

    /**
     * Vor der Transaktion ausgepackte Dateien: Eintrag im Archiv => Pfad im
     * Arbeitsverzeichnis.
     *
     * @var array<string, string>
     */
    private array $staged = [];

    /**
     * Schon in den Dateispeicher gelegte Einträge: Eintrag => neuer Pfad (für einen
     * zweiten Datensatz mit derselben Datei).
     *
     * @var array<string, string>
     */
    private array $placed = [];

    /**
     * Dateneinträge des laufenden Exports: Eintrag im Archiv => Datei im Arbeitsverzeichnis.
     *
     * @var array<string, string>
     */
    private array $dataEntries = [];

    /**
     * Dateien der in eigene Einträge ausgelagerten Verwaltungsgruppen (Pfad => true).
     *
     * @var array<string, true>
     */
    private array $exportedFiles = [];

    /** Arbeitsverzeichnis des laufenden Exports. */
    private ?string $exportWork = null;

    /** Ob der laufende Import den vorhandenen Stand ersetzt (statt hinzuzufügen). */
    private bool $replace = false;

    /** Wer den laufenden Import ausführt; null: Artisan auf dem Server. */
    private ?User $importer = null;

    /** Ersetzen: Gruppen, die ersetzt, neu angelegt bzw. nicht angefasst wurden. */
    private int $replacedGroups = 0;

    private int $createdGroups = 0;

    private int $untouchedGroups = 0;

    /** E-Mail-Adresse des Kontos, das das gerade importierte Backup erstellt hat. */
    private string $exporterEmail = '';

    /** Länge des zufälligen Passworts eines gesperrt wiederhergestellten Kontos. */
    private const LOCKED_PASSWORD_LENGTH = 40;

    /** Kennzeichen der persönlichen Gruppe ihres Besitzers im Backup. */
    private const PERSONAL_FLAG = 'personal';

    private readonly BackupStorage $storage;

    private readonly ConsistentSnapshot $snapshot;

    private readonly BackupReplacement $replacement;

    public function __construct(
        private readonly BackupEncryption $encryption = new BackupEncryption,
        ?BackupStorage $storage = null,
        ?ConsistentSnapshot $snapshot = null,
        ?BackupReplacement $replacement = null,
    ) {
        $this->storage = $storage ?? new BackupStorage;
        $this->snapshot = $snapshot ?? new ConsistentSnapshot;
        $this->replacement = $replacement ?? new BackupReplacement;
    }

    /**
     * Exports the given user's own data (type "user") as a ZIP file and returns
     * its absolute path: $target, sonst eine neue Datei im Arbeitsverzeichnis, die der
     * Aufrufer nach dem Download löscht. Enthalten ist jede Gruppe, in der der Benutzer
     * Mitglied ist (alles, was er sehen kann). Mit $password wird das ZIP verschlüsselt;
     * $progress bekommt beim Schreiben des Archivs den Anteil (0 bis 1).
     *
     * @param  (callable(float): void)|null  $progress
     */
    public function export(User $user, ?string $password = null, ?string $target = null, ?callable $progress = null): string
    {
        return $this->writeBackup(fn () => $this->userData($user), $password, $target, $progress);
    }

    /**
     * @return array<string, mixed>
     */
    private function userData(User $user): array
    {
        $groups = $user->groups()->orderBy('groups.id')->get();

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            self::APP_VERSION_KEY => AppVersion::current(),
            'type' => 'user',
            'exported_at' => now()->toIso8601String(),
            'exported_by' => $user->email,
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'theme_slug' => $user->theme?->slug,
            ],
            'groups' => $groups->map(fn (Group $group) => $this->exportGroup($group))->all(),
        ];
    }

    /**
     * Exports ALL settings (type "full"): every user, every group, and the
     * global reference data (themes, billing templates, cost categories).
     * Mit $password wird das ZIP verschlüsselt. Ohne $administrator stammt das Backup
     * von Artisan auf dem Server (php artisan backup:export).
     *
     * @param  (callable(float): void)|null  $progress
     */
    public function exportFull(?User $administrator, ?string $password = null, ?string $target = null, ?callable $progress = null): string
    {
        return $this->writeBackup(fn () => $this->fullData($administrator), $password, $target, $progress);
    }

    /**
     * @return array<string, mixed>
     */
    private function fullData(?User $administrator): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            self::APP_VERSION_KEY => AppVersion::current(),
            'type' => 'full',
            'exported_at' => now()->toIso8601String(),
            'exported_by' => $administrator?->email,
            // Mit Passwort-Hash (gesalzen), damit sich nach einer Wiederherstellung
            // jeder mit seinem bisherigen Passwort anmeldet. Nur hier – das
            // Gesamt-Backup darf ausschließlich der Administrator erstellen.
            'users' => User::orderBy('id')->get()->map(fn (User $user) => [
                'name' => $user->name,
                'email' => $user->email,
                'theme_slug' => $user->theme?->slug,
                'password_hash' => $user->getAuthPassword(),
                'must_change_password' => (bool) $user->must_change_password,
            ])->all(),
            'themes' => Theme::where('is_builtin', false)->orderBy('id')->get()
                ->map(fn (Theme $theme) => $theme->only(['name', 'slug', 'css']))->all(),
            // Gruppeneigene Vorlagen und Kategorien stecken seit Version 2 in ihrer
            // Gruppe; hier nur noch die systemweiten.
            'billing_templates' => BillingTemplate::whereNull('user_group_id')->orderBy('id')->get()
                ->map(fn (BillingTemplate $template) => $this->exportTemplate($template))->all(),
            'cost_categories' => CostCategory::whereNull('user_group_id')->orderBy('id')->get()
                ->map(fn (CostCategory $category) => $category->only(['name', 'is_relevant_for_billing', CostCategory::FIELD_LOAN_REPAYMENT]))->all(),
            'groups' => Group::orderBy('id')->get()->map(fn (Group $group) => $this->exportGroup($group))->all(),
        ];
    }

    /**
     * Sammelt die Daten in einem Schnappschuss der Datenbank, die Verwaltungsgruppen als
     * eigene Einträge im Arbeitsverzeichnis, und schreibt daraus das Archiv.
     *
     * @param  callable(): array<string, mixed>  $collect
     * @param  (callable(float): void)|null  $progress
     */
    private function writeBackup(callable $collect, ?string $password, ?string $target, ?callable $progress): string
    {
        $this->dataEntries = [];
        $this->exportedFiles = [];
        $this->exportWork = $this->storage->makeWorkDirectory('export-'.Str::uuid());

        try {
            $data = $this->snapshot->read($collect);
            $target ??= $this->storage->prepare($this->storage->workPath('export-'.Str::uuid().'.zip'));

            return $this->writeZip($data, $password, $target, $progress);
        } finally {
            $this->storage->deleteDirectory($this->exportWork);
            $this->exportWork = null;
            $this->dataEntries = [];
            $this->exportedFiles = [];
        }
    }

    /**
     * Imports a backup ZIP previously produced by export()/exportFull() for the
     * given user. "full" backups may only be imported by the Administrator – oder von
     * Artisan auf dem Server ($user null). Returns a short human-readable summary of what
     * was restored. Ein verschlüsseltes Backup braucht $password. Mit $mode "replace"
     * ersetzt der Import den vorhandenen Stand (Konzept.md "#### Hinzufügen oder
     * Ersetzen"), ganz oder gar nicht. $progress bekommt beim Auspacken der Dateien den
     * Anteil (0 bis 1); die Datenbank wird danach in einer Transaktion geschrieben.
     *
     * @param  (callable(float): void)|null  $progress
     */
    public function import(?User $user, string $zipPath, ?string $password = null, string $mode = BackupRun::MODE_MERGE, ?callable $progress = null): string
    {
        $archive = $this->open($zipPath, $password);

        try {
            $this->checkImport($user, $archive, $mode);

            return $this->importArchive($user, $archive, $mode, $progress);
        } finally {
            $archive->close();
        }
    }

    /**
     * Öffnet und prüft ein Archiv (BackupArchive) – auch vorab, bevor ein Import startet.
     */
    public function open(string $zipPath, ?string $password = null): BackupArchive
    {
        return BackupArchive::open($zipPath, $password, $this->encryption, $this->storage);
    }

    /**
     * Ob $user dieses Backup so einspielen darf; wirft sonst eine Ausnahme mit der Meldung
     * für den Benutzer. $user null: Artisan auf dem Server, darf alles – ein
     * Benutzer-Backup braucht dort aber das Konto, in das es kommt.
     */
    public function checkImport(?User $user, BackupArchive $archive, string $mode): void
    {
        if (! in_array($mode, BackupRun::MODES, true)) {
            throw new \InvalidArgumentException("Unbekannte Art des Imports: {$mode}");
        }

        if ($archive->isFull() && $user !== null && ! $user->isAdministrator()) {
            throw new \RuntimeException(__('Nur der Administrator darf ein Gesamt-Backup importieren.'));
        }

        if (! $archive->isFull() && $user === null) {
            throw new \RuntimeException(__('Ein Benutzer-Backup braucht das Konto, in das es eingespielt wird.'));
        }

        if ($mode === BackupRun::MODE_REPLACE && ! $archive->isFull() && ! $archive->hasGroupIdentities()) {
            throw new \RuntimeException(__('Dieses Backup stammt von einer älteren Version ohne Gruppenkennung und kann nur hinzugefügt, nicht ersetzt werden.'));
        }
    }

    /**
     * @param  (callable(float): void)|null  $progress
     */
    private function importArchive(?User $user, BackupArchive $archive, string $mode, ?callable $progress): string
    {
        $work = $this->storage->makeWorkDirectory('import-'.Str::uuid());
        $this->resetMaps();
        $this->archive = $archive;
        $this->importer = $user;
        $this->replace = $mode === BackupRun::MODE_REPLACE;
        $this->importedFiles = [];
        $this->staged = [];
        $this->placed = [];

        try {
            $this->stageFiles($archive, $work, $progress);

            // Ein Backup stellt den gesicherten Zustand wieder her, wie er war – auch
            // Altdaten, die der Gruppenregel (GroupOwnership) noch nicht entsprechen.
            return GroupOwnership::suspended(fn () => DB::transaction(fn () => $this->importData($user, $archive->data())));
        } catch (\Throwable $e) {
            // Die Transaktion ist zurückgerollt – bereits abgelegte Dateien gehören zu
            // keiner Datenbankzeile mehr und werden aufgeräumt.
            foreach ($this->importedFiles as $path) {
                FileStorage::disk()->delete($path);
            }
            OrphanedFiles::forget();

            throw $e;
        } finally {
            $this->storage->deleteDirectory($work);
            $this->archive = null;
            $this->importer = null;
            $this->replace = false;
            $this->staged = [];
            $this->placed = [];
        }
    }

    /**
     * Packt alle erlaubten Dateien des Archivs als Stream ins Arbeitsverzeichnis aus –
     * vor der Transaktion, damit die Datenbank nur für die Zeilen gesperrt ist. Prüft
     * vorher, ob der Platz reicht.
     *
     * @param  (callable(float): void)|null  $progress
     */
    private function stageFiles(BackupArchive $archive, string $work, ?callable $progress): void
    {
        $entries = array_filter($archive->fileEntries(), fn (int $size, string $name) => BackupArchive::allowedFile($name), ARRAY_FILTER_USE_BOTH);
        $total = array_sum($entries);
        $this->storage->assertSpaceFor($total);
        $done = 0;

        foreach ($entries as $name => $size) {
            $target = $work.DIRECTORY_SEPARATOR.count($this->staged);
            $archive->extract($name, $size, $target);
            $this->staged[$name] = $target;
            $done += $size;

            if ($progress !== null && $total > 0) {
                $progress($done / $total);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importData(?User $user, array $data): string
    {
        $isFull = ($data['type'] ?? 'user') === 'full';
        $this->exporterEmail = strtolower(trim((string) ($data['exported_by'] ?? $data['profile']['email'] ?? '')));

        if ($isFull && $this->replace) {
            $this->replacement->prepareFullRestore($user, $data);
        }

        if ($isFull) {
            foreach ($data['themes'] ?? [] as $theme) {
                Theme::firstOrCreate(['slug' => $theme['slug']], [
                    'name' => $theme['name'],
                    'css' => $theme['css'],
                    'is_builtin' => false,
                ]);
            }

            foreach ($data['billing_templates'] ?? [] as $template) {
                if (BillingTemplate::where('name', $template['name'])->whereNull('user_group_id')->exists()) {
                    continue;
                }

                $this->importTemplate($template, [
                    'name' => $template['name'],
                    'content' => $template['content'],
                    'css_content' => $template['css_content'] ?? null,
                    'header' => $template['header'] ?? null,
                    'footer' => $template['footer'] ?? null,
                    'is_default' => (bool) ($template['is_default'] ?? false),
                ]);
            }

            foreach ($data['cost_categories'] ?? [] as $category) {
                CostCategory::firstOrCreate(['name' => $category['name']], [
                    'is_relevant_for_billing' => (bool) ($category['is_relevant_for_billing'] ?? false),
                    CostCategory::FIELD_LOAN_REPAYMENT => (bool) ($category[CostCategory::FIELD_LOAN_REPAYMENT] ?? false),
                ]);
            }

            foreach ($data['users'] ?? [] as $userData) {
                $this->findOrCreateUser($userData['email'], $userData['name'], $userData);
            }
        } elseif ($user !== null) {
            // Profileinstellungen: Name und Theme des importierenden Benutzers
            // werden übernommen (die E-Mail identifiziert den Account und
            // bleibt unverändert).
            $profile = $data['profile'] ?? [];
            $user->name = $profile['name'] ?? $user->name;

            if (! empty($profile['theme_slug'])) {
                $user->theme_id = Theme::where('slug', $profile['theme_slug'])->value('id') ?? $user->theme_id;
            }

            $user->save();
        }

        $groupCount = 0;

        foreach ($data['groups'] ?? [] as $groupData) {
            if (! is_array($groupData)) {
                continue;
            }

            if (! $isFull && ! $this->backupRole($user, $groupData)->canWrite()) {
                $this->skippedViewerGroups++;

                continue;
            }

            if ($this->importGroup($user, $groupData, $isFull)) {
                $groupCount++;
            }
        }

        return $this->summary($groupCount, AppVersion::normalize($data[self::APP_VERSION_KEY] ?? null));
    }

    /**
     * @param  ?string  $backupVersion  geprüfte Softwareversion aus dem Backup, null wenn
     *                                  unbekannt (ältere Backups haben keine)
     */
    private function summary(int $groupCount, ?string $backupVersion): string
    {
        $summary = __(':groups Gruppe(n) importiert.', ['groups' => $groupCount]).$this->versionNote($backupVersion);

        if ($this->replace) {
            $summary .= ' '.__('Ersetzt: :replaced, neu: :created, unverändert gelassen: :untouched.', [
                'replaced' => $this->replacedGroups, 'created' => $this->createdGroups, 'untouched' => $this->untouchedGroups,
            ]);
        }

        if ($this->skippedMembers > 0) {
            $summary .= ' '.__(':members Mitglied(er) ohne Konto auf diesem System übersprungen.', ['members' => $this->skippedMembers]);
        }

        if ($this->skippedViewerGroups > 0) {
            $summary .= ' '.__(':groups Gruppe(n) mit Rolle „Nur Lesen“ nicht eingespielt.', ['groups' => $this->skippedViewerGroups]);
        }

        if ($this->invalidIbans !== []) {
            $summary .= ' '.$this->invalidIbanWarning();
        }

        return $summary;
    }

    /**
     * Mit welcher Softwareversion das Backup erstellt wurde – samt Warnung, wenn sie
     * neuer ist als die laufende: deren unbekannte Angaben übernimmt der Import nicht.
     */
    private function versionNote(?string $backupVersion): string
    {
        if ($backupVersion === null) {
            return '';
        }

        $note = ' '.__('Erstellt mit Version :version.', ['version' => $backupVersion]);
        $current = AppVersion::current();

        if (AppVersion::isNewer($backupVersion, $current)) {
            $note .= ' '.__('Warnung: Das Backup stammt von einer neueren Version als dieser (:current). Angaben, die diese Version nicht kennt, wurden nicht übernommen.', [
                'current' => $current,
            ]);
        }

        return $note;
    }

    /**
     * Warnung zu übernommenen, aber ungültigen IBANs; nennt höchstens
     * MAX_LISTED_INVALID_IBANS Kontakte, den Rest nur als Anzahl.
     */
    private function invalidIbanWarning(): string
    {
        $listed = array_slice($this->invalidIbans, 0, self::MAX_LISTED_INVALID_IBANS);
        $more = count($this->invalidIbans) - count($listed);
        $names = implode(', ', $listed).($more > 0 ? ' '.__('und :count weitere', ['count' => $more]) : '');

        return __('Warnung: :count ungültige IBAN(s) unverändert übernommen, bitte prüfen: :names.', [
            'count' => count($this->invalidIbans), 'names' => $names,
        ]);
    }

    /**
     * Merkt einen Kontakt für die Warnung vor, wenn seine IBAN angegeben, aber ungültig ist.
     */
    private function noteInvalidIban(?string $iban, string $kind, ?string $name): void
    {
        if ($iban === null || trim($iban) === '' || ValidIban::problem($iban) === null) {
            return;
        }

        $this->invalidIbans[] = trim("{$kind} „".trim((string) $name).'“');
    }

    /**
     * @return array<string, mixed>
     */
    private function exportGroup(Group $group): array
    {
        $group->load('users', 'owner');

        $managementGroups = ManagementGroup::where('user_group_id', $group->id)->orderBy('id')->get();

        return [
            'uuid' => $group->uuid,
            'name' => $group->name,
            'description' => $group->description,
            'owner_email' => $group->owner?->email,
            self::PERSONAL_FLAG => $group->owner?->personalGroup()?->id === $group->id,
            'members' => $group->users->map(fn (User $member) => [
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->pivot->role,
            ])->all(),
            'tenants' => Tenant::where('user_group_id', $group->id)->orderBy('id')->get()
                ->map(fn (Tenant $tenant) => [
                    'ref' => $tenant->id,
                    ...$tenant->only([
                        'salutation', 'last_name', 'first_name', 'company_name', 'street', 'postal_code', 'city',
                        'email', 'mobile_phone', 'iban', 'bic', 'notes',
                    ]),
                    'documents' => $this->documentEntries($tenant->documents()),
                ])->all(),
            'invoice_issuers' => InvoiceIssuer::where('user_group_id', $group->id)->orderBy('id')->get()
                ->map(fn (InvoiceIssuer $issuer) => [
                    'ref' => $issuer->id,
                    ...$issuer->only([
                        'name', 'first_name', 'salutation', 'company_name', 'street', 'postal_code', 'city',
                        'email', 'phone', 'mobile_phone', 'iban', 'bic', 'comment',
                    ]),
                    'accounts' => $issuer->accounts()->orderBy('id')->get()
                        ->map(fn (InvoiceIssuerAccount $account) => [
                            'ref' => $account->id,
                            ...$account->only(['customer_number', 'description', 'direct_debit', 'notes']),
                        ])->all(),
                ])->all(),
            'landlord' => $this->exportLandlord(
                Landlord::where('user_group_id', $group->id)->whereNull('management_group_id')->first()
            ),
            'cost_categories' => CostCategory::where('user_group_id', $group->id)->orderBy('id')->get()
                ->map(fn (CostCategory $category) => $category->only(['name', 'is_relevant_for_billing', 'is_tax_relevant', CostCategory::FIELD_LOAN_REPAYMENT]))
                ->all(),
            'billing_templates' => BillingTemplate::where('user_group_id', $group->id)->orderBy('id')->get()
                ->map(fn (BillingTemplate $template) => $this->exportTemplate($template))->all(),
            // Alle Tags der Gruppe, auch die gerade an keinem Datensatz hängenden.
            'tags' => $group->tags()->orderBy('id')->pluck('name')->all(),
            'document_warnings' => $this->exportDocumentWarnings($group),
            'management_group_entries' => $managementGroups
                ->map(fn (ManagementGroup $managementGroup) => $this->writeManagementGroupEntry($this->exportManagementGroup($managementGroup)))
                ->all(),
        ];
    }

    /**
     * Schreibt eine Verwaltungsgruppe als eigenen Eintrag ins Arbeitsverzeichnis und merkt
     * sich ihre Dateien; liefert den Namen des Eintrags im Archiv.
     *
     * @param  array<string, mixed>  $data
     */
    private function writeManagementGroupEntry(array $data): string
    {
        $name = sprintf(self::MANAGEMENT_GROUP_ENTRY, count($this->dataEntries) + 1);
        $path = $this->exportWork.DIRECTORY_SEPARATOR.$name;

        if (file_put_contents($path, (string) json_encode($data, self::JSON_FLAGS)) === false) {
            throw new \RuntimeException(__('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.'));
        }

        foreach ($this->collectFilePaths($data) as $filePath) {
            $this->exportedFiles[$filePath] = true;
        }

        $entry = BackupArchive::MANAGEMENT_GROUPS_FOLDER.$name;
        $this->dataEntries[$entry] = $path;

        return $entry;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function exportLandlord(?Landlord $landlord): ?array
    {
        return $landlord?->only(self::LANDLORD_FIELDS);
    }

    /**
     * @param  Collection<int, SettlementClaim>  $claims
     * @return array<int, array<string, mixed>>
     */
    private function exportSettlementClaims(Collection $claims): array
    {
        return $claims->map(fn (SettlementClaim $claim) => [
            'billing_interval_ref' => $claim->billing_interval_id,
            'amount' => $claim->amount,
            'date' => $claim->date?->toDateString(),
            'booking_date' => $claim->booking_date?->toDateString(),
            'notes' => $claim->notes,
            'account_ref' => $claim->account_id,
            'file' => $this->fileEntry($claim->file_path, $claim->file_original_name),
            'tags' => $this->tagNames($claim),
        ])->all();
    }

    /**
     * @param  Collection<int, SpecialAdvancePayment>  $payments
     * @return array<int, array<string, mixed>>
     */
    private function exportSpecialAdvancePayments(Collection $payments): array
    {
        return $payments->map(fn (SpecialAdvancePayment $payment) => [
            'billing_interval_ref' => $payment->billing_interval_id,
            'amount' => $payment->amount,
            'date' => $payment->date?->toDateString(),
            'booking_date' => $payment->booking_date?->toDateString(),
            'notes' => $payment->notes,
            'account_ref' => $payment->account_id,
            'file' => $this->fileEntry($payment->file_path, $payment->file_original_name),
        ])->all();
    }

    /**
     * @return list<string>
     */
    private function tagNames(Invoice|SettlementClaim $record): array
    {
        $tags = $record->relationLoaded(self::RELATION_TAGS) ? $record->tags : $record->tags()->orderBy('tags.id')->get();

        return $tags->pluck('name')->all();
    }

    /**
     * Tags zum Mitladen, in derselben Reihenfolge wie tagNames() ohne Mitladen.
     *
     * @return array<string, \Closure>
     */
    private function orderedTags(): array
    {
        return [self::RELATION_TAGS => fn ($query) => $query->orderBy('tags.id')];
    }

    /**
     * Tags einer Rechnung bzw. Forderung wiederherstellen; fehlt der Eintrag (ältere
     * Backups), bleibt der Datensatz ohne Tags.
     *
     * @param  array<string, mixed>  $data
     */
    private function restoreTags(Invoice|SettlementClaim $record, array $data): void
    {
        $names = RecordTags::valid($data['tags'] ?? []);

        if ($names !== []) {
            app(RecordTags::class)->sync($record, $names);
        }
    }

    /**
     * Ids of every Mietvertrag below the given Mieteinheiten – Rechnungen/Kosten
     * können auch direkt einem Mietvertrag zugeordnet sein (costable "lease").
     *
     * @param  Collection<int, int>  $rentalUnitIds
     * @return Collection<int, int>
     */
    private function leaseIdsFor(Collection $rentalUnitIds): Collection
    {
        return Lease::whereIn('rental_unit_id', $rentalUnitIds)->pluck('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function exportManagementGroup(ManagementGroup $managementGroup): array
    {
        $units = $managementGroup->managementUnits()->orderBy('id')->get();

        return [
            'ref' => $managementGroup->id,
            'description' => $managementGroup->description,
            'billing_start' => $managementGroup->billing_start?->toDateString(),
            'kontosystem_enabled' => (bool) $managementGroup->kontosystem_enabled,
            'variable_cost_forecast_mode' => $managementGroup->variable_cost_forecast_mode,
            'default_billing_template' => $managementGroup->defaultBillingTemplate?->name,
            'landlord' => $this->exportLandlord($managementGroup->landlord),
            'cost_categories' => $managementGroup->costCategories->map(fn (CostCategory $category) => [
                'name' => $category->name,
                'is_relevant_for_billing' => (bool) $category->is_relevant_for_billing,
                CostCategory::FIELD_LOAN_REPAYMENT => (bool) $category->is_loan_repayment,
                'allocation_key' => $category->pivot->allocation_key,
            ])->all(),
            'billing_intervals' => $managementGroup->billingIntervals()->orderBy('id')->get()
                ->map(fn (BillingInterval $interval) => [
                    'ref' => $interval->id,
                    'start_date' => $interval->start_date?->toDateString(),
                    'end_date' => $interval->end_date?->toDateString(),
                    'description' => $interval->description,
                ])->all(),
            'accounts' => $managementGroup->accounts()->orderBy('id')->get()
                ->map(fn (Account $account) => [
                    'ref' => $account->id,
                    ...$account->only(['name', Account::FIELD_TYPE, 'description', 'initial_balance', 'is_default']),
                    'start_date' => $account->start_date?->toDateString(),
                ])->all(),
            'account_balance_bookings' => AccountBalanceBooking::whereIn('account_id', $managementGroup->accounts()->pluck('id'))
                ->orderBy('id')->get()
                ->map(fn (AccountBalanceBooking $booking) => [
                    'account_ref' => $booking->account_id,
                    'booking_date' => $booking->booking_date->toDateString(),
                    ...$booking->only(['position', 'balance', 'comment']),
                ])->all(),
            'account_transfers' => AccountTransfer::whereIn('from_account_id', $managementGroup->accounts()->pluck('id'))
                ->orderBy('id')->get()
                ->map(fn (AccountTransfer $transfer) => [
                    'from_ref' => $transfer->from_account_id,
                    'to_ref' => $transfer->to_account_id,
                    'amount' => $transfer->amount,
                    'transfer_date' => $transfer->transfer_date?->toDateString(),
                    'comment' => $transfer->comment,
                    'file' => $this->fileEntry($transfer->file_path, $transfer->file_original_name),
                ])->all(),
            'account_external_repayments' => AccountExternalRepayment::whereIn('account_id', $managementGroup->accounts()->pluck('id'))
                ->orderBy('id')->get()
                ->map(fn (AccountExternalRepayment $repayment) => [
                    'account_ref' => $repayment->account_id,
                    'repayment_date' => $repayment->repayment_date->toDateString(),
                    'amount' => $repayment->amount,
                    'comment' => $repayment->comment,
                    'file' => $this->fileEntry($repayment->file_path, $repayment->file_original_name),
                ])->all(),
            'maintenance_contracts' => $managementGroup->maintenanceContracts()->orderBy('id')->get()
                ->map(fn (MaintenanceContract $contract) => [
                    'name' => $contract->name,
                    'type' => $contract->type,
                    'provider' => $contract->provider,
                    'start_date' => $contract->start_date?->toDateString(),
                    'end_date' => $contract->end_date?->toDateString(),
                ])->all(),
            'management_units' => $units->map(fn (ManagementUnit $unit) => $this->exportManagementUnit($unit))->all(),
            'fixed_assets' => $this->exportFixedAssets($managementGroup),
            'invoice_series' => $this->exportSeries($managementGroup),
            'invoices' => $this->exportInvoices($managementGroup, $units),
            'costs' => $this->exportCosts($managementGroup, $units),
        ];
    }

    /**
     * Anlagegüter mit Verweisen auf Verwaltungseinheit und Rechnung (deren "ref").
     *
     * @return list<array<string, mixed>>
     */
    private function exportFixedAssets(ManagementGroup $managementGroup): array
    {
        return $managementGroup->fixedAssets()->orderBy('id')->get()
            ->map(fn (FixedAsset $asset) => [
                'management_unit_ref' => $asset->management_unit_id,
                'invoice_ref' => $asset->invoice_id,
                ...$asset->only(self::FIXED_ASSET_FIELDS),
                'acquisition_date' => $asset->acquisition_date->toDateString(),
                'disposal_date' => $asset->disposal_date?->toDateString(),
            ])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function exportManagementUnit(ManagementUnit $unit): array
    {
        return [
            'ref' => $unit->id,
            ...$unit->only(['street', 'postal_code', 'city', 'description']),
            'rental_units' => $unit->rentalUnits()->orderBy('id')->get()->map(fn (RentalUnit $rentalUnit) => [
                'ref' => $rentalUnit->id,
                ...$rentalUnit->only(['size', 'type', 'description', 'floor', 'is_relevant_for_billing']),
                'settlement_claims' => $this->exportSettlementClaims(
                    $rentalUnit->settlementClaims()->whereNull('lease_id')->orderBy('id')->get()
                ),
                'leases' => $rentalUnit->leases()->orderBy('id')->get()->map(fn (Lease $lease) => [
                    'ref' => $lease->id,
                    ...collect($lease->only([
                        'start_date', 'end_date', 'rent_adjustment_type', 'cold_rent',
                        'deposit_amount', 'min_term_months', 'notice_period', 'notes', 'is_pre_contract',
                    ]))->map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value)->all(),
                    'coupled_to_lease_ref' => $lease->coupled_to_lease_id,
                    'tenant_refs' => $lease->tenants()->pluck('tenants.id')->all(),
                    'settlement_claims' => $this->exportSettlementClaims($lease->settlementClaims()->orderBy('id')->get()),
                    'special_advance_payments' => $this->exportSpecialAdvancePayments($lease->specialAdvancePayments()->orderBy('id')->get()),
                    'documents' => $this->documentEntries($lease->documents()),
                    'document_checks' => $this->exportDocumentChecks($lease),
                    'intervals' => $lease->leaseIntervals()->orderBy('id')->get()->map(fn (LeaseInterval $interval) => [
                        'ref' => $interval->id,
                        'start_date' => $interval->start_date?->toDateString(),
                        'end_date' => $interval->end_date?->toDateString(),
                        ...$interval->only(['rent_amount', 'occupant_count', 'utility_advance_payment', 'notes']),
                        'rent_payments' => $interval->rentPayments()->with('accounts')->orderBy('id')->get()->map(fn (RentPayment $payment) => [
                            'period_date' => $payment->period_date?->toDateString(),
                            'booking_date' => $payment->booking_date?->toDateString(),
                            ...$payment->only(['amount', 'rent_amount', 'utility_amount']),
                            'accounts' => $payment->accounts
                                ->map(fn (Account $account) => ['ref' => $account->id, 'amount' => $account->pivot->amount])->all(),
                        ])->all(),
                    ])->all(),
                ])->all(),
            ])->all(),
        ];
    }

    /**
     * All invoices belonging to this Verwaltungsgruppe's structure: matched via
     * their costable (the group itself, a unit, or a rental unit) OR – for
     * invoices without a Zuordnung (costable null), like "Concordia"/"F&M" in
     * the test data – via an issuer of the group's Benutzergruppe.
     *
     * @param  Collection<int, ManagementUnit>  $units
     * @return array<int, array<string, mixed>>
     */
    private function exportInvoices(ManagementGroup $managementGroup, $units): array
    {
        $rentalUnitIds = RentalUnit::whereIn('management_unit_id', $units->pluck('id'))->pluck('id');
        $leaseIds = $this->leaseIdsFor($rentalUnitIds);

        $invoices = Invoice::query()
            ->where(function ($query) use ($managementGroup, $units, $rentalUnitIds, $leaseIds) {
                $query->where(fn ($q) => $q->where('costable_type', 'management_group')->where('costable_id', $managementGroup->id))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'management_unit')->whereIn('costable_id', $units->pluck('id')))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'rental_unit')->whereIn('costable_id', $rentalUnitIds))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'lease')->whereIn('costable_id', $leaseIds))
                    ->orWhere(fn ($q) => $q->whereNull('costable_type')->whereHas(
                        'invoiceIssuer',
                        fn ($issuer) => $issuer->where('user_group_id', $managementGroup->user_group_id)
                    ));
            })
            // Alles Benötigte vorab: sonst je Rechnung eine Abfrage für Tags und Termine.
            ->with(['receipts', 'payments', ...$this->orderedTags(), self::RELATION_OCCURRENCES => fn ($query) => $query->orderBy('id')])
            ->orderBy('id')
            ->get();

        return $invoices->map(fn (Invoice $invoice) => [
            'ref' => $invoice->id,
            'issuer_ref' => $invoice->invoice_issuer_id,
            'issuer_account_ref' => $invoice->invoice_issuer_account_id,
            'loan_account_ref' => $invoice->loan_account_id,
            'costable' => $invoice->costable_type !== null
                ? ['type' => $invoice->costable_type, 'ref' => $invoice->costable_id]
                : null,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'booking_date' => $invoice->booking_date?->toDateString(),
            'recurrence_start' => $invoice->recurrence_start?->toDateString(),
            'recurrence_end' => $invoice->recurrence_end?->toDateString(),
            ...$invoice->only([
                'amount', 'effective_amount', 'invoice_number', 'description', 'periodicity', 'disable_amount_cap',
                'amount_segments', Invoice::FIELD_SETTLED_VIA_BILLING,
            ]),
            'files' => $invoice->receipts
                ->map(fn (InvoiceReceipt $receipt) => $this->fileEntry($receipt->file_path, $receipt->original_name))
                ->filter()->values()->all(),
            'tags' => $this->tagNames($invoice),
            'series_ref' => $invoice->invoice_series_id,
            'payments' => $invoice->payments->map(fn (InvoicePayment $payment) => [
                'period_date' => $payment->period_date->toDateString(),
                'payment_date' => $payment->payment_date->toDateString(),
                'amount' => $payment->amount,
                'account_ref' => $payment->account_id,
            ])->all(),
            'occurrences' => $invoice->occurrences
                ->map(fn ($occurrence) => [
                    'occurrence_date' => $occurrence->occurrence_date?->toDateString(),
                    'amount' => $occurrence->amount,
                ])->all(),
        ])->all();
    }

    /**
     * Serien der Verwaltungsgruppe (Konzept.md "#### Serie") – ohne ihre Prognose, die
     * beim Import neu berechnet wird.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportSeries(ManagementGroup $managementGroup): array
    {
        return ManagementGroupCostables::series(ManagementGroupCostables::idsOf($managementGroup))
            ->with('allocations.costCategory')
            ->orderBy('id')
            ->get()
            ->map(fn (InvoiceSeries $series) => [
                'ref' => $series->id,
                'issuer_ref' => $series->invoice_issuer_id,
                'issuer_account_ref' => $series->invoice_issuer_account_id,
                'costable' => ['type' => $series->costable_type, 'ref' => $series->costable_id],
                'description' => $series->description,
                'periodicity' => $series->periodicity,
                'recurrence_start' => $series->recurrence_start?->toDateString(),
                'recurrence_end' => $series->recurrence_end?->toDateString(),
                'allocations' => $series->allocations->map(fn ($allocation) => [
                    'category' => $allocation->costCategory?->name,
                    'amount' => $allocation->amount,
                ])->all(),
            ])->all();
    }

    /**
     * @param  Collection<int, ManagementUnit>  $units
     * @return array<int, array<string, mixed>>
     */
    private function exportCosts(ManagementGroup $managementGroup, $units): array
    {
        $rentalUnitIds = RentalUnit::whereIn('management_unit_id', $units->pluck('id'))->pluck('id');
        $leaseIds = $this->leaseIdsFor($rentalUnitIds);

        $costs = Cost::query()
            ->where(function ($query) use ($managementGroup, $units, $rentalUnitIds, $leaseIds) {
                $query->where(fn ($q) => $q->where('costable_type', 'management_group')->where('costable_id', $managementGroup->id))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'management_unit')->whereIn('costable_id', $units->pluck('id')))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'rental_unit')->whereIn('costable_id', $rentalUnitIds))
                    ->orWhere(fn ($q) => $q->where('costable_type', 'lease')->whereIn('costable_id', $leaseIds));
            })
            // Die Prognose einer Serie wird beim Import neu berechnet (SeriesForecast).
            ->whereNull('invoice_series_id')
            ->with('costCategory')
            ->orderBy('id')
            ->get();

        return $costs->map(fn (Cost $cost) => [
            'invoice_ref' => $cost->invoice_id,
            'costable' => ['type' => $cost->costable_type, 'ref' => $cost->costable_id],
            'billing_interval_ref' => $cost->billing_interval_id,
            'category' => $cost->costCategory?->name,
            'amount' => $cost->amount,
            'period_date' => $cost->period_date?->toDateString(),
            'note' => $cost->note,
        ])->all();
    }

    /**
     * Spielt eine Gruppe ein; false, wenn sie beim Ersetzen nicht angefasst wird (sie
     * gehört jemand anderem).
     *
     * @param  array<string, mixed>  $groupData
     */
    private function importGroup(?User $importer, array $groupData, bool $isFull): bool
    {
        // Beim Benutzer-Import gehört die neu angelegte Gruppe immer dem
        // Importierenden – wie bei einer Gruppe, die er in der Oberfläche anlegt.
        // Ein Gesamt-Backup ohne Besitzer (nur Artisan) bekommt den Administrator.
        $owner = $isFull && isset($groupData['owner_email'])
            ? $this->findOrCreateUser($groupData['owner_email'], $groupData['owner_email'])
            : ($importer ?? $this->replacement->administrator());

        if ($owner === null) {
            return false;
        }

        $group = $this->targetGroup($owner, $groupData, $isFull);

        if ($group === null) {
            return false;
        }

        if ($isFull || ($importer !== null && $this->wasGroupAdmin($importer, $groupData))) {
            $this->restoreMemberships($group, $groupData['members'] ?? [], $isFull);
        }

        if (! $isFull && $importer !== null && ! $group->users()->where('users.id', $importer->id)->exists()) {
            // Beim Selbst-Import muss der Importierende seine Gruppe auch wieder
            // verwalten können – auch wenn er im Backup nur Mitglied war oder die
            // Mitgliederliste ihn (z. B. nach einer E-Mail-Änderung) nicht enthält.
            $group->users()->attach($importer->id, ['role' => GroupRole::Admin->value]);
        }

        foreach ($groupData['tenants'] ?? [] as $tenantData) {
            $tenant = Tenant::create([
                'user_group_id' => $group->id,
                ...collect($tenantData)->only([
                    'salutation', 'last_name', 'first_name', 'company_name', 'street', 'postal_code', 'city',
                    'email', 'mobile_phone', 'iban', 'bic', 'notes',
                ])->all(),
            ]);
            $this->noteInvalidIban($tenant->iban, __('Mieter'), trim("{$tenant->first_name} {$tenant->last_name}"));
            $this->restoreDocuments($tenant->documents(), $tenantData['documents'] ?? [], FileStorage::TENANT_DOCUMENTS);
            $this->tenantMap[$tenantData['ref']] = $tenant->id;
        }

        foreach ($groupData['invoice_issuers'] ?? [] as $issuerData) {
            $issuer = InvoiceIssuer::create([
                'user_group_id' => $group->id,
                ...collect($issuerData)->only([
                    'name', 'first_name', 'salutation', 'company_name', 'street', 'postal_code', 'city',
                    'email', 'phone', 'mobile_phone', 'iban', 'bic', 'comment',
                ])->all(),
            ]);
            $this->issuerMap[$issuerData['ref']] = $issuer->id;
            $this->noteInvalidIban($issuer->iban, __('Rechnungssteller'), $issuer->name);

            foreach ($issuerData['accounts'] ?? [] as $accountData) {
                $account = InvoiceIssuerAccount::create([
                    'invoice_issuer_id' => $issuer->id,
                    ...collect($accountData)->only(['customer_number', 'description', 'direct_debit', 'notes'])->all(),
                ]);
                $this->issuerAccountMap[$accountData['ref']] = $account->id;
            }
        }

        $this->importLandlord($groupData['landlord'] ?? null, ['user_group_id' => $group->id, 'management_group_id' => null]);

        foreach ($groupData['cost_categories'] ?? [] as $categoryData) {
            $this->resolveOrCreateCostCategory($group, $categoryData['name'], [
                'is_relevant_for_billing' => (bool) ($categoryData['is_relevant_for_billing'] ?? false),
                'is_tax_relevant' => (bool) ($categoryData['is_tax_relevant'] ?? true),
                CostCategory::FIELD_LOAN_REPAYMENT => (bool) ($categoryData[CostCategory::FIELD_LOAN_REPAYMENT] ?? false),
            ]);
        }

        foreach ($groupData['billing_templates'] ?? [] as $templateData) {
            $this->importTemplate($templateData, [
                'user_group_id' => $group->id,
                ...collect($templateData)->only(self::TEMPLATE_FIELDS)->all(),
            ]);
        }

        // Nur die Tags dieser Gruppe – keine Obergrenze je Datensatz.
        $groupTags = is_array($groupData['tags'] ?? null) ? $groupData['tags'] : [];
        foreach (array_chunk($groupTags, RecordTags::MAX_PER_RECORD) as $chunk) {
            foreach (RecordTags::valid($chunk) as $tagName) {
                app(RecordTags::class)->findOrCreate($group->id, $tagName);
            }
        }

        $this->restoreDocumentWarnings($group, $groupData['document_warnings'] ?? []);

        foreach ($this->archive->managementGroups($groupData) as $managementGroupData) {
            $this->importManagementGroup($group, $managementGroupData);
        }

        return true;
    }

    /**
     * Die Gruppe, in die $groupData kommt; null, wenn sie nicht angefasst wird.
     *
     * Hinzufügen: die vorhandene persönliche Gruppe (siehe personalTarget()), sonst eine
     * neue. Ersetzen (Benutzer-Backup): die eigene Gruppe mit derselben Kennung bzw. die
     * persönliche wird geleert und neu befüllt; gehört die Kennung einer fremden Gruppe,
     * bleibt sie unberührt. Ersetzen (Gesamt-Backup): Der Stand ist schon geleert
     * (BackupReplacement::prepareFullRestore()), es bleibt beim Hinzufügen.
     *
     * @param  array<string, mixed>  $groupData
     */
    private function targetGroup(User $owner, array $groupData, bool $isFull): ?Group
    {
        $personal = $this->personalTarget($owner, $groupData, $isFull);
        $uuid = is_string($groupData['uuid'] ?? null) && Str::isUuid($groupData['uuid']) ? $groupData['uuid'] : null;

        if ($this->replace && ! $isFull) {
            $existing = $personal ?? ($uuid === null ? null : Group::where('uuid', $uuid)->first());

            if ($existing !== null && $existing->owner_id === $owner->id) {
                $this->replacedGroups++;

                return $this->replacement->recreate($existing, $groupData);
            }

            if ($existing !== null) {
                $this->untouchedGroups++;

                return null;
            }

            $this->createdGroups++;
        }

        if ($personal !== null) {
            // Nach dem Leeren für ein Gesamt-Backup bekommt die persönliche Gruppe ihre
            // Kennung aus dem Backup zurück.
            if ($this->replace) {
                $this->replacement->adoptUuid($personal, $uuid);
            }

            return $personal;
        }

        $group = Group::create([
            'name' => $groupData['name'],
            'description' => $groupData['description'] ?? null,
            'owner_id' => $owner->id,
        ]);
        $this->replacement->adoptUuid($group, $uuid);

        return $group;
    }

    /**
     * Ob der Importierende laut Backup Admin dieser Gruppe war.
     *
     * @param  array<string, mixed>  $groupData
     */
    /**
     * Die vorhandene persönliche Gruppe des Besitzers, wenn $groupData die
     * persönliche Gruppe ist – statt einer zweiten "Gruppe von …". Beim
     * Benutzer-Import gilt das nur für die persönliche Gruppe dessen, der das
     * Backup erstellt hat (persönliche Gruppen anderer, in denen er Mitglied war,
     * werden eigene Gruppen des Importierenden). null: neue Gruppe anlegen.
     *
     * @param  array<string, mixed>  $groupData
     */
    private function personalTarget(User $owner, array $groupData, bool $isFull): ?Group
    {
        if (($groupData[self::PERSONAL_FLAG] ?? false) !== true) {
            return null;
        }

        $groupOwner = strtolower(trim((string) ($groupData['owner_email'] ?? '')));

        if (! $isFull && ($groupOwner === '' || $groupOwner !== $this->exporterEmail)) {
            return null;
        }

        return $owner->personalGroup();
    }

    private function wasGroupAdmin(User $importer, array $groupData): bool
    {
        return $this->memberRole($groupData, $importer->email) === GroupRole::Admin;
    }

    /**
     * Die Rolle laut Backup: die des Importierenden, sonst die dessen, der das Backup
     * erstellt hat. Steht keiner von beiden in der Mitgliederliste (z. B. nach einer
     * E-Mail-Änderung), gilt die Gruppe als schreibbar – wie bisher.
     *
     * @param  array<string, mixed>  $groupData
     */
    private function backupRole(User $importer, array $groupData): GroupRole
    {
        return $this->memberRole($groupData, $importer->email)
            ?? $this->memberRole($groupData, $this->exporterEmail)
            ?? GroupRole::Admin;
    }

    /**
     * @param  array<string, mixed>  $groupData
     */
    private function memberRole(array $groupData, string $email): ?GroupRole
    {
        foreach ($groupData['members'] ?? [] as $member) {
            if ($email !== '' && strtolower(trim((string) ($member['email'] ?? ''))) === $email) {
                return GroupRole::fromPivot($member['role'] ?? null);
            }
        }

        return null;
    }

    /**
     * Mitglieder mit ihrer damaligen Rolle wieder eintragen. Fehlende Konten legt
     * nur der Gesamt-Import des Administrators an (findOrCreateUser()); ein
     * Benutzer-Import überspringt sie.
     *
     * @param  array<int, array<string, mixed>>  $members
     */
    private function restoreMemberships(Group $group, array $members, bool $isFull): void
    {
        foreach ($members as $member) {
            $email = strtolower(trim((string) ($member['email'] ?? '')));

            if ($email === '') {
                continue;
            }

            $memberUser = $isFull
                ? $this->findOrCreateUser($email, $member['name'] ?? $email)
                : User::where('email', $email)->first();

            if ($memberUser === null) {
                $this->skippedMembers++;

                continue;
            }

            $role = in_array($member['role'] ?? null, GroupRole::values(), true) ? $member['role'] : GroupRole::User->value;
            $group->users()->syncWithoutDetaching([$memberUser->id => ['role' => $role]]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @param  array{user_group_id: ?int, management_group_id: ?int}  $owner
     */
    private function importLandlord(?array $data, array $owner): void
    {
        if ($data === null) {
            return;
        }

        $landlord = Landlord::updateOrCreate($owner, collect($data)->only(self::LANDLORD_FIELDS)->all());
        $this->noteInvalidIban($landlord->iban, __('Vermieter'), $landlord->name);
    }

    /**
     * Gruppeneigene Vorlage gleichen Namens vor einer systemweiten – nach dem
     * Gruppen-Import existieren beide, wenn die Vorlage auch systemweit vorkommt.
     */
    private function resolveBillingTemplateId(Group $group, ?string $name): ?int
    {
        if ($name === null) {
            return null;
        }

        return BillingTemplate::where('name', $name)->where('user_group_id', $group->id)->value('id')
            ?? BillingTemplate::where('name', $name)->whereNull('user_group_id')->value('id');
    }

    /**
     * Sondervorauszahlungen eines Mietvertrags; eine ohne bekanntes Abrechnungsintervall
     * wird wie eine Forderung übergangen.
     *
     * @param  array<int, array<string, mixed>>  $payments
     */
    private function importSpecialAdvancePayments(array $payments, Lease $lease): void
    {
        foreach ($payments as $paymentData) {
            $billingIntervalId = $this->billingIntervalMap[$paymentData['billing_interval_ref'] ?? null] ?? null;

            if ($billingIntervalId === null) {
                continue;
            }

            SpecialAdvancePayment::create([
                'lease_id' => $lease->id,
                'billing_interval_id' => $billingIntervalId,
                ...collect($paymentData)->only(['amount', 'date', 'booking_date', 'notes'])->all(),
                'account_id' => isset($paymentData['account_ref']) ? ($this->accountMap[$paymentData['account_ref']] ?? null) : null,
                ...$this->restoreReceipt($paymentData, FileStorage::SPECIAL_ADVANCE_PAYMENTS),
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $claims
     * @param  array{lease_id: ?int, rental_unit_id: ?int}  $owner
     */
    private function importSettlementClaims(array $claims, array $owner): void
    {
        foreach ($claims as $claimData) {
            $billingIntervalId = $this->billingIntervalMap[$claimData['billing_interval_ref']] ?? null;

            if ($billingIntervalId === null) {
                continue;
            }

            $claim = SettlementClaim::create([
                ...$owner,
                'billing_interval_id' => $billingIntervalId,
                ...collect($claimData)->only(['amount', 'date', 'booking_date', 'notes'])->all(),
                // Ohne Konto im Backup (vor Version 5) gilt das Defaultkonto (SettlementClaim).
                'account_id' => isset($claimData['account_ref']) ? ($this->accountMap[$claimData['account_ref']] ?? null) : null,
                ...$this->restoreReceipt($claimData, FileStorage::SETTLEMENT_CLAIMS),
            ]);
            $this->restoreTags($claim, $claimData);
        }
    }

    /**
     * Kopplungen ("Mietvertrag: <ref>") können auf einen später exportierten
     * Mietvertrag zeigen und werden daher erst aufgelöst, wenn alle Mietverträge
     * der Verwaltungsgruppe angelegt sind.
     */
    private function resolvePendingCouplings(): void
    {
        foreach ($this->pendingCouplings as $coupling) {
            $targetId = $this->leaseMap[$coupling['ref']] ?? null;

            if ($targetId !== null) {
                Lease::withoutEvents(fn () => Lease::whereKey($coupling['lease'])->update(['coupled_to_lease_id' => $targetId]));
            }
        }

        $this->pendingCouplings = [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importManagementGroup(Group $group, array $data): void
    {
        $templateId = $this->resolveBillingTemplateId($group, $data['default_billing_template'] ?? null);

        // Ohne Events: der ManagementGroupObserver würde sonst ein eigenes
        // initiales BillingInterval anlegen – die Intervalle kommen hier
        // vollständig aus dem Backup.
        $managementGroup = ManagementGroup::withoutEvents(fn () => ManagementGroup::create([
            'description' => $data['description'],
            'billing_start' => $data['billing_start'] ?? null,
            'kontosystem_enabled' => (bool) ($data['kontosystem_enabled'] ?? false),
            'variable_cost_forecast_mode' => $data['variable_cost_forecast_mode'] ?? ManagementGroup::VARIABLE_FORECAST_LAST_BOOKING,
            'default_billing_template_id' => $templateId,
            'user_group_id' => $group->id,
        ]));
        $this->managementGroupMap[$data['ref']] = $managementGroup->id;
        $this->importLandlord($data['landlord'] ?? null, ['user_group_id' => null, 'management_group_id' => $managementGroup->id]);

        foreach ($data['cost_categories'] ?? [] as $categoryData) {
            $category = $this->resolveOrCreateCostCategory($group, $categoryData['name'], [
                'is_relevant_for_billing' => (bool) ($categoryData['is_relevant_for_billing'] ?? false),
                CostCategory::FIELD_LOAN_REPAYMENT => (bool) ($categoryData[CostCategory::FIELD_LOAN_REPAYMENT] ?? false),
            ]);
            $managementGroup->costCategories()
                ->syncWithoutDetaching([$category->id => ['allocation_key' => $categoryData['allocation_key'] ?? null]]);
        }

        foreach ($data['billing_intervals'] ?? [] as $intervalData) {
            $interval = BillingInterval::create([
                'management_group_id' => $managementGroup->id,
                'start_date' => $intervalData['start_date'],
                'end_date' => $intervalData['end_date'],
                'description' => $intervalData['description'] ?? null,
            ]);
            $this->billingIntervalMap[$intervalData['ref']] = $interval->id;
        }

        foreach ($data['accounts'] ?? [] as $accountData) {
            $account = Account::create([
                'management_group_id' => $managementGroup->id,
                // Ältere Backups ohne Kontoart: Bankkonto (Standardwert).
                ...collect($accountData)->only(['name', Account::FIELD_TYPE, 'description', 'initial_balance', 'is_default', 'start_date'])->all(),
            ]);
            $this->accountMap[$accountData['ref']] = $account->id;
        }

        foreach ($data['maintenance_contracts'] ?? [] as $contractData) {
            MaintenanceContract::create([
                'management_group_id' => $managementGroup->id,
                ...collect($contractData)->only(['name', 'type', 'provider', 'start_date', 'end_date'])->all(),
            ]);
        }

        foreach ($data['management_units'] ?? [] as $unitData) {
            $this->importManagementUnit($managementGroup, $unitData);
        }

        $this->resolvePendingCouplings();

        foreach ($data['account_transfers'] ?? [] as $transferData) {
            $from = $this->accountMap[$transferData['from_ref']] ?? null;
            $to = $this->accountMap[$transferData['to_ref']] ?? null;

            if ($from === null || $to === null) {
                continue;
            }

            AccountTransfer::create([
                'from_account_id' => $from,
                'to_account_id' => $to,
                'amount' => $transferData['amount'],
                'transfer_date' => $transferData['transfer_date'],
                'comment' => $transferData['comment'] ?? null,
                ...$this->restoreReceipt($transferData, FileStorage::ACCOUNT_TRANSFERS),
            ]);
        }

        foreach ($data['account_external_repayments'] ?? [] as $repaymentData) {
            $accountId = $this->accountMap[$repaymentData['account_ref'] ?? null] ?? null;

            if ($accountId === null) {
                continue;
            }

            AccountExternalRepayment::create([
                'account_id' => $accountId,
                ...collect($repaymentData)->only([AccountExternalRepayment::FIELD_REPAYMENT_DATE, AccountExternalRepayment::FIELD_AMOUNT, 'comment'])->all(),
                ...$this->restoreReceipt($repaymentData, FileStorage::EXTERNAL_REPAYMENTS),
            ]);
        }

        foreach ($data['invoice_series'] ?? [] as $seriesData) {
            $this->importSeries($group, $seriesData);
        }

        foreach ($data['invoices'] ?? [] as $invoiceData) {
            $this->importInvoice($invoiceData);
        }

        foreach ($data['costs'] ?? [] as $costData) {
            $this->importCost($group, $costData);
        }

        $this->refreshImportedSeries();
        $this->importFixedAssets($managementGroup, $data['fixed_assets'] ?? []);

        $this->completeAccountStartDates($managementGroup);
        $this->importBalanceBookings($data['account_balance_bookings'] ?? []);
    }

    /**
     * Anlagegüter nach denselben Regeln wie Web und API (FixedAssets) – ein Backup ist
     * eine Eingabe des Benutzers. Verweise auf Verwaltungseinheiten und Rechnungen, die
     * nicht im Backup stehen, entfallen.
     *
     * @param  list<array<string, mixed>>  $assets
     */
    private function importFixedAssets(ManagementGroup $managementGroup, array $assets): void
    {
        $service = app(FixedAssets::class);

        foreach ($assets as $assetData) {
            if (! is_array($assetData)) {
                continue;
            }

            $values = [
                ...collect($assetData)->only([...self::FIXED_ASSET_FIELDS, 'acquisition_date', 'disposal_date'])->all(),
                'management_unit_id' => $this->managementUnitMap[$assetData['management_unit_ref'] ?? null] ?? null,
                'invoice_id' => $this->invoiceMap[$assetData['invoice_ref'] ?? null] ?? null,
            ];

            try {
                $service->create($managementGroup, $service->validate($managementGroup, $values));
            } catch (ValidationException $exception) {
                throw new \RuntimeException(__('Ungültiges Anlagegut im Backup: :message', ['message' => implode(' ', $exception->validator->errors()->all())]), previous: $exception);
            }
        }
    }

    /**
     * Ein Backup von vor dem Startdatum der Konten: Wie die Migration beginnt ein Konto am
     * frühesten Tag, an dem auf ihm gebucht ist, sonst heute.
     */
    private function completeAccountStartDates(ManagementGroup $managementGroup): void
    {
        foreach ($managementGroup->accounts()->whereNull('start_date')->get() as $account) {
            $account->update([
                'start_date' => AccountBookingRules::earliestBookingDate($account->id) ?? now()->toDateString(),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $bookings
     */
    private function importBalanceBookings(array $bookings): void
    {
        foreach ($bookings as $bookingData) {
            $accountId = $this->accountMap[$bookingData['account_ref'] ?? null] ?? null;

            if ($accountId === null) {
                continue;
            }

            AccountBalanceBooking::create([
                'account_id' => $accountId,
                ...collect($bookingData)->only(['booking_date', 'position', 'balance', 'comment'])->all(),
            ]);
        }
    }

    /**
     * Resolves a Kosten-Kategorie by name to one this Group can already see
     * (systemweit oder bereits eigene, siehe CostCategory::scopeVisibleTo()) statt sie
     * zu duplizieren; nur wenn keine davon existiert, wird eine neue, auf diese Gruppe
     * beschränkte Kategorie angelegt.
     *
     * @param  array<string, mixed>  $attributesIfCreated
     */
    private function resolveOrCreateCostCategory(Group $group, string $name, array $attributesIfCreated): CostCategory
    {
        $category = CostCategory::where('name', $name)
            ->where(fn ($q) => $q->whereNull('user_group_id')->orWhere('user_group_id', $group->id))
            ->first();

        return $category ?? CostCategory::create(['user_group_id' => $group->id, 'name' => $name, ...$attributesIfCreated]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importManagementUnit(ManagementGroup $managementGroup, array $data): void
    {
        $unit = ManagementUnit::create([
            'management_group_id' => $managementGroup->id,
            ...collect($data)->only(['street', 'postal_code', 'city', 'description'])->all(),
        ]);
        $this->managementUnitMap[$data['ref']] = $unit->id;

        foreach ($data['rental_units'] ?? [] as $rentalUnitData) {
            $rentalUnit = RentalUnit::create([
                'management_unit_id' => $unit->id,
                ...collect($rentalUnitData)->only(['size', 'type', 'description', 'floor', 'is_relevant_for_billing'])->all(),
            ]);
            $this->rentalUnitMap[$rentalUnitData['ref']] = $rentalUnit->id;
            $this->importSettlementClaims($rentalUnitData['settlement_claims'] ?? [], ['lease_id' => null, 'rental_unit_id' => $rentalUnit->id]);

            foreach ($rentalUnitData['leases'] ?? [] as $leaseData) {
                $this->importLease($rentalUnit, $leaseData);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importLease(RentalUnit $rentalUnit, array $data): void
    {
        // Ohne Events: der LeaseObserver würde sonst ein eigenes erstes
        // LeaseInterval anlegen – die Intervalle kommen aus dem Backup.
        $lease = Lease::withoutEvents(fn () => Lease::create([
            'rental_unit_id' => $rentalUnit->id,
            ...collect($data)->only([
                'start_date', 'end_date', 'rent_adjustment_type', 'cold_rent',
                'deposit_amount', 'min_term_months', 'notice_period', 'notes', 'is_pre_contract',
            ])->all(),
        ]));

        if (isset($data['ref'])) {
            $this->leaseMap[$data['ref']] = $lease->id;
        }

        if (isset($data['coupled_to_lease_ref'])) {
            $this->pendingCouplings[] = ['lease' => $lease->id, 'ref' => $data['coupled_to_lease_ref']];
        }

        $this->importSettlementClaims($data['settlement_claims'] ?? [], ['lease_id' => $lease->id, 'rental_unit_id' => null]);
        $this->importSpecialAdvancePayments($data['special_advance_payments'] ?? [], $lease);

        $tenantIds = collect($data['tenant_refs'] ?? [])
            ->map(fn ($ref) => $this->tenantMap[$ref] ?? null)
            ->filter()
            ->all();
        $lease->tenants()->sync($tenantIds);

        $this->restoreDocuments($lease->documents(), $data['documents'] ?? [], FileStorage::LEASE_DOCUMENTS);
        $this->restoreDocumentChecks($lease, $data['document_checks'] ?? []);

        foreach ($data['intervals'] ?? [] as $intervalData) {
            $interval = LeaseInterval::create([
                'lease_id' => $lease->id,
                ...collect($intervalData)->only([
                    'start_date', 'end_date', 'rent_amount', 'occupant_count', 'utility_advance_payment', 'notes',
                ])->all(),
            ]);

            foreach ($intervalData['rent_payments'] ?? [] as $paymentData) {
                $payment = RentPayment::create([
                    'lease_interval_id' => $interval->id,
                    ...collect($paymentData)->only([
                        'period_date', 'amount', 'rent_amount', 'utility_amount', 'booking_date',
                    ])->all(),
                ]);

                $this->attachAccountAmounts($payment->accounts(), $paymentData['accounts'] ?? []);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importInvoice(array $data): void
    {
        $issuerId = $this->issuerMap[$data['issuer_ref']] ?? null;

        if ($issuerId === null) {
            return;
        }

        $costable = $data['costable'] ?? null;
        [$costableType, $costableId] = $costable !== null
            ? $this->resolveCostable($costable['type'], $costable['ref'])
            : [null, null];

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuerId,
            'invoice_issuer_account_id' => isset($data['issuer_account_ref'])
                ? ($this->issuerAccountMap[$data['issuer_account_ref']] ?? null)
                : null,
            'costable_type' => $costableType,
            'costable_id' => $costableId,
            InvoiceSeries::FIELD_SERIES => isset($data['series_ref']) ? ($this->seriesMap[$data['series_ref']] ?? null) : null,
            Invoice::FIELD_LOAN_ACCOUNT => isset($data['loan_account_ref']) ? ($this->accountMap[$data['loan_account_ref']] ?? null) : null,
            ...collect($data)->only([
                'amount', 'effective_amount', 'invoice_number', 'invoice_date', 'booking_date', 'description',
                'periodicity', 'recurrence_start', 'recurrence_end', 'disable_amount_cap', 'amount_segments',
                // Fehlt in älteren Backups: dann Vorbelegung nach der Zuordnung (InvoiceObserver).
                Invoice::FIELD_SETTLED_VIA_BILLING,
            ])->all(),
        ]);
        $this->invoiceMap[$data['ref']] = $invoice->id;
        $this->importInvoiceReceipts($invoice, $data);
        $this->restoreTags($invoice, $data);

        foreach ($data['occurrences'] ?? [] as $occurrenceData) {
            $invoice->occurrences()->create([
                'occurrence_date' => $occurrenceData['occurrence_date'],
                'amount' => $occurrenceData['amount'],
            ]);
        }

        foreach ($data['payments'] ?? [] as $paymentData) {
            $invoice->payments()->create([
                'period_date' => $paymentData['period_date'],
                'payment_date' => $paymentData['payment_date'],
                'amount' => $paymentData['amount'],
                'account_id' => isset($paymentData['account_ref']) ? ($this->accountMap[$paymentData['account_ref']] ?? null) : null,
            ]);
        }
    }

    /**
     * Serie ohne Prognose anlegen; die Prognose folgt nach den Rechnungen und Kostenzeilen
     * (refreshImportedSeries()). Ohne Rechnungssteller oder Zuordnung entfällt sie.
     *
     * @param  array<string, mixed>  $data
     */
    private function importSeries(Group $group, array $data): void
    {
        $issuerId = $this->issuerMap[$data['issuer_ref'] ?? null] ?? null;
        [$costableType, $costableId] = isset($data['costable']['type'], $data['costable']['ref'])
            ? $this->resolveCostable($data['costable']['type'], $data['costable']['ref'])
            : [null, null];

        if ($issuerId === null || $costableType === null || ! in_array($data['periodicity'] ?? null, InvoiceSeries::PERIODICITIES, true)) {
            return;
        }

        $series = InvoiceSeries::create([
            'invoice_issuer_id' => $issuerId,
            'invoice_issuer_account_id' => isset($data['issuer_account_ref']) ? ($this->issuerAccountMap[$data['issuer_account_ref']] ?? null) : null,
            'costable_type' => $costableType,
            'costable_id' => $costableId,
            ...collect($data)->only(['description', 'periodicity', 'recurrence_start', 'recurrence_end'])->all(),
        ]);

        foreach ($data['allocations'] ?? [] as $allocation) {
            if (! empty($allocation['category'])) {
                $series->allocations()->firstOrCreate(
                    ['cost_category_id' => $this->resolveOrCreateCostCategory($group, $allocation['category'], [])->id],
                    ['amount' => $allocation['amount'] ?? 0],
                );
            }
        }

        $this->seriesMap[$data['ref']] = $series->id;
    }

    private function refreshImportedSeries(): void
    {
        $forecast = app(SeriesForecast::class);

        foreach (InvoiceSeries::whereIn('id', array_values($this->seriesMap))->get() as $series) {
            $forecast->refresh($series);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function importCost(Group $group, array $data): void
    {
        [$costableType, $costableId] = $this->resolveCostable($data['costable']['type'], $data['costable']['ref']);
        $categoryId = isset($data['category']) ? $this->resolveOrCreateCostCategory($group, $data['category'], [])->id : null;
        $billingIntervalId = $this->billingIntervalMap[$data['billing_interval_ref']] ?? null;

        if ($costableType === null || $categoryId === null || $billingIntervalId === null) {
            return;
        }

        $cost = Cost::create([
            'invoice_id' => isset($data['invoice_ref']) ? ($this->invoiceMap[$data['invoice_ref']] ?? null) : null,
            'costable_type' => $costableType,
            'costable_id' => $costableId,
            'billing_interval_id' => $billingIntervalId,
            'cost_category_id' => $categoryId,
            'amount' => $data['amount'],
            'period_date' => $data['period_date'],
            'note' => $data['note'] ?? null,
        ]);

        $this->importLegacyCostBooking($cost, $data);
    }

    /**
     * Backup vor Version 4: Eine gebuchte Kostenzeile wird zu Zahlungen ihres Termins am
     * Buchungsdatum – je Konto mit dessen Betrag, ohne Konto über den Betrag der Zeile
     * (wie die Migration create_invoice_payments_table).
     *
     * @param  array<string, mixed>  $data
     */
    private function importLegacyCostBooking(Cost $cost, array $data): void
    {
        if (empty($data['booking_date']) || $cost->invoice_id === null) {
            return;
        }

        $parts = [];
        foreach ($data['accounts'] ?? [] as $entry) {
            $accountId = $this->accountMap[$entry['ref']] ?? null;

            if ($accountId !== null) {
                $parts[] = [$accountId, (float) $entry['amount']];
            }
        }

        $rest = round((float) $cost->amount - array_sum(array_column($parts, 1)), InvoiceTerms::DECIMALS);
        if (abs($rest) > InvoiceTerms::EPSILON) {
            $parts[] = [null, $rest];
        }

        foreach ($parts as [$accountId, $amount]) {
            InvoicePayment::create([
                'invoice_id' => $cost->invoice_id,
                'period_date' => $cost->period_date,
                'payment_date' => $data['booking_date'],
                'amount' => $amount,
                'account_id' => $accountId,
            ]);
        }
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private function resolveCostable(string $type, int|string $ref): array
    {
        $id = match ($type) {
            'management_group' => $this->managementGroupMap[$ref] ?? null,
            'management_unit' => $this->managementUnitMap[$ref] ?? null,
            'rental_unit' => $this->rentalUnitMap[$ref] ?? null,
            'lease' => $this->leaseMap[$ref] ?? null,
            default => null,
        };

        return $id !== null ? [$type, $id] : [null, null];
    }

    /**
     * @param  BelongsToMany<Account, covariant \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, array{ref: int|string, amount: mixed}>  $entries
     */
    private function attachAccountAmounts($relation, array $entries): void
    {
        foreach ($entries as $entry) {
            $accountId = $this->accountMap[$entry['ref']] ?? null;

            if ($accountId !== null) {
                $relation->attach($accountId, ['amount' => $entry['amount']]);
            }
        }
    }

    /**
     * Users are matched by e-mail. A missing one is recreated with the password
     * hash from the full backup ($userData, see exportFull()); without a usable
     * hash (older backup, other hashing configuration, a member only listed in a
     * group) the account is locked: random password and forced change until a new
     * one is set ("Passwort vergessen" or php artisan hv:password). Never an empty password – anyone knowing the
     * address could log in with it.
     *
     * @param  array<string, mixed>  $userData  Eintrag aus "users" des Gesamt-Backups
     */
    private function findOrCreateUser(string $email, string $name, array $userData = []): User
    {
        $email = strtolower($email);
        $user = User::where('email', $email)->first();

        if ($user !== null) {
            if ($this->replace && $userData !== []) {
                $this->replacement->updateUser($user, $userData, $this->restorableHash($userData['password_hash'] ?? null), $this->importer);
            }

            return $user;
        }

        $hash = $this->restorableHash($userData['password_hash'] ?? null);
        $themeSlug = is_string($userData['theme_slug'] ?? null) ? $userData['theme_slug'] : null;

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => $hash ?? Str::password(self::LOCKED_PASSWORD_LENGTH),
            'theme_id' => $themeSlug !== null ? Theme::where('slug', $themeSlug)->value('id') : null,
        ]);
        $user->must_change_password = $hash === null || (bool) ($userData['must_change_password'] ?? false);
        $user->save();

        return $user;
    }

    /**
     * Der Hash aus dem Backup, wenn er zur Hash-Konfiguration dieses Systems passt
     * (sonst lehnt das Modell ihn ab); null, wenn er fehlt oder nicht passt.
     */
    private function restorableHash(mixed $hash): ?string
    {
        if (! is_string($hash) || $hash === '' || ! Hash::isHashed($hash)) {
            return null;
        }

        return Hash::verifyConfiguration($hash) ? $hash : null;
    }

    /**
     * @return array{path: string, original_name: ?string}|null
     */
    /**
     * Eine Vorlage samt Kopf-, Fußbild und weiteren Bildern (Dateien im ZIP unter files/).
     *
     * @return array<string, mixed>
     */
    private function exportTemplate(BillingTemplate $template): array
    {
        return [
            ...$template->only(self::TEMPLATE_FIELDS),
            'header_image' => $this->fileEntry($template->header_image_path, null),
            'footer_image' => $this->fileEntry($template->footer_image_path, null),
            'images' => $template->images()->get()
                ->map(fn (BillingTemplateImage $image) => ['name' => $image->name, 'file' => $this->fileEntry($image->file_path, $image->original_name)])
                ->filter(fn (array $image) => $image['file'] !== null)
                ->values()->all(),
        ];
    }

    /**
     * Dokumente eines Mietvertrags oder Mieters als Dateieinträge des Backups;
     * Dokumente, deren Datei fehlt, entfallen.
     *
     * @param  HasMany<LeaseDocument, Lease>|HasMany<TenantDocument, Tenant>  $documents
     * @return list<array<string, mixed>>
     */
    private function documentEntries(HasMany $documents): array
    {
        return $documents->orderBy('id')->get()
            ->map(function (LeaseDocument|TenantDocument $document) {
                $entry = $this->fileEntry($document->file_path, $document->original_name);

                // Platzhalter und Beschreibung nur bei Mietvertragsdokumenten (Konzept.md "#### Dokumente").
                return $entry !== null && $document instanceof LeaseDocument
                    ? [...$entry, 'slot' => $document->slot?->value, 'description' => $document->description]
                    : $entry;
            })
            ->filter()->values()->all();
    }

    /**
     * Stellt die Dokumente eines Mietvertrags oder Mieters aus dem Backup wieder her;
     * Einträge ohne Datei im Archiv werden übergangen.
     *
     * @param  HasMany<LeaseDocument, Lease>|HasMany<TenantDocument, Tenant>  $documents
     * @param  mixed  $entries  Dateieinträge aus backup.json (ungeprüft)
     */
    private function restoreDocuments(HasMany $documents, mixed $entries, string $kind): void
    {
        $usedSlots = [];

        foreach (is_array($entries) ? $entries : [] as $entry) {
            $path = $this->restoreFile(is_array($entry) ? $entry : null, $kind);

            if ($path !== null) {
                $name = $entry['original_name'] ?? null;
                $documents->create([
                    'file_path' => $path,
                    'original_name' => is_string($name) && $name !== '' ? $name : basename($path),
                    ...($kind === FileStorage::LEASE_DOCUMENTS ? $this->restoredSlotFields($entry, $usedSlots) : []),
                ]);
            }
        }
    }

    /**
     * Platzhalter und Beschreibung eines Mietvertragsdokuments aus dem Backup; ein
     * unbekannter oder schon belegter Platzhalter macht es zu einem weiteren Dokument.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, true>  $usedSlots  bereits belegte Platzhalter dieses Mietvertrags
     * @return array{slot: ?LeaseDocumentSlot, description: ?string}
     */
    private function restoredSlotFields(array $entry, array &$usedSlots): array
    {
        $slot = is_string($entry['slot'] ?? null) ? LeaseDocumentSlot::tryFrom($entry['slot']) : null;

        if ($slot !== null && isset($usedSlots[$slot->value])) {
            $slot = null;
        }

        if ($slot !== null) {
            $usedSlots[$slot->value] = true;
        }

        $description = is_string($entry['description'] ?? null) ? trim($entry['description']) : '';

        return [
            'slot' => $slot,
            'description' => $slot === null && $description !== '' ? mb_substr($description, 0, LeaseDocument::DESCRIPTION_MAX_LENGTH) : null,
        ];
    }

    /**
     * Checkboxen "Prüfen" eines Mietvertrags: Platzhalter-Wert => geprüft.
     *
     * @return array<string, bool>
     */
    private function exportDocumentChecks(Lease $lease): array
    {
        return $lease->documentChecks()->orderBy('id')->get()
            ->mapWithKeys(fn (LeaseDocumentCheck $check) => [$check->slot->value => $check->active])->all();
    }

    /**
     * Nur bekannte Platzhalter mit Wahrheitswert; alles andere einer manipulierten
     * Datei fällt weg.
     */
    private function restoreDocumentChecks(Lease $lease, mixed $checks): void
    {
        $valid = collect(is_array($checks) ? $checks : [])
            ->filter(fn ($active, $slot) => is_bool($active) && LeaseDocumentSlot::tryFrom((string) $slot) !== null)
            ->all();

        app(LeaseDocumentSlots::class)->updateChecks($lease, $valid);
    }

    /**
     * Dokumenten-Warnung der Gruppe: Platzhalter-Wert => {active, warning_start}.
     *
     * @return array<string, array{active: bool, warning_start: string}>
     */
    private function exportDocumentWarnings(Group $group): array
    {
        return $group->documentWarnings()->orderBy('id')->get()->mapWithKeys(fn (GroupDocumentWarning $warning) => [
            $warning->slot->value => ['active' => $warning->active, 'warning_start' => $warning->warning_start->value],
        ])->all();
    }

    /**
     * Übernimmt nur gültige Einträge (bekannter Platzhalter, Wahrheitswert, bekannter Zeitpunkt).
     */
    private function restoreDocumentWarnings(Group $group, mixed $warnings): void
    {
        $valid = [];

        foreach (is_array($warnings) ? $warnings : [] as $slot => $values) {
            if (LeaseDocumentSlot::tryFrom((string) $slot) === null || ! is_array($values)) {
                continue;
            }

            $valid[(string) $slot] = array_filter([
                DocumentWarningSettings::FIELD_ACTIVE => is_bool($values['active'] ?? null) ? $values['active'] : null,
                DocumentWarningSettings::FIELD_START => is_string($values['warning_start'] ?? null)
                    ? DocumentWarningStart::tryFrom($values['warning_start'])?->value : null,
            ], fn ($value) => $value !== null);
        }

        app(DocumentWarningSettings::class)->update($group, $valid);
    }

    /**
     * Legt eine Vorlage aus dem Import an und stellt ihre Bilder wieder her; Backups
     * ohne Fußbild oder weitere Bilder (ältere Versionen) bleiben lesbar.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     */
    private function importTemplate(array $data, array $attributes): BillingTemplate
    {
        $template = BillingTemplate::create([
            ...$attributes,
            'header_image_path' => $this->restoreFile($data['header_image'] ?? null, FileStorage::BILLING_TEMPLATE_IMAGES),
            'footer_image_path' => $this->restoreFile($data['footer_image'] ?? null, FileStorage::BILLING_TEMPLATE_IMAGES),
        ]);

        foreach ($data['images'] ?? [] as $image) {
            // Nur Namen, die auch die Oberfläche zulässt (Datei aus fremder Quelle).
            if (preg_match(BillingTemplateImage::NAME_PATTERN, (string) ($image['name'] ?? '')) !== 1) {
                continue;
            }
            $path = $this->restoreFile($image['file'] ?? null, FileStorage::BILLING_TEMPLATE_IMAGES);
            if ($path !== null) {
                $template->images()->create(['name' => $image['name'], 'file_path' => $path, 'original_name' => $image['file']['original_name'] ?? null]);
            }
        }

        return $template;
    }

    private function fileEntry(?string $storagePath, ?string $originalName): ?array
    {
        if ($storagePath === null || ! FileStorage::disk()->exists($storagePath)) {
            return null;
        }

        return ['path' => $storagePath, 'original_name' => $originalName];
    }

    /**
     * Belege einer Rechnung aus dem Import: "files" (ab Version 3) bzw. "file" (ältere
     * Backups mit höchstens einem Beleg).
     *
     * @param  array<string, mixed>  $data
     */
    private function importInvoiceReceipts(Invoice $invoice, array $data): void
    {
        $entries = is_array($data['files'] ?? null) ? $data['files'] : [$data['file'] ?? null];

        foreach ($entries as $entry) {
            $path = is_array($entry) ? $this->restoreFile($entry, FileStorage::INVOICES) : null;

            if ($path !== null) {
                $original = $entry['original_name'] ?? null;
                $invoice->receipts()->create(['file_path' => $path, 'original_name' => is_string($original) ? $original : null]);
            }
        }
    }

    /**
     * Legt eine vorab ausgepackte Datei (stageFiles()) in den Dateispeicher (FileStorage),
     * unter einem neuen, kollisionsfreien Namen im Verzeichnis von $kind; liefert den neuen
     * Pfad. Nicht ausgepackte Einträge (fehlend oder mit unerlaubtem Dateityp) entfallen.
     *
     * @param  array{path?: string, original_name?: ?string}|null  $entry
     */
    private function restoreFile(?array $entry, string $kind): ?string
    {
        if ($entry === null || ! is_string($entry['path'] ?? null) || $entry['path'] === '') {
            return null;
        }

        $name = self::FILES_FOLDER.$entry['path'];
        $staged = $this->staged[$name] ?? null;

        if ($staged === null) {
            return null;
        }

        $extension = strtolower(pathinfo($entry['path'], PATHINFO_EXTENSION));
        $path = FileStorage::directory($kind).'/'.Str::uuid().($extension !== '' ? ".{$extension}" : '');

        $this->placeFile($name, $staged, $path);
        $this->importedFiles[] = $path;

        return $path;
    }

    /**
     * Verschiebt die ausgepackte Datei an ihren Platz (auf einer lokalen Disk ohne
     * Kopieren); braucht ein zweiter Datensatz dieselbe Datei, bekommt er eine Kopie.
     */
    private function placeFile(string $name, string $staged, string $path): void
    {
        $disk = FileStorage::disk();

        if (isset($this->placed[$name])) {
            $disk->copy($this->placed[$name], $path);
        } elseif ($disk instanceof FilesystemAdapter && $this->isLocal($disk)) {
            $absolute = $disk->path($path);
            $this->storage->ensureDirectory(dirname($absolute));

            if (! @rename($staged, $absolute)) {
                throw new \RuntimeException(__('Die Datei :entry konnte nicht abgelegt werden.', ['entry' => $name]));
            }
        } else {
            $stream = fopen($staged, 'rb');
            $disk->writeStream($path, $stream);
            is_resource($stream) && fclose($stream);
        }

        $this->placed[$name] = $path;
    }

    private function isLocal(FilesystemAdapter $disk): bool
    {
        return $disk->getAdapter() instanceof LocalFilesystemAdapter;
    }

    /**
     * Beleg (file_path, file_original_name) einer Forderung bzw. Umbuchung aus dem Import.
     *
     * @param  array<string, mixed>  $data
     * @return array{file_path: ?string, file_original_name: ?string}
     */
    private function restoreReceipt(array $data, string $kind): array
    {
        $path = $this->restoreFile($data['file'] ?? null, $kind);

        return ['file_path' => $path, 'file_original_name' => $path === null ? null : ($data['file']['original_name'] ?? null)];
    }

    /**
     * Schreibt das Archiv zuerst nach "<ziel>.part" und benennt es erst fertig um: Ein
     * abgebrochener Export hinterlässt keine Datei, die wie ein Backup aussieht – und nie
     * ein unverschlüsseltes Teilarchiv.
     *
     * @param  array<string, mixed>  $data
     * @param  (callable(float): void)|null  $progress
     */
    private function writeZip(array $data, ?string $password, string $target, ?callable $progress): string
    {
        $part = $target.self::PART_SUFFIX;
        $this->storage->ensureDirectory(dirname($target));
        @unlink($part);

        $zip = new ZipArchive;

        if ($zip->open($part, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not open the backup archive for writing.');
        }

        try {
            $this->addEntries($zip, $data, $password);

            if ($progress !== null) {
                $zip->registerProgressCallback(self::ZIP_PROGRESS_STEP, fn (float $ratio) => $progress($ratio));
            }
        } catch (\Throwable $e) {
            // Nichts schreiben – auch kein unverschlüsseltes Teilarchiv.
            $zip->unchangeAll();
            $zip->close();
            @unlink($part);

            throw $e;
        }

        // Erst hier liest libzip die Dateien; fehlt eine inzwischen, scheitert es.
        if (! @$zip->close()) {
            @unlink($part);
            throw new \RuntimeException(__('Das Backup-Archiv konnte nicht geschrieben werden (wurde währenddessen eine Datei gelöscht?).'));
        }

        if (! @rename($part, $target)) {
            @unlink($part);
            throw new \RuntimeException(__('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.'));
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function addEntries(ZipArchive $zip, array $data, ?string $password): void
    {
        $zip->addFromString(self::DATA_ENTRY, (string) json_encode($data, self::JSON_FLAGS));
        $this->protectEntry($zip, self::DATA_ENTRY, $password);

        foreach ($this->dataEntries as $entry => $path) {
            $zip->addFile($path, $entry);
            $this->protectEntry($zip, $entry, $password);
        }

        $filePaths = array_keys($this->exportedFiles + array_fill_keys($this->collectFilePaths($data), true));

        foreach ($filePaths as $filePath) {
            $absolute = FileStorage::disk()->path($filePath);

            if (is_file($absolute)) {
                $entry = self::FILES_FOLDER.$filePath;
                $zip->addFile($absolute, $entry);
                // Belege (PDF, Bilder) sind meist schon komprimiert: Deflate sparte im
                // Test rund 20 % Platz, kostete aber das Zwanzigfache an Zeit.
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                $this->protectEntry($zip, $entry, $password);
            }
        }
    }

    /**
     * Verschlüsselt einen Eintrag, wenn ein Passwort angegeben ist.
     */
    private function protectEntry(ZipArchive $zip, string $entry, ?string $password): void
    {
        if ($password !== null) {
            $this->encryption->protect($zip, $entry, $password);
        }
    }

    /**
     * Walks the serialized data for every file entry ({path, original_name})
     * produced by fileEntry() and returns the unique storage paths to bundle.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function collectFilePaths(array $data): array
    {
        $paths = [];

        array_walk_recursive($data, function ($value, $key) use (&$paths) {
            if ($key === 'path' && is_string($value)) {
                $paths[] = $value;
            }
        });

        return array_values(array_unique($paths));
    }

    private function resetMaps(): void
    {
        $this->tenantMap = [];
        $this->issuerMap = [];
        $this->issuerAccountMap = [];
        $this->managementGroupMap = [];
        $this->managementUnitMap = [];
        $this->rentalUnitMap = [];
        $this->billingIntervalMap = [];
        $this->accountMap = [];
        $this->invoiceMap = [];
        $this->seriesMap = [];
        $this->leaseMap = [];
        $this->pendingCouplings = [];
        $this->skippedMembers = 0;
        $this->skippedViewerGroups = 0;
        $this->invalidIbans = [];
        $this->replacedGroups = 0;
        $this->createdGroups = 0;
        $this->untouchedGroups = 0;
    }
}
