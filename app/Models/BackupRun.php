<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ein Backup-Lauf (Konzept.md "### Große Backups und Wiederherstellen"): ein Export oder
 * ein Import im Hintergrund. Ein Import beginnt mit dem Upload in Teilen.
 *
 * Ablauf: uploading → uploaded → queued → running → done|failed (Import),
 * queued → running → done|failed (Export). Ein Passwort steht nie in dieser Tabelle.
 *
 * @property string $id
 * @property ?int $user_id
 * @property string $type
 * @property ?string $mode
 * @property string $status
 * @property bool $is_full
 * @property bool $encrypted
 * @property int $progress
 * @property ?string $message
 * @property ?string $file_path
 * @property ?int $size
 * @property ?int $chunk_size
 * @property int $chunks_received
 * @property ?string $fingerprint
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $expires_at
 */
class BackupRun extends Model
{
    use HasUuids;

    public const TYPE_EXPORT = 'export';

    public const TYPE_IMPORT = 'import';

    public const TYPES = [self::TYPE_EXPORT, self::TYPE_IMPORT];

    /** Import: Daten hinzufügen (wie bisher) oder den vorhandenen Stand ersetzen. */
    public const MODE_MERGE = 'merge';

    public const MODE_REPLACE = 'replace';

    public const MODES = [self::MODE_MERGE, self::MODE_REPLACE];

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    /** Läufe, die noch etwas vorhaben: Je Benutzer gibt es höchstens einen davon. */
    public const ACTIVE_STATUSES = [self::STATUS_UPLOADING, self::STATUS_UPLOADED, self::STATUS_QUEUED, self::STATUS_RUNNING];

    /** Läufe, die gerade arbeiten oder gleich anfangen. */
    public const WORKING_STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    /** Läufe, die auf Teile des Uploads bzw. auf das Abschließen warten. */
    public const UPLOAD_STATUSES = [self::STATUS_UPLOADING, self::STATUS_UPLOADED];

    public const PROGRESS_COMPLETE = 100;

    /** Platzhalter in Adressvorlagen für die Weboberfläche (resources/js/backup-runs.js). */
    public const URL_PLACEHOLDER = '__ID__';

    public const INDEX_PLACEHOLDER = '__INDEX__';

    protected $fillable = [
        'user_id', 'type', 'mode', 'status', 'is_full', 'encrypted', 'progress', 'message',
        'file_path', 'size', 'chunk_size', 'chunks_received', 'fingerprint',
        'started_at', 'finished_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_full' => 'boolean',
            'encrypted' => 'boolean',
            'progress' => 'integer',
            'size' => 'integer',
            'chunk_size' => 'integer',
            'chunks_received' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<BackupRun>  $query
     * @return Builder<BackupRun>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function isExport(): bool
    {
        return $this->type === self::TYPE_EXPORT;
    }

    public function isImport(): bool
    {
        return $this->type === self::TYPE_IMPORT;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isWorking(): bool
    {
        return in_array($this->status, self::WORKING_STATUSES, true);
    }

    public function isReplace(): bool
    {
        return $this->mode === self::MODE_REPLACE;
    }

    /** Anzahl der Teile eines Uploads (0 ohne Größe oder Teilgröße). */
    public function chunkCount(): int
    {
        if (! $this->size || ! $this->chunk_size) {
            return 0;
        }

        return intdiv($this->size + $this->chunk_size - 1, $this->chunk_size);
    }

    /** Ob ein fertiger Export (noch) heruntergeladen werden kann. */
    public function isDownloadable(): bool
    {
        return $this->isExport()
            && $this->status === self::STATUS_DONE
            && $this->file_path !== null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
