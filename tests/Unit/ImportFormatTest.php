<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use TeampassClasses\ImportFormat\ImportFormat;

/**
 * Unit tests for the ImportFormat parser used by the "Other managers" import
 * (feature F13).
 *
 * The class is pure (no DB/session/filesystem dependency): each parser turns a
 * raw third-party export into the normalised TeamPass import row shape
 * (label, login, pwd, url, description, folder).
 *
 * Covered:
 *   - parse() dispatch + unknown-format handling.
 *   - parseBitwarden(): folder mapping, login extraction, TOTP/card append,
 *     encrypted-export rejection, structural errors, root items.
 *   - parseLastpass(): header mapping, nested folders, secure-note URL sentinel.
 *   - parseOnePassword(): title/login mapping, tag-as-folder, header reordering.
 *   - parseKeepassxc(): "Root/" stripping, group path, field mapping.
 *   - CSV robustness: BOM stripping, quoted embedded newlines, trailing backslashes.
 *   - Rows without a label are dropped.
 *   - Passwords keep their surrounding spaces; the other fields are trimmed.
 */
class ImportFormatTest extends TestCase
{
    // =========================================================================
    // Dispatch
    // =========================================================================

    public function testSupportedFormats(): void
    {
        $this->assertSame(
            ['bitwarden', 'lastpass', '1password', 'keepassxc'],
            ImportFormat::supportedFormats()
        );
    }

    public function testParseUnknownFormatReturnsError(): void
    {
        $result = ImportFormat::parse('does-not-exist', 'whatever');
        $this->assertTrue($result['error']);
        $this->assertSame('import_error_unknown_format', $result['message']);
        $this->assertSame([], $result['items']);
    }

    public function testParseIsCaseAndSpaceInsensitive(): void
    {
        $csv = "url,username,password,totp,extra,name,grouping,fav\n"
             . "https://x.com,bob,secret,,note,My Site,,0\n";
        $result = ImportFormat::parse('  LastPass  ', $csv);
        $this->assertFalse($result['error']);
        $this->assertCount(1, $result['items']);
    }

    // =========================================================================
    // Bitwarden
    // =========================================================================

    public function testBitwardenMapsLoginAndFolder(): void
    {
        $json = json_encode([
            'encrypted' => false,
            'folders'   => [['id' => 'f1', 'name' => 'Work/Servers']],
            'items'     => [[
                'type'     => 1,
                'name'     => 'SSH root',
                'folderId' => 'f1',
                'notes'    => 'prod box',
                'login'    => [
                    'username' => 'root',
                    'password' => 'p@ss',
                    'uris'     => [['uri' => 'https://host.example']],
                ],
            ]],
        ]);

        $result = ImportFormat::parseBitwarden($json);
        $this->assertFalse($result['error']);
        $this->assertCount(1, $result['items']);

        $item = $result['items'][0];
        $this->assertSame('SSH root', $item['label']);
        $this->assertSame('root', $item['login']);
        $this->assertSame('p@ss', $item['pwd']);
        $this->assertSame('https://host.example', $item['url']);
        $this->assertSame('Work/Servers', $item['folder']);
        $this->assertSame('prod box', $item['description']);
    }

    public function testBitwardenNullFolderGoesToRoot(): void
    {
        $json = json_encode([
            'encrypted' => false,
            'folders'   => [],
            'items'     => [[
                'type'     => 1,
                'name'     => 'No folder',
                'folderId' => null,
                'login'    => ['username' => 'u', 'password' => 'p'],
            ]],
        ]);

        $result = ImportFormat::parseBitwarden($json);
        $this->assertSame('', $result['items'][0]['folder']);
    }

    public function testBitwardenAppendsTotpAndCardToNotes(): void
    {
        $json = json_encode([
            'encrypted' => false,
            'items'     => [[
                'type'  => 1,
                'name'  => 'With TOTP',
                'notes' => 'base note',
                'login' => ['username' => 'u', 'password' => 'p', 'totp' => 'JBSWY3DP'],
                'card'  => ['number' => '4111111111111111', 'code' => '123'],
            ]],
        ]);

        $result = ImportFormat::parseBitwarden($json);
        $description = $result['items'][0]['description'];

        $this->assertStringContainsString('base note', $description);
        $this->assertStringContainsString('TOTP: JBSWY3DP', $description);
        $this->assertStringContainsString('4111111111111111', $description);
    }

