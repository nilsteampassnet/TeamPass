<?php

declare(strict_types=1);

namespace KeepassImportRegressionTest;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/otp.functions.php';

/**
 * Regression tests for the KeePass XML import (keepass_create_items).
 *
 * - An entry exported without a Title string reached stripslashes(null) when the
 *   result list was built: a TypeError under strict_types aborted the whole import.
 * - The items were sanitized with FILTER_SANITIZE_FULL_SPECIAL_CHARS before the
 *   password was encrypted, so "a&b" was stored as "a&amp;b". The CSV import already
 *   kept the raw password; the KeePass import now does the same.
 *
 * The handler needs a session and a database, so the production sections are
 * extracted and evaluated in isolation.
 */
class KeepassImportRegressionTest extends TestCase
{
    private static function source(): string
    {
        $source = file_get_contents(__DIR__ . '/../../app/sources/import.queries.php');
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }

    private static function between(string $source, string $start, string $end): string
    {
        $offset = strpos($source, $start);
        self::assertNotFalse($offset, 'Production section not found: ' . $start);
        $limit = strpos($source, $end, $offset + strlen($start));
        self::assertNotFalse($limit, 'Production section end not found: ' . $end);

        return substr($source, $offset, $limit - $offset);
    }

    private static function createItemsBlock(): string
    {
        return self::between(self::source(), "case 'keepass_create_items':", "case 'keepass_finalize':");
    }

    private static function loadBuildItemDefinition(): void
    {
        if (function_exists(__NAMESPACE__ . '\\buildItemDefinition') === false) {
            eval('namespace ' . __NAMESPACE__ . '; ' . self::between(
                self::source(),
                'function buildItemDefinition(',
                '/**'
            ));
        }
    }

    /**
     * Decode the fields of one entry the way the import handler does.
     */
    private static function decodeStrings(string $fields): array
    {
        $xml = simplexml_load_string('<Entry>' . $fields . '</Entry>');

        return json_decode((string) json_encode($xml), true)['String'];
    }

    public function testEntryWithASingleStringFieldIsImported(): void
    {
        self::loadBuildItemDefinition();

        $item = buildItemDefinition(
            self::decodeStrings('<String><Key>Title</Key><Value>Only a title</Value></String>'),
            7
        );

        self::assertSame('Only a title', $item['Title']);
        self::assertSame('', $item['Password']);
        self::assertSame(7, $item['parentFolderId']);
    }

    public function testFieldWithAnEmptyKeyOrNoValueDoesNotStopTheImport(): void
    {
        self::loadBuildItemDefinition();

        $item = buildItemDefinition(
            self::decodeStrings(
                '<String><Key/><Value>unnamed</Value></String>'
                . '<String><Key>URL</Key></String>'
                . '<String><Key>Password</Key><Value>secret</Value></String>'
            ),
            7
        );

        self::assertSame('', $item['URL']);
        self::assertSame('secret', $item['Password']);
        self::assertNotContains('unnamed', $item);

        // The same unnamed field, alone in its entry
        $item = buildItemDefinition(self::decodeStrings('<String><Key/><Value>unnamed</Value></String>'), 7);
        self::assertSame('', $item['Title']);
    }

    public function testEntryWithoutTitleOrUserNameGetsEmptyDefaults(): void
    {
        self::loadBuildItemDefinition();

        $item = buildItemDefinition([['Key' => 'Password', 'Value' => 'secret']], 7);

        self::assertSame('', $item['Title']);
        self::assertSame('', $item['UserName']);
        self::assertSame('secret', $item['Password']);
        self::assertSame(7, $item['parentFolderId']);
    }

    public function testRawPasswordsSurviveTheHtmlSanitization(): void
    {
        $capture = self::between(
            self::createItemsBlock(),
            '// Keep the raw passwords before the HTML sanitization',
            '$post_folders = filter_var_array('
        );
        $receivedParameters = [
            'items' => [
                ['Title' => 'A', 'Password' => 'a&b<"x\'y'],
                ['Title' => 'B'],
                ['Title' => 'C', 'Password' => ['unexpected']],
                'not-an-item',
            ],
        ];

        $rawPasswords = (static function (array $receivedParameters, string $capture): array {
            eval($capture);

            return $rawPasswords;
        })($receivedParameters, $capture);

        self::assertSame(['a&b<"x\'y', '', '', ''], $rawPasswords);
    }

    public function testTotpIsReadFromTheRawEntryAndAnUnusableOneIsDropped(): void
    {
        $capture = self::between(
            self::createItemsBlock(),
            '// Keep the raw passwords before the HTML sanitization',
            '$post_folders = filter_var_array('
        );
        $receivedParameters = [
            'items' => [
                ['Title' => 'A', 'otp' => 'otpauth://totp/A?secret=JBSWY3DPEHPK3PXP&digits=8&period=60'],
                ['Title' => 'B', 'TOTPSecret' => 'NOT-BASE32!'],
                ['Title' => 'C'],
            ],
        ];

        $configurations = (static function (array $receivedParameters, string $capture): array {
            eval($capture);

            return $totpConfigurations;
        })($receivedParameters, $capture);

        self::assertSame(
            ['secret' => 'JBSWY3DPEHPK3PXP', 'algorithm' => 'sha1', 'digits' => 8, 'period' => 60],
            $configurations[0]
        );
        self::assertNull($configurations[1]);
        self::assertNull($configurations[2]);
    }

    public function testImportedTotpIsStoredEncryptedAndEnabled(): void
    {
        $block = self::createItemsBlock();
        $offset = strpos($block, "prefixTable('items_otp')");
        self::assertNotFalse($offset);
        $insert = substr($block, $offset, 600);

        self::assertStringContainsString("cryption(\$totpConfiguration['secret'], '', 'encrypt')['string']", $insert);
        self::assertStringContainsString("'enabled' => 1", $insert);
        self::assertStringNotContainsString("\$item['TOTPSecret']", $block);
    }

    public function testEncryptionUsesTheRawPassword(): void
    {
        $block = self::createItemsBlock();

        self::assertStringContainsString('foreach($post_items as $itemKey => $item)', $block);
        self::assertStringContainsString('$itemPassword = $rawPasswords[$itemKey] ?? \'\';', $block);
        self::assertStringContainsString('doDataEncryption($itemPassword)', $block);
        self::assertStringNotContainsString("\$item['Password']", $block);
    }

    public function testEveryTitleReadIsGuarded(): void
    {
        self::assertDoesNotMatchRegularExpression(
            "/\\\$item\\['Title'\\](?!\\s*\\?\\?)/",
            self::createItemsBlock(),
            'A KeePass entry may have no Title: every read must fall back to an empty string.'
        );
    }

    public function testReturnedTitleIsDecodedAndNeverNull(): void
    {
        $block = self::createItemsBlock();
        $offset = strpos($block, "'title' =>");
        self::assertNotFalse($offset);
        $line = substr($block, $offset, strpos($block, "\n", $offset) - $offset);

        $title = static fn (array $item): string => eval('return [' . $line . "]['title'];");

        self::assertSame('', $title([]));
        self::assertSame('Tom & "Jerry" \\ backup', $title(['Title' => 'Tom &amp; &quot;Jerry&quot; \\ backup']));
    }
}
