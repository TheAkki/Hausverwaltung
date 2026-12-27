<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use App\Models\User;

/**
 * Ein Backup-Lauf als Daten für Web und API (JSON) – eine Darstellung für die Antworten
 * der Controller und die Liste im Profil.
 */
class BackupRunPresenter
{
    /** Höchstens so viele Läufe in der Liste. */
    public const LISTED_RUNS = 20;

    /**
     * @return array<string, mixed>
     */
    public function present(BackupRun $run, string $routePrefix): array
    {
        return [
            'id' => $run->id,
            'type' => $run->type,
            'mode' => $run->mode,
            'status' => $run->status,
            'full' => $run->is_full,
            'encrypted' => $run->encrypted,
            'progress' => $run->progress,
            'message' => $run->message,
            'size' => $run->size,
            'chunk_size' => $run->chunk_size,
            'chunks_received' => $run->chunks_received,
            'chunks_total' => $run->chunkCount(),
            'created_at' => $run->created_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'expires_at' => $run->expires_at?->toIso8601String(),
            'download_url' => $run->isDownloadable() ? route($routePrefix.'exports.download', $run) : null,
        ];
    }

    /**
     * Die letzten Läufe eines Benutzers, neueste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function latest(User $user, string $routePrefix): array
    {
        return BackupRun::where('user_id', $user->id)->latest()->limit(self::LISTED_RUNS)->get()
            ->map(fn (BackupRun $run) => $this->present($run, $routePrefix))->values()->all();
    }
}
