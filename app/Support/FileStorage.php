<?php

namespace App\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Die eine Stelle, an der hochgeladene Dateien liegen (config/files.php). Die Disk ist
 * nicht öffentlich; ausgeliefert wird nur über FileDownloadController.
 */
final class FileStorage
{
    public const INVOICES = 'invoices';

    public const LEASE_DOCUMENTS = 'lease_documents';

    public const TENANT_DOCUMENTS = 'tenant_documents';

    public const BILLING_TEMPLATE_IMAGES = 'billing_template_images';

    public const SETTLEMENT_CLAIMS = 'settlement_claims';

    public const SPECIAL_ADVANCE_PAYMENTS = 'special_advance_payments';

    public const ACCOUNT_TRANSFERS = 'account_transfers';

    public const EXTERNAL_REPAYMENTS = 'account_external_repayments';

    /** Erlaubte Dateitypen für Belege und Dokumente. */
    public const ALLOWED_EXTENSIONS = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

    /**
     * Größte Datei (32 MB; gescannte Abschlagsrechnungen werden schnell größer als 10 MB).
     * Muss zu upload_max_filesize in docker/php/hausverwaltung.ini passen.
     */
    public const MAX_KILOBYTES = 32768;

    private const BYTES_PER_KILOBYTE = 1024;

    /** Bezeichnung einer Datei in Fehlermeldungen von assertAcceptablePath(). */
    public const DEFAULT_FILE_LABEL = 'Die Datei';

    /**
     * Validierungsregeln für ein hochgeladenes Beleg- bzw. Dokumentfeld.
     *
     * @return list<string>
     */
    public static function uploadRules(): array
    {
        return ['file', 'max:'.self::MAX_KILOBYTES, 'mimes:'.implode(',', self::ALLOWED_EXTENSIONS)];
    }

    /**
     * Speichert eine Datei im Verzeichnis ihrer Art; liefert den gespeicherten Pfad.
     */
    public static function store(UploadedFile|File $file, string $kind): string
    {
        $path = self::disk()->putFile(self::directory($kind), $file);

        if ($path === false) {
            throw new \RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }

        return $path;
    }

    /**
     * Speichert erzeugten Inhalt (z. B. eine gerenderte PDF) unter einem neuen, zufälligen
     * Namen mit der Endung $extension im Verzeichnis seiner Art; liefert den Pfad.
     */
    public static function storeContents(string $contents, string $kind, string $extension): string
    {
        if (! in_array(strtolower($extension), self::ALLOWED_EXTENSIONS, true)) {
            throw new \InvalidArgumentException("Unzulässige Dateiendung \"{$extension}\".");
        }

        $path = self::directory($kind).'/'.Str::uuid().'.'.strtolower($extension);

        if (! self::disk()->put($path, $contents)) {
            throw new \RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }

        return $path;
    }

    public static function diskName(): string
    {
        return (string) config('files.disk');
    }

    public static function disk(): FilesystemAdapter
    {
        $disk = Storage::disk(self::diskName());
        assert($disk instanceof FilesystemAdapter);

        return $disk;
    }

    /**
     * Liefert eine gespeicherte Datei aus – zum Anzeigen im Browser ($inline) oder als
     * Download unter ihrem ursprünglichen Namen; 404, wenn es sie nicht gibt.
     */
    public static function response(?string $path, ?string $name, bool $inline = false): StreamedResponse
    {
        abort_if($path === null || ! self::disk()->exists($path), 404);

        return $inline ? self::disk()->response($path, $name) : self::disk()->download($path, $name);
    }

    /**
     * Verzeichnis einer Dateiart (eine der Konstanten oben).
     */
    public static function directory(string $kind): string
    {
        $directory = config("files.directories.{$kind}");

        if (! is_string($directory) || $directory === '') {
            throw new \InvalidArgumentException("Unbekannte Dateiart \"{$kind}\".");
        }

        return $directory;
    }

    /**
     * Kopiert eine gespeicherte Datei unter neuem Namen ins selbe Verzeichnis; null,
     * wenn es keine Datei gibt.
     */
    public static function duplicate(?string $path): ?string
    {
        if ($path === null || ! self::disk()->exists($path)) {
            return null;
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $copy = dirname($path).'/'.Str::uuid().($extension !== '' ? ".{$extension}" : '');
        self::disk()->copy($path, $copy);

        return $copy;
    }

    /**
     * Eine gespeicherte Datei als data:-URI, etwa für Bilder in der Betriebskosten-
     * abrechnung: mPDF lädt keine URLs nach, und ein Abruf der eigenen Seite würde unter
     * "php artisan serve" (ein Prozess) sich selbst blockieren. null, wenn es die Datei
     * nicht gibt.
     */
    public static function dataUri(?string $path): ?string
    {
        if ($path === null || ! self::disk()->exists($path)) {
            return null;
        }

        $mimeType = self::disk()->mimeType($path) ?: 'application/octet-stream';

        return 'data:'.$mimeType.';base64,'.base64_encode((string) self::disk()->get($path));
    }

    /**
     * Prüft eine Datei aus dem lokalen Dateisystem (Seeder) mit denselben Grenzen wie
     * uploadRules(): erlaubter Dateityp und höchstens MAX_KILOBYTES. $label benennt die
     * Datei in der Fehlermeldung (z. B. "Der Beleg").
     *
     * @throws \InvalidArgumentException bei unzulässigem Dateityp, zu großer oder fehlender Datei
     */
    public static function assertAcceptablePath(string $path, string $label = self::DEFAULT_FILE_LABEL): void
    {
        $name = basename($path);

        if (! is_file($path)) {
            throw new \InvalidArgumentException("{$label} \"{$name}\" wurde nicht gefunden.");
        }

        if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::ALLOWED_EXTENSIONS, true)) {
            throw new \InvalidArgumentException(
                "{$label} \"{$name}\" hat keinen erlaubten Dateityp (".implode(', ', self::ALLOWED_EXTENSIONS).').'
            );
        }

        if (filesize($path) > self::MAX_KILOBYTES * self::BYTES_PER_KILOBYTE) {
            throw new \InvalidArgumentException(
                "{$label} \"{$name}\" ist größer als ".(self::MAX_KILOBYTES / self::BYTES_PER_KILOBYTE).' MB.'
            );
        }
    }

    public static function delete(?string $path): void
    {
        if ($path !== null) {
            self::disk()->delete($path);
        }
    }
}
