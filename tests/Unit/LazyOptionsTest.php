<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\LazyOptions;
use PHPUnit\Framework\TestCase;

/**
 * LazyOptions: Listen für nachgeladene Auswahllisten und die längste Bezeichnung für
 * den Platzhalter, der die Breite der Auswahl vorab festlegt.
 */
class LazyOptionsTest extends TestCase
{
    // KI-generiert
    public function test_a_list_maps_value_and_label_in_order(): void
    {
        $list = LazyOptions::list(
            [['id' => 3, 'name' => 'Zinsen'], ['id' => 1, 'name' => 'Abwasser']],
            fn (array $item) => $item['id'],
            fn (array $item) => $item['name'],
        );

        $this->assertSame([['value' => 3, 'label' => 'Zinsen'], ['value' => 1, 'label' => 'Abwasser']], $list);
        $this->assertSame([], LazyOptions::list([], fn ($item) => $item, fn ($item) => $item));
    }

    // KI-generiert
    public function test_the_longest_label_counts_characters_not_bytes(): void
    {
        $list = [
            ['value' => 1, 'label' => 'Müllgebühr'],   // 10 Zeichen, 11 Bytes
            ['value' => 2, 'label' => 'Hausmeister'],  // 11 Zeichen
            ['value' => 3, 'label' => 'Grundsteuer'],  // gleich lang: der erste bleibt
        ];

        $this->assertSame('Hausmeister', LazyOptions::longestLabel($list));
        $this->assertSame('', LazyOptions::longestLabel([]));
    }
}
