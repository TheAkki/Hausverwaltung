<?php

// KI-generiert

namespace Tests\Unit;

use App\Support\TableSort;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Sortierung über die Spaltenköpfe: nur erlaubte Spalten und Richtungen, sonst die
 * Vorgabe; Link-Parameter, aria-sort und das stabile Sortieren von Zeilen.
 */
class TableSortTest extends TestCase
{
    private const COLUMNS = ['date', 'name'];

    private function sortFor(array $query): TableSort
    {
        return TableSort::fromRequest(Request::create('/', 'GET', $query), self::COLUMNS, 'date', TableSort::DESC);
    }

    public function test_without_parameters_the_default_applies(): void
    {
        $sort = $this->sortFor([]);

        $this->assertSame('date', $sort->column);
        $this->assertSame(TableSort::DESC, $sort->direction);
        $this->assertFalse($sort->isAscending());
    }

    public function test_an_allowed_column_and_direction_are_taken(): void
    {
        $sort = $this->sortFor(['sort' => 'name', 'direction' => 'desc']);

        $this->assertSame('name', $sort->column);
        $this->assertSame(TableSort::DESC, $sort->direction);
        $this->assertTrue($sort->isActive('name'));
        $this->assertFalse($sort->isActive('date'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'unbekannte Spalte' => [['sort' => 'password', 'direction' => 'asc'], 'date', TableSort::DESC],
            'SQL in der Spalte' => [['sort' => 'date; DROP TABLE invoices', 'direction' => 'asc'], 'date', TableSort::DESC],
            'Spalte als Array' => [['sort' => ['name'], 'direction' => 'asc'], 'date', TableSort::DESC],
            'unbekannte Richtung' => [['sort' => 'name', 'direction' => 'sideways'], 'name', TableSort::ASC],
            'Richtung als Array' => [['sort' => 'name', 'direction' => ['desc']], 'name', TableSort::ASC],
            'Richtung fehlt' => [['sort' => 'name'], 'name', TableSort::ASC],
            'Großschreibung' => [['sort' => 'NAME', 'direction' => 'asc'], 'date', TableSort::DESC],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_falls_back_quietly(array $query, string $column, string $direction): void
    {
        $sort = $this->sortFor($query);

        $this->assertSame($column, $sort->column);
        $this->assertSame($direction, $sort->direction);
    }

    public function test_an_invalid_default_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TableSort::fromRequest(Request::create('/'), self::COLUMNS, 'missing');
    }

    public function test_an_invalid_default_direction_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TableSort::fromRequest(Request::create('/'), self::COLUMNS, 'date', 'sideways');
    }

    public function test_the_active_column_toggles_and_others_start_ascending(): void
    {
        $ascending = $this->sortFor(['sort' => 'name', 'direction' => 'asc']);
        $descending = $this->sortFor(['sort' => 'name', 'direction' => 'desc']);

        $this->assertSame(TableSort::DESC, $ascending->nextDirection('name'));
        $this->assertSame(TableSort::ASC, $descending->nextDirection('name'));
        $this->assertSame(TableSort::ASC, $descending->nextDirection('date'));
    }

    public function test_the_link_query_resets_the_page(): void
    {
        $sort = $this->sortFor(['sort' => 'name', 'direction' => 'asc']);

        $this->assertSame(['sort' => 'name', 'direction' => 'desc', 'page' => null], $sort->queryFor('name'));
        $this->assertSame(['sort' => 'date', 'direction' => 'asc', 'page' => null], $sort->queryFor('date'));
    }

    public function test_a_link_for_an_unknown_column_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->sortFor([])->queryFor('missing');
    }

    public function test_aria_sort_describes_the_state(): void
    {
        $this->assertSame('ascending', $this->sortFor(['sort' => 'name', 'direction' => 'asc'])->ariaSort('name'));
        $this->assertSame('descending', $this->sortFor(['sort' => 'name', 'direction' => 'desc'])->ariaSort('name'));
        $this->assertSame('none', $this->sortFor(['sort' => 'name'])->ariaSort('date'));
    }

    public function test_rows_are_sorted_stably_in_both_directions(): void
    {
        $rows = [['n' => 'b', 'id' => 1], ['n' => 'a', 'id' => 2], ['n' => 'b', 'id' => 3], ['n' => 'c', 'id' => 4]];
        $keys = ['name' => fn (array $row) => $row['n'], 'date' => fn (array $row) => $row['id']];

        $ascending = $this->sortFor(['sort' => 'name', 'direction' => 'asc'])->sortRows($rows, $keys);
        $descending = $this->sortFor(['sort' => 'name', 'direction' => 'desc'])->sortRows($rows, $keys);

        // Gleiche Schlüssel ("b") behalten ihre Reihenfolge 1, 3.
        $this->assertSame([2, 1, 3, 4], array_column($ascending, 'id'));
        $this->assertSame([4, 1, 3, 2], array_column($descending, 'id'));
        $this->assertSame([], $this->sortFor([])->sortRows([], $keys));
    }

    public function test_rows_need_a_key_for_the_active_column(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->sortFor(['sort' => 'name'])->sortRows([['n' => 'a']], ['date' => fn (array $row) => 0]);
    }
}
