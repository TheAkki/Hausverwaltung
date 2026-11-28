<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Cost;
use App\Models\Invoice;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Collection;

/**
 * "Buchung-*" unter einer einmaligen Rechnung (Konzept.md "## Testdaten"): Teilzahlungen
 * mit eigenem Datum, Betrag und optional "Konto". Ein nicht bezahlter Rest bleibt offen,
 * mehr als der Rechnungsbetrag bricht ab (außer mit "Betragsüberprüfung: false"); das
 * "Buchungsdatum" der Rechnung beeinflusst die Teilzahlungen nicht.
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
     * Kostenzeilen als [Betrag, Buchungsdatum, Konten], nach Buchungsdatum (offene zuletzt).
     *
     * @return list<array{0: float, 1: ?string, 2: list<string>}>
     */
    private function rows(): array
    {
        return Cost::with('accounts')->get()
            ->sortBy(fn (Cost $cost) => $cost->booking_date?->toDateString() ?? '9999')
            ->map(fn (Cost $cost) => [
                round((float) $cost->amount, 2),
                $cost->booking_date?->toDateString(),
                $cost->accounts->pluck('name')->all(),
            ])->values()->all();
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
            [1000.0, '2021-05-18', ['Gesellschafter']],
            [2329.99, '2021-06-17', ['Geschäftskonto']],
        ], $this->rows());
        $invoice = Invoice::sole();
        $this->assertSame('2021-06-17', $invoice->booking_date->toDateString(), 'das Buchungsdatum bleibt, wie angegeben');
        $this->assertTrue($invoice->isSettled());
        $this->assertEqualsWithDelta(1000.0, (float) Cost::whereDate('booking_date', '2021-05-18')->sole()->accounts()->sole()->pivot->amount, 0.001);
    }

    // KI-generiert
    public function test_seeding_again_changes_nothing(): void
    {
        $this->seedInvoice(self::TWO_PAYMENTS);
        $before = $this->rows();

        $this->seed(TestDataSeeder::class);

        $this->assertSame($before, $this->rows());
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

        $this->assertSame([
            [1000.0, '2021-05-18', ['Gesellschafter']],
            [2329.99, null, []],
        ], $this->rows());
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
            [1000.0, '2021-05-18', ['Gesellschafter']],
            [2329.99, '2021-06-17', ['Geschäftskonto']],
        ], $this->rows());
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
            [1000.0, '2021-05-18', ['Geschäftskonto']],
            [2329.99, '2021-06-17', ['Geschäftskonto']],
        ], $this->rows());
        $this->assertNull(Invoice::sole()->booking_date);
    }

    // KI-generiert
    public function test_payments_above_the_invoice_amount_abort(): void
    {
        $this->assertSeedFails('übersteigen den Rechnungsbetrag', fn () => $this->seedInvoice(<<<'YAML'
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

        $this->assertEqualsWithDelta(5329.99, (float) Cost::whereNotNull('booking_date')->sum('amount'), 0.001);
        $this->assertSame(0, Cost::whereNull('booking_date')->count());
    }

    // KI-generiert
    public function test_several_categories_are_paid_with_betrag_n(): void
    {
        $this->seedInvoice(<<<'YAML'
        Buchung-0:
            Datum: 18.05.2021
            Betrag-1: 600
            Betrag-2: 400
            Konto: Konto-2
        Buchung-1:
            Datum: 17.6.2021
            Betrag-1: 400
            Betrag-2: 100
        YAML, betrag: '1500', zuordnung: <<<YAML
        Betrag-1: 1000
        Kategorie-1: "{$this->category()}"
        Betrag-2: 500
        Kategorie-2: "{$this->otherCategory()}"
        YAML);

        $byCategory = Cost::with('costCategory', 'accounts')->get()->groupBy(fn (Cost $cost) => $cost->costCategory->name);
        $this->assertSame([600.0, 400.0], $this->amounts($byCategory[self::CATEGORY]));
        $this->assertSame([400.0, 100.0], $this->amounts($byCategory[self::OTHER_CATEGORY]));
        $this->assertTrue(Invoice::sole()->isSettled());
        $this->assertSame(['Gesellschafter'], $byCategory[self::OTHER_CATEGORY]->first()->accounts->pluck('name')->all());
    }

    // KI-generiert
    public function test_a_payment_for_a_category_the_invoice_does_not_have_aborts(): void
    {
        $this->assertSeedFails('gehört nicht zu dieser Rechnung', fn () => $this->seedInvoice(<<<YAML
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

        $this->assertSeedFails('ergibt keine gültige [Betrag, Kategorie]-Zuweisung', fn () => $this->seedInvoice(<<<'YAML'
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
            [100.0, '2021-05-03', ['Gesellschafter']],
            [100.0, '2021-06-03', ['Geschäftskonto']],
        ], $this->rows());
    }

    private function category(): string
    {
        return self::CATEGORY;
    }

    private function otherCategory(): string
    {
        return self::OTHER_CATEGORY;
    }

    /**
     * @param  Collection<int, Cost>  $costs
     * @return list<float>
     */
    private function amounts(Collection $costs): array
    {
        return $costs->sortBy('booking_date')->map(fn (Cost $cost) => round((float) $cost->amount, 2))->values()->all();
    }
}
