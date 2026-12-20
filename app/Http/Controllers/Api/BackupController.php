<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BackupEncryption;
use App\Services\BackupService;
use App\Support\BackupPasswordInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * REST-API für Backup und Restore, gespiegelt von BackupController: eigenes
 * Backup als ZIP, Gesamt-Backup (nur Administrator) und Import eines Backup-ZIPs.
 *
 * Verschlüsselt (Konzept.md "### Verschlüsseltes Backup"): Parameter
 * encryption=aes-256, das Passwort im Header X-Backup-Password – nie in der Adresse.
 */
class BackupController extends Controller
{
    private const DOWNLOAD_NAME = 'hausverwaltung-backup-%s.zip';

    private const FULL_DOWNLOAD_NAME = 'hausverwaltung-gesamtbackup-%s.zip';

    private const DATE_FORMAT = 'Y-m-d';

    private const ENCRYPTION_PARAMETER = 'encryption';

    public function __construct(
        private readonly BackupService $backupService,
        private readonly BackupEncryption $encryption,
        private readonly BackupPasswordInput $passwordInput,
    ) {}

    public function export(Request $request): BinaryFileResponse
    {
        $password = $this->exportPassword($request);

        return $this->download($this->backupService->export($request->user(), $password), self::DOWNLOAD_NAME);
    }

    public function exportFull(Request $request): BinaryFileResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);

        $password = $this->exportPassword($request);

        return $this->download($this->backupService->exportFull($request->user(), $password), self::FULL_DOWNLOAD_NAME);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'backup' => ['required', 'file', 'mimes:zip'],
        ]);

        $password = $this->passwordInput->fromHeader($request);

        try {
            $summary = $this->backupService->import($request->user(), $request->file('backup')->getRealPath(), $password);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['backup' => [$e->getMessage()]]], 422);
        }

        return response()->json(['message' => $summary]);
    }

    /**
     * Passwort für einen verschlüsselten Export, sonst null. Parameter und Header
     * gehören zusammen: Ein Passwort ohne Parameter (oder umgekehrt) ist ein Fehler,
     * damit niemand ein unverschlüsseltes Backup für ein verschlüsseltes hält.
     */
    private function exportPassword(Request $request): ?string
    {
        $request->validate([
            self::ENCRYPTION_PARAMETER => ['nullable', 'string', Rule::in($this->encryption->methods())],
        ]);

        $method = $request->query(self::ENCRYPTION_PARAMETER);
        $password = $this->passwordInput->fromHeader($request);

        if ($method === null && $password !== null) {
            throw ValidationException::withMessages([self::ENCRYPTION_PARAMETER => __(
                'Für ein verschlüsseltes Backup fehlt der Parameter encryption=:method.',
                ['method' => BackupEncryption::METHOD_AES_256],
            )]);
        }

        if ($method !== null && $password === null) {
            throw ValidationException::withMessages([BackupPasswordInput::API_FIELD => __(
                'Für ein verschlüsseltes Backup fehlt das Passwort im Header :header.',
                ['header' => BackupPasswordInput::HEADER],
            )]);
        }

        return $password;
    }

    private function download(string $path, string $nameFormat): BinaryFileResponse
    {
        return response()
            ->download($path, sprintf($nameFormat, now()->format(self::DATE_FORMAT)))
            ->deleteFileAfterSend();
    }
}
