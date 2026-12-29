<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/personal_root.functions.php';

/**
 * A folder titled with a user id is only a personal root at the root of the tree, and nobody can
 * create such a title. The lookups themselves run on MySQL in personal_root_database.php.
 */
class PersonalRootFolderTest extends TestCase
{
    #[DataProvider('titleProvider')]
    public function testNumericTitles(string $title, bool $numeric): void
    {
        self::assertSame($numeric, folderTitleIsNumeric($title));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function titleProvider(): iterable
    {
        yield 'digits' => ['10000001', true];
        yield 'decimal' => ['10.5', true];
        yield 'full-width digits' => ["\u{FF11}0000001", true];
        yield 'Arabic digits' => ["\u{0661}\u{0662}", true];
        yield 'zero-width space' => ["1000\u{200B}0001", true];
        yield 'no-break space' => ["10000001\u{00A0}", true];
        yield 'control character' => ["1\u{0001}0", true];
        yield 'empty' => ['', false];
        yield 'letters' => ['Servers', false];
        yield 'letters and digits' => ['2024 projects', false];
        yield 'date' => ['2024-12', false];
        yield 'accents' => ["\u{00C9}t\u{00E9} 2024", false];
    }

    public function testNoLookupPicksAPersonalFolderByItsTitleAlone(): void
    {
        $root = dirname(__DIR__, 2) . '/app/';
        $found = [];
        foreach (['sources', 'api/Model', 'scripts'] as $directory) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                if (preg_match('/title ?= ?%[si] +AND personal_folder ?= ?(%i|1)\b(?! AND parent_id)/', $source) === 1
                    || preg_match('/WHERE title = %i/', $source) === 1
                ) {
                    $found[] = $file->getFilename();
                }
            }
        }
        self::assertSame([], $found, 'Use personalRootFolderId().');
    }

    #[DataProvider('writerProvider')]
    public function testTitlesAreCheckedBeforeTheFolderIsWritten(string $file, string $start, string $write): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/' . $file);
        $from = strpos($source, $start);
        self::assertIsInt($from);
        $check = strpos($source, 'folderTitleIsNumeric(', $from);
        $written = strpos($source, $write, $from);
        self::assertIsInt($check);
        self::assertIsInt($written);
        self::assertLessThan($written, $check);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function writerProvider(): iterable
    {
        yield 'copy' => ['sources/folders.queries.php', "case 'copy_folder':", 'DB::insert('];
        yield 'update' => ['sources/folders.queries.php', "case 'update_folder':", 'DB::update('];
        yield 'items page, update' => ['sources/items.queries.php', "case 'update_folder':", 'DB::update('];
        yield 'KeePass import' => ['sources/import.queries.php', 'function createFolder(', 'DB::insert('];
        yield 'API update' => ['api/Model/FolderModel.php', 'function updateFolder(', '->updateFolder('];
    }
}
