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

require_once __DIR__ . '/../../../app/api/Model/ItemSummaryModel.php';

final class ItemSummaryTest extends TestCase
{
    /** Support both folder syntaxes and decode the URL exactly once. */
    public function testValidFilters(): void
    {
        self::assertSame(['folders' => [12, 4], 'label' => '', 'limit' => 50, 'offset' => 0],
            ItemSummaryModel::parseQuery('folders=12,4,12'));
        self::assertSame(['folders' => [12, 4], 'label' => 'R&D %_+&amp;', 'limit' => 500, 'offset' => 20],
            ItemSummaryModel::parseQuery('folders=%5B12,%204%5D&label=R%26D+%25_%2B%26amp%3B&limit=500&offset=20'));
        self::assertSame(['folders' => [], 'label' => '0', 'limit' => 1, 'offset' => 0],
            ItemSummaryModel::parseQuery('label=0&limit=1&offset=0'));
        self::assertSame(ItemSummaryModel::parseQuery('label=x&folders=12'),
            ItemSummaryModel::parseQuery('&&_=123&label=x&&folders=12&debug&_=456&'));
    }

    /** Keep spaces literal unless the caller explicitly requests all terms. */
    public function testLabelTerms(): void
    {
        $label = " DÉMO  orbi\u{00A0}0 + " . str_repeat('é', 100) . ' ';
        $query = 'label=' . rawurlencode($label);
        $literal = ItemSummaryModel::parseQuery($query);
        self::assertSame($label, $literal['label']);
        self::assertArrayNotHasKey('terms', $literal);
        self::assertSame(['DÉMO', 'orbi', '0', '+', str_repeat('é', 100)],
            ItemSummaryModel::parseQuery($query . '&label_mode=all')['terms']);
        self::assertSame(['0'], ItemSummaryModel::parseQuery('label_mode=all&label=0')['terms']);
    }

    /** A cache buster alone cannot authorize an unfiltered listing. */
    public function testMissingFilterMessage(): void
    {
        foreach (['', '&', '_=123&limit=50&'] as $query) {
            try {
                ItemSummaryModel::parseQuery($query);
                self::fail('A filter is required');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Provide folders or a label.', $exception->getMessage());
            }
        }
    }

    /** A malformed filter must never silently select more data. */
    public static function invalidQueries(): iterable
    {
        foreach ([
            '', 'limit=3', 'label=', 'label=++', 'label=%C2%A0', 'label=%FF', 'label=%00x', 'label=%GG',
            'folders=', 'folders=[]', 'folders=[1,]', 'folders=1,,2', 'folders=1,2.5', 'folders=1,-2',
            'folders=0', 'folders=1e2', 'folders=1,2]', 'folders[]=1', 'folders=1&label=',
            'folders=01', 'label=x&limit=050', 'label=x&offset=00', 'label=x&offset=%2B1',
            'folders=1&folders=2', 'label=x&%6Cabel=y', 'label[]=x', 'label=x&folders%5B%5D=2',
            'folders=1&label', 'label=x&limit=1&limit=2', 'label=x&offset=1&_=1&offset=2',
            'label=x&folders=[bad]', 'label=x&limit=0', 'folders=1&limit=501', 'label=x&limit=',
            'label=x&offset=-1', 'label=x&offset=1.0', 'label=x&offset=' . PHP_INT_MAX . '0',
            'label=x&folders=' . PHP_INT_MAX . '0',
            'folders=1&label_mode=all', 'label=x&label_mode=', 'label=x&label_mode=any',
            'label=x&label_mode=all&label%5Fmode=all', 'label=x&label_mode%5B%5D=all',
            'label_mode=all&label=a+b+c+d+e+f', 'label_mode=all&label=' . rawurlencode(str_repeat('é', 101)),
            'label_mode=all&label=x+%CC%81',
        ] as $query) {
            yield $query => [$query];
        }
    }

    /** Reject invalid and ambiguous query strings at the boundary. */
    #[DataProvider('invalidQueries')]
    public function testInvalidFilters(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        ItemSummaryModel::parseQuery($query);
    }

    /** Keep the JSON whitelist, types and documented response in sync. */
    public function testClosedSummarySchema(): void
    {
        $stored = [
            'id' => '42', 'id_tree' => '12', 'label' => 'R&amp;D &lt;QA&gt; &amp;amp;', 'revision' => '0',
            'pw' => 'opaque', 'secret' => 'opaque', '_search_key' => 'internal',
            'login' => 'o&#039;brien', 'url' => 'https://example.test/?a=1&amp;b=2', 'has_otp' => '1',
            'favicon_url' => 'https://example.test/i.png?a=1&amp;b=2', 'fa_icon' => 'fa-solid fa-key',
            'tags' => 'r&amp;d, &lt;x&gt;',
        ];
        $shared = ['id' => 42, 'folder_id' => 12, 'label' => 'R&D <QA> &amp;', 'revision' => 0];
        self::assertSame($shared, ItemSummaryModel::serialize($stored), 'The catalogue entry must not change');
        $row = ItemSummaryModel::serializeListEntry($stored);
        self::assertSame($shared + ['login' => "o'brien", 'url' => 'https://example.test/?a=1&b=2', 'has_otp' => 1,
            'favicon_url' => 'https://example.test/i.png?a=1&b=2', 'fa_icon' => 'fa-solid fa-key', 'tags' => 'r&d, <x>'], $row);
        $empty = ItemSummaryModel::serializeListEntry(['login' => null, 'url' => null, 'has_otp' => '0',
            'favicon_url' => null, 'fa_icon' => null, 'tags' => null] + $stored);
        self::assertSame(['', '', 0, '', '', ''],
            [$empty['login'], $empty['url'], $empty['has_otp'], $empty['favicon_url'], $empty['fa_icon'], $empty['tags']]);
        $spec = json_decode(file_get_contents(__DIR__ . '/../../../app/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $response = $spec['paths']['/item/summaries']['get']['responses']['200'];
        self::assertSame(['#/components/schemas/ItemListEntry', '#/components/schemas/ItemListEntryWithFavorite'],
            array_column($response['content']['application/json']['schema']['items']['oneOf'], '$ref'));
        self::assertSame('no-store', $response['headers']['Cache-Control']['schema']['const']);
        $schema = $spec['components']['schemas']['ItemListEntry'];
        $extended = $spec['components']['schemas']['ItemListEntryWithFavorite'];
        self::assertFalse($extended['additionalProperties']);
        self::assertSame([...$schema['required'], 'is_favorite'], $extended['required']);
        self::assertSame($schema['properties'] + ['is_favorite' => ['type' => 'boolean']], $extended['properties']);
        self::assertFalse($schema['additionalProperties']);
        self::assertEqualsCanonicalizing(array_keys($row), $schema['required']);
        self::assertEqualsCanonicalizing(array_keys($row), array_keys($schema['properties']));
        foreach ($row as $name => $value) {
            self::assertSame(gettype($value), $schema['properties'][$name]['type']);
        }
    }
}
