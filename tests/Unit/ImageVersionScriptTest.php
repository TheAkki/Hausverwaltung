<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\AppVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Prüft .github/scripts/image-version.sh, das in GitHub Actions die Versionskennung
 * des Docker-Images berechnet: Tag + Bauzeitpunkt bzw. Commit + Bauzeitpunkt.
 */
class ImageVersionScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../.github/scripts/image-version.sh';

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    // 2026-12-23 10:30:00 UTC
    private const EPOCH = '1798021800';

    private const TIMESTAMP = '20261223T1030Z';

    /**
     * @param  list<string>  $arguments
     */
    private function runScript(array $arguments, string|false $epoch = self::EPOCH): Process
    {
        $process = new Process(['sh', realpath(self::SCRIPT), ...$arguments], null, ['BUILD_EPOCH' => $epoch]);
        $process->run();

        return $process;
    }

    private function versionOf(string $refType, string $refName, string $sha = self::SHA): string
    {
        $process = $this->runScript([$refType, $refName, $sha]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return trim($process->getOutput());
    }

    /** @return array<string, array{string, string}> */
    public static function tags(): array
    {
        return [
            'Version' => ['v1.2.3', '1.2.3'],
            'Vorabversion' => ['v2.0.0-rc.1', '2.0.0-rc.1'],
            'Nullen' => ['v0.0.0', '0.0.0'],
            'ohne v' => ['1.10.0', '1.10.0'],
        ];
    }

    #[DataProvider('tags')]
    public function test_a_tag_gives_the_tag_version_with_the_build_time(string $tag, string $expected): void
    {
        $this->assertSame($expected.'+'.self::TIMESTAMP, $this->versionOf('tag', $tag));
    }

    public function test_without_a_tag_the_short_commit_id_and_the_build_time_are_used(): void
    {
        $this->assertSame('0.0.0-g0123456+'.self::TIMESTAMP, $this->versionOf('branch', 'main'));
        $this->assertSame('0.0.0-g0123456+'.self::TIMESTAMP, $this->versionOf('', ''));
    }

    public function test_a_sha256_commit_id_is_shortened_as_well(): void
    {
        $this->assertSame('0.0.0-gabcdef0+'.self::TIMESTAMP, $this->versionOf('branch', 'main', 'abcdef0'.str_repeat('1', 57)));
    }

    public function test_the_current_time_is_used_without_build_epoch(): void
    {
        $process = $this->runScript(['branch', 'main', self::SHA], false);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertMatchesRegularExpression('/^0\.0\.0-g0123456\+\d{8}T\d{4}Z$/', trim($process->getOutput()));
    }

    public function test_every_result_is_accepted_by_app_version(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hv-image-version-');
        try {
            foreach ([['tag', 'v1.2.3'], ['tag', 'v2.0.0-rc.1'], ['branch', 'main']] as [$refType, $refName]) {
                $version = $this->versionOf($refType, $refName);
                file_put_contents($file, $version."\n");
                $this->assertSame($version, AppVersion::current($file));
            }
        } finally {
            @unlink($file);
        }
    }

    /** @return array<string, array{list<string>, string|false, string}> */
    public static function invalidInputs(): array
    {
        $sha = self::SHA;
        $epoch = self::EPOCH;

        return [
            'zu wenige Argumente' => [['tag', 'v1.2.3'], $epoch, 'Aufruf'],
            'zu viele Argumente' => [['tag', 'v1.2.3', $sha, 'x'], $epoch, 'Aufruf'],
            'Tag mit zwei Stellen' => [['tag', 'v0.1', $sha], $epoch, 'keine Version'],
            'Tag mit führender Null' => [['tag', 'v01.2.3', $sha], $epoch, 'keine Version'],
            'Tag mit Build-Kennung' => [['tag', 'v1.2.3+abc', $sha], $epoch, 'keine Version'],
            'Tag mit Leerzeichen' => [['tag', 'v1.2.3 ; id', $sha], $epoch, 'keine Version'],
            'Tag mit Zeilenumbruch' => [['tag', "v1.2.3\nversion=x", $sha], $epoch, 'keine Version'],
            'leerer Tag' => [['tag', '', $sha], $epoch, 'keine Version'],
            'zu lange Vorabkennung' => [['tag', 'v1.2.3-'.str_repeat('a', 60), $sha], $epoch, 'länger als 64'],
            'kurze Commit-ID' => [['branch', 'main', '0123456'], $epoch, 'Commit-ID'],
            'Großbuchstaben in der Commit-ID' => [['branch', 'main', strtoupper($sha)], $epoch, 'Commit-ID'],
            'leere Commit-ID' => [['branch', 'main', ''], $epoch, 'Commit-ID'],
            'BUILD_EPOCH keine Zahl' => [['branch', 'main', $sha], 'gestern', 'keine Zahl'],
            'BUILD_EPOCH negativ' => [['branch', 'main', $sha], '-1', 'keine Zahl'],
            'BUILD_EPOCH zu groß' => [['branch', 'main', $sha], str_repeat('9', 30), 'kein gültiger Zeitpunkt'],
        ];
    }

    /**
     * @param  list<string>  $arguments
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_input_stops_with_a_message(array $arguments, string|false $epoch, string $message): void
    {
        $process = $this->runScript($arguments, $epoch);

        $this->assertSame(1, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString('FEHLER', $process->getErrorOutput());
        $this->assertStringContainsString($message, $process->getErrorOutput());
    }
}
