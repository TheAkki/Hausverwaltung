<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\Invoice;
use App\Services\Accounts\AccountLedger;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;

/**
 * Kredite in den Seed-Daten (Konzept.md "### Kontosystem"): "Art" eines Kontos,
 * "Darlehenskonto" einer Rechnung und "Sondertilgungen" unter "Buchungen" der
 * Verwaltungsgruppe. Alle Namen und Beträge sind ausgedacht.
 */
class TestDataSeederLoanAccountsTest extends TestDataSeederTestCase
{
    private const KONTEN = <<<'YAML'
                Konto-1:
                    Name: "Giro"
                    Startdatum: 1.1.2026
                    Default: true

                Konto-2:
                    Name: "Darlehen"
                    Art: Kredit
                    Initial: -10000
                    Startdatum: 1.1.2026

                Konto-3:
                    Name: "Partner"
                    Art: Einlage
                    Startdatum: 1.1.2026
        YAML;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
    }

    /**
     * @param  string  $rechnung  zusätzliche Zeilen der Rechnung (ohne Einrückung)
     * @param  string  $buchungen  Inhalt unter "Buchungen: Verwaltungsgruppe-1:" (ohne Einrückung)
     */
    private function seedWith(string $rechnung = 'Darlehenskonto: Konto-2', string $buchungen = '', string $konten = self::KONTEN): void
    {
        $rechnung = preg_replace('/^/m', '                ', $rechnung);
        $buchungen = $buchungen === '' ? '' : "    Buchungen:\n        Verwaltungsgruppe-1:\n".preg_replace('/^/m', '            ', $buchungen);

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Kredite"
                Kontosystem: true

        {$konten}

            Rechnungssteller-1:
                Firma: "Bank"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-1:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnungsdatum: 2.2.2026
                        Buchungsdatum: 3.2.2026
                        Betrag: 100,00€
                        Beschreibung: "Rate"
                        Wiederholung: "einmalig"
        {$rechnung}
                        Zuordnung:
                            Betrag-1: 30,00€
                            Kategorie-1: "Zinsen"
                            Betrag-2: 70,00€
                            Kategorie-2: "Tilgung"

        {$buchungen}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function account(string $name): Account
    {
        return Account::where('name', $name)->sole();
    }

    private function assertSeedFails(string $message, \Closure $seed): void
    {
        try {
            $seed();
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function test_art_sets_the_account_type_and_bank_is_the_default(): void
    {
        $this->seedWith();

        $this->assertSame(
            [Account::TYPE_BANK, Account::TYPE_LOAN, Account::TYPE_CONTRIBUTION],
            [$this->account('Giro')->type, $this->account('Darlehen')->type, $this->account('Partner')->type],
        );
    }

    public function test_an_unknown_art_aborts_with_the_konto(): void
    {
        $this->assertSeedFails("Konto-3 (Partner): 'Art' ist \"Sparbuch\"", fn () => $this->seedWith(konten: str_replace('Art: Einlage', 'Art: Sparbuch', self::KONTEN)));
    }

    public function test_reseeding_applies_a_changed_art_to_the_existing_account(): void
    {
        $this->seedWith('');
        file_put_contents($this->path, str_replace('Art: Einlage', 'Art: Bank', file_get_contents($this->path)));

        $this->seed(TestDataSeeder::class);

        $this->assertSame(Account::TYPE_BANK, $this->account('Partner')->type);
    }

    public function test_the_darlehenskonto_receives_the_repayment_share(): void
    {
        $this->seedWith();

        $loan = $this->account('Darlehen');
        $this->assertSame($loan->id, Invoice::sole()->loan_account_id);
        $ledger = (new AccountLedger)->forAccounts(collect([$loan]))[$loan->id];
        $this->assertSame(['2026-02-03', AccountLedger::TYPE_LOAN_REPAYMENT, 70.0, -9930.0], [
            $ledger['entries'][1]['date'], $ledger['entries'][1]['type'], $ledger['entries'][1]['amount'], $ledger['entries'][1]['balance'],
        ]);
    }

    public function test_reseeding_sets_a_darlehenskonto_on_the_existing_invoice(): void
    {
        $this->seedWith('');
        $this->assertNull(Invoice::sole()->loan_account_id);

        $this->seedWith();

        $this->assertSame($this->account('Darlehen')->id, Invoice::sole()->loan_account_id);
    }

    public function test_a_darlehenskonto_that_is_no_loan_aborts_with_the_invoice(): void
    {
        $this->assertSeedFails('Rechnung "Rate"', fn () => $this->seedWith('Darlehenskonto: Konto-3'));
        $this->assertSeedFails('ist kein Kredit', fn () => $this->seedWith('Darlehenskonto: Konto-3'));
    }

    public function test_an_unknown_darlehenskonto_aborts_with_the_key(): void
    {
        $this->assertSeedFails('"Darlehenskonto" muss ein bestehendes Konto-* dieser Verwaltungsgruppe referenzieren', fn () => $this->seedWith('Darlehenskonto: Konto-9'));
    }

    public function test_paying_from_the_darlehenskonto_aborts_with_the_invoice(): void
    {
        $this->assertSeedFails('Darlehenskonto ihrer Rechnung', fn () => $this->seedWith("Darlehenskonto: Konto-2\nKonto: Konto-2"));
    }

    public function test_sondertilgungen_are_seeded_and_recognised_again(): void
    {
        file_put_contents($this->fixturePath('zuschuss.pdf'), '%PDF-1.4 test');
        $buchungen = <<<'YAML'
        Sondertilgungen:
            Sondertilgung-1:
                Konto: Konto-2
                Datum: 30.6.2026
                Betrag: 2.500,00€
                Notiz: "Tilgungszuschuss"
                Beleg: zuschuss.pdf
        YAML;

        $this->seedWith(buchungen: $buchungen);
        file_put_contents($this->path, str_replace('Tilgungszuschuss', 'Zuschuss', file_get_contents($this->path)));
        $this->seed(TestDataSeeder::class);

        $repayment = AccountExternalRepayment::sole();
        $this->assertSame([$this->account('Darlehen')->id, '2026-06-30', '2500.00', 'Zuschuss', 'zuschuss.pdf'], [
            $repayment->account_id, $repayment->repayment_date->toDateString(), $repayment->amount, $repayment->comment, $repayment->file_original_name,
        ]);
    }

    public function test_an_incomplete_sondertilgung_aborts(): void
    {
        $this->assertSeedFails("Sondertilgung-1: 'Konto', 'Datum' und 'Betrag' sind alle Pflichtangaben.", fn () => $this->seedWith(buchungen: <<<'YAML'
        Sondertilgungen:
            Sondertilgung-1:
                Konto: Konto-2
                Betrag: 10
        YAML));
    }

    public function test_a_sondertilgung_on_a_bank_account_aborts_with_the_entry(): void
    {
        $this->assertSeedFails('Sondertilgung-1: Das Konto „Giro“ ist kein Kredit.', fn () => $this->seedWith(buchungen: <<<'YAML'
        Sondertilgungen:
            Sondertilgung-1:
                Konto: Konto-1
                Datum: 30.6.2026
                Betrag: 10
        YAML));
    }

    public function test_an_empty_beleg_of_a_sondertilgung_aborts(): void
    {
        $this->assertSeedFails('Sondertilgung-1: "Beleg" muss ein Pfad zu einer Datei sein.', fn () => $this->seedWith(buchungen: <<<'YAML'
        Sondertilgungen:
            Sondertilgung-1:
                Konto: Konto-2
                Datum: 30.6.2026
                Betrag: 10
                Beleg: ""
        YAML));
    }
}
