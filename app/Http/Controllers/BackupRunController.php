<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesBackupRuns;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupRuns;
use App\Support\BackupPasswordInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backup-Läufe in der Weboberfläche (Profil, Abschnitt „Backup“; Konzept.md "### Große
 * Backups und Wiederherstellen"): Export im Hintergrund starten (Formular), Stand und
 * Upload in Teilen per fetch (resources/js/backup-runs.js). Das Passwort kommt aus dem
 * POST-Formular, nie aus der Adresse.
 */
class BackupRunController extends Controller
{
    use HandlesBackupRuns;

    /** Routen, deren Fehler bei fetch als JSON kommen (bootstrap/app.php). */
    public const JSON_ROUTES = ['backup.runs.*', 'backup.uploads.*', 'backup.exports.*'];

    public function __construct(private readonly BackupPasswordInput $passwordInput) {}

    /**
     * Startet den Export aus dem Formular und kehrt zum Profil zurück; der Lauf erscheint
     * in der Liste, sein Download, sobald er fertig ist. Über fetch kommt JSON zurück.
     */
    public function storeExport(Request $request, BackupRuns $runs): RedirectResponse|JsonResponse
    {
        try {
            $run = $this->startExport($request, $runs);
        } catch (BackupRunException $exception) {
            return $request->expectsJson()
                ? $this->failure($exception)
                : back()->withErrors([BackupPasswordInput::EXPORT_FIELD => $exception->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $this->present($run->refresh())], Response::HTTP_ACCEPTED);
        }

        return back()->with('status', __('Backup gestartet. Sobald es fertig ist, kannst du es unten herunterladen.'));
    }

    protected function routePrefix(): string
    {
        return 'backup.';
    }

    protected function exportPassword(Request $request): ?string
    {
        return $this->passwordInput->fromForm(
            $request,
            BackupPasswordInput::EXPORT_FIELD,
            BackupPasswordInput::EXPORT_CONFIRMATION_FIELD,
        );
    }

    protected function importPassword(Request $request): ?string
    {
        return $this->passwordInput->fromForm($request, BackupPasswordInput::IMPORT_FIELD);
    }
}
