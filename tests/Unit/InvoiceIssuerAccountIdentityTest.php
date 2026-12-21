<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * InvoiceIssuerAccount::findSame(): ein Kundenaccount wird an Kundennummer und
 * Beschreibung wiedererkannt (Seeder, Verschieben von Verwaltungsgruppen).
 */
class InvoiceIssuerAccountIdentityTest extends TestCase
{
    use RefreshDatabase;

    private InvoiceIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $groupId = User::factory()->create()->groups()->first()->id;
        $this->issuer = InvoiceIssuer::create(['user_group_id' => $groupId, 'name' => 'Versorger', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
    }

    // KI-generiert
    public function test_it_finds_the_account_with_the_same_number_and_description(): void
    {
        $this->issuer->accounts()->create(['customer_number' => '42', 'description' => 'Fernwärme']);
        $statement = $this->issuer->accounts()->create(['customer_number' => '42', 'description' => 'Betriebskostenabrechnung']);

        $this->assertTrue(InvoiceIssuerAccount::findSame($this->issuer, '42', 'Betriebskostenabrechnung')->is($statement));
    }

    // KI-generiert
    public function test_a_different_description_or_number_is_another_account(): void
    {
        $this->issuer->accounts()->create(['customer_number' => '42', 'description' => 'Fernwärme']);

        $this->assertNull(InvoiceIssuerAccount::findSame($this->issuer, '42', 'Wasser'));
        $this->assertNull(InvoiceIssuerAccount::findSame($this->issuer, '43', 'Fernwärme'));
        $this->assertNull(InvoiceIssuerAccount::findSame($this->issuer, '42', null));
        // Groß-/Kleinschreibung zählt – auf jeder Datenbank gleich.
        $this->assertNull(InvoiceIssuerAccount::findSame($this->issuer, '42', 'fernwärme'));
    }

    // KI-generiert
    public function test_surrounding_spaces_and_empty_descriptions_do_not_count(): void
    {
        $plain = $this->issuer->accounts()->create(['customer_number' => '0', 'description' => '']);
        $padded = $this->issuer->accounts()->create(['customer_number' => '7', 'description' => ' Wasser ']);

        $this->assertTrue(InvoiceIssuerAccount::findSame($this->issuer, '0', null)->is($plain));
        $this->assertTrue(InvoiceIssuerAccount::findSame($this->issuer, '0', '  ')->is($plain));
        $this->assertTrue(InvoiceIssuerAccount::findSame($this->issuer, '7', 'Wasser')->is($padded));
    }

    // KI-generiert
    public function test_only_accounts_of_the_given_issuer_count(): void
    {
        $other = InvoiceIssuer::create(['user_group_id' => $this->issuer->user_group_id, 'name' => 'Anderer', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $other->accounts()->create(['customer_number' => '42', 'description' => 'Fernwärme']);

        $this->assertNull(InvoiceIssuerAccount::findSame($this->issuer, '42', 'Fernwärme'));
    }

    // KI-generiert
    public function test_of_two_identical_accounts_the_older_one_is_found(): void
    {
        $first = $this->issuer->accounts()->create(['customer_number' => '42', 'description' => 'Wasser']);
        $this->issuer->accounts()->create(['customer_number' => '42', 'description' => 'Wasser']);

        $this->assertTrue(InvoiceIssuerAccount::findSame($this->issuer, '42', 'Wasser')->is($first));
    }

    // KI-generiert
    public function test_descriptions_are_normalized_for_comparison(): void
    {
        $this->assertNull(InvoiceIssuerAccount::normalizedDescription(null));
        $this->assertNull(InvoiceIssuerAccount::normalizedDescription(" \t"));
        $this->assertSame('Gas', InvoiceIssuerAccount::normalizedDescription(' Gas '));
    }
}
