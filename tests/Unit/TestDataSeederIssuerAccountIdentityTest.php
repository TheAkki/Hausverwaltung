<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;

/**
 * KI-generiert
 *
 * Kundenaccounts im Seeder: Ein Rechnungssteller kann unter derselben Kundennummer
 * mehrere Accounts führen (z. B. "Fernwärme" und "Betriebskostenabrechnung"). Sie
 * werden an Kundennummer und Beschreibung erkannt – vorher landete der zweite still
 * im ersten, samt seiner Rechnungen.
 */
class TestDataSeederIssuerAccountIdentityTest extends TestDataSeederTestCase
{
    private function yaml(string $secondDescription): string
    {
        return <<<YAML
        lang: "de"

        Account-1:
            Name: "Account Identity User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Identity Gruppe"

                Verwaltungseinheit-1:
                    Straße: "Identitätsweg 1"
                    PLZ: 11111
                    Stadt: "Beispielstadt"

            Rechnungssteller-1:
                Firma: "Beispiel-Versorger"
                PLZ: 11111
                Ort: "Beispielstadt"

                Kundenaccount-1:
                    Kundenummer: "4711"
                    Beschreibung: "Fernwärme"
                    Lastschrift: true
                Kundenaccount-2:
                    Kundenummer: "4711"
                    Beschreibung: "{$secondDescription}"
                    Lastschrift: false

            Rechnungen:
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-1:
                        Rechnung-1:
                            Rechnungssteller: Rechnungssteller-1
                            Account: Kundenaccount-1
                            Rechnungsdatum: 1.3.2026
                            Betrag: 100
                            Beschreibung: "Abschlag"
                            Wiederholung: "einmalig"
                            Zuordnung:
                                Kategorie: "Heizkosten"
                        Rechnung-2:
                            Rechnungssteller: Rechnungssteller-1
                            Account: Kundenaccount-2
                            Rechnungsdatum: 1.11.2026
                            Betrag: 200
                            Beschreibung: "Abrechnung"
                            Wiederholung: "einmalig"
                            Zuordnung:
                                Kategorie: "Wasserversorgung"
        YAML;
    }

    private function issuer(): InvoiceIssuer
    {
        return InvoiceIssuer::where('company_name', 'Beispiel-Versorger')->sole();
    }

    // KI-generiert
    public function test_accounts_with_the_same_number_but_different_descriptions_stay_separate(): void
    {
        $this->seed(CostCategorySeeder::class);
        file_put_contents($this->path, $this->yaml('Betriebskostenabrechnung'));

        $this->seed(TestDataSeeder::class);

        $accounts = $this->issuer()->accounts()->orderBy('id')->get();
        $this->assertSame(['Fernwärme', 'Betriebskostenabrechnung'], $accounts->pluck('description')->all());
        $this->assertSame(['4711', '4711'], $accounts->pluck('customer_number')->all());
        // Jeder Account behält seine eigenen Angaben.
        $this->assertSame([true, false], $accounts->pluck('direct_debit')->all());

        $this->assertSame('Fernwärme', Invoice::where('description', 'Abschlag')->sole()->invoiceIssuerAccount->description);
        $this->assertSame('Betriebskostenabrechnung', Invoice::where('description', 'Abrechnung')->sole()->invoiceIssuerAccount->description);
    }

    // KI-generiert
    public function test_accounts_with_the_same_number_and_description_are_still_one_account(): void
    {
        $this->seed(CostCategorySeeder::class);
        // Gleiche Beschreibung bis auf Leerzeichen am Rand: derselbe Account.
        file_put_contents($this->path, $this->yaml(' Fernwärme '));

        $this->seed(TestDataSeeder::class);

        $account = $this->issuer()->accounts()->sole();
        $this->assertSame(2, $account->invoices()->count());
    }
}
