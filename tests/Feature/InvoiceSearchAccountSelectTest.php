<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\InvoiceIssuer;
use App\Models\InvoiceIssuerAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Suchdialog der Rechnungsübersicht: Die Auswahl "Account" gruppiert die Kundenaccounts
 * nach Rechnungssteller und zeigt die Beschreibung – gleiche Kundennummern verschiedener
 * Rechnungssteller (z. B. Platzhalter "0") sind so unterscheidbar.
 */
class InvoiceSearchAccountSelectTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const PLACEHOLDER_NUMBER = '0';

    private function issuer(User $user, string $name): InvoiceIssuer
    {
        return InvoiceIssuer::create([
            'user_group_id' => $this->groupOf($user)->id, 'name' => $name, 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
    }

    // KI-generiert
    public function test_accounts_are_grouped_by_issuer_and_labelled_with_their_description(): void
    {
        $user = User::factory()->create();
        $water = $this->issuer($user, 'Wasserwerk');
        $bank = $this->issuer($user, 'Bank');
        $waterAccount = $water->accounts()->create(['customer_number' => self::PLACEHOLDER_NUMBER, 'description' => 'Hausanschluss']);
        $bankAccount = $bank->accounts()->create(['customer_number' => self::PLACEHOLDER_NUMBER]);
        $foreign = $this->issuer(User::factory()->create(), 'Fremd');
        $foreign->accounts()->create(['customer_number' => '4711', 'description' => 'Geheim']);

        $html = $this->actingAs($user)->get(route('invoices.index', ['issuer_account_id' => $waterAccount->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<optgroup label="Bank" data-issuer="'.$bank->id.'">\s*<option value="'.$bankAccount->id.'"\s*>0<\/option>/', $html);
        $this->assertMatchesRegularExpression('/<optgroup label="Wasserwerk" data-issuer="'.$water->id.'">\s*<option value="'.$waterAccount->id.'" selected>0 \(Hausanschluss\)<\/option>/', $html);
        $this->assertStringNotContainsString('Geheim', $html);
        $this->assertStringNotContainsString('data-issuer="'.$foreign->id.'"', $html);
    }

    // KI-generiert
    public function test_an_issuer_without_accounts_gets_no_empty_group(): void
    {
        $user = User::factory()->create();
        $this->issuer($user, 'Ohne Account');

        $this->actingAs($user)->get(route('invoices.index'))->assertOk()->assertDontSee('<optgroup label="Ohne Account"', false);
    }

    // KI-generiert
    public function test_the_label_shows_the_description_only_when_present(): void
    {
        $this->assertSame('123 (Strom)', (new InvoiceIssuerAccount(['customer_number' => '123', 'description' => 'Strom']))->label());
        $this->assertSame('123', (new InvoiceIssuerAccount(['customer_number' => '123']))->label());
    }
}
