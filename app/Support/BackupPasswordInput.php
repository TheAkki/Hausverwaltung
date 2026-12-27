<?php

namespace App\Support;

use App\Services\BackupEncryption;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Liest das Passwort eines verschlüsselten Backups (Konzept.md "### Verschlüsseltes
 * Backup") aus der Anfrage, prüft es und entfernt es danach aus der Anfrage, damit es
 * in keiner Fehlerseite und keiner Session (alte Formulareingaben) auftaucht.
 *
 * - API: nur im Header X-Backup-Password, nie in der Adresse (sie landet in Logs).
 * - Web: nur im POST-Formular.
 * - Nur über HTTPS oder von diesem Rechner aus, solange backup.require_https gilt.
 */
class BackupPasswordInput
{
    public const HEADER = 'X-Backup-Password';

    /** Formularfelder: Export (mit Bestätigung) und Import. */
    public const EXPORT_FIELD = 'backup_password';

    public const EXPORT_CONFIRMATION_FIELD = 'backup_password_confirmation';

    public const IMPORT_FIELD = 'backup_import_password';

    /** Fehlerfeld der API. */
    public const API_FIELD = 'password';

    /** Parameter der API, der einen verschlüsselten Export verlangt (encryption=aes-256). */
    public const ENCRYPTION_PARAMETER = 'encryption';

    /** Alle Felder, die nie in die Session geschrieben werden dürfen. */
    public const SECRET_FIELDS = [self::EXPORT_FIELD, self::EXPORT_CONFIRMATION_FIELD, self::IMPORT_FIELD];

    /** Anfragen von diesem Rechner sind auch ohne HTTPS nicht mitlesbar. */
    private const LOOPBACK_NETWORKS = ['127.0.0.0/8', '::1'];

    /** Adressparameter, unter denen ein Passwort nichts zu suchen hat. */
    private const FORBIDDEN_QUERY_KEYS = [self::API_FIELD, self::EXPORT_FIELD, self::IMPORT_FIELD];

    public function __construct(private readonly BackupEncryption $encryption) {}

    /**
     * Passwort aus dem Header (API); null, wenn keines angegeben ist.
     */
    public function fromHeader(Request $request): ?string
    {
        $this->rejectPasswordInQuery($request, self::API_FIELD);

        $password = $request->headers->get(self::HEADER);
        $request->headers->remove(self::HEADER);
        $request->server->remove('HTTP_'.strtoupper(str_replace('-', '_', self::HEADER)));

        return $this->validated($request, self::API_FIELD, $password);
    }

    /**
     * Passwort für einen verschlüsselten Export über die API, sonst null. Parameter
     * "encryption" und Header gehören zusammen: Eines ohne das andere ist ein Fehler,
     * damit niemand ein unverschlüsseltes Backup für ein verschlüsseltes hält.
     */
    public function exportFromApi(Request $request): ?string
    {
        Validator::make($request->all(), [
            self::ENCRYPTION_PARAMETER => ['nullable', 'string', Rule::in($this->encryption->methods())],
        ])->validate();

        $method = $request->input(self::ENCRYPTION_PARAMETER);
        $password = $this->fromHeader($request);

        if ($method === null && $password !== null) {
            throw ValidationException::withMessages([self::ENCRYPTION_PARAMETER => __(
                'Für ein verschlüsseltes Backup fehlt der Parameter encryption=:method.',
                ['method' => BackupEncryption::METHOD_AES_256],
            )]);
        }

        if ($method !== null && $password === null) {
            throw ValidationException::withMessages([self::API_FIELD => __(
                'Für ein verschlüsseltes Backup fehlt das Passwort im Header :header.',
                ['header' => self::HEADER],
            )]);
        }

        return $password;
    }

    /**
     * Passwort aus dem POST-Formular (Web); null, wenn das Feld leer ist. Mit
     * $confirmationField (Export) muss die Bestätigung übereinstimmen.
     */
    public function fromForm(Request $request, string $field, ?string $confirmationField = null): ?string
    {
        $this->rejectPasswordInQuery($request, $field);

        $password = $this->takeFormValue($request, $field);
        $confirmation = $confirmationField === null ? null : $this->takeFormValue($request, $confirmationField);

        $password = $this->validated($request, $field, $password);

        if ($confirmationField !== null && ! hash_equals((string) $password, (string) $confirmation)) {
            throw ValidationException::withMessages([$field => __('Die beiden Passwörter für das Backup stimmen nicht überein.')]);
        }

        return $password;
    }

    private function takeFormValue(Request $request, string $field): ?string
    {
        $value = $request->request->get($field);
        $request->request->remove($field);

        return is_string($value) ? $value : null;
    }

    private function validated(Request $request, string $field, ?string $password): ?string
    {
        if ($password === null || $password === '') {
            return null;
        }

        if (! $this->transportAllowed($request)) {
            throw ValidationException::withMessages([$field => __('Ein Backup-Passwort wird nur über HTTPS angenommen.')]);
        }

        Validator::make([$field => $password], [$field => $this->encryption->passwordRules()], [], [$field => __('Backup-Passwort')])
            ->validate();

        return $password;
    }

    private function transportAllowed(Request $request): bool
    {
        if (! filter_var(config('backup.require_https'), FILTER_VALIDATE_BOOL)) {
            return true;
        }

        return $request->secure() || IpUtils::checkIp((string) $request->ip(), self::LOOPBACK_NETWORKS);
    }

    private function rejectPasswordInQuery(Request $request, string $field): void
    {
        foreach (self::FORBIDDEN_QUERY_KEYS as $key) {
            if ($request->query->has($key)) {
                throw ValidationException::withMessages([$field => __('Das Backup-Passwort gehört nicht in die Adresse, sie landet in Protokollen.')]);
            }
        }
    }
}
