<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\RelativeUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * RelativeUrl::of() lässt von einer Adresse nur Pfad, Query und Fragment übrig.
 */
class RelativeUrlTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function urls(): array
    {
        return [
            'Host mit Port' => ['http://hostname:9090/invoices', '/invoices'],
            'HTTPS' => ['https://hv.example.test/login', '/login'],
            'Query und Fragment' => ['http://localhost/invoices?page=2&search=a#liste', '/invoices?page=2&search=a#liste'],
            'nur Host' => ['http://localhost', '/'],
            'nur Host mit Schrägstrich' => ['http://localhost/', '/'],
            'Benutzer und Passwort' => ['http://user:geheim@localhost:8080/up', '/up'],
            'IPv6' => ['http://[::1]:8080/dashboard', '/dashboard'],
            'schon relativ' => ['/tenants/3/edit', '/tenants/3/edit'],
            'ohne führenden Schrägstrich' => ['tenants', '/tenants'],
            'nur Query' => ['?page=2', '/?page=2'],
            'Leerzeichen außen' => ['  http://localhost/login  ', '/login'],
            'leer' => ['', '/'],
        ];
    }

    // KI-generiert
    #[DataProvider('urls')]
    public function test_only_path_query_and_fragment_remain(string $url, string $expected): void
    {
        $this->assertSame($expected, RelativeUrl::of($url));
    }

    /**
     * Was der Browser als fremden Host lesen würde, bleibt ein Pfad der App.
     *
     * @return array<string, array{string, string}>
     */
    public static function foreignHosts(): array
    {
        return [
            'protokollrelativ' => ['//evil.example/phish', '/phish'],
            'doppelter Schrägstrich im Pfad' => ['http://localhost//evil.example/phish', '/evil.example/phish'],
            'Backslash' => ['/\\evil.example/phish', '/evil.example/phish'],
            'gemischt' => ['http://localhost/\\/evil.example', '/evil.example'],
            'nicht lesbar' => ['///evil.example', '/'],
            'Port ungültig' => ['http://localhost:99999/x', '/'],
        ];
    }

    // KI-generiert
    #[DataProvider('foreignHosts')]
    public function test_a_foreign_host_never_survives(string $url, string $expected): void
    {
        $relative = RelativeUrl::of($url);

        $this->assertSame($expected, $relative);
        $this->assertStringStartsNotWith('//', $relative);
        $this->assertStringStartsNotWith('/\\', $relative);
    }
}
