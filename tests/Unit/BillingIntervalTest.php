<?php

namespace Tests\Unit;

use App\Models\BillingInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * KI-generiert: Zugehörigkeit eines Abrechnungsintervalls zu einer Verwaltungsgruppe.
 */
class BillingIntervalTest extends TestCase
{
    private const OWN_GROUP_ID = 7;

    private const OTHER_GROUP_ID = 8;

    /**
     * @return array<string, array{0: int|string|null, 1: bool}>
     */
    public static function managementGroupIds(): array
    {
        return [
            'eigene Gruppe' => [self::OWN_GROUP_ID, true],
            'eigene Gruppe als String' => [(string) self::OWN_GROUP_ID, true],
            'fremde Gruppe' => [self::OTHER_GROUP_ID, false],
            'keine Gruppe' => [null, false],
        ];
    }

    #[DataProvider('managementGroupIds')]
    public function test_it_belongs_only_to_its_own_management_group(int|string|null $managementGroupId, bool $expected): void
    {
        $billingInterval = new BillingInterval(['management_group_id' => self::OWN_GROUP_ID]);

        $this->assertSame($expected, $billingInterval->belongsToManagementGroup($managementGroupId));
    }

    public function test_an_interval_without_management_group_belongs_to_none(): void
    {
        $this->assertFalse((new BillingInterval)->belongsToManagementGroup(null));
    }
}