    public function testBitwardenAppendsCustomFieldsToNotes(): void
    {
        $json = json_encode([
            'encrypted' => false,
            'items'     => [[
                'type'   => 1,
                'name'   => 'My Bank',
                'notes'  => 'main account',
                'login'  => ['username' => 'u', 'password' => 'p'],
                'fields' => [
                    ['name' => 'PIN', 'value' => '4821', 'type' => 1],
                    ['name' => 'Security answer', 'value' => 'Rex', 'type' => 0],
                    ['name' => 'Username copy', 'value' => null, 'type' => 3, 'linkedId' => 100],
                ],
            ]],
        ]);

        $result = ImportFormat::parseBitwarden($json);
        $description = $result['items'][0]['description'];

        $this->assertStringContainsString('main account', $description);
        $this->assertStringContainsString('PIN: 4821', $description);
        $this->assertStringContainsString('Security answer: Rex', $description);
        $this->assertStringNotContainsString('Username copy', $description);
    }

    public function testBitwardenSecureNoteHasNoLoginButKeepsNotes(): void
    {
        $json = json_encode([
            'encrypted' => false,
            'items'     => [[
                'type'  => 2,
                'name'  => 'A note',
                'notes' => 'secret memo',
            ]],
        ]);

        $result = ImportFormat::parseBitwarden($json);
        $item = $result['items'][0];

        $this->assertSame('A note', $item['label']);
        $this->assertSame('', $item['login']);
        $this->assertSame('', $item['pwd']);
        $this->assertSame('secret memo', $item['description']);
    }

    public function testBitwardenEncryptedExportIsRejected(): void
    {
        $json = json_encode([
            'encrypted' => true,
            'items'     => [],
        ]);

        $result = ImportFormat::parseBitwarden($json);
        $this->assertTrue($result['error']);
        $this->assertSame('import_error_encrypted_export', $result['message']);
    }

    public function testBitwardenInvalidJsonIsRejected(): void
    {
        $result = ImportFormat::parseBitwarden('{not valid json');
        $this->assertTrue($result['error']);
        $this->assertSame('import_error_invalid_structure', $result['message']);
    }

    public function testBitwardenMissingItemsKeyIsRejected(): void
    {
        $result = ImportFormat::parseBitwarden(json_encode(['folders' => []]));
        $this->assertTrue($result['error']);
        $this->assertSame('import_error_invalid_structure', $result['message']);
    }

    // =========================================================================
    // LastPass
    // =========================================================================

    public function testLastpassMapsColumnsAndNestedFolder(): void
    {
        $csv = "url,username,password,totp,extra,name,grouping,fav\n"
             . "https://bank.example,alice,s3cr3t,,my notes,Bank Login,Personal\\Banking,0\n";

        $result = ImportFormat::parseLastpass($csv);
        $this->assertFalse($result['error']);
        $item = $result['items'][0];

        $this->assertSame('Bank Login', $item['label']);
        $this->assertSame('alice', $item['login']);
        $this->assertSame('s3cr3t', $item['pwd']);
        $this->assertSame('https://bank.example', $item['url']);
        $this->assertSame('my notes', $item['description']);
        $this->assertSame('Personal\\Banking', $item['folder']);
    }

    public function testLastpassSecureNoteUrlSentinelIsStripped(): void
    {
        $csv = "url,username,password,totp,extra,name,grouping,fav\n"
             . "http://sn,,,,a secure note,My Note,Personal,0\n";

        $result = ImportFormat::parseLastpass($csv);
        $item = $result['items'][0];

        $this->assertSame('My Note', $item['label']);
        $this->assertSame('', $item['url']);
        $this->assertSame('a secure note', $item['description']);
    }

    public function testLastpassHandlesQuotedEmbeddedNewline(): void
    {
        $csv = "url,username,password,totp,extra,name,grouping,fav\n"
             . "https://x.example,joe,pw,,\"line1\nline2\",Multi,,0\n";

        $result = ImportFormat::parseLastpass($csv);
        $this->assertCount(1, $result['items']);
        $this->assertStringContainsString('line1', $result['items'][0]['description']);
        $this->assertStringContainsString('line2', $result['items'][0]['description']);
    }

