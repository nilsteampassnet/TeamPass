<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * TCPDF 7 is installed without any font: the PDF export only works with the ones kept in
 * app/includes/fonts/tcpdf, and the constant pointing to them must be set before TCPDF is loaded.
 */
class PdfExportFontsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testTheFontPathIsDefinedBeforeTcpdfIsLoaded(): void
    {
        $source = (string) file_get_contents(self::ROOT . '/app/sources/export.queries.php');
        $define = strpos($source, "define('K_PATH_FONTS', TEAMPASS_APP . '/includes/fonts/tcpdf/');");

        self::assertIsInt($define);
        self::assertLessThan(strpos($source, '/vendor/tecnickcom/tcpdf/tcpdf.php'), $define);
    }

    /** The default mode of SetProtection() is RC4 40-bit, too weak for a file holding passwords. */
    public function testTheExportIsEncryptedWithAes256(): void
    {
        $source = (string) file_get_contents(self::ROOT . '/app/sources/export.queries.php');

        self::assertStringContainsString(
            "SetProtection(array('print'), \$dataReceived['pdf_password'], null, 4);",
            $source
        );
    }

    public function testAProtectedPdfIsBuiltWithTheShippedFonts(): void
    {
        $code = <<<'PHP'
            define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
            define('K_PATH_FONTS', $argv[1] . '/app/includes/fonts/tcpdf/');
            require $argv[1] . '/app/vendor/autoload.php';
            require_once $argv[1] . '/app/vendor/tecnickcom/tcpdf/tcpdf.php';
            $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
            $pdf->SetProtection(['print'], 'secret', null, 4);
            $pdf->setHeaderFont(['helvetica', '', 10]);
            $pdf->setFooterFont(['helvetica', '', 8]);
            $pdf->addPage('L');
            $pdf->setFontSubsetting(true);
            $pdf->SetFont('freeserif', '', 12);
            $pdf->writeHTML('<table><thead><tr><th>Label</th></tr></thead><tbody><tr><td>été €</td></tr></tbody></table>');
            echo $pdf->Output('export.pdf', 'S');
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', (string) realpath(self::ROOT)],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process));
        self::assertStringStartsWith('%PDF-', $output);
        self::assertStringContainsString('/Encrypt', $output);
        self::assertStringContainsString('/AESV3', $output);
        self::assertMatchesRegularExpression('~/R 6\b~', $output);
        self::assertStringContainsString('FreeSerif', $output);
    }
}
