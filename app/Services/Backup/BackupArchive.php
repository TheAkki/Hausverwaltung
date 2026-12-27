<?php

namespace App\Services\Backup;

use App\Services\BackupEncryption;
use App\Support\FileStorage;
use ZipArchive;

/**
 * Ein geöffnetes Backup-Archiv, geprüft, bevor irgendetwas ausgepackt wird (Konzept.md
 * "#### Ressourcen"): lesbares ZIP, Passwort, Größe der Einträge gegen Zip-Bomben und
 * Format. Dateneinträge (backup.json und ab Version 9 je Verwaltungsgruppe einer) werden
 * einzeln und nur bis zu einer Höchstgröße gelesen; Dateien nur als Stream.
 */
class BackupArchive
{
    public const FORMAT = 'hausverwaltung-backup';

    /** Eintrag mit den strukturierten Daten (ab Version 9 ohne die Verwaltungsgruppen). */
    public const DATA_ENTRY = 'backup.json';

    /** Ordner der angehängten Dateien im Archiv. */
    public const FILES_FOLDER = 'files/';

    /** Ordner der Verwaltungsgruppen (ab Version 9), je eine JSON-Datei. */
    public const MANAGEMENT_GROUPS_FOLDER = 'data/management-groups/';

    public const TYPE_FULL = 'full';

    public const TYPE_USER = 'user';

    private const PARENT_SEGMENT = '..';

    /**
     * Bildtypen, die Vorlagenbilder zusätzlich zu den Belegen haben dürfen (Regel
     * "image" von Laravel, ohne SVG – BillingTemplateImages::imageRules()).
     */
    private const TEMPLATE_IMAGE_EXTENSIONS = ['gif', 'bmp', 'webp', 'avif', 'heic', 'heif'];

    /** @var array<string, mixed> */
    private array $data;

    private bool $encrypted;

    private int $fileBytes = 0;

    private function __construct(
        private readonly ZipArchive $zip,
        private readonly BackupStorage $storage,
    ) {}