    // =========================================================================
    // 1Password
    // =========================================================================

    public function testOnePasswordMapsTitleAndTagFolder(): void
    {
        $csv = "Title,Url,Username,Password,OTPAuth,Favorite,Archived,Tags,Notes\n"
             . "Gmail,https://gmail.com,me@x.example,pw123,,,,Email,some note\n";

        $result = ImportFormat::parseOnePassword($csv);
        $item = $result['items'][0];

        $this->assertSame('Gmail', $item['label']);
        $this->assertSame('me@x.example', $item['login']);
        $this->assertSame('pw123', $item['pwd']);
        $this->assertSame('https://gmail.com', $item['url']);
        $this->assertSame('some note', $item['description']);
        $this->assertSame('Email', $item['folder']);
    }

    public function testOnePasswordUsesFirstTagOnlyAsFolder(): void
    {
        $csv = "Title,Url,Username,Password,Tags,Notes\n"
             . "Item,https://x.example,u,p,\"Primary,Secondary\",note\n";

        $result = ImportFormat::parseOnePassword($csv);
        $this->assertSame('Primary', $result['items'][0]['folder']);
    }

    public function testOnePasswordWithoutTagsIsFlat(): void
    {
        $csv = "Title,Url,Username,Password,Notes\n"
             . "Item,https://x.example,u,p,note\n";

        $result = ImportFormat::parseOnePassword($csv);
        $this->assertSame('', $result['items'][0]['folder']);
    }

    public function testOnePasswordColumnReorderingIsHandled(): void
    {
        // Columns in a different order than the canonical export.
        $csv = "Notes,Password,Username,Title,Url\n"
             . "a note,secret,bob,My Account,https://acct.example\n";

        $result = ImportFormat::parseOnePassword($csv);
        $item = $result['items'][0];

        $this->assertSame('My Account', $item['label']);
        $this->assertSame('bob', $item['login']);
        $this->assertSame('secret', $item['pwd']);
        $this->assertSame('https://acct.example', $item['url']);
        $this->assertSame('a note', $item['description']);
    }

    // =========================================================================
    // KeePassXC
    // =========================================================================

    public function testKeepassxcMapsFieldsAndStripsRoot(): void
    {
        $csv = "\"Group\",\"Title\",\"Username\",\"Password\",\"URL\",\"Notes\",\"TOTP\",\"Icon\"\n"
             . "\"Root/Databases\",\"MySQL\",\"admin\",\"dbpw\",\"https://db.example\",\"prod\",\"\",\"0\"\n";

        $result = ImportFormat::parseKeepassxc($csv);
        $item = $result['items'][0];

        $this->assertSame('MySQL', $item['label']);
        $this->assertSame('admin', $item['login']);
        $this->assertSame('dbpw', $item['pwd']);
        $this->assertSame('https://db.example', $item['url']);
        $this->assertSame('prod', $item['description']);
        $this->assertSame('Databases', $item['folder']);
    }

    public function testKeepassxcPasswordEndingInBackslash(): void
    {
        $csv = "\"Group\",\"Title\",\"Username\",\"Password\",\"URL\",\"Notes\"\n"
             . "\"Root\",\"NAS\",\"admin\",\"Xk9#q2\\\",\"https://nas.local\",\"share at \\\\nas\\backup\"\n";

        $item = ImportFormat::parseKeepassxc($csv)['items'][0];

        $this->assertSame('Xk9#q2\\', $item['pwd']);
        $this->assertSame('https://nas.local', $item['url']);
        $this->assertSame('share at \\\\nas\\backup', $item['description']);
    }

    public function testKeepassxcBareRootBecomesEmptyFolder(): void
    {
        $csv = "\"Group\",\"Title\",\"Username\",\"Password\",\"URL\",\"Notes\"\n"
             . "\"Root\",\"Top item\",\"u\",\"p\",\"\",\"\"\n";

        $result = ImportFormat::parseKeepassxc($csv);
        $this->assertSame('', $result['items'][0]['folder']);
    }

