<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\MailUrl;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * APP_URL ist optional und dient nur Links in E-Mails (siehe MailUrl).
 */
class MailUrlTest extends TestCase
{
    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function validValues(): array
    {
        return [
            'nicht gesetzt' => [null, null],
            'leer' => ['', null],
            'nur Leerzeichen' => ['   ', null],
            'mit Port' => ['http://hostname:9090', 'http://hostname:9090'],
            'HTTPS mit Schrägstrich' => ['https://hv.example.test/', 'https://hv.example.test'],
            'Schema groß' => ['HTTPS://hv.example.test', 'https://hv.example.test'],
            'IP-Adresse' => ['http://192.0.2.20:9090', 'http://192.0.2.20:9090'],
            'IPv6' => ['http://[::1]:8080', 'http://[::1]:8080'],
            'Leerzeichen außen' => [' http://localhost ', 'http://localhost'],
        ];
    }

    // KI-generiert
    #[DataProvider('validValues')]
    public function test_a_valid_value_becomes_scheme_host_and_port(?string $value, ?string $expected): void
    {
        $this->assertSame($expected, MailUrl::fromEnvironment($value));
    }

    /**
     * @return array<string, array{bool|string, string}>
     */
    public static function invalidValues(): array
    {
        return [
            'ohne Schema' => ['hostname:9090', 'muss mit http:// oder https:// beginnen'],
            'nur Host' => ['hostname', 'ist keine Adresse'],
            'falsches Schema' => ['ftp://hostname', 'muss mit http:// oder https:// beginnen'],
            'javascript' => ['javascript://hostname', 'muss mit http:// oder https:// beginnen'],
            'mit Pfad' => ['https://example.test/hausverwaltung', 'darf keinen Pfad enthalten'],
            'mit Query' => ['https://example.test?x=1', 'darf keine Query'],
            'mit Fragment' => ['https://example.test#x', 'darf kein Fragment'],
            'mit Benutzer' => ['https://admin@example.test', 'darf keinen Benutzer enthalten'],
            'mit Passwort' => ['https://admin:geheim@example.test', 'darf keinen Benutzer enthalten'],
            'kaputt' => ['http://', 'ist keine Adresse'],
            'Wahrheitswert' => [true, 'ist keine Adresse'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidValues')]
    public function test_an_unusable_value_fails_with_a_message(bool|string $value, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessageMatches('/^APP_URL: /');

        MailUrl::fromEnvironment($value);
    }

    // KI-generiert
    public function test_an_address_without_host_fails(): void
    {
        try {
            MailUrl::fromEnvironment('https:///');
            $this->fail('Eine Adresse ohne Host muss abgelehnt werden.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('ist keine Adresse', $exception->getMessage());
        }
    }

    // KI-generiert
    public function test_links_are_built_from_app_url_and_the_relative_path(): void
    {
        config([MailUrl::CONFIG_KEY => 'https://hv.example.test']);

        $this->assertTrue(MailUrl::available());
        $this->assertSame('https://hv.example.test/reset-password/abc?email=a%40b.test', MailUrl::to('/reset-password/abc?email=a%40b.test'));
        // Ein Host im übergebenen Link wird nie übernommen.
        $this->assertSame('https://hv.example.test/reset-password/abc', MailUrl::to('http://evil.example/reset-password/abc'));
    }

    // KI-generiert
    public function test_without_app_url_no_link_can_be_built(): void
    {
        config([MailUrl::CONFIG_KEY => null]);

        $this->assertFalse(MailUrl::available());
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('APP_URL fehlt');

        MailUrl::to('/reset-password/abc');
    }

    // KI-generiert
    public function test_an_empty_config_value_counts_as_missing(): void
    {
        config([MailUrl::CONFIG_KEY => '']);

        $this->assertFalse(MailUrl::available());
    }
}
