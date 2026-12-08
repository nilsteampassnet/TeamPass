<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Issue #5508: MySQL 8.4 rejects "SET SESSION wait_timeout = GREATEST(...)" (error 1232).
 * CI runs on MariaDB, which accepts it, so the statements are checked at source level.
 */
class UpgradeWaitTimeoutStatementTest extends TestCase
{
    public function testComputedWaitTimeoutIsCastToUnsigned(): void
    {
        foreach (['upgrade_wizard.php', 'upgrade_cli.functions.php'] as $file) {
            $source = (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file);
            preg_match_all("/'SET SESSION wait_timeout = ([^']*)'/", $source, $matches);

            $this->assertNotEmpty($matches[1], $file . ' no longer extends wait_timeout');
            foreach ($matches[1] as $value) {
                $this->assertMatchesRegularExpression('/^CAST\(.+ AS UNSIGNED\)$/', $value, $file);
            }
        }
    }
}
