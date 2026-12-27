<?php

// KI-generiert

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Prüft docker/backup/hv-backup.sh ohne Server: curl wird durch ein kleines Skript
 * ersetzt, das seine Argumente protokolliert, eine vorbereitete Antwort in die Datei
 * hinter --output kopiert und den HTTP-Status ausgibt.
 */
class BackupCronScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../docker/backup/hv-backup.sh';

    private const URL = 'https://hv.example.test/api';

    private const PASSWORD = 'ein-langes-test-passwort-123';

    private const TOKEN = '1|testtoken';

    private const RUN_ID = 'a1b2c3d4-0000-4000-8000-000000000001';

    private string $work;

    private string $config;

    private string $backups;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir().'/hv-cron-test-'.bin2hex(random_bytes(6));
        $this->backups = $this->work.'/backups';
        mkdir($this->work.'/bin', 0700, true);
        $this->config = $this->work.'/backup.curl';
        file_put_contents($this->config, 'header = "Authorization: Bearer '.self::TOKEN."\"\n".'header = "X-Backup-Password: '.self::PASSWORD."\"\n");
        chmod($this->config, 0600);
        $this->fakeCurl();
        $this->respondWith($this->archive(true));
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->work]))->run();

        parent::tearDown();
    }

    /**
     * Ersatz für curl, je nach Anfrage: Start (POST …/backup/exports, Status
     * FAKE_START_STATUS, Standard 202), Stand (GET …/backup/runs/…, der Reihe nach die
     * Zustände aus FAKE_RUN_STATES, danach der letzte), Download und direkter Download
     * (FAKE_BODY mit FAKE_STATUS) und Löschen (204). Jede Anfrage steht als
     * "METHODE ADRESSE" in FAKE_REQUESTS.
     */
    private function fakeCurl(): void
    {
        $path = $this->work.'/bin/curl';
        file_put_contents($path, <<<'SH'
            #!/bin/sh
            out=""
            method=GET
            for arg in "$@"; do
                printf '%s\n' "$arg" >> "$FAKE_ARGS"
            done
            while [ $# -gt 0 ]; do
                case "$1" in
                    --output) out=$2 ;;
                    --request) method=$2 ;;
                esac
                url=$1
                shift
            done
            printf '%s %s\n' "$method" "$url" >> "$FAKE_REQUESTS"
            [ -n "${FAKE_CURL_FAILS:-}" ] && exit 7
            case "$method $url" in
                "POST "*/backup/exports*)
                    status=${FAKE_START_STATUS:-202}
                    if [ "$status" = 202 ]; then
                        printf '{"data":{"id":"%s","status":"queued","message":null}}' "$FAKE_RUN_ID" > "$out"
                    else
                        cp "$FAKE_BODY" "$out"
                    fi
                    printf '%s' "$status" ;;
                "GET "*/backup/runs/*)
                    count=$(($(cat "$FAKE_COUNTER" 2>/dev/null || echo 0) + 1))
                    echo "$count" > "$FAKE_COUNTER"
                    state=$(echo "${FAKE_RUN_STATES:-done}" | awk -v n="$count" '{ print (n <= NF ? $n : $NF) }')
                    printf '{"data":{"id":"%s","status":"%s","message":"Platte voll"}}' "$FAKE_RUN_ID" "$state" > "$out"
                    printf '200' ;;
                "DELETE "*)
                    : > "$out"
                    printf '204' ;;
                *)
                    cp "$FAKE_BODY" "$out"
                    printf '%s' "${FAKE_STATUS:-200}" ;;
            esac
            SH);
        chmod($path, 0700);
    }

    private function archive(bool $encrypted): string
    {
        $path = $this->work.'/antwort.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('backup.json', '{}');
        if ($encrypted) {
            $zip->setEncryptionName('backup.json', ZipArchive::EM_AES_256, self::PASSWORD);
        }
        $zip->close();

        return $path;
    }

    private function respondWith(string $bodyFile): void
    {
        copy($bodyFile, $this->work.'/body');
    }

    /**
     * @param  array<string, string|false>  $environment  false entfernt eine Variable
     */
    private function runScript(array $environment = []): Process
    {
        $process = new Process(['sh', realpath(self::SCRIPT)], $this->work, $environment + [
            'PATH' => $this->work.'/bin:'.getenv('PATH'),
            'HV_BACKUP_URL' => self::URL,
            'HV_BACKUP_CURL_CONFIG' => $this->config,
            'HV_BACKUP_DIR' => $this->backups,
            'FAKE_ARGS' => $this->work.'/args',
            'FAKE_BODY' => $this->work.'/body',
            'FAKE_REQUESTS' => $this->work.'/requests',
            'FAKE_COUNTER' => $this->work.'/counter',
            'FAKE_RUN_ID' => self::RUN_ID,
            'HV_BACKUP_POLL_SECONDS' => '0',
            'CREDENTIALS_DIRECTORY' => false,
            'HV_BACKUP_RESOLVE' => false,
            'HV_BACKUP_TYPE' => false,
        ]);
        $process->run();

        return $process;
    }

    /**
     * @return list<string>
     */
    private function curlArguments(): array
    {
        return file($this->work.'/args', FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * @return list<string> "METHODE ADRESSE" je Anfrage
     */
    private function requests(): array
    {
        return file($this->work.'/requests', FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * @return list<string>
     */
    private function storedBackups(): array
    {
        return array_map('basename', glob($this->backups.'/hausverwaltung-*.zip') ?: []);
    }

    public function test_an_encrypted_full_backup_is_stored_and_no_secret_is_on_the_command_line(): void
    {
        $process = $this->runScript();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getOutput().$process->getErrorOutput(), 'Erfolg bleibt still (Cron-Mail)');
        $stored = $this->storedBackups();
        $this->assertCount(1, $stored);
        $this->assertMatchesRegularExpression('/^hausverwaltung-full-\d{4}-\d{2}-\d{2}_\d{6}\.zip$/', $stored[0]);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->backups.'/'.$stored[0])), -4));
        $this->assertSame([], glob($this->backups.'/.*.part') ?: [], 'keine Teildatei bleibt liegen');

        $this->assertSame([
            'POST '.self::URL.'/backup/exports?encryption=aes-256',
            'GET '.self::URL.'/backup/runs/'.self::RUN_ID,
            'GET '.self::URL.'/backup/exports/'.self::RUN_ID.'/download',
            'DELETE '.self::URL.'/backup/exports/'.self::RUN_ID,
        ], $this->requests());
        $arguments = $this->curlArguments();
        $this->assertContains('{"full":true}', $arguments);
        $this->assertContains($this->config, $arguments);
        $this->assertContains('=https', $arguments);
        $commandLine = implode(' ', $arguments);
        $this->assertStringNotContainsString(self::PASSWORD, $commandLine);
        $this->assertStringNotContainsString(self::TOKEN, $commandLine);
    }

    public function test_the_user_backup_uses_its_own_endpoint(): void
    {
        $this->assertSame(0, $this->runScript(['HV_BACKUP_TYPE' => 'user', 'HV_BACKUP_URL' => self::URL.'/'])->getExitCode());

        $this->assertContains('{"full":false}', $this->curlArguments());
        $this->assertStringStartsWith('hausverwaltung-user-', $this->storedBackups()[0]);
    }

    public function test_resolve_keeps_the_call_on_this_machine(): void
    {
        $this->runScript(['HV_BACKUP_RESOLVE' => '127.0.0.1']);
        $this->assertContains('hv.example.test:443:127.0.0.1', $this->curlArguments());
    }

    public function test_resolve_handles_ports_and_ipv6(): void
    {
        $this->runScript(['HV_BACKUP_RESOLVE' => '::1', 'HV_BACKUP_URL' => 'https://hv.example.test:8443/api']);
        $this->assertContains('hv.example.test:8443:[::1]', $this->curlArguments());
    }

    public function test_a_resolve_value_that_is_no_ip_address_is_refused(): void
    {
        $process = $this->runScript(['HV_BACKUP_RESOLVE' => '127.0.0.1;rm']);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('HV_BACKUP_RESOLVE', $process->getErrorOutput());
    }

    public function test_a_resolve_value_with_port_is_refused_with_a_hint(): void
    {
        $process = $this->runScript(['HV_BACKUP_RESOLVE' => '127.0.0.1:8081']);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('ohne Port', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->work.'/args', 'curl wurde nicht aufgerufen');
    }

    public function test_the_systemd_credential_is_used_when_no_path_is_set(): void
    {
        $credentials = $this->work.'/credentials';
        mkdir($credentials, 0700);
        copy($this->config, $credentials.'/backup.curl');
        // systemd gibt den Lesezugriff per ACL; die Gruppenbits zeigen dann die ACL-Maske.
        chmod($credentials.'/backup.curl', 0440);

        $process = $this->runScript(['HV_BACKUP_CURL_CONFIG' => false, 'CREDENTIALS_DIRECTORY' => $credentials]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertContains($credentials.'/backup.curl', $this->curlArguments());
    }

    public function test_an_explicit_path_into_another_directory_is_still_checked(): void
    {
        $credentials = $this->work.'/credentials';
        mkdir($credentials, 0700);
        chmod($this->config, 0640);

        $process = $this->runScript(['CREDENTIALS_DIRECTORY' => $credentials]);

        $this->assertSame(2, $process->getExitCode(), 'nur das Credential selbst ist ausgenommen');
    }

    public function test_a_readable_config_is_refused(): void
    {
        chmod($this->config, 0644);

        $process = $this->runScript();

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('chmod 600', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->work.'/args', 'curl wurde nicht aufgerufen');
    }

    public function test_a_missing_config_is_refused(): void
    {
        $process = $this->runScript(['HV_BACKUP_CURL_CONFIG' => $this->work.'/fehlt.curl']);

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('fehlt', $process->getErrorOutput());
    }

    public function test_a_config_with_placeholders_is_refused(): void
    {
        file_put_contents($this->config, "header = \"Authorization: Bearer <TOKEN>\"\n");

        $process = $this->runScript();

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('Platzhalter', $process->getErrorOutput());
    }

    public function test_plain_http_needs_the_explicit_switch(): void
    {
        $refused = $this->runScript(['HV_BACKUP_URL' => 'http://127.0.0.1:8080/api']);
        $this->assertSame(2, $refused->getExitCode());
        $this->assertStringContainsString('HV_BACKUP_ALLOW_HTTP', $refused->getErrorOutput());

        $allowed = $this->runScript(['HV_BACKUP_URL' => 'http://127.0.0.1:8080/api', 'HV_BACKUP_ALLOW_HTTP' => 'true']);
        $this->assertSame(0, $allowed->getExitCode(), $allowed->getErrorOutput());
        $this->assertContains('=http', $this->curlArguments());
    }

    public function test_invalid_settings_are_refused(): void
    {
        $this->assertSame(2, $this->runScript(['HV_BACKUP_URL' => false])->getExitCode());
        $this->assertSame(2, $this->runScript(['HV_BACKUP_URL' => 'ftp://hv.example.test'])->getExitCode());
        $this->assertSame(2, $this->runScript(['HV_BACKUP_TYPE' => 'alles'])->getExitCode());
        $this->assertSame(2, $this->runScript(['HV_BACKUP_KEEP_DAYS' => 'viele'])->getExitCode());
        $this->assertSame(2, $this->runScript(['HV_BACKUP_MAX_TIME' => '-1'])->getExitCode());
        $this->assertSame(2, $this->runScript(['HV_BACKUP_MAX_TIME' => '0'])->getExitCode());
        $this->assertSame(2, $this->runScript(['HV_BACKUP_POLL_SECONDS' => 'oft'])->getExitCode());
        $this->assertSame([], $this->storedBackups());
    }

    public function test_an_http_error_is_reported_with_the_message_and_nothing_is_stored(): void
    {
        file_put_contents($this->work.'/fehler.json', '{"message":"Diesem API-Token fehlt die Berechtigung"}');
        $this->respondWith($this->work.'/fehler.json');

        $process = $this->runScript(['FAKE_START_STATUS' => '403']);

        $this->assertSame(3, $process->getExitCode());
        $this->assertStringContainsString('HTTP 403', $process->getErrorOutput());
        $this->assertStringContainsString('Berechtigung', $process->getErrorOutput());
        $this->assertSame([], $this->storedBackups());
        $this->assertSame([], glob($this->backups.'/.*.part') ?: []);
    }

    public function test_a_failed_download_is_reported_and_nothing_is_stored(): void
    {
        file_put_contents($this->work.'/fehler.json', '{"message":"Nicht gefunden"}');
        $this->respondWith($this->work.'/fehler.json');

        $process = $this->runScript(['FAKE_STATUS' => '404']);

        $this->assertSame(3, $process->getExitCode());
        $this->assertStringContainsString('HTTP 404: {"message":"Nicht gefunden"}', $process->getErrorOutput());
        $this->assertSame([], $this->storedBackups());
        $this->assertSame([], glob($this->backups.'/.hausverwaltung-*') ?: [], 'keine Teil- oder Antwortdatei bleibt liegen');
    }

    public function test_the_script_waits_until_the_backup_is_done(): void
    {
        $process = $this->runScript(['FAKE_RUN_STATES' => 'queued running running done']);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertCount(4, array_filter($this->requests(), fn ($request) => str_contains($request, '/backup/runs/')));
        $this->assertCount(1, $this->storedBackups());
    }

    public function test_a_failed_backup_is_reported_with_its_message(): void
    {
        $process = $this->runScript(['FAKE_RUN_STATES' => 'running failed']);

        $this->assertSame(3, $process->getExitCode());
        $this->assertStringContainsString('Backup fehlgeschlagen: Platte voll', $process->getErrorOutput());
        $this->assertSame([], $this->storedBackups());
    }

    public function test_waiting_ends_after_the_maximum_time(): void
    {
        $process = $this->runScript(['FAKE_RUN_STATES' => 'running', 'HV_BACKUP_MAX_TIME' => '1', 'HV_BACKUP_POLL_SECONDS' => '1']);

        $this->assertSame(3, $process->getExitCode());
        $this->assertStringContainsString('Zeitüberschreitung', $process->getErrorOutput());
        $this->assertStringContainsString('Backup-Worker', $process->getErrorOutput());
    }

    public function test_an_invalid_run_id_is_refused(): void
    {
        $process = $this->runScript(['FAKE_RUN_ID' => '../../users']);

        $this->assertSame(3, $process->getExitCode());
        $this->assertStringContainsString('keinen gültigen Backup-Lauf', $process->getErrorOutput());
        $this->assertCount(1, $this->requests());
    }

    public function test_an_older_server_gets_the_direct_download(): void
    {
        foreach (['404', '405'] as $status) {
            @unlink($this->work.'/requests');

            $process = $this->runScript(['FAKE_START_STATUS' => $status]);

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame([
                'POST '.self::URL.'/backup/exports?encryption=aes-256',
                'GET '.self::URL.'/backup/full?encryption=aes-256',
            ], $this->requests());
        }
    }

    public function test_a_failing_curl_is_reported(): void
    {
        $process = $this->runScript(['FAKE_CURL_FAILS' => '1']);

        $this->assertSame(3, $process->getExitCode());
        $this->assertSame([], $this->storedBackups());
    }

    public function test_an_unencrypted_archive_is_not_stored(): void
    {
        $this->respondWith($this->archive(false));

        $process = $this->runScript();

        $this->assertSame(4, $process->getExitCode());
        $this->assertStringContainsString('nicht verschlüsselt', $process->getErrorOutput());
        $this->assertSame([], $this->storedBackups());
    }

    public function test_an_answer_that_is_no_zip_is_not_stored(): void
    {
        file_put_contents($this->work.'/kein.zip', '<html>Anmeldung</html>');
        $this->respondWith($this->work.'/kein.zip');

        $this->assertSame(4, $this->runScript()->getExitCode());
        $this->assertSame([], $this->storedBackups());
    }

    public function test_old_backups_are_removed_after_a_successful_run(): void
    {
        mkdir($this->backups, 0700, true);
        $old = $this->backups.'/hausverwaltung-full-2000-01-01_000000.zip';
        $recent = $this->backups.'/hausverwaltung-full-2000-01-02_000000.zip';
        $foreign = $this->backups.'/andere-datei.zip';
        foreach ([$old, $recent, $foreign] as $file) {
            touch($file);
        }
        touch($old, time() - 40 * 86400);
        touch($foreign, time() - 40 * 86400);

        $this->assertSame(0, $this->runScript(['HV_BACKUP_KEEP_DAYS' => '30'])->getExitCode());

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);
        $this->assertFileExists($foreign, 'fremde Dateien bleiben');
    }

    public function test_keep_days_zero_keeps_everything(): void
    {
        mkdir($this->backups, 0700, true);
        $old = $this->backups.'/hausverwaltung-full-2000-01-01_000000.zip';
        touch($old, time() - 400 * 86400);

        $this->assertSame(0, $this->runScript(['HV_BACKUP_KEEP_DAYS' => '0'])->getExitCode());

        $this->assertFileExists($old);
    }
}
