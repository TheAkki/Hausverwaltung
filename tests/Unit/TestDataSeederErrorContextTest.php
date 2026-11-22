<?php

// KI-generiert

namespace Tests\Unit;

use Database\Seeders\TestDataSeeder;

/**
 * Eine Fehlermeldung des Seeders nennt, wo der Fehler steckt: Account mit Datei
 * (Seed-Datei oder From-File), Verwaltungsgruppe samt Beschreibung und bei Buchungen
 * die Buchungen-Dateien – etwa bei gleichnamigen "Konto-1" in verschiedenen Dateien.
 */
class TestDataSeederErrorContextTest extends TestDataSeederTestCase
{
    private function messageOf(callable $seed): string
    {
        try {
            $seed();
        } catch (\RuntimeException $exception) {
            return $exception->getMessage();
        }

        $this->fail('Der Seed hätte abbrechen müssen.');
    }

    public function test_a_konto_error_names_the_seed_file_and_the_management_group(): void
    {
        file_put_contents($this->path, <<<'YAML'
        lang: "de"

        Account-2:
            Name: "Kontext User"
            Passwort: "geheim123"

            Verwaltungsgruppe-3:
                Beschreibung: "Haus am See"
                Kontosystem: true
                Konto-1:
                    Name: "Giro"
        YAML);

        $message = $this->messageOf(fn () => $this->seed(TestDataSeeder::class));

        $this->assertSame(
            "Konto-1 (Giro): 'Startdatum' ist eine Pflichtangabe (Beginn des Kontos, Datum der Initialbuchung)."
            ." [Account-2 (Datei „{$this->path}“) › Verwaltungsgruppe-3 („Haus am See“)]",
            $message,
        );
    }

    public function test_an_account_from_file_is_named_instead_of_the_seed_file(): void
    {
        file_put_contents($this->fixturePath('konto-user.yaml'), <<<'YAML'
        Name: "Datei User"
        Passwort: "geheim123"
        Verwaltungsgruppe-1:
            Kontosystem: true
            Konto-1:
                Name: "Giro"
        YAML);
        file_put_contents($this->path, "lang: \"de\"\n\nAccount-1:\n    From-File: \"konto-user.yaml\"\n");

        $message = $this->messageOf(fn () => $this->seed(TestDataSeeder::class));

        $this->assertStringEndsWith('[Account-1 (Datei „'.$this->fixturePath('konto-user.yaml').'“) › Verwaltungsgruppe-1]', $message);
    }

    public function test_a_buchungen_error_names_the_buchungen_files_and_the_management_group(): void
    {
        file_put_contents($this->fixturePath('buchungen-2026.yaml'), <<<'YAML'
        Buchungen:
            Verwaltungsgruppe-1:
                Salden:
                    Saldo-1:
                        Konto: Konto-1
                        Datum: 2026-03-31
                        Betrag: 1
                        Time: Mittag
        YAML);
        file_put_contents($this->path, <<<'YAML'
        lang: "de"

        Account-1:
            Name: "Buchungen User"
            Passwort: "geheim123"
            Verwaltungsgruppe-1:
                Beschreibung: "Mit Konten"
                Kontosystem: true
                Konto-1:
                    Name: "Giro"
                    Startdatum: 2026-01-01
            Buchungen:
                from-File: "buchungen-2026.yaml"
        YAML);

        $message = $this->messageOf(fn () => $this->seed(TestDataSeeder::class));

        $this->assertStringStartsWith('Saldo-1: \'Time\' ist "Mittag"', $message);
        $this->assertStringEndsWith(
            "› Buchungen aus „{$this->fixturePath('buchungen-2026.yaml')}“ › Verwaltungsgruppe-1 („Mit Konten“)]",
            $message,
        );
    }

    public function test_a_rechnungen_error_names_the_management_group(): void
    {
        file_put_contents($this->path, <<<'YAML'
        lang: "de"

        Account-1:
            Name: "Rechnungen User"
            Passwort: "geheim123"
            Verwaltungsgruppe-1:
                Beschreibung: "Haus"
            Rechnungen:
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-9:
                        Rechnung-1:
                            Rechnungsdatum: 2026-01-01
        YAML);

        $message = $this->messageOf(fn () => $this->seed(TestDataSeeder::class));

        $this->assertStringEndsWith('› Rechnungen › Verwaltungsgruppe-1 („Haus“)]', $message);
    }

    public function test_a_later_management_group_does_not_keep_the_label_of_an_earlier_one(): void
    {
        file_put_contents($this->path, <<<'YAML'
        lang: "de"

        Account-1:
            Name: "Zwei Gruppen"
            Passwort: "geheim123"
            Verwaltungsgruppe-1:
                Beschreibung: "Erste"
            Verwaltungsgruppe-2:
                Beschreibung: "Zweite"
                Kontosystem: true
                Konto-1:
                    Name: "Giro"
        YAML);

        $message = $this->messageOf(fn () => $this->seed(TestDataSeeder::class));

        $this->assertStringEndsWith('“) › Verwaltungsgruppe-2 („Zweite“)]', $message);
        $this->assertStringNotContainsString('Erste', $message);
    }
}