    public function testKeepassxcDeepGroupPathPreserved(): void
    {
        $csv = "\"Group\",\"Title\",\"Username\",\"Password\",\"URL\",\"Notes\"\n"
             . "\"Root/A/B/C\",\"Deep\",\"u\",\"p\",\"\",\"\"\n";

        $result = ImportFormat::parseKeepassxc($csv);
        $this->assertSame('A/B/C', $result['items'][0]['folder']);
    }

    // =========================================================================
    // Cross-cutting
    // =========================================================================

    public function testRowsWithoutLabelAreDropped(): void
    {
        $csv = "Title,Url,Username,Password,Notes\n"
             . "Has label,https://x.example,u,p,n\n"
             . ",https://y.example,u2,p2,n2\n";

        $result = ImportFormat::parseOnePassword($csv);
        $this->assertCount(1, $result['items']);
        $this->assertSame('Has label', $result['items'][0]['label']);
    }

    public function testPasswordSurroundingSpacesAreKept(): void
    {
        $csv = "\"Group\",\"Title\",\"Username\",\"Password\",\"URL\",\"Notes\"\n"
             . "\"Root\",\" Spaced \",\" admin \",\"  pass word  \",\" https://x.example \",\"n\"\n";

        $item = ImportFormat::parseKeepassxc($csv)['items'][0];

        $this->assertSame('  pass word  ', $item['pwd']);
        $this->assertSame('Spaced', $item['label']);
        $this->assertSame('admin', $item['login']);
        $this->assertSame('https://x.example', $item['url']);
    }

    public function testPasswordMadeOfSpacesIsKept(): void
    {
        $csv = "Title,Url,Username,Password,Notes\n"
             . "Blank,https://x.example,u,\"   \",n\n";

        $item = ImportFormat::parseOnePassword($csv)['items'][0];

        $this->assertSame('   ', $item['pwd']);
    }

    public function testBlankCandidateDoesNotHideTheNextOne(): void
    {
        $csv = "Title,Name,Url,Username,Password,Notes\n"
             . "\"  \",Real name,https://x.example,u,p,n\n";

        $item = ImportFormat::parseOnePassword($csv)['items'][0];

        $this->assertSame('Real name', $item['label']);
    }

    public function testCsvBomIsStripped(): void
    {
        $bom = "\xEF\xBB\xBF";
        $csv = $bom . "Title,Url,Username,Password,Notes\n"
             . "Item,https://x.example,u,p,n\n";

        $result = ImportFormat::parseOnePassword($csv);
        $this->assertCount(1, $result['items']);
        // Without BOM stripping the first header key would be "\xEF\xBB\xBFtitle"
        // and the title would not be picked up.
        $this->assertSame('Item', $result['items'][0]['label']);
    }

    public function testEmptyContentReturnsNoItems(): void
    {
        $result = ImportFormat::parseLastpass('');
        // No header → invalid structure.
        $this->assertTrue($result['error']);
        $this->assertSame('import_error_invalid_structure', $result['message']);
    }

    public function testHeaderOnlyReturnsEmptyItemList(): void
    {
        $result = ImportFormat::parseOnePassword("Title,Url,Username,Password,Notes\n");
        $this->assertFalse($result['error']);
        $this->assertSame([], $result['items']);
    }

    // =========================================================================
    // TeamPass generic CSV (issue #5470)
    // =========================================================================

    public function testGenericCsvDocumentedCommentsColumnFillsDescription(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(
            ['label', 'login', 'password', 'url', 'comments', 'folder']
        );
        $item = ImportFormat::mapTeampassCsvRow(
            $header,
            ['Test item', 'testlogin', 'Secret123!', 'http://example.com', 'This must land in the description', 'Test']
        );

        $this->assertSame([
            'label'       => 'Test item',
            'login'       => 'testlogin',
            'pwd'         => 'Secret123!',
            'url'         => 'http://example.com',
            'description' => 'This must land in the description',
            'folder'      => 'Test',
            'email'       => '',
        ], $item);
    }

    public function testGenericCsvEmailColumnIsImported(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(
            ['label', 'login', 'password', 'url', 'comments', 'folder', 'Email']
        );
        $item = ImportFormat::mapTeampassCsvRow(
            $header,
            ['Item', 'u', 'p', 'https://x.example', 'Notes', 'F', ' a@x.example ']
        );

        $this->assertSame('a@x.example', $item['email']);
    }

