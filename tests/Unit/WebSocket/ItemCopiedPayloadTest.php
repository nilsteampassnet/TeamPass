<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The copy event reaches every reader of the destination folder, who may have no
 * access to the source item: its id must not be part of the payload.
 */
class ItemCopiedPayloadTest extends TestCase
{
    public function testCopyEventOnlyIdentifiesTheNewItem(): void
    {
        $source = file_get_contents(__DIR__ . '/../../../app/sources/items.queries.php');
        self::assertIsString($source);

        self::assertSame(1, preg_match_all(
            "/emitWebSocketEvent\(\s*'item_copied',(.*?)\n\s*\);/s",
            $source,
            $matches
        ));
        $payload = $matches[1][0];

        self::assertStringContainsString("'new_item_id' => intval(\$newItemId)", $payload);
        self::assertStringContainsString("'folder_id' => (int) \$post_dest_id", $payload);
        self::assertStringNotContainsString("'item_id'", $payload);
        self::assertStringNotContainsString("\$inputData['itemId']", $payload);
    }
}
