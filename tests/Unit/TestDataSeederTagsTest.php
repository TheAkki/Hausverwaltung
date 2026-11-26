<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\SettlementClaim;
use App\Models\Tag;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "Tag" einer Rechnung und einer Forderung in den Seed-Daten (Konzept.md "## Testdaten"):
 * fehlende Tags entstehen in der Gruppe der Verwaltungsgruppe, ein erneuter Lauf setzt
 * genau die angegebenen Tags, ohne Eintrag bleiben sie unverändert.
 */
class TestDataSeederTagsTest extends TestDataSeederTestCase
{
    private const RECHNUNG_INDENT = '                ';

    private const FORDERUNG_INDENT = '                            ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
    }

    private function seedWith(string $rechnungTags = '', string $forderungTags = ''): void
    {
        $rechnungTags = $rechnungTags === '' ? '' : self::RECHNUNG_INDENT.$rechnungTags;
        $forderungTags = $forderungTags === '' ? '' : self::FORDERUNG_INDENT.$forderungTags;

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Tag User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Tag Gruppe"

                Intervall-0:
                    Start: 1.1.2026
                    Ende: 31.12.2026

                Verwaltungseinheit-1:
                    Straße: "Tagweg 1"
                    PLZ: 11111
                    Stadt: "Tagstadt"

                    Mieteinheit-1:
                        Typ: "Wohnung"
                        Größe: 60

                        Mietvertrag-1:
                            MieterId: Mieter-1
                            Beginn: 1.1.2026
                            Mietpreistyp: "Fix"
                            Kaltmiete: 500
                            Nebenkosten: 100
                            Intervall-0:
                                Personen: 1

            Mieter-1:
                Vorname: "Erika"
                Name: "Muster"
                Straße: "A"
                PLZ: 1
                Ort: "B"

            Rechnungssteller-1:
                Firma: "Stadtwerke"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-1:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnungsdatum: 2.1.2026
                        Betrag: 70,00€
                        Beschreibung: "Wasser"
                        Wiederholung: "einmalig"
        {$rechnungTags}
                        Zuordnung:
                            Kategorie: "Sach- und Haftpflichtversicherung"

            Buchungen:
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-1:
                        Mieteinheit-1:
                            Mietvertrag-1:
                                Forderung-0:
                                    Abrechnungsintervall: Intervall-0
                                    Datum: 1.3.2026
                                    Betrag: 120,50
        {$forderungTags}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    /**
     * @return list<string>
     */
    private function invoiceTags(): array
    {
        return Invoice::sole()->tags()->pluck('name')->all();
    }

    public function test_tags_are_created_in_the_group_of_the_management_group(): void
    {
        $this->seedWith('Tag: ["Wasser", "Nebenkosten 2026"]', 'Tag: ["wasser", "BKA"]');

        $groupId = ManagementGroup::sole()->user_group_id;
        $this->assertSame(['Nebenkosten 2026', 'Wasser'], $this->invoiceTags());
        $this->assertSame(['BKA', 'Wasser'], SettlementClaim::sole()->tags()->pluck('name')->all());
        $this->assertSame(3, Tag::where('group_id', $groupId)->count());
    }

    public function test_a_single_name_and_a_block_list_are_accepted(): void
    {
        $this->seedWith('Tag: Wasser', 'Tag: 2026');

        $this->assertSame(['Wasser'], $this->invoiceTags());
        $this->assertSame(['2026'], SettlementClaim::sole()->tags()->pluck('name')->all());
    }

    public function test_reseeding_sets_exactly_the_given_tags_and_keeps_them_without_entry(): void
    {
        $this->seedWith('Tag: ["Wasser", "Alt"]');
        $this->seedWith('Tag: ["Wasser"]');
        $this->assertSame(['Wasser'], $this->invoiceTags());

        $this->seedWith();
        $this->assertSame(['Wasser'], $this->invoiceTags());

        $this->seedWith('Tag: []');
        $this->assertSame([], $this->invoiceTags());
        $this->assertSame(1, Invoice::count());
        $this->assertSame(2, Tag::count(), 'Ungenutzte Tags bleiben bis zum Löschen bestehen.');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidTags(): array
    {
        return [
            'Komma im Namen' => ['Tag: ["Heizung, Wasser"]', 'kein Komma'],
            'zu lang' => ['Tag: ["'.str_repeat('x', Tag::NAME_MAX_LENGTH + 1).'"]', 'höchstens 50 Zeichen'],
            'Zuordnung' => ['Tag: { a: [1] }', 'muss eine Liste von Namen sein'],
        ];
    }

    #[DataProvider('invalidTags')]
    public function test_invalid_tags_abort_the_seed_with_the_record(string $tags, string $message): void
    {
        try {
            $this->seedWith($tags);
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Rechnung', $exception->getMessage());
            $this->assertStringContainsString('"Tag"', $exception->getMessage());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
