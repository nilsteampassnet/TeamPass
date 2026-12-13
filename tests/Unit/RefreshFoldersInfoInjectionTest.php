<?php

declare(strict_types=1);

use Elegant\Sanitizer\Sanitizer;
use PHPUnit\Framework\TestCase;
use voku\helper\AntiXSS;

require_once __DIR__ . '/../../app/sources/item_access_logic.php';

/**
 * Guards for refresh_folders_other_info (GHSA-6cjc-vq4r-59x9).
 *
 * The handler joined the folder ids sent by the client into a literal placeholder, so
 * any signed-in user could read the whole database with a UNION. It also never checked
 * the ids against the user's folders, which disclosed the titles of any subfolder.
 */
class RefreshFoldersInfoInjectionTest extends TestCase
{
    /** The reported payload survives the request filters, then is dropped. */
    public function testReportedPayloadIsDropped(): void
    {
        $raw = '[%221) UNION SELECT 999,CONCAT(CHAR(34),HEX(DATABASE()),CHAR(34)) -- document.cookie%22]';
        // Same chain as items.queries.php and dataSanitizer()
        $sanitizer = new Sanitizer(
            ['data' => filter_var($raw, FILTER_SANITIZE_SPECIAL_CHARS)],
            ['data' => 'trim|escape']
        );
        $decoded = json_decode((new AntiXSS())->xss_clean($sanitizer->sanitize())['data'], true);

        self::assertIsArray($decoded, 'The payload must still reach the handler, or this test proves nothing.');
        self::assertStringContainsString('UNION SELECT', $decoded[0]);
        self::assertSame([], itemAccessFilterFolderIds($decoded, [1, 999]));
    }

    /** Ids outside the scope are removed, the others keep the request order. */
    public function testOnlyFoldersInScopeAreKept(): void
    {
        self::assertSame([12, 11], itemAccessFilterFolderIds([12, 99, '11', 12], [11, 12, 13]));
        self::assertSame([], itemAccessFilterFolderIds([11], []));
    }

    /** Malformed lists never reach the query. */
    public function testMalformedValuesAreDropped(): void
    {
        self::assertSame([], itemAccessFilterFolderIds(null, [1]));
        self::assertSame([], itemAccessFilterFolderIds('1', [1]));
        self::assertSame([], itemAccessFilterFolderIds([null, [1], '1) OR 1=1', true, ''], [1]));
    }

    /** The handler filters the requested ids and the subfolders, and binds integers. */
    public function testHandlerFiltersBothListsAndBindsIntegers(): void
    {
        $content = file_get_contents(__DIR__ . '/../../app/sources/items.queries.php');
        self::assertIsString($content);
        $start = strpos($content, "case 'refresh_folders_other_info':");
        self::assertNotFalse($start);
        $end = strpos($content, "\n    case '", $start + 1);
        self::assertNotFalse($end);
        $case = substr($content, $start, $end - $start);

        self::assertStringNotContainsString('%l)', $case, 'No literal placeholder may receive the ids.');
        self::assertStringContainsString("itemAccessFilterFolderIds(json_decode(\$inputData['data'], true), \$scopeFolderIds)", $case);
        self::assertMatchesRegularExpression(
            '/\$ids = itemAccessFilterFolderIds\(\s*\$tree->getDescendants\(/',
            $case,
            'Subfolder titles must be limited to the folders in scope.'
        );
        self::assertSame(2, substr_count($case, 'WHERE id IN %li'));
    }
}
