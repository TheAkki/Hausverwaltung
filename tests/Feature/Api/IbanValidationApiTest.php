<?php

namespace Tests\Feature\Api;

use App\Models\InvoiceIssuer;
use App\Models\Landlord;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

// KI-generiert
/**
 * Every REST-API endpoint that writes an IBAN (Mieter, Rechnungssteller, Vermieter –
 * create and update) rejects one with a wrong format or checksum (ValidIban) and
 * stores a valid one unchanged.
 */
class IbanValidationApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    /** Gültige Beispiel-IBAN (Prüfsumme stimmt). */
    private const VALID_IBAN = 'DE89 3704 0044 0532 0130 00';

    /** Gleiche IBAN mit falscher Prüfsumme. */
    private const WRONG_CHECKSUM = 'DE89370400440532013001';

    /** Kein IBAN-Format. */
    private const WRONG_FORMAT = 'DE00123';

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIbans(): array
    {
        return ['falsche Prüfsumme' => [self::WRONG_CHECKSUM], 'falsches Format' => [self::WRONG_FORMAT]];
    }

    /**
     * @return array<string, mixed>
     */
    private function address(array $overrides = []): array
    {
        return ['street' => 'Weg 1', 'postal_code' => '12345', 'city' => 'Stadt', ...$overrides];
    }

    #[DataProvider('invalidIbans')]
    public function test_a_tenant_update_with_an_invalid_iban_is_rejected(string $iban): void
    {
        $user = $this->apiUser();
        $tenant = $this->makeTenant($user);

        $this->putJson(route('api.tenants.update', $tenant), $this->address([
            'user_group_id' => $this->groupOf($user)->id, 'last_name' => 'Mustermann', 'iban' => $iban,
        ]))->assertUnprocessable()->assertJsonValidationErrors('iban');

        $this->assertNull($tenant->fresh()->iban);
    }

    public function test_a_tenant_with_a_valid_iban_is_created(): void
    {
        $user = $this->apiUser();

        $this->postJson(route('api.tenants.store'), $this->address([
            'user_group_id' => $this->groupOf($user)->id, 'last_name' => 'Mustermann', 'iban' => self::VALID_IBAN,
        ]))->assertCreated();

        $this->assertSame(self::VALID_IBAN, Tenant::first()->iban);
    }

    #[DataProvider('invalidIbans')]
    public function test_an_invoice_issuer_with_an_invalid_iban_is_not_created(string $iban): void
    {
        $user = $this->apiUser();

        $this->postJson(route('api.invoice-issuers.store'), $this->address([
            'user_group_id' => $this->groupOf($user)->id, 'name' => 'Stadtwerke', 'iban' => $iban,
        ]))->assertUnprocessable()->assertJsonValidationErrors('iban');

        $this->assertSame(0, InvoiceIssuer::count());
    }

    #[DataProvider('invalidIbans')]
    public function test_an_invoice_issuer_update_with_an_invalid_iban_is_rejected(string $iban): void
    {
        $user = $this->apiUser();
        $issuer = $this->makeIssuer($user);

        $this->putJson(route('api.invoice-issuers.update', $issuer), $this->address([
            'user_group_id' => $this->groupOf($user)->id, 'name' => 'Stadtwerke', 'iban' => $iban,
        ]))->assertUnprocessable()->assertJsonValidationErrors('iban');

        $this->assertNull($issuer->fresh()->iban);
    }

    public function test_an_invoice_issuer_with_a_valid_iban_is_created(): void
    {
        $user = $this->apiUser();

        $this->postJson(route('api.invoice-issuers.store'), $this->address([
            'user_group_id' => $this->groupOf($user)->id, 'name' => 'Stadtwerke', 'iban' => self::VALID_IBAN,
        ]))->assertCreated()->assertJsonPath('iban', self::VALID_IBAN);
    }

    #[DataProvider('invalidIbans')]
    public function test_a_management_group_landlord_with_an_invalid_iban_is_rejected(string $iban): void
    {
        $managementGroup = $this->makeManagementGroup($this->apiUser());

        $this->putJson(route('api.landlords.update', $managementGroup), ['name' => 'Vermieter', 'iban' => $iban])
            ->assertUnprocessable()->assertJsonValidationErrors('iban');

        $this->assertSame(0, Landlord::count());
    }

    #[DataProvider('invalidIbans')]
    public function test_a_group_landlord_with_an_invalid_iban_is_rejected(string $iban): void
    {
        $user = $this->apiUser();

        $this->putJson(route('api.groups.landlord.update', $this->groupOf($user)), ['name' => 'Vermieter', 'iban' => $iban])
            ->assertUnprocessable()->assertJsonValidationErrors('iban');

        $this->assertSame(0, Landlord::count());
    }

    public function test_a_landlord_with_a_valid_iban_is_stored(): void
    {
        $managementGroup = $this->makeManagementGroup($this->apiUser());

        $this->putJson(route('api.landlords.update', $managementGroup), ['name' => 'Vermieter', 'iban' => self::VALID_IBAN])
            ->assertOk()->assertJsonPath('iban', self::VALID_IBAN);
    }

    public function test_a_long_iban_written_in_blocks_is_accepted(): void
    {
        $user = $this->apiUser();
        $spaced = 'LC55 HEMM 0001 0001 0012 0012 0002 3015';

        $this->postJson(route('api.invoice-issuers.store'), $this->address([
            'user_group_id' => $this->groupOf($user)->id, 'name' => 'Bank', 'iban' => $spaced,
        ]))->assertCreated()->assertJsonPath('iban', $spaced);
    }
}
