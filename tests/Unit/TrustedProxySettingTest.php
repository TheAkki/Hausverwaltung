<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\TrustedProxySetting;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrustedProxySettingTest extends TestCase
{
    // KI-generiert
    public function test_an_unset_or_empty_value_trusts_no_proxy(): void
    {
        $this->assertSame([], TrustedProxySetting::proxies(null));
        $this->assertSame([], TrustedProxySetting::proxies(''));
        $this->assertSame([], TrustedProxySetting::proxies(' , '));
    }

    // KI-generiert
    public function test_addresses_and_networks_are_accepted_and_trimmed(): void
    {
        $this->assertSame(
            ['172.18.0.1', '10.0.0.0/8', '::1', 'fd00::/64', '192.168.1.5/32'],
            TrustedProxySetting::proxies(' 172.18.0.1, 10.0.0.0/8 ,::1,fd00::/64,192.168.1.5/32,'),
        );
    }

    // KI-generiert
    public function test_only_forwarded_for_and_proto_are_trusted(): void
    {
        $this->assertSame(
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
            TrustedProxySetting::TRUSTED_HEADERS,
        );
    }

    /**
     * @return array<string, array{0: bool|string, 1: string}>
     */
    public static function rejectedValues(): array
    {
        return [
            'Stern' => ['*', 'vertraut jedem Absender'],
            'Doppelstern' => ['**', 'vertraut jedem Absender'],
            'Stern in Liste' => ['172.18.0.1,*', 'vertraut jedem Absender'],
            'alle IPv4' => ['0.0.0.0/0', 'umfasst alle Adressen'],
            'alle IPv6' => ['::/0', 'umfasst alle Adressen'],
            'Platzhalter' => ['docker-gateway', 'Docker-Container'],
            'Platzhalter groß' => ['Docker-Gateway', 'Docker-Container'],
            'Hostname' => ['proxy.example.org', 'keine IP-Adresse'],
            'unvollständig' => ['172.18.0', 'keine IP-Adresse'],
            'Präfix zu groß IPv4' => ['10.0.0.0/33', 'kein gültiges Präfix (1 bis 32)'],
            'Präfix zu groß IPv6' => ['fd00::/129', 'kein gültiges Präfix (1 bis 128)'],
            'Präfix keine Zahl' => ['10.0.0.0/acht', 'kein gültiges Präfix'],
            'Präfix negativ' => ['10.0.0.0/-8', 'kein gültiges Präfix'],
            'Präfix leer' => ['10.0.0.0/', 'kein gültiges Präfix'],
            'true' => [true, 'keine IP-Adresse'],
            'false' => [false, 'keine IP-Adresse'],
        ];
    }

    // KI-generiert
    #[DataProvider('rejectedValues')]
    public function test_invalid_or_unsafe_values_are_rejected(bool|string $value, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        TrustedProxySetting::proxies($value);
    }

    // KI-generiert
    public function test_the_message_names_the_variable_and_the_entry(): void
    {
        $this->expectExceptionMessage('TRUSTED_PROXIES: "10.0.0.300"');

        TrustedProxySetting::proxies('172.18.0.1, 10.0.0.300');
    }
}
