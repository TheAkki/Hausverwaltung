<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Angaben „Über die Anwendung“ für Fußzeile und Profil: Version aus der Datei VERSION
 * (AppVersion) samt Bauzeitpunkt und Commit, dazu Lizenz und Quellcode
 * (config/about.php).
 */
final class AboutInfo
{
    /** Anzeige des Bauzeitpunkts, z. B. "23.12.2026 10:30 UTC". */
    public const BUILD_TIME_DISPLAY_FORMAT = 'd.m.Y H:i T';

    private const LINKABLE_SCHEMES = ['http', 'https'];

    public function __construct(
        public readonly ?string $version,
        public readonly ?CarbonImmutable $buildTime,
        public readonly ?string $commit,
        public readonly ?string $sourceUrl,
    ) {}

    public static function current(): self
    {
        return self::forVersion(AppVersion::current());
    }

    public static function forVersion(?string $version): self
    {
        return new self(
            $version,
            AppVersion::buildTime($version),
            AppVersion::commit($version),
            self::linkableUrl(config('about.source_url')),
        );
    }

    public function product(): string
    {
        return (string) config('about.product');
    }

    public function license(): string
    {
        return (string) config('about.license');
    }

    public function licenseUrl(): ?string
    {
        return self::linkableUrl(config('about.license_url'));
    }

    /** Version ohne Build-Kennung (die zeigt formattedBuildTime() lesbar). */
    public function shortVersion(): ?string
    {
        return $this->version === null ? null : AppVersion::withoutBuild($this->version);
    }

    public function formattedBuildTime(): ?string
    {
        return $this->buildTime?->timezone((string) config('app.timezone'))->format(self::BUILD_TIME_DISPLAY_FORMAT);
    }

    /** Seite des Commits im Repository, nur bei bekannter Commit-ID und Quellcode-Adresse. */
    public function commitUrl(): ?string
    {
        if ($this->commit === null || $this->sourceUrl === null) {
            return null;
        }

        return $this->sourceUrl.config('about.commit_path').$this->commit;
    }

    /** Nur vollständige http(s)-Adressen, ohne abschließenden Schrägstrich; sonst null. */
    private static function linkableUrl(mixed $url): ?string
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, self::LINKABLE_SCHEMES, true) ? rtrim($url, '/') : null;
    }
}
