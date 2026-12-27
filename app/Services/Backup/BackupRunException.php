<?php

namespace App\Services\Backup;

use Symfony\Component\HttpFoundation\Response;

/**
 * Ein Backup-Lauf kann nicht starten oder weitergehen; die Meldung ist für den
 * Benutzer bestimmt. Der Status entspricht dem HTTP-Status der Antwort von Web und API,
 * der Grund (reason) einer Maschine, z. B. dem Python-Client.
 */
class BackupRunException extends \RuntimeException
{
    public const INVALID = Response::HTTP_UNPROCESSABLE_ENTITY;

    public const CONFLICT = Response::HTTP_CONFLICT;

    public const INSUFFICIENT_STORAGE = Response::HTTP_INSUFFICIENT_STORAGE;

    public const TOO_LARGE = Response::HTTP_REQUEST_ENTITY_TOO_LARGE;

    /** Gründe einer Ablehnung, die ein Client gezielt behandeln kann. */
    public const REASON_BUSY = 'busy';

    public const REASON_DUPLICATE = 'duplicate';

    public const REASON_PASSWORD = 'password';

    public function __construct(
        string $message,
        public readonly int $status = self::INVALID,
        public readonly ?string $reason = null,
    ) {
        parent::__construct($message);
    }
}
