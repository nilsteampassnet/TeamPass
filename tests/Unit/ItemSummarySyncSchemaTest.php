<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/item_summary_sync_schema.php';

final class ItemSummarySyncSchemaTest extends TestCase
{
    /** Ensure both installation paths use the same restartable DDL. */
    public function testCatalogueInstallationAndRecovery(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['install-steps/run.step5.php', 'upgrade_run_3.2.5.php'] as $path) {
            self::assertStringContainsString('itemSummarySyncSchema(', file_get_contents($root . '/public/install/' . $path));
        }
        $recovery = file_get_contents($root . '/app/sources/recovery.functions.php');
        foreach (['api_catalogues', 'api_catalogue_items'] as $index => $table) {
            $sql = itemSummarySyncSchema('site_')[$index];
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `site_' . $table . '`', $sql);
            self::assertStringContainsString('ON DELETE CASCADE', $sql);
            self::assertStringContainsString('ENGINE=InnoDB', $sql);
            self::assertStringContainsString("'" . $table . "'", $recovery);
        }
    }

    /** Reject an invalid identifier before creating either table. */
    public function testInvalidPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        itemSummarySyncSchema('invalid`');
    }
}
