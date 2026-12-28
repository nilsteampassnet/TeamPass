<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A read-only account cannot change a shared folder from the web interface (GHSA-m8rh-x95w-9jhv).
 *
 * The session holds users.read_only as the database returns it, a string: a strict comparison of
 * the raw value with an integer never matches.
 */
class ReadOnlyAccountFolderAuthorizationTest extends TestCase
{
    private static function handler(string $file, string $case): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file));
        $start = strpos($source, "case '" . $case . "':");
        self::assertIsInt($start);
        $end = preg_match("/\n {4,8}case '/", $source, $match, PREG_OFFSET_CAPTURE, $start + 10) === 1
            ? $match[0][1]
            : strlen($source);

        return substr($source, $start, $end - $start);
    }

    /** The items page needs the same folder management right as the folders page. */
    public function testTheItemsPageChecksTheFolderManagementRight(): void
    {
        $handler = self::handler('items.queries.php', 'update_folder');
        $check = strpos($handler, 'folderListUserCanManageSharedFolders(');
        self::assertIsInt($check);
        self::assertLessThan((int) strpos($handler, 'DB::update('), $check);
    }

    /**
     * @dataProvider handlerProvider
     */
    public function testTheAccountFlagIsCastAndCheckedBeforeTheWrite(string $file, string $case, string $write): void
    {
        $handler = self::handler($file, $case);

        self::assertStringNotContainsString("\$session->get('user-read_only') === 1", str_replace('(int) $session', '', $handler));
        $check = strpos($handler, "(int) \$session->get('user-read_only')");
        self::assertIsInt($check);
        $position = strpos($handler, $write);
        self::assertIsInt($position);
        self::assertLessThan($position, $check);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function handlerProvider(): iterable
    {
        yield 'items page, update' => ['items.queries.php', 'update_folder', 'DB::update('];
        yield 'update' => ['folders.queries.php', 'update_folder', '$folderParameters = array('];
        yield 'add' => ['folders.queries.php', 'add_folder', '->createNewFolder('];
        yield 'delete' => ['folders.queries.php', 'delete_folders', '->deleteFolders('];
        yield 'copy' => ['folders.queries.php', 'copy_folder', '$nodeDescendants = $tree->getDescendants('];
    }

    /** Every subfolder is checked against the current rights before a deletion. */
    public function testDeletionChecksEverySubfolder(): void
    {
        $handler = self::handler('folders.queries.php', 'delete_folders');
        $refresh = strpos($handler, 'refreshUserFolderPermissionScope(');
        $check = strpos($handler, "'can_delete_folder' =>");
        self::assertIsInt($refresh);
        self::assertIsInt($check);
        self::assertLessThan($check, $refresh);

        $engine = (string) file_get_contents(__DIR__ . '/../../app/sources/folders.class.php');
        $guard = strpos($engine, "\$context['can_delete_folder'](\$folderId) === false");
        self::assertIsInt($guard);
        self::assertLessThan((int) strpos($engine, "'INSERT INTO %l (type, intitule, valeur, created_at)"), $guard);
        self::assertStringContainsString(
            "'can_delete_folder' =>",
            (string) file_get_contents(__DIR__ . '/../../app/api/Model/FolderModel.php')
        );
    }
}
