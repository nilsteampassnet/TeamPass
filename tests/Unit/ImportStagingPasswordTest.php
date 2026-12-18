<?php

declare(strict_types=1);

use Defuse\Crypto\Key;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An import left unfinished must not leave clear passwords in items_importations.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ImportStagingPasswordTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    private string $secrets;

    protected function setUp(): void
    {
        $this->secrets = sys_get_temp_dir() . '/tp-import-staging-' . bin2hex(random_bytes(6));
        mkdir($this->secrets, 0700);
        file_put_contents($this->secrets . '/key', Key::createNewRandomKey()->saveToAsciiSafeString());
        define('TEAMPASS_SECRETS', $this->secrets);
        define('SECUREFILE', 'key');

        // main.functions.php needs an installed instance: evaluate the production cryption() alone.
        $source = self::source('app/sources/main.functions.php');
        $start = strpos($source, 'function cryption(');
        self::assertIsInt($start);
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);
        eval('use Defuse\Crypto\Crypto; use Defuse\Crypto\Exception as CryptoException; use Defuse\Crypto\Key; '
            . substr($source, $start, $end + 3 - $start));

        require_once self::ROOT . 'app/sources/import_staging_logic.php';
    }

    protected function tearDown(): void
    {
        unlink($this->secrets . '/key');
        rmdir($this->secrets);
    }

    private static function source(string $path): string
    {
        $source = file_get_contents(self::ROOT . $path);
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }

    public function testStagedPasswordIsUnreadableAndRestoredVerbatim(): void
    {
        foreach (['S3cret!', '0', "a&b<\"x'y\\", "pässwörd\nline"] as $password) {
            $staged = importStagedPasswordEncrypt($password);
            self::assertStringNotContainsString($password, strlen($password) > 1 ? $staged : '');
            self::assertNotSame($password, $staged);
            // The CSV staging query is built with addslashes(): the value must not be altered by it.
            self::assertSame($staged, addslashes($staged));
            self::assertSame($password, importStagedPasswordDecrypt($staged));
        }
    }

    public function testEmptyPasswordStaysEmpty(): void
    {
        self::assertSame('', importStagedPasswordEncrypt(''));
        self::assertSame('', importStagedPasswordDecrypt(''));
    }

    public function testUnreadableStagedValueIsRefused(): void
    {
        $previous = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            $this->expectException(RuntimeException::class);
            importStagedPasswordDecrypt('clear password');
        } finally {
            ini_set('error_log', $previous);
        }
    }

    public function testEveryStagingPathEncryptsAndTheItemCreationDecrypts(): void
    {
        $source = self::source('app/sources/import.queries.php');
        self::assertSame(2, substr_count($source, '$pwd      = importStagedPasswordEncrypt($rawPassword);'));
        self::assertDoesNotMatchRegularExpression('/\$pwd\s*=\s*\$rawPassword\s*;/', $source);

        $decrypt = strpos($source, '$item[\'pwd\'] = importStagedPasswordDecrypt(');
        $use = strpos($source, 'doDataEncryption($item[\'pwd\'])');
        self::assertIsInt($decrypt);
        self::assertIsInt($use);
        self::assertLessThan($use, $decrypt);
    }

    public function testAbandonedRowsArePurgedByTheSchedulerAndTheUpgrade(): void
    {
        $handler = self::source('app/scripts/background_tasks___handler.php');
        self::assertStringContainsString("/../sources/import_staging_logic.php'", $handler);
        self::assertStringContainsString('$this->cleanAbandonedImportRows();', $handler);
        self::assertStringContainsString('importStagingPurgeAbandoned()', $handler);

        self::assertStringContainsString(
            "'DELETE FROM `' . \$pre . 'items_importations`'",
            self::source('public/install/upgrade_run_3.2.5.php')
        );
    }
}
