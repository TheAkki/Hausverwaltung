<?php

namespace App\Http\Controllers\Concerns;

use App\Models\BackupRun;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupRunPresenter;
use App\Services\Backup\BackupRuns;
use App\Services\Backup\BackupStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backup-Läufe für Weboberfläche und API (Konzept.md "### Große Backups und
 * Wiederherstellen"): Liste und Stand, Export starten und herunterladen, Upload in
 * Teilen und Abschließen. Jeder sieht nur seine eigenen Läufe; ein fremder Lauf ist 404.
 * Woher das Passwort kommt (Formular oder Header), legt der Controller fest.
 */
trait HandlesBackupRuns
{
    /** Header mit der SHA-256-Prüfsumme eines Upload-Teils. */
    public const CHUNK_HASH_HEADER = 'X-Chunk-Sha256';

    private const DOWNLOAD_NAME = 'hausverwaltung-backup-%s.zip';

    private const FULL_DOWNLOAD_NAME = 'hausverwaltung-gesamtbackup-%s.zip';

    private const DATE_FORMAT = 'Y-m-d';

    private const ZIP_TYPE = 'application/zip';

    /** Präfix der Routennamen, z. B. "backup." oder "api.backup.". */
    abstract protected function routePrefix(): string;

    /** Passwort für einen verschlüsselten Export, sonst null. */
    abstract protected function exportPassword(Request $request): ?string;

    /** Passwort eines verschlüsselten Backups beim Import, sonst null. */
    abstract protected function importPassword(Request $request): ?string;

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => app(BackupRunPresenter::class)->latest($request->user(), $this->routePrefix())]);
    }

    public function show(Request $request, BackupRun $backupRun): JsonResponse
    {
        return response()->json(['data' => $this->present($this->own($request, $backupRun))]);
    }

    /**
     * Startet einen Export im Hintergrund; mit "full" das Gesamt-Backup (nur Administrator).
     */
    protected function startExport(Request $request, BackupRuns $runs): BackupRun
    {
        $validated = $request->validate(['full' => ['sometimes', 'boolean']]);
        $full = (bool) ($validated['full'] ?? false);

        abort_if($full && ! $request->user()->isAdministrator(), Response::HTTP_FORBIDDEN);

        return $runs->startExport($request->user(), $full, $this->exportPassword($request));
    }

    public function storeUpload(Request $request, BackupRuns $runs): JsonResponse
    {
        $validated = $request->validate(['size' => ['required', 'integer', 'min:1']]);

        return $this->respond(fn () => $runs->startUpload($request->user(), (int) $validated['size']), Response::HTTP_CREATED);
    }

    public function storeChunk(Request $request, BackupRuns $runs, BackupRun $backupRun, int $index): JsonResponse
    {
        $run = $this->own($request, $backupRun);
        $hash = strtolower(trim((string) $request->header(self::CHUNK_HASH_HEADER)));

        return $this->respond(fn () => $runs->storeChunk($run, $index, $request->getContent(true), $hash));
    }

    public function complete(Request $request, BackupRuns $runs, BackupRun $backupRun): JsonResponse
    {
        $run = $this->own($request, $backupRun);
        $validated = $request->validate([
            'mode' => ['sometimes', 'string', Rule::in(BackupRun::MODES)],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ]);
        $password = $this->importPassword($request);

        return $this->respond(fn () => $runs->complete(
            $request->user(),
            $run,
            $validated['mode'] ?? BackupRun::MODE_MERGE,
            $password,
            (bool) ($validated['confirm_duplicate'] ?? false),
        ), Response::HTTP_ACCEPTED);
    }

    public function download(Request $request, BackupStorage $storage, BackupRun $backupRun): Response
    {
        $run = $this->own($request, $backupRun);
        abort_unless($run->isDownloadable() && is_file($storage->path((string) $run->file_path)), Response::HTTP_NOT_FOUND);

        $name = sprintf($run->is_full ? self::FULL_DOWNLOAD_NAME : self::DOWNLOAD_NAME, ($run->finished_at ?? now())->format(self::DATE_FORMAT));

        if (filter_var(config('backup.sendfile'), FILTER_VALIDATE_BOOL)) {
            // nginx liefert die Datei selbst aus (interne location, docker/nginx/default.conf).
            return response('', Response::HTTP_OK, [
                'Content-Type' => self::ZIP_TYPE,
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'X-Accel-Redirect' => config('backup.sendfile_prefix').basename((string) $run->file_path),
            ]);
        }

        return response()->download($storage->path((string) $run->file_path), $name, ['Content-Type' => self::ZIP_TYPE]);
    }

    public function destroyExport(Request $request, BackupRuns $runs, BackupRun $backupRun): JsonResponse
    {
        $run = $this->own($request, $backupRun);
        abort_unless($run->isExport(), Response::HTTP_NOT_FOUND);

        return $this->discard($runs, $run);
    }

    public function destroyUpload(Request $request, BackupRuns $runs, BackupRun $backupRun): JsonResponse
    {
        $run = $this->own($request, $backupRun);
        abort_unless($run->isImport(), Response::HTTP_NOT_FOUND);

        return $this->discard($runs, $run);
    }

    /**
     * Der Lauf, wenn er dem angemeldeten Benutzer gehört; sonst 404.
     */
    protected function own(Request $request, BackupRun $run): BackupRun
    {
        abort_unless($run->user_id !== null && (int) $run->user_id === (int) $request->user()->id, Response::HTTP_NOT_FOUND);

        return $run;
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(BackupRun $run): array
    {
        return app(BackupRunPresenter::class)->present($run, $this->routePrefix());
    }

    /**
     * Antwort mit dem Lauf; eine BackupRunException wird zu ihrer Meldung mit Status.
     *
     * @param  callable(): BackupRun  $action
     */
    protected function respond(callable $action, int $status = Response::HTTP_OK): JsonResponse
    {
        try {
            $run = $action();
        } catch (BackupRunException $exception) {
            return $this->failure($exception);
        }

        return response()->json(['data' => $this->present($run->refresh())], $status);
    }

    protected function failure(BackupRunException $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'reason' => $exception->reason,
            'errors' => ['backup' => [$exception->getMessage()]],
        ], $exception->status);
    }

    private function discard(BackupRuns $runs, BackupRun $run): JsonResponse
    {
        try {
            $runs->discard($run);
        } catch (BackupRunException $exception) {
            return $this->failure($exception);
        }

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
