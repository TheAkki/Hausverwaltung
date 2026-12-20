<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Hinter einem Reverse Proxy (TRUSTED_PROXIES) zählen X-Forwarded-For und
 * X-Forwarded-Proto – aber nur von den eingetragenen Adressen, und
 * X-Forwarded-Host nie.
 */
class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    private const PROBE_URI = '/_test/trusted-proxies';

    // Docker-Gateway, über das der Reverse Proxy den Container erreicht
    private const PROXY_IP = '172.18.0.1';

    private const OTHER_IP = '192.168.1.50';

    private const CLIENT_IP = '203.0.113.7';

    private const SECOND_CLIENT_IP = '198.51.100.9';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get(self::PROBE_URI, fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->secure(),
            'host' => $request->getHost(),
        ]);
    }

    private function trust(array $proxies): void
    {
        config(['trustedproxy.proxies' => $proxies]);
    }

    private function probe(string $remoteAddress, array $headers): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remoteAddress])
            ->getJson(self::PROBE_URI, $headers)
            ->assertOk()
            ->json();
    }

    // KI-generiert
    public function test_without_trusted_proxies_forwarded_headers_are_ignored(): void
    {
        $this->trust([]);

        $result = $this->probe(self::PROXY_IP, ['X-Forwarded-For' => self::CLIENT_IP, 'X-Forwarded-Proto' => 'https']);

        $this->assertSame(self::PROXY_IP, $result['ip']);
        $this->assertFalse($result['secure']);
    }

    // KI-generiert
    public function test_a_trusted_proxy_passes_on_client_ip_and_scheme(): void
    {
        $this->trust([self::PROXY_IP]);

        $result = $this->probe(self::PROXY_IP, ['X-Forwarded-For' => self::CLIENT_IP, 'X-Forwarded-Proto' => 'https']);

        $this->assertSame(self::CLIENT_IP, $result['ip']);
        $this->assertTrue($result['secure']);
    }

    // KI-generiert
    public function test_a_trusted_network_in_cidr_notation_works(): void
    {
        $this->trust(['172.16.0.0/12']);

        $result = $this->probe(self::PROXY_IP, ['X-Forwarded-For' => self::CLIENT_IP]);

        $this->assertSame(self::CLIENT_IP, $result['ip']);
    }

    // KI-generiert
    public function test_an_untrusted_sender_can_not_spoof_its_ip(): void
    {
        $this->trust([self::PROXY_IP]);

        $result = $this->probe(self::OTHER_IP, ['X-Forwarded-For' => self::CLIENT_IP, 'X-Forwarded-Proto' => 'https']);

        $this->assertSame(self::OTHER_IP, $result['ip']);
        $this->assertFalse($result['secure']);
    }

    // KI-generiert
    public function test_a_spoofed_entry_before_the_real_client_is_ignored(): void
    {
        $this->trust([self::PROXY_IP]);

        // Apache hängt die echte Adresse an einen vom Browser mitgeschickten Wert an.
        $result = $this->probe(self::PROXY_IP, ['X-Forwarded-For' => '10.9.9.9, '.self::CLIENT_IP]);

        $this->assertSame(self::CLIENT_IP, $result['ip']);
    }

    // KI-generiert
    public function test_forwarded_host_is_never_trusted(): void
    {
        $this->trust([self::PROXY_IP]);

        $result = $this->probe(self::PROXY_IP, ['X-Forwarded-Host' => 'evil.example.org']);

        $this->assertNotSame('evil.example.org', $result['host']);
    }

    // KI-generiert
    public function test_the_login_lock_applies_per_client_behind_the_proxy(): void
    {
        $this->trust([self::PROXY_IP]);
        $user = User::factory()->create(['password' => 'richtig123']);

        foreach (range(1, 5) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => self::PROXY_IP])
                ->post('/login', ['email' => $user->email, 'password' => 'falsch'], ['X-Forwarded-For' => self::CLIENT_IP]);
        }

        // Der Angreifer ist gesperrt …
        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY_IP])
            ->post('/login', ['email' => $user->email, 'password' => 'richtig123'], ['X-Forwarded-For' => self::CLIENT_IP])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // … der echte Benutzer von einer anderen Adresse nicht.
        $this->withServerVariables(['REMOTE_ADDR' => self::PROXY_IP])
            ->post('/login', ['email' => $user->email, 'password' => 'richtig123'], ['X-Forwarded-For' => self::SECOND_CLIENT_IP])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }
}
