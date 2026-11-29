<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Payments\InvoiceTerms;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;

/**
 * "Buchung-*" unter einer einmaligen Rechnung (Konzept.md "## Testdaten", "####
 * Zahlungen"): Zahlungen mit eigenem Datum, Betrag und optional "Konto" – ohne
 * Kategorie, auch bei einer auf mehrere Kategorien aufgeteilten Rechnung. Ein nicht
 * bezahlter Rest bleibt offen, mehr als der Rechnungsbetrag bricht ab (außer mit
 * "Betragsüberprüfung: false"); das "Buchungsdatum" der Rechnung erzeugt dann keine
 * eigene Zahlung.
 */
class TestDataSeederPartialPaymentsTest extends TestDataSeederTestCase
{
    /** Einrückung der Felder einer Rechnung im Seed-YAML. */
    private const INDENT = '                ';

    /** Einrückung der Felder unter "Zuordnung". */
    private const ZUORDNUNG_INDENT = '                    ';

    private const CATEGORY = 'Sach- und Haftpflichtversicherung';

    private const OTHER_CATEGORY = 'Hauswart';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
    }

    /**
     * @param  string  $fields  weitere Felder der Rechnung (ohne Einrückung, je Zeile)
     */
    private function seedInvoice(string $fields, string $betrag = '3329,99€', string $wiederholung = 'einmalig', string $kontosystem = 'true', string $zuordnung = ''): void
    {
        $indented = implode("\n", array_map(fn (string $line) => $line === '' ? '' : self::INDENT.$line, explode("\n", $fields)));
        $zuordnung = $zuordnung !== '' ? $zuordnung : 'Kategorie: "'.self::CATEGORY.'"';
        $zuordnung = implode("\n".self::ZUORDNUNG_INDENT, explode("\n", $zuordnung));

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Teilzahlung User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Teilzahlungen"
                Kontosystem: {$kontosystem}

                Konto-0:
                    Name: "Geschäftskonto"
                    Startdatum: 1.1.2021
                    Default: true

                Konto-2:
                    Name: "Gesellschafter"
                    Startdatum: 1.1.2021

            Rechnungssteller-1:
                Firma: "Tiefbau GmbH"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-1:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnungsdatum: 6.5.2021
                        Betrag: {$betrag}
                        Beschreibung: "Tiefbauarbeiten"
                        Rechnungsnummer: "21 175"
                        Wiederholung: "{$wiederholung}"
                        Zuordnung:
                            {$zuordnung}
        {$indented}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    /** Zwei Teilzahlungen wie bei Rechnung 21 175 (Anteil vom Gesellschafter, Rest vom Geschäftskonto). */
    private const TWO_PAYMENTS = <<<'YAML'
    Buchungsdatum: 17.6.2021
    Buchung-0:
        Datum: 18.05.2021
        Betrag: 1000,00
        Konto: Konto-2
    Buchung-1:
        Datum: 17.6.2021
        Betrag: 2329,99
        Konto: Konto-0
    YAML;

    /**
     * KI-generiert: Zahlungen als [Betrag, Zahlungsdatum, Konto], nach Zahlungsdatum.
     *
     * @return list<array{0: float, 1: string, 2: ?string}>
     */
    private function payments(): array
    {
        return InvoicePayment::with('account')->orderBy('payment_date')->orderBy('id')->get()
            ->map(fn (InvoicePayment $payment) => [
                round((float) $payment->amount, 2),
                $payment->payment_date->toDateString(),
                $payment->account?->name,
            ])->values()->all();
    }

    /**
     * Offener Rest der (einzigen) Rechnung.
     */
    private function openRest(): float
    {
        return array_sum(InvoiceTerms::openByTerm(Invoice::with('costs', 'payments')->sole()));
    }

    private function assertSeedFails(string $message, callable $seed): void
    {
        try {
            $seed();
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    // KI-generiert
    public function test_two_partial_payments_from_different_accounts_are_booked_separately(): void
    {
        $this->seedInvoice(self::TWO_PAYMENTS);

        $this->assertSame([
            [1000.0, '2021-05-18', 'Gesellschafter'],
            [2329.99, '2021-06-17', 'Geschäftskonto'],
        ], $this->payments());
        $invoice = Invoice::sole();
        $this->assertSame('2021-06-17', $invoice->booking_date->toDateString(), 'das Buchungsdatum bleibt, wie angegeben');
        $this->assertTrue($invoice->isSettled());
        $this->assertSame([3329.99], Cost::pluck('amount')->map(fn ($amount) => (float) $amount)->all(), 'die Zuordnung bleibt eine Zeile');
    }

    // KI-generiert
    public function test_seeding_again_changes_nothing(): void
    {
        $this->seedInvoice(self::TWO_PAYMENTS);
        $before = $this->payments();

        $this->seed(TestDataSeeder::class);

        $this->assertSame($before, $this->payments());
        $this->assertSame(1, Invoice::count());
    }

    // KI-generiert
    public function test_an_unpaid_remainder_stays_open_and_the_invoice_is_open(): void
    {
        $this->seedInvoice(<<<'YAML'
        Buchungsdatum: 17.6.2021
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 1000,00
            Konto: Konto-2
        YAML);

        $this->assertSame([[1000.0, '2021-05-18', 'Gesellschafter']], $this->payments());
        $this->assertSame(2329.99, $this->openRest());
        $this->assertFalse(Invoice::sole()->isSettled());
    }

    // KI-generiert
    public function test_without_konto_the_invoice_konto_and_then_the_default_account_apply(): void
    {
        $this->seedInvoice(<<<'YAML'
        Konto: Konto-2
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 1000,00
        Buchung-1:
            Datum: 17.6.2021
            Betrag: 2329,99
            Konto: Konto-0
        YAML);

        $this->assertSame([
            [1000.0, '2021-05-18', 'Gesellschafter'],
            [2329.99, '2021-06-17', 'Geschäftskonto'],
        ], $this->payments());
    }

    // KI-generiert
    public function test_without_any_konto_the_default_account_applies_and_no_booking_date_is_needed(): void
    {
        $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 1000,00
        Buchung-1:
            Datum: 17.6.2021
            Betrag: 2329,99
        YAML);

        $this->assertSame([
            [1000.0, '2021-05-18', 'Geschäftskonto'],
            [2329.99, '2021-06-17', 'Geschäftskonto'],
        ], $this->payments());
        $this->assertNull(Invoice::sole()->booking_date);
    }

    // KI-generiert
    public function test_payments_above_the_invoice_amount_abort(): void
    {
        $this->assertSeedFails('übersteigen den fälligen Betrag', fn () => $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 3000,00
        Buchung-1:
            Datum: 17.6.2021
            Betrag: 2329,99
        YAML));
    }

    // KI-generiert
    public function test_without_amount_check_higher_payments_are_booked_without_remainder(): void
    {
        $this->seedInvoice(<<<'YAML'
        Betragsüberprüfung: false
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 3000,00
        Buchung-1:
            Datum: 17.6.2021
            Betrag: 2329,99
        YAML);

        $this->assertEqualsWithDelta(5329.99, (float) InvoicePayment::sum('amount'), 0.001);
        $this->assertSame(0.0, $this->openRest());
    }

    // KI-generiert: Zahlung und Zuordnung getrennt – der Fall aus test-konto-seeder.yaml.
    public function test_a_split_invoice_is_paid_without_categories_from_two_accounts(): void
    {
        $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 13.5.2021
            Betrag: 18,00
            Konto: Konto-0
        Buchung-1:
            Datum: 14.5.2021
            Betrag: 18
            Konto: Konto-2
        YAML, betrag: '36,00', zuordnung: <<<YAML
        Betrag-1: 12,00 €
        Kategorie-1: "{$this->category()}"
        Betrag-2: 24,00 €
        Kategorie-2: "{$this->otherCategory()}"
        YAML);

        $this->assertSame([[18.0, '2021-05-13', 'Geschäftskonto'], [18.0, '2021-05-14', 'Gesellschafter']], $this->payments());
        $byCategory = Cost::with('costCategory')->get()->mapWithKeys(fn (Cost $cost) => [$cost->costCategory->name => (float) $cost->amount]);
        $this->assertSame([self::CATEGORY => 12.0, self::OTHER_CATEGORY => 24.0], $byCategory->all());
        $this->assertTrue(Invoice::sole()->isSettled());
    }

    // KI-generiert
    public function test_a_payment_with_categories_aborts(): void
    {
        $this->assertSeedFails('Eine Zahlung hat keine Kategorie', fn () => $this->seedInvoice(<<<YAML
        Buchung-0:
            Datum: 18.05.2021
            Betrag-1: 100
            Kategorie-1: "{$this->otherCategory()}"
        YAML));
    }

    // KI-generiert
    public function test_a_payment_without_date_or_amount_aborts(): void
    {
        $this->assertSeedFails("'Buchung-0' hat kein gültiges Datum", fn () => $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Betrag: 100
        YAML));

        $this->assertSeedFails('"Betrag" fehlt oder ist kein gültiger Betrag', fn () => $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 18.05.2021
        YAML));
    }

    // KI-generiert
    public function test_an_unknown_konto_aborts_for_the_payment_and_for_the_invoice(): void
    {
        $this->assertSeedFails("'Buchung-0': \"Konto\" muss ein bestehendes Konto-*", fn () => $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 100
            Konto: Konto-9
        YAML));

        $this->assertSeedFails('"Konto" muss ein bestehendes Konto-*', fn () => $this->seedInvoice(<<<'YAML'
        Konto: Konto-9
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 100
        YAML));
    }

    // KI-generiert
    public function test_a_konto_without_kontosystem_aborts(): void
    {
        $this->assertSeedFails('Kontensystem nicht aktiv', fn () => $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 18.05.2021
            Betrag: 100
            Konto: Konto-2
        YAML, kontosystem: 'false'));
    }

    // KI-generiert
    public function test_a_konto_at_a_buchung_of_a_recurring_invoice_applies_to_that_booking(): void
    {
        $this->seedInvoice(<<<'YAML'
        Anfang: 1.5.2021
        Ende: 30.6.2021
        Konto: Konto-0
        Buchung-0:
            Datum: 3.5.2021
            Betrag: 100
            Konto: Konto-2
        Buchung-1:
            Datum: 3.6.2021
            Betrag: 100
        YAML, betrag: '100', wiederholung: 'monatlich');

        $this->assertSame([
            [100.0, '2021-05-03', 'Gesellschafter'],
            [100.0, '2021-06-03', 'Geschäftskonto'],
        ], $this->payments());
    }

    private function category(): string
    {
        return self::CATEGORY;
    }

    private function otherCategory(): string
    {
        return self::OTHER_CATEGORY;
    }

    // KI-generiert: Rechnung im Dezember, Teilzahlungen vor und nach Neujahr.
    public function test_payments_across_new_year_keep_their_own_dates_and_the_invoice_its_interval(): void
    {
        $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 30.12.2021
            Betrag: 1000,00
            Konto: Konto-2
        Buchung-1:
            Datum: 4.1.2022
            Betrag: 2329,99
        YAML);

        $this->assertSame([[1000.0, '2021-12-30', 'Gesellschafter'], [2329.99, '2022-01-04', 'Geschäftskonto']], $this->payments());
        $this->assertSame('2021', Cost::sole()->billingInterval->start_date->format('Y'));
        $this->assertTrue(Invoice::sole()->isSettled());

        // Ein zweiter Lauf ändert nichts.
        $this->seed(TestDataSeeder::class);
        $this->assertSame(2, InvoicePayment::count());
    }

    // KI-generiert: monatliche Rechnung, Abbuchungen über den Jahreswechsel.
    public function test_monthly_bookings_across_new_year_pay_their_own_terms(): void
    {
        $this->seedInvoice(<<<'YAML'
        Anfang: 1.11.2021
        Ende: 1.2.2022
        Buchungen:
            - 2.11.2021
            - 1.12.2021
            - 30.12.2021
            - 31.1.2022
        YAML, betrag: '100', wiederholung: 'monatlich');

        $terms = InvoicePayment::orderBy('payment_date')->get()->map(fn (InvoicePayment $payment) => [$payment->period_date->toDateString(), $payment->payment_date->toDateString()])->all();
        $this->assertSame([
            ['2021-11-01', '2021-11-02'],
            ['2021-12-01', '2021-12-01'],
            ['2022-01-01', '2021-12-30'],
            ['2022-02-01', '2022-01-31'],
        ], $terms);
        $this->assertTrue(Invoice::with('costs', 'payments')->sole()->isFullyPaid());
    }

    // KI-generiert: wie Rechnung-3048 – dieselbe Kategorie zweimal unter "Zuordnung"
    // ginge sonst als zweiter Anteil still verloren.
    public function test_the_same_category_twice_in_one_allocation_aborts_the_seed(): void
    {
        $zuordnung = implode("\n", [
            'Betrag-1: 3000,00',
            'Kategorie-1: "'.self::CATEGORY.'"',
            'Betrag-2: 329,99',
            'Kategorie-2: "'.self::CATEGORY.'"',
        ]);

        $this->assertSeedFails(
            'Die Kategorie "'.self::CATEGORY.'" ist mehrfach zugeordnet',
            fn () => $this->seedInvoice('Buchungsdatum: 17.6.2021', zuordnung: $zuordnung),
        );
        $this->assertSame(0, Cost::count());
    }

    // KI-generiert: zwei verschiedene Kategorien bleiben erlaubt.
    public function test_two_different_categories_in_one_allocation_are_seeded(): void
    {
        $this->seedInvoice('Buchungsdatum: 17.6.2021', zuordnung: implode("\n", [
            'Betrag-1: 3000,00',
            'Kategorie-1: "'.self::CATEGORY.'"',
            'Betrag-2: 329,99',
            'Kategorie-2: "'.self::OTHER_CATEGORY.'"',
        ]));

        $this->assertSame([3000.0, 329.99], Cost::orderBy('id')->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
    }
}