    /**
     * Öffnet und prüft ein Archiv. Wirft BackupRunException mit einer Meldung für den
     * Benutzer (REASON_PASSWORD bei fehlendem oder falschem Passwort).
     */
    public static function open(string $path, ?string $password, BackupEncryption $encryption, BackupStorage $storage): self
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new BackupRunException(__('Die Datei ist kein lesbares ZIP-Archiv.'));
        }

        $archive = new self($zip, $storage);

        try {
            $archive->checkEntries();
            $archive->unlock($encryption, $password);
            $archive->data = $archive->readHeader();
        } catch (\Throwable $exception) {
            $zip->close();

            throw $exception;
        }

        return $archive;
    }

    /** @return array<string, mixed> Inhalt von backup.json */
    public function data(): array
    {
        return $this->data;
    }

    public function isEncrypted(): bool
    {
        return $this->encrypted;
    }

    public function isFull(): bool
    {
        return ($this->data['type'] ?? self::TYPE_USER) === self::TYPE_FULL;
    }

    /** Summe der Größen aller angehängten Dateien (ausgepackt). */
    public function fileBytes(): int
    {
        return $this->fileBytes;
    }

    /**
     * Ob jede Gruppe des Backups ihre dauerhafte Kennung trägt (ab Version 9) – nur dann
     * kann ein Benutzer-Import ersetzen.
     */
    public function hasGroupIdentities(): bool
    {
        foreach ($this->data['groups'] ?? [] as $group) {
            if (! is_array($group) || ! is_string($group['uuid'] ?? null) || $group['uuid'] === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Die Verwaltungsgruppen einer Gruppe: eingebettet (bis Version 8) oder je ein
     * Eintrag (ab Version 9), einzeln gelesen, damit nie alle gleichzeitig im
     * Arbeitsspeicher liegen.
     *
     * @param  array<string, mixed>  $groupData
     * @return iterable<array<string, mixed>>
     */
    public function managementGroups(array $groupData): iterable
    {
        foreach (is_array($groupData['management_groups'] ?? null) ? $groupData['management_groups'] : [] as $managementGroup) {
            if (is_array($managementGroup)) {
                yield $managementGroup;
            }
        }

        foreach (is_array($groupData['management_group_entries'] ?? null) ? $groupData['management_group_entries'] : [] as $entry) {
            if (is_string($entry) && str_starts_with($entry, self::MANAGEMENT_GROUPS_FOLDER) && ! $this->escapes($entry)) {
                yield $this->readData($entry);
            }
        }
    }

    /**
     * Die angehängten Dateien des Archivs: Eintragsname => Größe.
     *
     * @return array<string, int>
     */
    public function fileEntries(): array
    {
        $entries = [];

        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $stat = $this->zip->statIndex($index);
            $name = is_array($stat) ? (string) $stat['name'] : '';

            if (str_starts_with($name, self::FILES_FOLDER) && ! str_ends_with($name, '/') && ! $this->escapes($name)) {
                $entries[$name] = (int) $stat['size'];
            }
        }

        return $entries;
    }

    /**
     * Ob eine Datei nach ihrer Endung ausgepackt werden darf (dieselben Typen wie beim
     * Hochladen von Belegen, Dokumenten und Vorlagenbildern). Alles andere – etwa eine
     * eingeschmuggelte .php-Datei – bleibt im Archiv.
     */
    public static function allowedFile(string $name): bool
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($extension, [...FileStorage::ALLOWED_EXTENSIONS, ...self::TEMPLATE_IMAGE_EXTENSIONS], true);
    }

    /**
     * Packt einen Dateieintrag als Stream nach $target aus – höchstens so viele Bytes, wie
     * das Archiv angibt (eine Zip-Bombe mit falscher Größenangabe bricht ab).
     */
    public function extract(string $entry, int $size, string $target): void
    {
        $source = $this->zip->getStream($entry);

        if ($source === false) {
            throw new BackupRunException(__('Die Datei :entry im Backup ist nicht lesbar.', ['entry' => $entry]));
        }

        $output = @fopen($target, 'wb');

        if ($output === false) {
            fclose($source);
            throw new \RuntimeException(__('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.'));
        }

        try {
            $copied = stream_copy_to_stream($source, $output, $size + 1);
        } finally {
            fclose($source);
            fclose($output);
        }

        if ($copied !== $size) {
            @unlink($target);
            throw new BackupRunException(__('Die Datei :entry im Backup ist beschädigt.', ['entry' => $entry]));
        }
    }

    /**
     * Liest einen Dateneintrag (JSON) bis zur Höchstgröße.
     *
     * @return array<string, mixed>
     */
    public function readData(string $entry): array
    {
        $stat = $this->zip->statName($entry);

        if ($stat === false) {
            throw new BackupRunException(__('Im Archiv fehlt der Eintrag :entry.', ['entry' => $entry]));
        }

        $json = $this->zip->getFromName($entry, $this->storage->maxDataBytes());
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data)) {
            throw new BackupRunException(__('Der Eintrag :entry im Backup ist kein gültiges JSON.', ['entry' => $entry]));
        }

        return $data;
    }

    public function close(): void
    {
        $this->zip->close();
    }

    /**
     * Größen prüfen, bevor etwas gelesen wird: jeder Dateneintrag höchstens
     * max_data_megabytes, alle Dateien zusammen höchstens max_megabytes.
     */
    private function checkEntries(): void
    {
        $maxData = $this->storage->maxDataBytes();

        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $stat = $this->zip->statIndex($index);

            if (! is_array($stat)) {
                throw new BackupRunException(__('Die Datei ist kein lesbares ZIP-Archiv.'));
            }

            $name = (string) $stat['name'];
            $size = (int) $stat['size'];

            if (str_starts_with($name, self::FILES_FOLDER)) {
                $this->fileBytes += $size;
            } elseif ($size > $maxData) {
                throw new BackupRunException(__('Der Eintrag :entry im Backup ist größer als :max MB.', [
                    'entry' => $name, 'max' => $this->storage->megabytes($maxData),
                ]), BackupRunException::TOO_LARGE);
            }
        }

        if ($this->fileBytes > $this->storage->maxBytes()) {
            throw new BackupRunException(__('Das Backup ist größer als :max MB.', [
                'max' => $this->storage->megabytes($this->storage->maxBytes()),
            ]), BackupRunException::TOO_LARGE);
        }
    }

    private function unlock(BackupEncryption $encryption, ?string $password): void
    {
        try {
            $this->encrypted = $encryption->unlock($this->zip, $password);
        } catch (\RuntimeException $exception) {
            throw new BackupRunException($exception->getMessage(), BackupRunException::INVALID, BackupRunException::REASON_PASSWORD);
        }
    }

    /**
     * backup.json lesen und das Format prüfen; bei einem verschlüsselten Archiv zeigt
     * erst dieses Lesen, ob das Passwort stimmt.
     *
     * @return array<string, mixed>
     */
    private function readHeader(): array
    {
        if ($this->zip->locateName(self::DATA_ENTRY) === false) {
            throw new BackupRunException(__('Im Archiv fehlt eine gültige backup.json.'));
        }

        $json = $this->zip->getFromName(self::DATA_ENTRY);

        if ($json === false && $this->encrypted) {
            throw new BackupRunException(__('Das Passwort für das Backup ist falsch.'), BackupRunException::INVALID, BackupRunException::REASON_PASSWORD);
        }

        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data)) {
            throw new BackupRunException(__('Im Archiv fehlt eine gültige backup.json.'));
        }

        if (($data['format'] ?? null) !== self::FORMAT) {
            throw new BackupRunException(__('Die Datei ist kein Backup dieser Anwendung.'));
        }

        return $data;
    }

    /** Ob ein Eintragsname aus seinem Ordner herausführt (z. B. "files/../x"). */
    private function escapes(string $name): bool
    {
        return in_array(self::PARENT_SEGMENT, explode('/', str_replace('\\', '/', $name)), true)
            || str_starts_with($name, '/');
    }
}
