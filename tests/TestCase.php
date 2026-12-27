<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    /** Arbeitsverzeichnis der Backups in Tests (statt storage/app/private/backups). */
    private const TEST_BACKUP_DIRECTORY = 'framework/testing/backups';

    protected function setUp(): void
    {
        parent::setUp();

        // KI-generiert: Exporte und Importe der Tests nie im echten Arbeitsverzeichnis.
        $directory = storage_path(self::TEST_BACKUP_DIRECTORY);
        config(['backup.directory' => $directory]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
    }
}
