<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A PDF export left unfinished must not leave clear passwords in the export table
 * (GHSA-7gv3-cfr8-qh3v). The encryption itself is covered by ImportStagingPasswordTest.
 */
class PdfExportStagingTest extends TestCase
{
    private static function source(string $path): string
    {
        $source = file_get_contents(__DIR__ . '/../../' . $path);
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }

    public function testTheStagedPasswordIsEncryptedAndThePdfDecryptsIt(): void
    {
        $source = self::source('app/sources/export.queries.php');

        self::assertMatchesRegularExpression("/'pw' => importStagedPasswordEncrypt\(\s*cleanStringForExport\(/", $source);
        self::assertStringContainsString("importStagedPasswordDecrypt((string) \$record['pw'])", $source);
        self::assertStringNotContainsString("htmlspecialchars(\$record['pw'])", $source);
    }

    /**
     * The rows go before the PDF is built, so a failure does not keep them, and only those of this
     * export: emptying the table broke the exports other users were preparing.
     */
    public function testOnlyTheFinishedExportIsRemovedBeforeThePdfIsBuilt(): void
    {
        $source = self::source('app/sources/export.queries.php');
        $case = substr($source, (int) strpos($source, "case 'finalize_export_pdf':"));

        self::assertStringNotContainsString('TRUNCATE', $source);
        $delete = strpos($case, "DB::delete(prefixTable('export'), 'export_tag = %s', \$dataReceived['export_tag']);");
        self::assertIsInt($delete);
        self::assertLessThan(strpos($case, 'new TCPDF('), $delete);
    }

    public function testAbandonedRowsArePurgedByTheSchedulerAndTheUpgrade(): void
    {
        $handler = self::source('app/scripts/background_tasks___handler.php');
        self::assertStringContainsString('$this->cleanAbandonedExportRows();', $handler);
        self::assertStringContainsString('exportStagingPurgeAbandoned()', $handler);

        $upgrade = self::source('public/install/upgrade_run_3.2.5.php');
        self::assertStringContainsString("'DELETE FROM `' . \$pre . 'export`'", $upgrade);
        self::assertStringContainsString("addColumnIfNotExist(\$pre . 'export', 'created_at'", $upgrade);
    }
}
