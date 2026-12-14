<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/admin_dashboard_logic.php';

/** Decisions and wiring of the administration dashboard. */
class AdminDashboardLogicTest extends TestCase
{
    public function testImposedMaintenanceCannotBeLifted(): void
    {
        $this->assertSame('', adminDashboardMaintenanceLock(false, false, false));
        $this->assertSame('restore', adminDashboardMaintenanceLock(true, true, true));
        $this->assertSame('checks', adminDashboardMaintenanceLock(false, true, false));
        $this->assertSame('operation', adminDashboardMaintenanceLock(false, false, true));
    }

    public function testBackupAge(): void
    {
        $now = 2_000_000;
        $this->assertSame(['status' => 'danger', 'days' => null], adminDashboardBackupAge(0, $now));
        $this->assertSame(['status' => 'success', 'days' => 0], adminDashboardBackupAge($now - 3600, $now));
        $this->assertSame(['status' => 'warning', 'days' => 9], adminDashboardBackupAge($now - 9 * 86400, $now));
    }

    public function testPageKeepsTheIdentifiersTheScriptsFill(): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../../app/pages/admin.php');
        foreach ([
            'system-last-cron', 'system-tasks', 'health-cron', 'task_duration_status', 'last-refresh-time',
            'extension-licence-status', 'tp-admin-version-alert', 'tp-admin-version-link', 'tp-version-current',
            'tp-instance-status', 'tp-instance-problems', 'admin-notices-column', 'admin-notices-list',
        ] as $id) {
            $this->assertSame(1, substr_count($page, 'id="' . $id . '"'), $id);
        }
    }

    public function testLiftingMaintenanceIsGuardedOnTheServer(): void
    {
        $queries = (string) file_get_contents(__DIR__ . '/../../app/sources/admin.queries.php');
        $start = (int) strpos($queries, "case 'admin_dashboard_disable_maintenance':");
        $block = substr($queries, $start, (int) strpos($queries, 'break;' . "\n\n// ===", $start) - $start);
        $this->assertStringContainsString("get('user-admin') !== 1", $block);
        $this->assertStringContainsString("adminDashboardMaintenanceState()['lock'] !== ''", $block);
    }
}
