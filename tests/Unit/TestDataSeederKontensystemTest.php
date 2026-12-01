<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use Database\Seeders\TestDataSeeder;

/**
 * Seeder für das Kontensystem (Konzept.md "### Buchungen", "##### Initialbuchung"):
 * Startdatum am Konto, "Umbuchungen" und "Salden" unter der Verwaltungsgruppe.
 */
class TestDataSeederKontensystemTest extends TestDataSeederTestCase
{
    private const KONTEN = <<<'YAML'
                Konto-1:
                    Name: "Giro"
                    Initial: 1000,00€
                    Startdatum: 2026-01-01
                    Default: true

                Konto-2:
                    Name: "Rücklage"
                    Startdatum: 2026-01-01
        YAML;

    /**
     * @param  string  $buchungen  Inhalt unter "Buchungen: Verwaltungsgruppe-1:", vier Leerzeichen tief
     */
    private function seedWith(string $buchungen = '', string $konten = self::KONTEN): void
    {
        $buchungen = $buchungen === '' ? '' : "    Buchungen:\n        Verwaltungsgruppe-1:\n".preg_replace('/^/m', '            ', $buchungen);

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Konten"
                Kontosystem: true

        {$konten}

        {$buchungen}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function account(string $name): Account
    {
        return Account::where('name', $name)->sole();
    }

    private function assertSeedFails(string $message, string $buchungen, string $konten = self::KONTEN): void
    {
        try {
            $this->seedWith($buchungen, $konten);
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public function test_start_date_and_initial_form_the_initial_booking(): void
    {
        $this->seedWith();

        $this->assertSame(['2026-01-01', '1000.00'], [$this->account('Giro')->start_date->toDateString(), $this->account('Giro')->initial_balance]);
        $this->assertSame('0.00', $this->account('Rücklage')->initial_balance);
    }

    public function test_a_konto_without_startdatum_aborts_the_seed(): void
    {
        $this->assertSeedFails("Konto-1 (Giro): 'Startdatum' ist eine Pflichtangabe", '', <<<'YAML'
                Konto-1:
                    Name: "Giro"
        YAML);
    }

    public function test_reseeding_updates_the_initial_booking_of_an_existing_account(): void
    {
        $this->seedWith();
        file_put_contents($this->path, str_replace(['Initial: 1000,00€', 'Startdatum: 2026-01-01'], ['Initial: 50,00€', 'Startdatum: 2025-06-01'], file_get_contents($this->path)));

        $this->seed(TestDataSeeder::class);

        $this->assertSame(2, Account::count());
        $this->assertSame(['2025-06-01', '50.00'], [$this->account('Giro')->start_date->toDateString(), $this->account('Giro')->initial_balance]);
    }

    public function test_reseeding_a_start_date_after_existing_bookings_aborts_with_the_konto(): void
    {
        $this->seedWith(<<<'YAML'
        Salden:
            Saldo-1:
                Konto: Konto-1
                Datum: 2026-02-01
                Betrag: 10
                Time: Ende
        YAML);
        file_put_contents($this->path, str_replace('Startdatum: 2026-01-01', 'Startdatum: 2026-03-01', file_get_contents($this->path)));

        try {
            $this->seed(TestDataSeeder::class);
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringStartsWith('Konto-1 (Giro):', $exception->getMessage());
        }
    }

    public function test_umbuchungen_are_seeded_under_their_node(): void
    {
        $this->seedWith(<<<'YAML'
        Umbuchungen:
            Umbuchung-1:
                Von: Konto-1
                Nach: Konto-2
                Datum: 2026-03-01
                Betrag: 200,00€
                Notiz: "Rücklage"
        YAML);

        $transfer = AccountTransfer::sole();
        $this->assertSame([$this->account('Giro')->id, $this->account('Rücklage')->id, '200.00', 'Rücklage'], [
            $transfer->from_account_id, $transfer->to_account_id, $transfer->amount, $transfer->comment,
        ]);
    }

    public function test_the_former_direct_umbuchung_aborts_with_a_hint(): void
    {
        $this->assertSeedFails('"Umbuchung-*" steht unter "Umbuchungen"', <<<'YAML'
        Umbuchung-1:
            Von: Konto-1
            Nach: Konto-2
            Datum: 2026-03-01
            Betrag: 1
        YAML);
    }

    public function test_an_umbuchung_must_be_positive_and_not_before_the_start(): void
    {
        $this->assertSeedFails("Umbuchung-1: 'Betrag' muss positiv sein.", <<<'YAML'
        Umbuchungen:
            Umbuchung-1:
                Von: Konto-1
                Nach: Konto-2
                Datum: 2026-03-01
                Betrag: -5
        YAML);
        $this->assertSeedFails('Umbuchung-2: Am 31.12.2025', <<<'YAML'
        Umbuchungen:
            Umbuchung-2:
                Von: Konto-1
                Nach: Konto-2
                Datum: 2025-12-31
                Betrag: 5
        YAML);
    }

    public function test_salden_are_seeded_and_updated_on_a_second_run(): void
    {
        $this->seedWith(<<<'YAML'
        Salden:
            Saldo-1:
                Konto: Konto-1
                Datum: 2026-03-31
                Betrag: 1234,56€
                Time: Ende
                Notiz: "Auszug März"
            Saldo-2:
                Konto: Konto-2
                Datum: 2026-04-01
                Betrag: 0
                Time: Anfang
        YAML);
        $this->assertSame([['end', '1234.56', 'Auszug März'], ['start', '0.00', null]],
            AccountBalanceBooking::orderBy('id')->get()->map(fn ($b) => [$b->position, $b->balance, $b->comment])->all());

        file_put_contents($this->path, str_replace(['1234,56€', 'Auszug März'], ['1200,00€', 'korrigiert'], file_get_contents($this->path)));
        $this->seed(TestDataSeeder::class);

        $this->assertSame(2, AccountBalanceBooking::count());
        $this->assertSame(['1200.00', 'korrigiert'], [AccountBalanceBooking::first()->balance, AccountBalanceBooking::first()->comment]);
    }

    public function test_invalid_salden_abort_the_seed(): void
    {
        $saldo = fn (string $fields) => "Salden:\n    Saldo-1:\n".preg_replace('/^/m', '        ', $fields);

        $this->assertSeedFails("Saldo-1: 'Konto', 'Datum', 'Betrag' und 'Time' sind alle Pflichtangaben.", $saldo("Konto: Konto-1\nDatum: 2026-03-31\nBetrag: 1"));
        $this->assertSeedFails('Saldo-1: \'Time\' ist "Mittag", erlaubt sind Anfang oder Ende.', $saldo("Konto: Konto-1\nDatum: 2026-03-31\nBetrag: 1\nTime: Mittag"));
        $this->assertSeedFails('Saldo-1: "Konto-9" referenziert kein bestehendes Konto', $saldo("Konto: Konto-9\nDatum: 2026-03-31\nBetrag: 1\nTime: Ende"));
        $this->assertSeedFails('Saldo-1: Zu Beginn des Startdatums gilt die Initialbuchung', $saldo("Konto: Konto-1\nDatum: 2026-01-01\nBetrag: 1\nTime: Anfang"));
        $this->assertSeedFails('Buchungen: "Salden" muss Einträge enthalten.', 'Salden: "kaputt"');
    }

    // KI-generiert
    public function test_equally_numbered_transfers_and_balances_of_several_year_files_are_all_kept(): void
    {
        foreach (['2026-02-01' => '100,00', '2026-03-01' => '200,00'] as $date => $amount) {
            file_put_contents($this->fixturePath("jahr-{$date}.yaml"), <<<YAML
            Buchungen:
                Verwaltungsgruppe-1:
                    Umbuchungen:
                        Umbuchung-1:
                            Von: Konto-1
                            Nach: Konto-2
                            Datum: {$date}
                            Betrag: {$amount}
                    Salden:
                        Saldo-0:
                            Konto: Konto-1
                            Datum: {$date}
                            Betrag: {$amount}
                            Time: Ende
            YAML);
        }

        $konten = self::KONTEN;
        $files = "    Buchungen:\n        from-File:\n            - \"".$this->fixturePath('jahr-2026-02-01.yaml')."\"\n            - \"".$this->fixturePath('jahr-2026-03-01.yaml').'"';
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Konten"
                Kontosystem: true

        {$konten}

        {$files}
        YAML);

        $this->seed(TestDataSeeder::class);

        $this->assertSame(['2026-02-01', '2026-03-01'], AccountTransfer::orderBy('transfer_date')->get()->map(fn ($t) => $t->transfer_date->toDateString())->all());
        $this->assertSame(['2026-02-01', '2026-03-01'], AccountBalanceBooking::orderBy('booking_date')->get()->map(fn ($b) => $b->booking_date->toDateString())->all());
    }

    // KI-generiert: Ein leerer Knoten in einer späteren Jahresdatei darf die Einträge der früheren nicht löschen.
    public function test_an_empty_node_in_a_later_year_file_keeps_the_earlier_entries(): void
    {
        file_put_contents($this->fixturePath('jahr-1.yaml'), <<<'YAML'
        Buchungen:
            Verwaltungsgruppe-1:
                Umbuchungen:
                    Umbuchung-1:
                        Von: Konto-1
                        Nach: Konto-2
                        Datum: 2026-02-01
                        Betrag: 100,00
        YAML);
        file_put_contents($this->fixturePath('jahr-2.yaml'), <<<'YAML'
        Buchungen:
            Verwaltungsgruppe-1:
                Umbuchungen:
        YAML);

        $konten = self::KONTEN;
        $files = "    Buchungen:\n        from-File:\n            - \"".$this->fixturePath('jahr-1.yaml')."\"\n            - \"".$this->fixturePath('jahr-2.yaml').'"';
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Konten"
                Kontosystem: true

        {$konten}

        {$files}
        YAML);

        $this->seed(TestDataSeeder::class);

        $this->assertSame(['2026-02-01'], AccountTransfer::get()->map(fn ($t) => $t->transfer_date->toDateString())->all());
    }
}
