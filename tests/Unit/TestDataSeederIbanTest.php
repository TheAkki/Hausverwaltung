<?php

namespace Tests\Unit;

use App\Models\InvoiceIssuer;
use App\Models\Landlord;
use App\Models\Tenant;
use Database\Seeders\TestDataSeeder;

// KI-generiert
/**
 * Covers the IBAN check in SeedsContacts: Mieter, Rechnungssteller and Vermieter
 * (account level and Verwaltungsgruppen-Override) abort the seed run with a wrong IBAN
 * format or checksum – the same ValidIban rule as Web and REST-API – and keep a valid,
 * an empty or a missing one.
 */
class TestDataSeederIbanTest extends TestDataSeederTestCase
{
    /** Gültige Beispiel-IBAN (Prüfsumme stimmt). */
    private const VALID_IBAN = 'DE89 3704 0044 0532 0130 00';

    /** Gleiche IBAN mit falscher Prüfsumme. */
    private const WRONG_CHECKSUM = 'DE89 3704 0044 0532 0130 01';

    /** Kein IBAN-Format. */
    private const WRONG_FORMAT = 'DE00123';

    /**
     * Seed-Datei mit je einem Mieter, Rechnungssteller, Vermieter (Account) und
     * Vermieter-Override (Verwaltungsgruppe); die IBANs sind einzeln wählbar.
     *
     * @param  array{mieter?: string, rechnungssteller?: string, vermieter?: string, override?: string}  $ibans
     */
    private function writeSeed(array $ibans): void
    {
        $line = fn (string $key, int $indent) => array_key_exists($key, $ibans)
            ? str_repeat(' ', $indent).'IBAN: "'.$ibans[$key].'"'
            : '';

        file_put_contents($this->path, implode("\n", [
            'lang: "de"',
            '',
            'Account-1:',
            '    Name: "Iban User"',
            '    Passwort: "geheim123"',
            '',
            '    Vermieter-0:',
            '        Name: "Erwin Eigentümer"',
            $line('vermieter', 8),
            '',
            '    Verwaltungsgruppe-1:',
            '        Beschreibung: "Iban Gruppe"',
            '        Vermieter-0:',
            '            Firma: "Sonder-GbR"',
            $line('override', 12),
            '',
            '    Mieter-1:',
            '        Vorname: "Erika"',
            '        Name: "Musterfrau"',
            '        Straße: "Musterweg 3"',
            '        PLZ: 33333',
            '        Ort: "Musterhausen"',
            $line('mieter', 8),
            '',
            '    Rechnungssteller-1:',
            '        Firma: "Versorger GmbH"',
            '        Straße: ""',
            '        PLZ: 1',
            '        Ort: "Stadt"',
            $line('rechnungssteller', 8),
            '',
        ]));
    }

    private function seedMessage(): string
    {
        try {
            $this->seed(TestDataSeeder::class);
        } catch (\RuntimeException $exception) {
            return $exception->getMessage();
        }

        $this->fail('Der Seed hätte mit einer IBAN-Meldung abbrechen müssen.');
    }

    public function test_valid_ibans_are_seeded_for_all_contacts(): void
    {
        $this->writeSeed(['mieter' => self::VALID_IBAN, 'rechnungssteller' => self::VALID_IBAN,
            'vermieter' => self::VALID_IBAN, 'override' => self::VALID_IBAN]);

        $this->seed(TestDataSeeder::class);

        $this->assertSame(self::VALID_IBAN, Tenant::where('last_name', 'Musterfrau')->value('iban'));
        $this->assertSame(self::VALID_IBAN, InvoiceIssuer::where('name', 'Versorger GmbH')->value('iban'));
        $this->assertSame([self::VALID_IBAN, self::VALID_IBAN], Landlord::orderBy('id')->pluck('iban')->all());
    }

    public function test_a_lowercase_iban_without_spaces_is_accepted(): void
    {
        $this->writeSeed(['mieter' => 'de89370400440532013000']);

        $this->seed(TestDataSeeder::class);

        $this->assertSame('de89370400440532013000', Tenant::where('last_name', 'Musterfrau')->value('iban'));
    }

    public function test_a_missing_or_empty_iban_is_not_checked(): void
    {
        $this->writeSeed(['mieter' => '', 'rechnungssteller' => '   ']);

        $this->seed(TestDataSeeder::class);

        $this->assertNotNull(Tenant::where('last_name', 'Musterfrau')->first());
        $this->assertNotNull(InvoiceIssuer::where('name', 'Versorger GmbH')->first());
        $this->assertSame(2, Landlord::count());
    }

    public function test_a_mieter_with_a_wrong_checksum_aborts_the_seed(): void
    {
        $this->writeSeed(['mieter' => self::WRONG_CHECKSUM]);

        $message = $this->seedMessage();

        $this->assertStringContainsString('Mieter "Erika Musterfrau"', $message);
        $this->assertStringContainsString('Die IBAN-Prüfsumme ist ungültig.', $message);
        $this->assertStringContainsString(self::WRONG_CHECKSUM, $message);
        $this->assertSame(0, Tenant::count());
    }

    public function test_a_rechnungssteller_with_a_wrong_format_aborts_the_seed(): void
    {
        $this->writeSeed(['rechnungssteller' => self::WRONG_FORMAT]);

        $message = $this->seedMessage();

        $this->assertStringContainsString('Rechnungssteller "Versorger GmbH"', $message);
        $this->assertStringContainsString('Die IBAN hat kein gültiges Format.', $message);
        $this->assertSame(0, InvoiceIssuer::count());
    }

    public function test_an_account_level_vermieter_with_a_wrong_checksum_aborts_the_seed(): void
    {
        $this->writeSeed(['vermieter' => self::WRONG_CHECKSUM]);

        $message = $this->seedMessage();

        $this->assertStringContainsString('Vermieter "Erwin Eigentümer"', $message);
        $this->assertStringContainsString('Prüfsumme', $message);
    }

    public function test_a_verwaltungsgruppen_vermieter_with_a_wrong_format_aborts_the_seed(): void
    {
        $this->writeSeed(['override' => self::WRONG_FORMAT]);

        $message = $this->seedMessage();

        $this->assertStringContainsString('Vermieter "Sonder-GbR"', $message);
        $this->assertStringContainsString('Format', $message);
        $this->assertSame(0, Landlord::whereNotNull('management_group_id')->count());
    }
}
