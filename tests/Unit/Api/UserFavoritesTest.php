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

require_once __DIR__ . '/../../../app/api/Model/UserFavoritesModel.php';

final class UserFavoritesTest extends TestCase
{
    /** Preserve old representations unless the option is explicitly requested once. */
    public function testProjectionOption(): void
    {
        self::assertFalse(UserFavoritesModel::requested('label=include_favorite'));
        self::assertTrue(UserFavoritesModel::requested('folders=2&include_favorite=1'));
        foreach (['include_favorite', 'include_favorite=0', 'include_favorite[]=1',
            'include_favorite=1&%69nclude_favorite=1'] as $query) {
            try {
                UserFavoritesModel::requested($query);
                self::fail('Ambiguous option accepted');
            } catch (AccessScopeRefusal $e) {
                self::assertSame(400, $e->getCode());
            }
        }
    }

    /** A personal preference requires reading, never editing, the vault. */
    public function testEligibility(): void
    {
        $reader = ['is_admin' => 0, 'is_read_only' => 1, 'allowed_to_read' => 1];
        $on = ['enable_favourites' => '1'];
        self::assertTrue(UserFavoritesModel::allowed($reader, $on));
        self::assertFalse(UserFavoritesModel::allowed($reader, []));
        self::assertFalse(UserFavoritesModel::allowed(['is_admin' => 1] + $reader, $on));
        self::assertFalse(UserFavoritesModel::allowed(['allowed_to_read' => 0] + $reader, $on));
    }

    /** The documented defaults and bounds are shared with browsing. */
    public function testQueryDefaults(): void
    {
        self::assertSame(['limit' => 50, 'offset' => 0], UserFavoritesModel::parseQuery('', true));
        self::assertSame(['limit' => 500, 'offset' => 4], UserFavoritesModel::parseQuery('limit=500&offset=4&&_=3', true));
        self::assertSame(['id' => 42], UserFavoritesModel::parseQuery('id=42&', false));
    }

    /** Ambiguous identifiers and out-of-range values are always refused. */
    public static function invalidQueries(): iterable
    {
        foreach (['id=3', 'user_id=1', 'limit=0', 'limit=501', 'offset=-1', 'offset=00', 'limit=2&limit=1'] as $query) {
            yield [$query, true];
        }
        foreach (['', 'id=42&user_id=2', 'id=0', 'id=-1', 'id=+1', 'id=01', 'id=2.0', 'id=2147483648',
            'id=1&%69d=2', 'id[]=2', 'id=2&offset=1', 'id=%ZZ', 'id=1%00'] as $query) {
            yield [$query, false];
        }
    }

    /** A malformed request cannot silently select a different item. */
    #[DataProvider('invalidQueries')]
    public function testInvalidQueries(string $query, bool $listing): void
    {
        $this->expectException(AccessScopeRefusal::class);
        $this->expectExceptionCode(400);
        UserFavoritesModel::parseQuery($query, $listing);
    }

    /** Bookmark metadata has a closed schema and no dependency on secret readers. */
    public function testMetadataContract(): void
    {
        $api = __DIR__ . '/../../../app/api/';
        $spec = json_decode(file_get_contents($api . 'openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $entry = $spec['components']['schemas']['FavoriteEntry'];
        self::assertFalse($entry['additionalProperties']);
        self::assertSame(['id', 'folder_id', 'label', 'revision', 'added_at'], $entry['required']);
        self::assertSame($entry['required'], array_keys($entry['properties']));
        self::assertSame(['get', 'put', 'delete'], array_keys($spec['paths']['/user/favorites']));
        $source = file_get_contents($api . 'Model/UserFavoritesModel.php');
        foreach (['getItems(', 'get_user_keys(', 'getUserPrivateKey(', 'items_otp', 'getItemCustomFields(',
            'decryptUserObjectKeyWithMigration(', 'logItems(', 'items_edition', 'items_revisions'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source);
        }
    }
}
