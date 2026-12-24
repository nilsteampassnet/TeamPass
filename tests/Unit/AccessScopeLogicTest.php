<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/access_scope_logic.php';
require_once __DIR__ . '/../../app/sources/stored_text_search.php';

final class AccessScopeLogicTest extends TestCase
{
    /** A comparison tag can be sent independently of the projection. */
    public function testStateOptions(): void
    {
        $tag = str_repeat('a', 64);
        self::assertSame(['folders' => false, 'previous' => null], accessScopeQuery(''));
        self::assertSame(['folders' => true, 'previous' => $tag], accessScopeQuery('previous=' . $tag . '&include=folders'));
        $this->expectException(InvalidArgumentException::class);
        accessScopeQuery('previous=' . $tag . '&%70revious=' . $tag);
    }

    /** Tags use distinct account keys and purpose labels. */
    public function testTagSeparation(): void
    {
        $value = [[1, 'W'], [2, 'R']];
        $tag = accessScopeTag('a', 'folders', $value);
        self::assertSame($tag, accessScopeTag('a', 'folders', $value));
        self::assertNotSame($tag, accessScopeTag('b', 'folders', $value));
        self::assertNotSame($tag, accessScopeTag('a', 'permissions', $value));
        self::assertNotSame($tag, accessScopeTag('a', 'folders', array_reverse($value)));
    }

    /** A pending page can change membership without replacing the last completed tag. */
    public function testMembershipAcrossPages(): void
    {
        $next = ['nonce' => 'catalogue', 'membership' => 'initial'];
        $state = ['state_tag' => 'same'];
        $first = accessScopeCompletion($next, $state, 'key');
        $entries = [['id' => 7]];
        self::assertSame([], accessScopeReferences($next, $entries, [['id' => 7]], [], 'key'));
        self::assertSame($first['access_scope'], $next['access_scope']);
        $added = accessScopeCompletion($next, $state, 'key');
        self::assertTrue($added['scope_changed']);
        $ref = $entries[0]['ref'];
        accessScopeReferences($next, $entries, [['id' => 7, 'prior' => 'old']], [], 'key');
        self::assertSame($ref, $entries[0]['ref']);
        self::assertFalse(accessScopeCompletion($next, $state, 'key')['scope_changed']);
        $entries = [];
        self::assertSame([['ref' => $ref]], accessScopeReferences($next, $entries, [], [7], 'key'));
        self::assertTrue(accessScopeCompletion($next, $state, 'key')['scope_changed']);
    }

    /** Return plain labels and only links within the authorized projection. */
    public function testProjection(): void
    {
        $rows = [
            ['id' => '5', 'parent_id' => 3, 'deletion_protected' => 0, 'title' => 'R&amp;D &lt;O&#039;Brien&gt; &quot;QA&quot;'],
            ['id' => '6', 'parent_id' => 5, 'deletion_protected' => 1, 'title' => 'A &amp;amp; B'],
        ];
        $folders = accessScopeFolders($rows, [], [5 => 'ND', 6 => 'R'], 'user');
        self::assertSame([null, 5], array_column($folders, 'parent_id'));
        self::assertSame(['R&D <O\'Brien> "QA"', 'A &amp; B'], array_column($folders, 'label'));
        self::assertSame(['ND', 'R'], array_column($folders, 'access_type'));
        self::assertSame([false, true], array_column($folders, 'deletion_protected'));
    }

    /** A visible parent change invalidates the tree even without a rename or grant change. */
    public function testVisibleMoveAndPersonalAccess(): void
    {
        $rows = [
            ['id' => 1, 'parent_id' => 0, 'deletion_protected' => 0, 'title' => '42'],
            ['id' => 2, 'parent_id' => 1, 'deletion_protected' => 0, 'title' => 'A'],
            ['id' => 3, 'parent_id' => 1, 'deletion_protected' => 0, 'title' => 'B'],
        ];
        $project = static fn (array $tree): array => accessScopeFolders($tree, [1, 2, 3], [3 => ''], 'reader');
        $before = $project($rows);
        $rows[2]['parent_id'] = 2;
        $after = $project($rows);
        self::assertSame('reader', $after[0]['label']);
        self::assertSame(['W', 'W', 'W'], array_column($after, 'access_type'));
        self::assertSame(2, $after[2]['parent_id']);
        self::assertNotSame(accessScopeTag('key', 'folders', $before), accessScopeTag('key', 'folders', $after));
    }
}
