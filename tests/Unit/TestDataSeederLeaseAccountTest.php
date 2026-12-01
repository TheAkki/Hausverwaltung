<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Lease;
use Database\Seeders\TestDataSeeder;

/**
 * "Konto" einer Rechnung an einem Mietvertrag (Konzept.md "### Kostenzuweisung"):
 * Bezahlt wird vom Konto, angerechnet wird dem Mieter. Wie bei jeder anderen Zuordnung
 * geht die Zahlung auf das genannte Konto, ohne Angabe auf das Defaultkonto. Eine
 * Rechnung ohne Buchungsdatum (extern ermittelte Kosten) hat keine Zahlung.
 */
class TestDataSeederLeaseAccountTest extends TestDataSeederTestCase
{
    /** Einrückung der Felder der Rechnung am Mietvertrag im Seed-YAML. */
    private const RECHNUNG_INDENT = '                            ';

    /**
     * @param  string  $konto  YAML-Zeile "Konto: …" unter der Rechnung (ohne Einrückung) oder leer
     */
    private function seedWith(string $konto = '', string $buchungsdatum = '20.4.2026'): void
    {
        $konto = $konto === '' ? '' : self::RECHNUNG_INDENT.$konto;
        $buchung = $buchungsdatum === '' ? '' : self::RECHNUNG_INDENT."Buchungsdatum: {$buchungsdatum}";

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Mietvertragskonto"
            Passwort: "geheim123"

            Kategorien:
                Kategorie-0:
                    Name: "Schornsteinreinigung"
                    Abrechnungsrelevant: true
                    Abrechnungsschlüssel: "Individuell"

            Mieter-1:
                Vorname: "Erika"
                Name: "Muster"
                Straße: "A"
                PLZ: 1
                Ort: "B"

            Verwaltungsgruppe-1:
                Beschreibung: "VG"
                Kontosystem: true

                Konto-1:
                    Name: "Giro"
                    Startdatum: 1.1.2026
                    Default: true

                Konto-2:
                    Name: "Kasse"
                    Startdatum: 1.1.2026

                Verwaltungseinheit-1:
                    Straße: "Weg 1"
                    PLZ: 12345
                    Stadt: "Ort"

                    Mieteinheit-1:
                        Typ: "Wohnung"
                        Größe: 50

                        Mietvertrag-1:
                            MieterId: Mieter-1
                            Beginn: 1.1.2026
                            Mietpreistyp: "Fix"
                            Kaltmiete: 500
                            Nebenkosten: 100

            Rechnungssteller-1:
                Firma: "Schornsteinfeger"
                Ort: "Ort"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-1:
                        Mieteinheit-1:
                            Mietvertrag-1:
                                Rechnung-0:
                                    Rechnungssteller: Rechnungssteller-1
                                    Rechnungsdatum: 20.4.2026
                                    Betrag: 14,28€
                                    Beschreibung: "Feuerstättenbescheid"
                                    Wiederholung: "einmalig"
        {$buchung}
        {$konto}
                                    Zuordnung:
                                        Kategorie: "Schornsteinreinigung"
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function paymentAccountName(): ?string
    {
        return InvoicePayment::with('account')->sole()->account?->name;
    }

    // KI-generiert
    public function test_the_named_konto_pays_the_lease_invoice(): void
    {
        $this->seedWith('Konto: Konto-2');

        $invoice = Invoice::sole();
        $this->assertInstanceOf(Lease::class, $invoice->costable);
        $this->assertSame('Kasse', $this->paymentAccountName());
        $this->assertEqualsWithDelta(14.28, (float) InvoicePayment::sole()->amount, 0.001);
    }

    // KI-generiert
    public function test_without_konto_the_default_account_pays_the_lease_invoice(): void
    {
        $this->seedWith();

        $this->assertSame('Giro', $this->paymentAccountName());
    }

    // KI-generiert
    public function test_an_externally_determined_lease_cost_without_booking_has_no_payment(): void
    {
        $this->seedWith(buchungsdatum: '');

        $this->assertSame(1, Invoice::count());
        $this->assertSame(0, InvoicePayment::count());
    }

    // KI-generiert
    public function test_an_unknown_konto_still_aborts_at_a_lease(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"Konto" muss ein bestehendes Konto-* dieser Verwaltungsgruppe referenzieren');

        $this->seedWith('Konto: Konto-9');
    }
}
