<?php

// KI-generiert

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Prüft die Funktionen aus docker/entrypoint-functions.sh ohne Container: Jede
 * Probe liest die Datei mit sh ein und ruft eine Funktion auf. Programme wie php
 * und id werden durch kleine Skripte in einem eigenen PATH-Verzeichnis ersetzt.
 */
class DockerEntrypointFunctionsTest extends TestCase
{
    private const FUNCTIONS_FILE = __DIR__.'/../../docker/entrypoint-functions.sh';

    private const VALID_KEY = 'base64:dGVzdHNjaGx1ZXNzZWwtZnVlci1kZW4tdGVzdC0zMmI=';

    // /proc/net/route mit Standardroute über 172.18.0.1 (hexadezimal, Bytes umgekehrt)
    private const ROUTE_TABLE = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
        ."eth0\t00000000\t010012AC\t0003\t0\t0\t0\t00000000\t0\t0\t0\n"
        ."eth0\t000012AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n";

    private string $work;

    private string $fakeBin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir().'/hv-entrypoint-test-'.bin2hex(random_bytes(6));
        $this->fakeBin = $this->work.'/bin';
        mkdir($this->fakeBin, 0700, true);
        mkdir($this->work.'/app/storage', 0700, true);
        file_put_contents($this->work.'/route', self::ROUTE_TABLE);
    }

    protected function tearDown(): void
    {
        // Schreibschutz aus dem Test wieder aufheben, sonst bleibt der Ordner liegen.
        chmod($this->work.'/app/storage', 0700);
        (new Process(['rm', '-rf', $this->work]))->run();

        parent::tearDown();
    }

    /**
     * Ersetzt ein Programm für die Probe durch ein Shell-Skript.
     */
    private function fake(string $program, string $body): void
    {
        $path = $this->fakeBin.'/'.$program;
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0700);
    }

    /**
     * @param  array<string, string|false>  $environment  false entfernt eine Variable
     */
    private function probe(string $snippet, array $environment = []): Process
    {
        $process = new Process(
            ['sh', '-c', '. "$0"; '.$snippet, realpath(self::FUNCTIONS_FILE)],
            $this->work,
            $environment + [
                'PATH' => $this->fakeBin.':'.getenv('PATH'),
                'APP_DIR' => $this->work.'/app',
                'NGINX_RUNTIME_DIR' => $this->work.'/nginx',
                'ROUTE_TABLE' => $this->work.'/route',
                'APP_KEY_FILE' => $this->work.'/app/storage/.app_key',
                'APP_KEY' => false,
                'APP_BIND' => false,
                'TRUSTED_PROXIES' => false,
                'PORT' => false,
                'ADMIN_EMAIL' => false,
                'DB_CONNECTION' => false,
                'DB_DATABASE' => false,
                'DB_HOST' => false,
                'DB_USERNAME' => false,
                'DB_PASSWORD' => false,
                'DB_PORT' => false,
                'DB_WAIT_TIMEOUT' => false,
                'BACKUP_DIRECTORY' => false,
                'BACKUP_QUEUE' => false,
            ],
        );
        $process->run();

        return $process;
    }

    private function assertSucceeds(Process $process): string
    {
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return trim($process->getOutput());
    }

    private function assertFailsWith(Process $process, string $message): void
    {
        $this->assertSame(1, $process->getExitCode(), $process->getOutput());
        $this->assertMatchesRegularExpression('/^FEHLER: /m', $process->getErrorOutput());
        $this->assertStringContainsString($message, $process->getErrorOutput());
    }

    // --- Version ---------------------------------------------------------------

    // KI-generiert
    public function test_the_start_announces_the_version_of_the_version_file(): void
    {
        file_put_contents($this->work.'/app/VERSION', "1.2.3+20261223T1030Z\n");

        $this->assertSame('Hausverwaltung 1.2.3+20261223T1030Z', $this->assertSucceeds($this->probe('announce_version')));
    }

    // KI-generiert
    public function test_the_start_names_an_unknown_version_without_version_file(): void
    {
        $this->assertSame('Hausverwaltung (Version unbekannt)', $this->assertSucceeds($this->probe('announce_version')));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function untidyVersionFiles(): array
    {
        return [
            'Steuerzeichen' => ["1.2.3\e[31m+x\r", '1.2.331m+x'],
            'nur erste Zeile' => ["1.2.3\nFEHLER: gefälscht\n", '1.2.3'],
            'zu lang' => [str_repeat('9', 100), str_repeat('9', 64)],
            'nur fremde Zeichen' => ["\t \n", '(Version unbekannt)'],
        ];
    }

    // KI-generiert
    #[DataProvider('untidyVersionFiles')]
    public function test_the_announced_version_contains_only_version_characters(string $content, string $expected): void
    {
        file_put_contents($this->work.'/app/VERSION', $content);

        $this->assertSame('Hausverwaltung '.$expected, $this->assertSucceeds($this->probe('announce_version')));
    }

    // KI-generiert
    public function test_the_entrypoint_announces_the_version_first(): void
    {
        $entrypoint = (string) file_get_contents(__DIR__.'/../../docker/entrypoint.sh');

        $this->assertMatchesRegularExpression('/cd "\$APP_DIR"\s+announce_version\s+require_non_root/', $entrypoint);
    }

    // --- Port und nginx --------------------------------------------------------

    // KI-generiert
    public function test_the_port_defaults_to_8080(): void
    {
        $this->assertSame('8080', $this->assertSucceeds($this->probe('validate_port; echo "$PORT"')));
    }

    // KI-generiert
    public function test_an_unprivileged_port_is_accepted(): void
    {
        $this->assertSame('1024 65535', $this->assertSucceeds($this->probe(
            'PORT=1024; validate_port; a=$PORT; PORT=65535; validate_port; echo "$a $PORT"',
        )));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidPorts(): array
    {
        return [
            'privilegiert' => ['80'],
            'knapp darunter' => ['1023'],
            'zu groß' => ['65536'],
            'keine Zahl' => ['acht'],
            'negativ' => ['-8080'],
            'mit Leerzeichen' => ['80 80'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidPorts')]
    public function test_an_invalid_port_stops_the_start(string $port): void
    {
        $this->assertFailsWith($this->probe('validate_port', ['PORT' => $port]), 'PORT muss eine Zahl von 1024 bis 65535 sein');
    }

    // KI-generiert
    public function test_nginx_gets_its_temp_directories_and_the_listen_line(): void
    {
        $this->assertSucceeds($this->probe('validate_port; prepare_nginx', ['PORT' => '9123']));

        $this->assertSame("listen 0.0.0.0:9123;\n", file_get_contents($this->work.'/nginx/listen.conf'));
        foreach (['client_body', 'fastcgi', 'proxy', 'scgi', 'uwsgi'] as $subdir) {
            $this->assertDirectoryExists($this->work.'/nginx/'.$subdir);
        }
    }

    // --- Backups ---------------------------------------------------------------

    // KI-generiert
    public function test_backups_get_their_directories_the_download_location_and_the_worker(): void
    {
        $output = $this->assertSucceeds($this->probe('prepare_backups; echo "worker=$HV_BACKUP_WORKER"'));

        $directory = $this->work.'/app/storage/app/private/backups';
        foreach (['exports', 'uploads', 'work'] as $subdir) {
            $this->assertDirectoryExists($directory.'/'.$subdir);
            $this->assertSame(0700, fileperms($directory.'/'.$subdir) & 0777);
        }
        $this->assertSame(
            "location /_backup-downloads/ {\n    internal;\n    alias {$directory}/exports/;\n}\n",
            file_get_contents($this->work.'/nginx/backup-downloads.conf'),
        );
        $this->assertSame('worker=true', $output);
        $this->assertStringContainsString("'sendfile_prefix' => '/_backup-downloads/'", (string) file_get_contents(__DIR__.'/../../config/backup.php'));
    }

    // KI-generiert
    public function test_an_own_backup_directory_is_used(): void
    {
        $directory = $this->work.'/eigene-backups/';

        $this->assertSucceeds($this->probe('prepare_backups', ['BACKUP_DIRECTORY' => $directory]));

        $this->assertDirectoryExists($directory.'exports');
        $this->assertStringContainsString('alias '.$this->work.'/eigene-backups/exports/;', (string) file_get_contents($this->work.'/nginx/backup-downloads.conf'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function backupQueueSwitches(): array
    {
        return [
            'false' => ['false', 'false'],
            'Off' => ['Off', 'false'],
            '0' => ['0', 'false'],
            'yes' => ['yes', 'true'],
            '1' => ['1', 'true'],
        ];
    }

    // KI-generiert
    #[DataProvider('backupQueueSwitches')]
    public function test_the_backup_queue_switches_the_worker(string $value, string $expected): void
    {
        $output = $this->assertSucceeds($this->probe('prepare_backups; echo "$HV_BACKUP_WORKER"', ['BACKUP_QUEUE' => $value]));

        $this->assertSame($expected, $output);
    }

    // KI-generiert
    public function test_an_unknown_backup_queue_value_stops_the_start(): void
    {
        $this->assertFailsWith($this->probe('prepare_backups', ['BACKUP_QUEUE' => 'vielleicht']), 'BACKUP_QUEUE muss true oder false sein');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBackupDirectories(): array
    {
        return [
            'relativ' => ['backups'],
            'Leerzeichen' => ['/var/meine backups'],
            'Semikolon' => ['/var/backups;'],
            'nach oben' => ['/var/www/../backups'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidBackupDirectories')]
    public function test_an_unusable_backup_directory_stops_the_start(string $directory): void
    {
        $this->assertFailsWith($this->probe('prepare_backups', ['BACKUP_DIRECTORY' => $directory]), 'BACKUP_DIRECTORY muss ein absoluter Pfad');
    }

    // KI-generiert
    public function test_an_unwritable_backup_directory_stops_the_start_with_a_hint(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root darf in jedes Verzeichnis schreiben.');
        }
        $directory = $this->work.'/eingebunden';
        mkdir($directory, 0500);

        try {
            $result = $this->probe('prepare_backups', ['BACKUP_DIRECTORY' => $directory]);
        } finally {
            chmod($directory, 0700);
        }

        $this->assertFailsWith($result, $directory.' ist nicht beschreibbar.');
        $this->assertFailsWith($result, 'braucht ein eingebundenes Verzeichnis, das UID 33 gehört');
    }

    // KI-generiert
    public function test_the_compose_template_and_the_env_example_name_the_same_backup_directory(): void
    {
        $compose = (string) file_get_contents(dirname(self::FUNCTIONS_FILE, 2).'/docker-compose.yml');
        $env = (string) file_get_contents(dirname(self::FUNCTIONS_FILE, 2).'/.env.docker.example');

        $this->assertStringContainsString('# - /mnt/platte/hv-backups:/backup-work', $compose);
        $this->assertStringContainsString('# BACKUP_DIRECTORY=/backup-work', $env);
    }

    // KI-generiert
    public function test_the_entrypoint_prepares_the_backups_after_the_storage(): void
    {
        $entrypoint = (string) file_get_contents(dirname(self::FUNCTIONS_FILE).'/entrypoint.sh');

        $this->assertMatchesRegularExpression('/^prepare_storage\nprepare_backups$/m', $entrypoint);
    }

    // --- Benutzer und Speicher -------------------------------------------------

    // KI-generiert
    public function test_root_is_refused(): void
    {
        $this->fake('id', 'echo 0');

        $this->assertFailsWith($this->probe('require_non_root'), 'Der Container darf nicht als root laufen');
    }

    // KI-generiert
    public function test_another_user_is_accepted(): void
    {
        $this->fake('id', 'echo 33');

        $this->assertSucceeds($this->probe('require_non_root'));
    }

    // KI-generiert
    public function test_storage_must_be_writable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Als root ist jedes Verzeichnis beschreibbar.');
        }

        $this->assertSucceeds($this->probe('require_writable_storage'));

        chmod($this->work.'/app/storage', 0500);
        $this->assertFailsWith($this->probe('require_writable_storage'), $this->work.'/app/storage ist für');
    }

    // KI-generiert
    public function test_storage_directories_are_created(): void
    {
        $this->assertSucceeds($this->probe('prepare_storage'));

        foreach (['storage/app/private', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $directory) {
            $this->assertDirectoryExists($this->work.'/app/'.$directory);
        }
    }

    // --- Administrator ---------------------------------------------------------

    /**
     * @return array<string, array{0: string|false, 1: string}>
     */
    public static function invalidAdminEmails(): array
    {
        return [
            'fehlt' => [false, 'ADMIN_EMAIL muss auf die E-Mail-Adresse'],
            'leer' => ['', 'ADMIN_EMAIL muss auf die E-Mail-Adresse'],
            'Platzhalter .com' => ['admin@example.com', 'ADMIN_EMAIL muss auf die E-Mail-Adresse'],
            'Platzhalter .org' => ['admin@example.org', 'ADMIN_EMAIL muss auf die E-Mail-Adresse'],
            'ohne @' => ['verwalter', 'ADMIN_EMAIL ist keine E-Mail-Adresse'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidAdminEmails')]
    public function test_the_admin_email_is_checked(string|false $email, string $message): void
    {
        $this->assertFailsWith($this->probe('require_admin_email', ['ADMIN_EMAIL' => $email]), $message);
    }

    // KI-generiert
    public function test_a_real_admin_email_is_accepted(): void
    {
        $this->assertSucceeds($this->probe('require_admin_email', ['ADMIN_EMAIL' => 'verwalter@beispiel.test']));
    }

    // --- Reverse Proxy ---------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function bindAddresses(): array
    {
        return [
            'IPv4 loopback' => ['127.0.0.1', true],
            'anderes 127er' => ['127.0.1.1', true],
            'IPv6 loopback' => ['::1', true],
            'IPv6 loopback in Klammern' => ['[::1]', true],
            'alle' => ['0.0.0.0', false],
            'Heimnetz' => ['192.168.1.10', false],
            'leer' => ['', false],
            'Name' => ['localhost', false],
        ];
    }

    // KI-generiert
    #[DataProvider('bindAddresses')]
    public function test_loopback_addresses_are_recognised(string $address, bool $loopback): void
    {
        $process = $this->probe('is_loopback_address '.escapeshellarg($address).' && echo ja || echo nein');

        $this->assertSame($loopback ? 'ja' : 'nein', $this->assertSucceeds($process));
    }

    // KI-generiert
    public function test_the_docker_gateway_is_read_from_the_route_table(): void
    {
        $this->assertSame('172.18.0.1', $this->assertSucceeds($this->probe('docker_gateway')));
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function unusableRouteTables(): array
    {
        return [
            'fehlt' => [null],
            'ohne Standardroute' => ["Iface\tDestination\tGateway\neth0\t000012AC\t00000000\n"],
            'kein Hex' => ["Iface\tDestination\tGateway\neth0\t00000000\tZZ0012AC\n"],
            'zu kurz' => ["Iface\tDestination\tGateway\neth0\t00000000\t0012AC\n"],
        ];
    }

    // KI-generiert
    #[DataProvider('unusableRouteTables')]
    public function test_an_unusable_route_table_yields_no_gateway(?string $table): void
    {
        $table === null ? unlink($this->work.'/route') : file_put_contents($this->work.'/route', $table);

        $this->assertSame(1, $this->probe('docker_gateway')->getExitCode());
    }

    // KI-generiert
    public function test_without_trusted_proxies_nothing_is_checked(): void
    {
        $process = $this->probe('configure_trusted_proxies; echo "[${TRUSTED_PROXIES:-}]"', ['APP_BIND' => '0.0.0.0']);

        $this->assertSame('[]', $this->assertSucceeds($process));
    }

    // KI-generiert
    public function test_the_placeholder_becomes_the_gateway_address(): void
    {
        $process = $this->probe('configure_trusted_proxies >/dev/null; echo "$TRUSTED_PROXIES"', [
            'APP_BIND' => '127.0.0.1',
            'TRUSTED_PROXIES' => 'Docker-Gateway, 10.0.0.0/8',
        ]);

        $this->assertSame('172.18.0.1, 10.0.0.0/8', $this->assertSucceeds($process));
    }

    // KI-generiert
    public function test_fixed_addresses_need_no_route_table(): void
    {
        unlink($this->work.'/route');

        $process = $this->probe('configure_trusted_proxies', ['APP_BIND' => '127.0.0.1', 'TRUSTED_PROXIES' => '172.20.0.1']);

        $this->assertStringContainsString('von: 172.20.0.1', $this->assertSucceeds($process));
    }

    // KI-generiert
    public function test_trusted_proxies_require_a_loopback_binding(): void
    {
        $this->assertFailsWith(
            $this->probe('configure_trusted_proxies', ['APP_BIND' => '0.0.0.0', 'TRUSTED_PROXIES' => 'docker-gateway']),
            'TRUSTED_PROXIES ist gesetzt, aber APP_BIND ist nicht 127.0.0.1 (sondern: 0.0.0.0)',
        );
        $this->assertFailsWith(
            $this->probe('configure_trusted_proxies', ['TRUSTED_PROXIES' => '172.20.0.1']),
            'APP_BIND ist nicht 127.0.0.1 (sondern: leer)',
        );
    }

    // KI-generiert
    public function test_an_undeterminable_gateway_stops_the_start(): void
    {
        unlink($this->work.'/route');

        $this->assertFailsWith(
            $this->probe('configure_trusted_proxies', ['APP_BIND' => '127.0.0.1', 'TRUSTED_PROXIES' => 'docker-gateway']),
            'Das Gateway des Docker-Netzes ist nicht ermittelbar',
        );
    }

    // --- APP_KEY ---------------------------------------------------------------

    // KI-generiert
    public function test_a_valid_configuration_passes_quietly(): void
    {
        $this->fake('php', 'echo "$*" > "$PWD/php.log"; echo "The application environment is [production]."');

        $this->assertSame('', $this->assertSucceeds($this->probe('CONFIGURATION_ERRORS="$PWD/config.err"; check_configuration')));
        $this->assertSame("artisan env --no-ansi\n", file_get_contents($this->work.'/php.log'));
        $this->assertFileDoesNotExist($this->work.'/config.err');
    }

    // KI-generiert
    public function test_an_invalid_setting_stops_the_start_with_its_message(): void
    {
        // So gibt artisan eine Ausnahme aus der Konfiguration aus: auf stdout, eingerahmt.
        $this->fake('php', 'printf "\\n%s\\n%s\\n%s\\n" "In MailUrl.php line 106:" "      " "  APP_URL: \\"hostname:9090\\" muss mit http:// oder https:// beginnen.  "; exit 1');

        $process = $this->probe('CONFIGURATION_ERRORS="$PWD/config.err"; check_configuration');

        $this->assertFailsWith($process, 'Ungültige Einstellung in der .env (siehe oben).');
        $this->assertStringContainsString("In MailUrl.php line 106:\nAPP_URL: \"hostname:9090\" muss mit http:// oder https:// beginnen.\nFEHLER: ", $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->work.'/config.err');
    }

    // KI-generiert
    public function test_a_fatal_error_is_shown_without_its_stack_trace(): void
    {
        $this->fake('php', 'printf "%s\\n" "PHP Fatal error:  Uncaught InvalidArgumentException: TRUSTED_PROXIES: \\"*\\" vertraut jedem Absender." "Stack trace:" "#0 /var/www/html/config/trustedproxy.php(7)" >&2; exit 255');

        $process = $this->probe('CONFIGURATION_ERRORS="$PWD/config.err"; check_configuration');

        $this->assertFailsWith($process, 'Ungültige Einstellung in der .env (siehe oben).');
        $this->assertStringContainsString('TRUSTED_PROXIES: "*" vertraut jedem Absender.', $process->getErrorOutput());
        $this->assertStringNotContainsString('Stack trace', $process->getErrorOutput());
        $this->assertStringNotContainsString('#0 ', $process->getErrorOutput());
    }

    // KI-generiert
    public function test_a_given_app_key_is_kept(): void
    {
        $this->fake('php', 'exit 99');

        $process = $this->probe('ensure_app_key; echo "$APP_KEY"', ['APP_KEY' => self::VALID_KEY]);

        $this->assertSame(self::VALID_KEY, $this->assertSucceeds($process));
        $this->assertFileDoesNotExist($this->work.'/app/storage/.app_key');
    }

    // KI-generiert
    public function test_a_missing_key_is_generated_once_and_stored_privately(): void
    {
        $this->fake('php', 'echo '.self::VALID_KEY);

        $this->assertStringEndsWith(self::VALID_KEY, $this->assertSucceeds($this->probe('ensure_app_key; echo "$APP_KEY"')));
        $this->assertSame(self::VALID_KEY."\n", file_get_contents($this->work.'/app/storage/.app_key'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->work.'/app/storage/.app_key')), -4));

        // Beim nächsten Start wird der gespeicherte Schlüssel gelesen, nicht neu erzeugt.
        $this->fake('php', 'exit 99');
        $this->assertSame(self::VALID_KEY, $this->assertSucceeds($this->probe('ensure_app_key >/dev/null; echo "$APP_KEY"')));
    }

    // KI-generiert
    public function test_a_failing_key_generation_shows_the_reason(): void
    {
        $this->fake('php', 'echo "TRUSTED_PROXIES: \"*\" vertraut jedem Absender."; exit 1');

        $process = $this->probe('ensure_app_key');

        $this->assertFailsWith($process, 'APP_KEY konnte nicht erzeugt werden');
        $this->assertStringContainsString('vertraut jedem Absender', $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->work.'/app/storage/.app_key');
        $this->assertFileDoesNotExist($this->work.'/app/storage/.app_key.tmp');
    }

    // KI-generiert
    public function test_a_stored_invalid_key_stops_the_start(): void
    {
        file_put_contents($this->work.'/app/storage/.app_key', 'kein-schluessel');

        $this->assertFailsWith($this->probe('ensure_app_key'), 'enthält keinen gültigen Schlüssel');
    }

    // --- Datenbank -------------------------------------------------------------

    // KI-generiert
    public function test_sqlite_is_the_default_and_the_file_is_created(): void
    {
        $output = $this->assertSucceeds($this->probe('configure_database; echo "$DB_CONNECTION $DB_DATABASE"'));

        $this->assertSame('sqlite '.$this->work.'/app/storage/app/database.sqlite', $output);
        $this->assertFileExists($this->work.'/app/storage/app/database.sqlite');
    }

    // KI-generiert
    public function test_a_relative_sqlite_path_is_refused(): void
    {
        $this->assertFailsWith(
            $this->probe('configure_database', ['DB_DATABASE' => 'database.sqlite']),
            'DB_DATABASE muss für SQLite ein absoluter Pfad sein',
        );
    }

    // KI-generiert
    public function test_a_database_server_needs_all_credentials(): void
    {
        $this->assertFailsWith(
            $this->probe('configure_database', ['DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'postgres']),
            'Für DB_CONNECTION=pgsql fehlen: DB_DATABASE DB_USERNAME DB_PASSWORD',
        );
    }

    /**
     * @return array<string, array{0: string, 1: string|false, 2: string}>
     */
    public static function databaseServers(): array
    {
        return [
            'MariaDB Standardport' => ['mariadb', false, '3306'],
            'MySQL eigener Port' => ['mysql', '3307', '3307'],
            'PostgreSQL Standardport' => ['pgsql', false, '5432'],
        ];
    }

    // KI-generiert
    #[DataProvider('databaseServers')]
    public function test_a_database_server_gets_its_port(string $connection, string|false $port, string $expected): void
    {
        $process = $this->probe('configure_database; echo "$DB_PORT"', [
            'DB_CONNECTION' => $connection, 'DB_HOST' => 'db', 'DB_DATABASE' => 'hv',
            'DB_USERNAME' => 'hv', 'DB_PASSWORD' => 'geheim', 'DB_PORT' => $port,
        ]);

        $this->assertSame($expected, $this->assertSucceeds($process));
    }

    // KI-generiert
    public function test_an_invalid_database_port_is_refused(): void
    {
        $this->assertFailsWith($this->probe('configure_database', [
            'DB_CONNECTION' => 'mariadb', 'DB_HOST' => 'db', 'DB_DATABASE' => 'hv',
            'DB_USERNAME' => 'hv', 'DB_PASSWORD' => 'geheim', 'DB_PORT' => '70000',
        ]), 'DB_PORT ist keine gültige Portnummer: 70000');
    }

    // KI-generiert
    public function test_an_unknown_database_is_refused(): void
    {
        $this->assertFailsWith(
            $this->probe('configure_database', ['DB_CONNECTION' => 'oracle']),
            'DB_CONNECTION muss sqlite, mysql, mariadb oder pgsql sein, nicht: oracle',
        );
    }

    // KI-generiert
    public function test_waiting_for_the_database_ends_when_it_answers(): void
    {
        $this->fake('php', 'exit 0');

        $this->assertSucceeds($this->probe('DATABASE_READY_ERRORS="$PWD/db.err"; wait_for_database', ['DB_CONNECTION' => 'sqlite']));
        $this->assertFileDoesNotExist($this->work.'/db.err');
    }

    // KI-generiert
    public function test_an_unreachable_database_stops_the_start_after_the_timeout(): void
    {
        $this->fake('php', 'echo "Connection refused" >&2; exit 1');

        $process = $this->probe('DATABASE_READY_ERRORS="$PWD/db.err"; wait_for_database', [
            'DB_CONNECTION' => 'mariadb', 'DB_WAIT_TIMEOUT' => '0',
        ]);

        $this->assertFailsWith($process, 'Datenbank (mariadb) nach 0 Sekunden nicht erreichbar');
        $this->assertStringContainsString('Connection refused', $process->getErrorOutput());
    }

    // KI-generiert
    public function test_an_invalid_wait_timeout_is_refused(): void
    {
        $this->assertFailsWith($this->probe('wait_for_database', ['DB_WAIT_TIMEOUT' => 'lange']), 'DB_WAIT_TIMEOUT ist keine Zahl: lange');
    }

    // KI-generiert
    public function test_reference_data_is_seeded_but_never_the_admin(): void
    {
        $this->fake('php', 'echo "$*" >> "$PWD/php.log"');

        $this->assertSucceeds($this->probe('seed_reference_data'));

        $log = file_get_contents($this->work.'/php.log');
        $this->assertStringContainsString('--class=CostCategorySeeder', $log);
        $this->assertStringContainsString('--class=BillingTemplateSeeder', $log);
        $this->assertStringContainsString('--class=ThemeSeeder', $log);
        $this->assertStringNotContainsString('AdminUserSeeder', $log);
    }
}
