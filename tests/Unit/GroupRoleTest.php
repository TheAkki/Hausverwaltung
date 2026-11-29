<?php

// KI-generiert

namespace Tests\Unit;

use App\Enums\GroupRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Rollen einer Benutzergruppe (Konzept.md "### Benutzergruppen"): nur Admin und
 * Benutzer schreiben, der Viewer liest nur; unbekannte Werte gelten als Viewer.
 */
class GroupRoleTest extends TestCase
{
    public function test_only_admin_and_user_may_write(): void
    {
        $this->assertTrue(GroupRole::Admin->canWrite());
        $this->assertTrue(GroupRole::User->canWrite());
        $this->assertFalse(GroupRole::Viewer->canWrite());
        $this->assertSame(['admin', 'user'], GroupRole::writingValues());
        $this->assertSame(['admin', 'user', 'viewer'], GroupRole::values());
    }

    /**
     * @return array<string, array{0: mixed, 1: GroupRole}>
     */
    public static function pivotValues(): array
    {
        return [
            'admin' => ['admin', GroupRole::Admin],
            'user' => ['user', GroupRole::User],
            'viewer' => ['viewer', GroupRole::Viewer],
            'unbekannt' => ['owner', GroupRole::Viewer],
            'Großschreibung' => ['Admin', GroupRole::Viewer],
            'leer' => ['', GroupRole::Viewer],
            'null' => [null, GroupRole::Viewer],
            'Zahl' => [1, GroupRole::Viewer],
        ];
    }

    #[DataProvider('pivotValues')]
    public function test_a_pivot_value_maps_to_a_role_and_unknown_values_only_read(mixed $value, GroupRole $expected): void
    {
        $this->assertSame($expected, GroupRole::fromPivot($value));
    }

    public function test_every_role_has_a_label(): void
    {
        $this->assertSame(__('Admin'), GroupRole::Admin->label());
        $this->assertSame(__('Benutzer'), GroupRole::User->label());
        $this->assertSame(__('Nur Lesen'), GroupRole::Viewer->label());
    }
}
