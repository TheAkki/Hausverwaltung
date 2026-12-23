<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\AppVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Hilfsfunktionen von AppVersion für die Kennungen des Builds
 * (.github/scripts/image-version.sh): Prüfen von Werten von außen, Bauzeitpunkt,
 * Commit-ID, Vergleich und Produktname mit Version. Das Lesen der Datei VERSION
 * prüft tests/Feature/Api/VersionTest.php.
 */
class AppVersionTest extends TestCase
{
    public function test_normalize_accepts_only_version_strings(): void
    {
        $this->assertSame('1.2.3+20261223T1030Z', AppVersion::normalize(" 1.2.3+20261223T1030Z\n"));
        $this->assertSame('0.0.0-ga1b2c3d+20261223T1030Z', AppVersion::normalize('0.0.0-ga1b2c3d+20261223T1030Z'));

        foreach ([null, 123, 1.5, true, ['1.0.0'], '', '1.0', 'v1.0.0', '<script>1.0.0</script>', "1.0.0\n2.0.0", '1.0.0-'.str_repeat('a', 64)] as $value) {
            $this->assertNull(AppVersion::normalize($value), var_export($value, true));
        }
    }

    public function test_the_build_time_is_read_from_the_build_identifier_in_utc(): void
    {
        $time = AppVersion::buildTime('1.2.3+20261223T1030Z');

        $this->assertNotNull($time);
        $this->assertSame('2026-12-23T10:30:00+00:00', $time->toIso8601String());
        $this->assertSame('2026-12-23T10:30:00+00:00', AppVersion::buildTime('0.0.0-ga1b2c3d+20261223T1030Z')?->toIso8601String());
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function versionsWithoutBuildTime(): array
    {
        return [
            'unbekannt' => [null],
            'ohne Build-Kennung' => ['1.2.3'],
            'andere Build-Kennung' => ['1.2.3+build.7'],
            'Monat 13' => ['1.2.3+20261323T1030Z'],
            'Stunde 25' => ['1.2.3+20261223T2530Z'],
            '30. Februar' => ['1.2.3+20260230T1030Z'],
            'ohne Z' => ['1.2.3+20261223T1030'],
        ];
    }

    #[DataProvider('versionsWithoutBuildTime')]
    public function test_without_a_valid_build_time_there_is_none(?string $version): void
    {
        $this->assertNull(AppVersion::buildTime($version));
    }

    public function test_the_commit_is_read_only_from_builds_without_a_tag(): void
    {
        $this->assertSame('a1b2c3d', AppVersion::commit('0.0.0-ga1b2c3d+20261223T1030Z'));
        $this->assertSame('a1b2c3d', AppVersion::commit('0.0.0-ga1b2c3d'));
        $this->assertSame(str_repeat('f', 40), AppVersion::commit('0.0.0-g'.str_repeat('f', 40)));

        foreach ([null, '1.2.3', '1.2.3+20261223T1030Z', '1.2.3-rc.1', '0.0.0-gabc', '0.0.0-gXYZ1234', '0.0.0-ga1b2c3d.1'] as $version) {
            $this->assertNull(AppVersion::commit($version), (string) $version);
        }
    }

    /**
     * @return array<string, array{?string, ?string, bool}>
     */
    public static function comparisons(): array
    {
        return [
            'höhere Patch-Version' => ['1.2.4', '1.2.3', true],
            'zweistellige Minor-Version' => ['1.10.0', '1.9.9', true],
            'Release nach Vorabversion' => ['1.2.3', '1.2.3-rc.1', true],
            'Vorabversion vor Release' => ['1.2.3-rc.1', '1.2.3', false],
            'gleich' => ['1.2.3', '1.2.3', false],
            'älter' => ['1.2.2', '1.2.3', false],
            'nur jüngerer Build' => ['1.2.3+20271231T2359Z', '1.2.3+20261223T1030Z', false],
            'höher trotz älterem Build' => ['1.2.4+20250101T0000Z', '1.2.3+20261223T1030Z', true],
            'Backup von Stand ohne Tag' => ['0.0.0-ga1b2c3d+20261223T1030Z', '0.0.0', false],
            'laufender Stand ohne Tag' => ['1.2.3', '0.0.0-ga1b2c3d+20261223T1030Z', false],
            'unbekannte Version' => [null, '1.2.3', false],
            'unbekannte laufende Version' => ['1.2.3', null, false],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_is_newer_compares_without_build_identifiers(?string $version, ?string $than, bool $newer): void
    {
        $this->assertSame($newer, AppVersion::isNewer($version, $than));
    }

    public function test_without_build_removes_only_the_build_identifier(): void
    {
        $this->assertSame('1.2.3', AppVersion::withoutBuild('1.2.3+20261223T1030Z'));
        $this->assertSame('0.0.0-ga1b2c3d', AppVersion::withoutBuild('0.0.0-ga1b2c3d+20261223T1030Z'));
        $this->assertSame('1.2.3-rc.1', AppVersion::withoutBuild('1.2.3-rc.1'));
    }

    public function test_the_label_names_the_product_and_the_version(): void
    {
        config(['about.product' => 'Beispielprodukt']);

        $this->assertSame('Beispielprodukt 1.2.3+20261223T1030Z', AppVersion::label('1.2.3+20261223T1030Z'));
        $this->assertSame('Beispielprodukt', AppVersion::label(null));
    }
}
