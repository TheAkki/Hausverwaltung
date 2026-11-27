<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\InvoiceIssuer;
use App\Models\Landlord;
use App\Models\Tenant;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unbekannte Einträge unter Mieter-*, Rechnungssteller-*, Kundenaccount-* und
 * Vermieter-* (z. B. "Datei" statt "Dateien") brechen den Seed mit einem Vorschlag ab,
 * statt still übergangen zu werden.
 */
class TestDataSeederContactKeysTest extends TestDataSeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
    }

    /**
     * @param  array<string, string>  $extra  YAML-Zeile je Block: mieter, rechnungssteller, kundenaccount, vermieter, vg-vermieter
     */
    private function seedWith(array $extra = []): void
    {
        $line = fn (string $block, int $indent) => isset($extra[$block]) ? str_repeat(' ', $indent).$extra[$block] : '';

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Schlüssel User"
            Passwort: "geheim123"

            Vermieter-1:
                Name: "Vera Vermieterin"
                Straße: "V-Weg 1"
                PLZ: 1
                Ort: "V-Stadt"
        {$line('vermieter', 8)}

            Verwaltungsgruppe-1:
                Beschreibung: "Schlüssel Gruppe"
                Vermieter-1:
                    Firma: "Eigene GbR"
        {$line('vg-vermieter', 12)}

            Mieter-1:
                Vorname: "Max"
                Name: "Mustermann"
                Straße: "A"
                PLZ: 1
                Ort: "B"
                Mobilfunk: "0170"
                Notiz: "ruhig"
        {$line('mieter', 8)}

            Rechnungssteller-1:
                Firma: "Stadtwerke"
                PLZ: 1
                Ort: "B"
                Notiz: "Wasser"
                Telefon: "0123"
        {$line('rechnungssteller', 8)}
                Kundenaccount-1:
                    Kundenummer: "K-1"
                    Lastschrift: true
                    Notizen: "monatlich"
        {$line('kundenaccount', 12)}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    public function test_all_known_keys_are_accepted(): void
    {
        $this->seedWith();

        $this->assertSame('0170', Tenant::sole()->mobile_phone);
        $this->assertSame('0123', InvoiceIssuer::sole()->phone);
        $this->assertSame(2, Landlord::count());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unknownKeys(): array
    {
        return [
            'Mieter mit Tippfehler' => ['mieter', 'Datei: "x.pdf"', 'Mieter "Max Mustermann": unbekannte Einträge "Datei" (meintest du "Dateien"?). Erlaubt sind: Firma,'],
            'Rechnungssteller' => ['rechnungssteller', 'Telfon: "1"', 'Rechnungssteller "Stadtwerke": unbekannte Einträge "Telfon" (meintest du "Telefon"?).'],
            'Mieter ohne Festnetz' => ['mieter', 'Telefon: "0123"', 'Mieter "Max Mustermann": unbekannte Einträge "Telefon". Erlaubt sind: Firma, Anrede, Vorname, Name, Straße, PLZ, Ort, Email, Mobilfunk, IBAN, BIC, Notiz, Dateien.'],
            'Kundenaccount' => ['kundenaccount', 'Kundennummer: "K-2"', 'Kundenaccount-1 des Rechnungsstellers "Stadtwerke": unbekannte Einträge "Kundennummer" (meintest du "Kundenummer"?).'],
            'Vermieter auf Account-Ebene' => ['vermieter', 'Steuernummer: "1"', 'Vermieter "Vera Vermieterin": unbekannte Einträge "Steuernummer". Erlaubt sind:'],
            'Vermieter der Verwaltungsgruppe' => ['vg-vermieter', 'Ortt: "X"', 'Vermieter "Eigene GbR": unbekannte Einträge "Ortt" (meintest du "Ort"?).'],
        ];
    }

    #[DataProvider('unknownKeys')]
    public function test_unknown_keys_abort_with_a_suggestion(string $block, string $line, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->seedWith([$block => $line]);
    }

    public function test_the_rechnungssteller_list_names_the_kundenaccount_prefix(): void
    {
        try {
            $this->seedWith(['rechnungssteller' => 'Konto: "1"']);
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Notiz, Kundenaccount-*.', $exception->getMessage());
        }
    }
}
