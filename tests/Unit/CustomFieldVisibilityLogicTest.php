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

require_once __DIR__ . '/../../app/sources/custom_field_visibility_logic.php';

/** Custom fields limited to roles stay closed on every path, not only on the item card. */
class CustomFieldVisibilityLogicTest extends TestCase
{
    private const FIELDS = [
        ['id' => 2, 'title' => 'Recovery code', 'visible' => false],
        ['id' => 3, 'title' => 'Recovery', 'visible' => true],
        ['id' => 4, 'title' => 'Site', 'visible' => true],
        ['id' => 5, 'title' => 'Site', 'visible' => false],
    ];

    /** Roles of the user are ';'-joined, roles of the field are ','-joined. */
    public function testVisibilityFollowsTheRoles(): void
    {
        self::assertTrue(customFieldIsVisibleToRoles('all', ''));
        self::assertTrue(customFieldIsVisibleToRoles('3,7', '2;7'));
        self::assertFalse(customFieldIsVisibleToRoles('3,7', '2;37'));
        self::assertFalse(customFieldIsVisibleToRoles('', ''));
        self::assertFalse(customFieldIsVisibleToRoles('3', ''));
    }

    #[DataProvider('historyEntries')]
    public function testHistoryEntryFollowsTheFieldVisibility(bool $expected, string $reason): void
    {
        self::assertSame($expected, customFieldHistoryEntryIsVisible($reason, self::FIELDS));
    }

    /** @return array<string, array{bool, string}> */
    public static function historyEntries(): array
    {
        return [
            'another kind of entry' => [true, 'at_label : Old => New'],
            'visible field' => [true, 'at_field : Recovery => old value'],
            'visible field, no previous value' => [true, 'at_field : Recovery =>'],
            'hidden field, modification' => [false, 'at_field : Recovery code => old value'],
            'hidden field, creation' => [false, 'at_field : Recovery code : value'],
            'hidden field, multi-line value' => [false, "at_field : Recovery code => line 1\nline 2"],
            'title shared with a hidden field' => [false, 'at_field : Site => old value'],
            'title of no current field' => [false, 'at_field : Renamed => old value'],
        ];
    }

    /** A user who sees every field keeps the entries of the renamed or deleted ones. */
    public function testNothingIsHiddenFromAUserWhoSeesEveryField(): void
    {
        self::assertTrue(customFieldHistoryEntryIsVisible(
            'at_field : Renamed => old value',
            [['id' => 3, 'title' => 'Recovery', 'visible' => true]]
        ));
        self::assertTrue(customFieldHistoryEntryIsVisible('at_field : Renamed => old value', []));
    }

    /** Every path that reads or writes the fields applies the decision. */
    public function testEveryPathAppliesTheVisibility(): void
    {
        $items = $this->source('sources/items.queries.php');
        self::assertSame(2, substr_count($items, 'customFieldsVisibleIds((string) $session->get(\'user-roles\'))'));
        self::assertSame(2, substr_count($items, 'in_array((int) $field[\'id\'], $visibleFieldIds, true) === false'));
        self::assertStringContainsString('customFieldHistoryEntryIsVisible((string) $record[\'raison\']', $items);

        $find = $this->source('sources/find.queries.php');
        self::assertSame(2, substr_count($find, '{$customFieldsJoin}'));
        self::assertStringNotContainsString('AS ci ON (ci.item_id = c.id)', $find);

        self::assertStringContainsString(
            "customFieldsVisibleIds(implode(';', getUserRoles(\$userId)))",
            $this->source('api/Model/ItemModel.php')
        );
    }

    private function source(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../../app/' . $file);
    }
}
