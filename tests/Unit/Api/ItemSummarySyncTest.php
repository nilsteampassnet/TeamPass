<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../app/sources/item_summary_sync_logic.php';

final class ItemSummarySyncTest extends TestCase
{
    /** No new interpretation of historical limits or generation tokens. */
    public function testSelectsModeBeforeLegacyParsing(): void
    {
        self::assertNull(itemSummarySyncQuery('since=23&limit=-4&generation=old'));
        self::assertNull(itemSummarySyncQuery('since=0&limit=1&limit=2'));
        self::assertNull(itemSummarySyncQuery('since=5&cursor=ignored'));
        self::assertSame(['cursor' => null, 'limit' => 200], itemSummarySyncQuery('_=1&&%6dode=summary&'));
        $cursor = 'sc1_' . str_repeat('a', 64);
        self::assertSame(['cursor' => $cursor, 'limit' => 1000],
            itemSummarySyncQuery('cursor=' . $cursor . '&mode=summary&limit=1000'));
    }

    /** Ambiguous options must never select a full item response. */
    public static function invalidOptions(): iterable
    {
        foreach (['mode', 'mode=', 'mode=Summary', 'mode=detail&since=1', 'mode[]=summary',
            'mode=summary&mode=summary', 'mode=summary&%6dode=other', 'mode=summary&since=0',
            'mode=summary&limit=1&limit=1', 'mode=summary&cursor=1', 'mode=summary&offset=0',
            'mode=summary&cursor[]=x', 'mode=summary&generation=bad', 'mode=summary&label=test',
            'mode=scope&since=0', 'mode=scope&generation=bad', 'mode=scope&cursor=sc1_' . str_repeat('b', 64),
            'mode=scope&unknown=true', 'since=1&cursor=ac1_' . str_repeat('a', 64),
            'since=1&cursor=ac1_' . str_repeat('a', 64) . '&cursor=ignored',
            'since=1&cursor=ignored&%63ursor=ac1_' . str_repeat('a', 64),
            'mode=summary&cursor=ac1_' . str_repeat('a', 64)] as $query) {
            yield [$query];
        }
        foreach (['', '-1', '+2', '00', '01', '0', '1001', '1%20', '1.2', '1e3', '9999999999999999999999'] as $limit) {
            yield ['mode=summary&limit=' . $limit];
        }
    }

    /** Reject malformed or mixed protocol requests. */
    #[DataProvider('invalidOptions')]
    public function testRejectsAmbiguousOptions(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        itemSummarySyncQuery($query);
    }

    /** Exercise both inclusive boundaries and a rollback without exposing a global sequence. */
    public function testCatalogueWindow(): void
    {
        $state = ['generation' => '', 'touched_at' => 10];
        $bounds = ['min' => 20, 'max' => 25];
        self::assertFalse(itemSummarySyncExpired(0, ['min' => null, 'max' => 0], '', $state, null));
        self::assertFalse(itemSummarySyncExpired(19, $bounds, '', $state, 10));
        self::assertTrue(itemSummarySyncExpired(18, $bounds, '', $state, 10));
        self::assertTrue(itemSummarySyncExpired(26, $bounds, '', $state, null));
        self::assertTrue(itemSummarySyncExpired(25, $bounds, 'new', $state, null));
        self::assertTrue(itemSummarySyncExpired(25, $bounds, '', $state, 11));
    }

    /** Supplement runtime audit checks with a guard against introducing secret readers. */
    public function testCatalogueCannotHydrateItems(): void
    {
        $model = file_get_contents(__DIR__ . '/../../../app/api/Model/ItemSummarySyncModel.php');
        foreach (['get_user_keys(', 'getUserPrivateKey(', 'getItems(', 'getItemCustomFields(', 'doDataDecryption(',
            'decryptUserObjectKeyWithMigration(', 'cryption(', 'logItems(', 'items_otp', 'sharekeys_fields',
            'encrypted_private_key', 'session_aes_key', 'categories_items'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $model);
        }
    }

    /** Clients discover summary support on the operation, before sending a cursor. */
    public function testClosedOpenApiContract(): void
    {
        $api = json_decode(file_get_contents(__DIR__ . '/../../../app/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $operation = $api['paths']['/item/changes']['get'];
        $parameters = array_column($operation['parameters'], null, 'name');
        self::assertSame(['summary', 'scope'], $parameters['mode']['schema']['enum']);
        self::assertFalse($parameters['since']['required']);
        self::assertSame(ITEM_REVISION_MAX_LIMIT, $parameters['limit']['schema']['maximum']);
        self::assertSame(ITEM_REVISION_DEFAULT_LIMIT, $parameters['limit']['schema']['default']);
        $options = $operation['responses']['200']['content']['application/json']['schema']['oneOf'];
        self::assertSame(['#/components/schemas/ItemChangesResponse', '#/components/schemas/ItemSummarySyncResponse',
            '#/components/schemas/ItemScopeSyncResponse'],
            array_column($options, '$ref'));
        $schemas = $api['components']['schemas'];
        foreach ([
            'ItemSummarySyncEntry' => ['id', 'folder_id', 'label', 'revision', 'revision_changed_at'],
            'ItemSummarySyncRemoval' => ['id'],
            'ItemSummarySyncResponse' => ['mode', 'phase', 'cursor', 'has_more', 'full_sync_required', 'changed', 'removed'],
            'ItemScopeSyncEntry' => ['id', 'folder_id', 'label', 'revision', 'revision_changed_at', 'ref'],
            'ItemScopeSyncRemoval' => ['ref'],
            'ItemScopeSyncResponse' => ['mode', 'phase', 'cursor', 'has_more', 'full_sync_required', 'changed', 'removed', 'state'],
        ] as $type => $fields) {
            self::assertFalse($schemas[$type]['additionalProperties']);
            self::assertSame($fields, array_keys($schemas[$type]['properties']));
            self::assertSame($fields, $schemas[$type]['required']);
        }
    }
}
