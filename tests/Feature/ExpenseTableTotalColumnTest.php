<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * KI-generiert
 *
 * Position der Summenspalte in der Ausgabentabelle (financials/_expense-table): Standard
 * nach dem Dezember, mit totalFirst (Steuerübersicht) vor dem Januar – im Kopf, in den
 * Kategorie-, Rechnungs- und Summenzeilen.
 */
class ExpenseTableTotalColumnTest extends TestCase
{
    private const MONTHS = 12;

    /** Beträge sind eindeutig, damit die Reihenfolge im HTML prüfbar ist. */
    private function expenses(): array
    {
        $months = array_fill(0, self::MONTHS, 0.0);
        $months[0] = 11.0;
        $months[11] = 22.0;

        return [
            'categories' => [[
                'name' => 'Kategorie X',
                'months' => $months,
                'total' => 33.0,
                'invoices' => [['label' => 'Rechnung Y', 'months' => $months, 'total' => 33.0]],
            ]],
            'totals' => $months,
            'grandTotal' => 33.0,
        ];
    }

    // KI-generiert
    public function test_the_total_column_follows_december_by_default(): void
    {
        $view = $this->view('financials._expense-table', ['expenses' => $this->expenses()]);

        $view->assertSeeInOrder(['Kategorie', 'Jan', 'Dez', 'Summe'], false);
        $view->assertSeeInOrder(['Kategorie X', '11,00', '22,00', '33,00'], false);
        $view->assertSeeInOrder(['Rechnung Y', '11,00', '22,00', '33,00'], false);
        $view->assertSeeInOrder(['<tfoot', 'Summe', '11,00', '22,00', '33,00'], false);
    }

    // KI-generiert
    public function test_the_total_column_precedes_january_when_requested(): void
    {
        $view = $this->view('financials._expense-table', ['expenses' => $this->expenses(), 'totalFirst' => true]);

        $view->assertSeeInOrder(['Kategorie', 'Summe', 'Jan', 'Dez'], false);
        $view->assertSeeInOrder(['Kategorie X', '33,00', '11,00', '22,00'], false);
        $view->assertSeeInOrder(['Rechnung Y', '33,00', '11,00', '22,00'], false);
        $view->assertSeeInOrder(['<tfoot', 'Summe', '33,00', '11,00', '22,00'], false);
    }

    // KI-generiert
    public function test_an_empty_table_keeps_its_column_count(): void
    {
        $view = $this->view('financials._expense-table', [
            'expenses' => ['categories' => [], 'totals' => [], 'grandTotal' => 0.0],
            'totalFirst' => true,
        ]);

        $view->assertSee('colspan="'.(2 + self::MONTHS).'"', false);
        $view->assertDontSee('<tfoot', false);
    }
}
