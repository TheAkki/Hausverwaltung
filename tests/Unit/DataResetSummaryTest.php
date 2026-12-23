<?php

// KI-generiert

namespace Tests\Unit;

use App\Services\DataReset\DataResetSummary;
use PHPUnit\Framework\TestCase;

/**
 * DataResetSummary: Summe, leere Tabellen ausblenden, "nichts zu tun".
 */
class DataResetSummaryTest extends TestCase
{
    // KI-generiert
    public function test_it_sums_rows_and_hides_empty_tables(): void
    {
        $summary = new DataResetSummary(['invoices' => 3, 'tenants' => 0, 'leases' => 2], groups: 1, memberships: 0);

        $this->assertSame(5, $summary->totalRows());
        $this->assertSame(['invoices' => 3, 'leases' => 2], $summary->nonEmptyRows());
        $this->assertFalse($summary->isEmpty());
    }

    // KI-generiert
    public function test_it_is_empty_only_without_rows_groups_and_memberships(): void
    {
        $this->assertTrue((new DataResetSummary(['invoices' => 0], 0, 0))->isEmpty());
        $this->assertTrue((new DataResetSummary([], 0, 0))->isEmpty());
        $this->assertFalse((new DataResetSummary([], 1, 0))->isEmpty());
        $this->assertFalse((new DataResetSummary([], 0, 1))->isEmpty());
    }
}
