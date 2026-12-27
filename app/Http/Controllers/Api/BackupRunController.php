<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\HandlesBackupRuns;
use App\Http\Controllers\Controller;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupRuns;
use App\Support\BackupPasswordInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backup-Läufe über die REST-API (Konzept.md "### Große Backups und Wiederherstellen"),
 * gespiegelt von BackupRunController der Weboberfläche. Ein Export im Hintergrund startet
 * mit POST /backup/exports, ein Import mit dem Upload in Teilen (POST /backup/uploads,
 * PUT …/chunks/{index}, POST …/complete). Das Passwort steht – wie bei GET /backup – im
 * Header X-Backup-Password, ein verschlüsselter Export braucht encryption=aes-256.
 */
class BackupRunController extends Controller
{
    use HandlesBackupRuns;

    public function __construct(private readonly BackupPasswordInput $passwordInput) {}

    public function storeExport(Request $request, BackupRuns $runs): JsonResponse
    {
        try {
            $run = $this->startExport($request, $runs);
        } catch (BackupRunException $exception) {
            return $this->failure($exception);
        }

        return response()->json(['data' => $this->present($run->refresh())], Response::HTTP_ACCEPTED);
    }

    protected function routePrefix(): string
    {
        return 'api.backup.';
    }

    protected function exportPassword(Request $request): ?string
    {
        return $this->passwordInput->exportFromApi($request);
    }

    protected function importPassword(Request $request): ?string
    {
        return $this->passwordInput->fromHeader($request);
    }
}
