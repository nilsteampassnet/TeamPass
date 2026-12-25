<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/folder_list_logic.php';

/** Regression coverage for large folder lists and damaged tree snapshots. */
class FolderListLogicTest extends TestCase
{
    /** Preserve root-to-parent ordering even when names repeat. */
    public function testPathsKeepRootOrderAndDuplicateNames(): void
    {
        $nodes = [
            7 => (object) ['parent_id' => 0, 'title' => 'Servers'],
            8 => (object) ['parent_id' => 7, 'title' => 'Servers'],
            9 => (object) ['parent_id' => 8, 'title' => 'Production'],
        ];
        self::assertSame(['ids' => [7, 8], 'titles' => ['Servers', 'Servers']], folderListAncestorPath($nodes, 9));
        self::assertSame(['ids' => [], 'titles' => []], folderListAncestorPath($nodes, 7));
    }

    /** Bound traversal for incomplete or corrupt snapshots. */
    public function testMissingParentsAndCyclesTerminateWithoutIncludingTheFolderItself(): void
    {
        $nodes = [
            7 => (object) ['parent_id' => 8, 'title' => 'A'],
            8 => (object) ['parent_id' => 7, 'title' => 'B'],
            9 => (object) ['parent_id' => 99, 'title' => 'Orphan'],
        ];
        self::assertSame(['ids' => [8], 'titles' => ['B']], folderListAncestorPath($nodes, 7));
        self::assertSame(['ids' => [], 'titles' => []], folderListAncestorPath($nodes, 9));
    }

    /** Exercise production-sized path resolution without any database connection. */
    public function testThousandsOfPathsNeedNoDatabaseConnection(): void
    {
        $nodes = [1 => (object) ['parent_id' => 0, 'title' => 'Root']];
        for ($id = 2; $id <= 3161; $id++) {
            $nodes[$id] = (object) ['parent_id' => 1, 'title' => 'Folder ' . $id];
        }
        foreach ($nodes as $id => $node) {
            self::assertSame($id === 1 ? [] : [1], folderListAncestorPath($nodes, $id)['ids']);
        }
    }

    /** Prevent parent searches from restoring per-folder SQL reads. */
    public function testParentListsNeverReadOnePathPerFolderFromTheDatabase(): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../../app/pages/folders.php');
        $queries = (string) file_get_contents(__DIR__ . '/../../app/sources/folders.queries.php');
        $search = substr($queries, (int) strpos($queries, "case 'search_folder_parents':"));
        self::assertStringNotContainsString('->getPath(', $page);
        self::assertStringNotContainsString('->getPath(', $search);
    }

    /** Only the admin, manager and root-folder rights open the root (GHSA-c2rh-qwj7-9m7j). */
    public function testRootNeedsAnExplicitRootPrivilege(): void
    {
        self::assertTrue(folderListUserCanUseRoot(1, 0, 0));
        self::assertTrue(folderListUserCanUseRoot(0, 1, 0));
        self::assertTrue(folderListUserCanUseRoot(0, 0, 1));
        self::assertFalse(folderListUserCanUseRoot(0, 0, 0));
    }

    /** Any single grant lets a user manage shared folders, the root privilege is not required (issue #5512). */
    public function testSharedFolderManagementAcceptsEachGrantOnItsOwn(): void
    {
        self::assertTrue(folderListUserCanManageSharedFolders(1, 0, 0, 0, 0, 0));
        self::assertTrue(folderListUserCanManageSharedFolders(0, 1, 0, 0, 0, 0));
        self::assertTrue(folderListUserCanManageSharedFolders(0, 0, 1, 0, 0, 0));
        self::assertTrue(folderListUserCanManageSharedFolders(0, 0, 0, 1, 0, 0));
        self::assertTrue(folderListUserCanManageSharedFolders(0, 0, 0, 0, 1, 0));
        self::assertFalse(folderListUserCanManageSharedFolders(0, 0, 0, 0, 0, 0));
    }

    /** A read-only account manages no shared folder, whatever else it was granted (GHSA-m8rh-x95w-9jhv). */
    public function testReadOnlyAccountsCannotManageSharedFolders(): void
    {
        self::assertFalse(folderListUserCanManageSharedFolders(0, 1, 1, 1, 1, 1));
        self::assertTrue(folderListUserCanManageSharedFolders(1, 0, 0, 0, 0, 1));
    }

    /** The setting that lets users manage subfolders never opens the root by itself. */
    public function testSubfolderSettingDoesNotGrantTheRoot(): void
    {
        self::assertTrue(folderListUserCanManageSharedFolders(0, 0, 0, 0, 1, 0));
        self::assertFalse(folderListUserCanUseRoot(0, 0, 0));
    }

    public function testOnlyAKnownColourIsStored(): void
    {
        self::assertSame('teal', folderColor('teal'));
        self::assertSame('#0a7f3c', folderColor('#0a7f3c'));
        foreach (['', null, 0, true, ['teal'], 'Teal', 'red" onclick="x', '#FF0000', '#f00', "#ff0000\n", '#ff0000;x'] as $value) {
            self::assertSame('', folderColor($value));
        }
        // Same names on both sides, and a palette of Tailwind CSS for each
        $page = (string) file_get_contents(__DIR__ . '/../../frontend/src/items/folders.js');
        preg_match('/FOLDER_COLORS = \[(.+?)\]/s', $page, $list);
        preg_match_all("/'([a-z]+)'/", $list[1], $names);
        self::assertSame(FOLDER_COLORS, $names[1]);
        $sheet = (string) file_get_contents(__DIR__ . '/../../public/dist/items.css');
        foreach (FOLDER_COLORS as $color) {
            self::assertStringContainsString("--color-$color-600:", $sheet);
            self::assertStringContainsString("--color-$color-400:", $sheet);
        }
    }

    /**
     * The classic pages do not send the colour: they must not erase it, nor lose it on the way.
     */
    public function testTheColourFollowsTheFolder(): void
    {
        $source = static fn (string $file): string => (string) file_get_contents(__DIR__ . '/../../' . $file);
        self::assertStringContainsString("if (isset(\$dataReceived['color']) === true) {", $source('app/sources/folders.queries.php'));
        self::assertStringContainsString("'color' => \$nodeInfo->color,", $source('app/sources/folders.queries.php'));
        self::assertStringContainsString("\$folderDeletedData['color']", $source('app/sources/folders.class.php'));
        self::assertStringContainsString("\$insertData['color'] = folderColor(\$fd['color']);", $source('app/sources/utilities.queries.php'));
        self::assertSame(2, substr_count($source('app/sources/tree.php'), 'data-color="\'.folderColor('));
        self::assertStringContainsString("`color` VARCHAR(20) NOT NULL DEFAULT ''", $source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("'nested_tree', 'color', \"VARCHAR(20) NOT NULL DEFAULT ''", $source('public/install/upgrade_run_3.2.5.php'));
    }
}