    public function testGenericCsvExportNonePlaceholderIsEmptyEmail(): void
    {
        $this->assertSame('', ImportFormat::normaliseItemEmail('none'));
        $this->assertSame('', ImportFormat::normaliseItemEmail(' NONE '));
        $this->assertSame('', ImportFormat::normaliseItemEmail(''));
        $this->assertSame('none@x.example', ImportFormat::normaliseItemEmail('none@x.example'));
    }

    public function testGenericCsvDescriptionColumnStillAccepted(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(['label', 'login', 'password', 'url', 'description']);
        $item = ImportFormat::mapTeampassCsvRow($header, ['Item', 'u', 'p', 'https://x.example', 'Notes']);

        $this->assertSame('Notes', $item['description']);
        $this->assertSame('', $item['folder']);
    }

    public function testGenericCsvTeampassExportHeaderIsImported(): void
    {
        // Header written by export.queries.php (export_to_csv_format)
        $header = ImportFormat::normaliseTeampassCsvHeader([
            'id', 'label', 'description', 'pw', 'login', 'restricted_to', 'perso',
            'url', 'email', 'kb', 'tag', 'folder', 'totp',
        ]);
        $item = ImportFormat::mapTeampassCsvRow($header, [
            '12', 'Item', 'Notes', 'Secret', 'u', '', 'False',
            'https://x.example', 'a@x.example', '', '', 'Folder/Sub', '',
        ]);

        $this->assertSame('Secret', $item['pwd']);
        $this->assertSame('Notes', $item['description']);
        $this->assertSame('Folder/Sub', $item['folder']);
        $this->assertSame('u', $item['login']);
        $this->assertSame('a@x.example', $item['email']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function csvCellProvider(): iterable
    {
        foreach (['=HYPERLINK("https://x.example","x")', '+1', '-1', '@SUM(A1)', "\t=1", "\r=1", '  =1', "\u{FF1D}1", "\u{FF0B}1", "\u{FF0D}1", "\u{FF20}1", "'=1", "''=1"] as $value) {
            yield json_encode($value) ?: $value => [$value, true];
        }
        foreach (['', "'", "'quoted'", 'a=1', 'user@x.example', "\u{E9}t\u{E9}", "\xEF\xBC\x81", "\xE9="] as $value) {
            yield 'kept ' . bin2hex($value) => [$value, false];
        }
    }

    /**
     * @dataProvider csvCellProvider
     */
    public function testExportedCellIsProtectedAndReadBackUnchanged(string $value, bool $isProtected): void
    {
        $cell = ImportFormat::protectCsvCell($value);

        $this->assertSame($isProtected ? "'" . $value : $value, $cell);
        $this->assertSame($value, ImportFormat::restoreCsvCell($cell));
    }

    /** The row goes through the writer of export.queries.php, then through the import. */
    public function testTeampassExportKeepsEveryValueWhenImportedBack(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/export.queries.php'));
        $this->assertSame(1, preg_match('/^function array2csv\(.*?^}$/ms', $source, $match));
        eval('namespace ExportCsvRuntime; use ' . ImportFormat::class . '; ' . $match[0]);

        $columns = ['id', 'label', 'description', 'pw', 'login', 'restricted_to', 'perso', 'url', 'email', 'kb', 'tag', 'folder', 'totp'];
        $values = [12, '=HYPERLINK("https://x.example","x")', "- one\n- two", "'=p\"w ", '@admin', null, 'False', '', '', '', '', '+Folder/Sub', ''];
        $csv = \ExportCsvRuntime\array2csv($values);
        $this->assertStringContainsString("\"'=HYPERLINK(", $csv);

        $item = ImportFormat::mapTeampassCsvRow($columns, str_getcsv($csv, ',', '"', ''));
        $this->assertSame($values[1], $item['label']);
        $this->assertSame($values[2], $item['description']);
        $this->assertSame($values[3], $item['pwd']);
        $this->assertSame($values[4], $item['login']);
        $this->assertSame($values[11], $item['folder']);
    }

    /** A file from somewhere else may hold a password that really starts with a quote. */
    public function testQuoteOfAFileWrittenByHandIsKept(): void
    {
        $item = ImportFormat::mapTeampassCsvRow(['label', 'password'], ['Item', "'=secret"]);

        $this->assertSame("'=secret", $item['pwd']);
    }

    public function testGenericCsvHeaderIsCaseInsensitiveAndBomStripped(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(
            ["\xEF\xBB\xBFLabel", ' Login ', 'Password', 'URL', 'Comments', 'Folder']
        );

        $this->assertSame(['label', 'login', 'password', 'url', 'comments', 'folder'], $header);
        $this->assertTrue(ImportFormat::teampassCsvHeaderIsValid($header));
    }

    public function testGenericCsvQuotedHeaderIsReadWithAndWithoutBom(): void
    {
        // Issue #5504: PowerShell 5.1 writes a BOM followed by a quoted header
        foreach (["\xEF\xBB\xBF", ''] as $bom) {
            $path = (string) tempnam(sys_get_temp_dir(), 'tpcsv');
            file_put_contents($path, $bom . "\"label\",\"login\",\"pw\"\r\n\"Item\",\"u\",\"p\"\r\n");
            $header = ImportFormat::readTeampassCsvHeader($path);
            unlink($path);

            $this->assertSame(['label', 'login', 'pw'], $header);
        }
    }

    public function testGenericCsvEmptyFileHasNoHeader(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'tpcsv');
        $header = ImportFormat::readTeampassCsvHeader($path);
        unlink($path);

        $this->assertFalse($header);
    }

    public function testGenericCsvHeaderWithoutLabelIsInvalid(): void
    {
        $this->assertFalse(ImportFormat::teampassCsvHeaderIsValid(
            ImportFormat::normaliseTeampassCsvHeader(['name', 'login', 'password', 'url', 'comments'])
        ));
        // Blank first line, as fgetcsv() returns it
        $this->assertFalse(ImportFormat::teampassCsvHeaderIsValid(
            ImportFormat::normaliseTeampassCsvHeader([null])
        ));
    }

    public function testGenericCsvShortAndLongRowsArePaddedOrCut(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(['label', 'login', 'password', 'url', 'comments', 'folder']);

        $short = ImportFormat::mapTeampassCsvRow($header, ['Item', 'u']);
        $this->assertSame('Item', $short['label']);
        $this->assertSame('', $short['pwd']);
        $this->assertSame('', $short['folder']);

        $long = ImportFormat::mapTeampassCsvRow($header, ['Item', 'u', 'p', 'url', 'c', 'F', 'extra']);
        $this->assertSame('F', $long['folder']);
    }

    public function testGenericCsvPasswordIsKeptVerbatim(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(['label', 'login', 'password', 'url', 'comments']);
        $item = ImportFormat::mapTeampassCsvRow($header, [' Item ', ' u ', '  p w  ', ' url ', ' c ']);

        $this->assertSame('  p w  ', $item['pwd']);
        $this->assertSame('Item', $item['label']);
        $this->assertSame('u', $item['login']);
        $this->assertSame('url', $item['url']);
        $this->assertSame('c', $item['description']);
    }

    public function testGenericCsvBlankCommentsFallsBackToDescription(): void
    {
        $header = ImportFormat::normaliseTeampassCsvHeader(['label', 'comments', 'description']);
        $item = ImportFormat::mapTeampassCsvRow($header, ['Item', '', 'From description']);

        $this->assertSame('From description', $item['description']);
    }

    // =========================================================================
    // Dual-location copies
    // =========================================================================

    public function testImportFormatCopiesAreByteIdentical(): void
    {
        $root = dirname(__DIR__, 2);
        $vendor = $root . '/app/vendor/teampassclasses/importformat/src/ImportFormat.php';
        $includes = $root . '/app/includes/libraries/teampassclasses/importformat/src/ImportFormat.php';

        $this->assertFileExists($vendor);
        $this->assertFileExists($includes);
        $this->assertSame(
            hash_file('sha256', $vendor),
            hash_file('sha256', $includes),
            'The two ImportFormat.php copies have diverged — edit both identically (see CLAUDE.md). '
            . 'Only the vendor copy is autoloaded.'
        );
    }
}
