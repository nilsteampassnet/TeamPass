<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/**
 * Export page of the new interface: when it is served, and the texts it uses.
 */
final class NewExportPageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    private static function sources(string ...$patterns): string
    {
        $files = [];
        foreach ($patterns as $pattern) {
            $files = array_merge($files, glob(self::ROOT . '/frontend/src/' . $pattern) ?: []);
        }
        // The set-up of the browser extension is not offered here
        $files = array_filter($files, static fn (string $file): bool => basename($file) !== 'extension.js');
        return implode("\n", array_map('file_get_contents', $files));
    }

    public function testThePageIsOffByDefaultAndIndependentOfTheOthers(): void
    {
        $dist = self::ROOT . '/public/dist';
        self::assertTrue(uiV2PageIsEnabled('export', ['ui_v2_export' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('export', ['ui_v2_items' => '1', 'ui_v2_search' => '1'], false, false, $dist));

        self::assertStringContainsString("array('admin', 'ui_v2_export', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("('admin', 'ui_v2_export', '0')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("id='ui_v2_export'", self::source('app/pages/options.php'));
    }

    /**
     * The page is served before any output of index.php, and runs the access checks of the classic
     * page.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/export_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString(
            "if (in_array(\$get['page'], ['search', 'favourites', 'kb', 'dashboard', 'utilities.renewal', 'export', 'import'], true) === true && empty(\$session->get('user-id')) === false && (int) \$session_user_admin !== 1)",
            $index
        );

        $page = self::source('app/core/export_v2.php');
        self::assertMatchesRegularExpression("/checkSession\(\) === false\s*\|\| \\\$\w+->userAccessPage\('export'\) === false/", $page);
        self::assertStringContainsString("exportAllowedForUser(", $page);
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }

    public function testEveryTextOfThePageIsPassedToItAndTranslated(): void
    {
        $keys = static function (string $sources): array {
            preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', $sources, $used);
            return array_unique($used[1]);
        };
        $used = $keys(self::sources('export/*', 'frame/*', 'shared/*'));
        self::assertGreaterThan(25, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$exportV2Key\)/s', self::source('app/core/export_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_diff($passed[1], $used)), 'passed to the page but not used');

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (array_merge($passed[1], ['settings_ui_v2_export', 'settings_ui_v2_export_tip']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
        }
    }

    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::sources('export/*', 'frame/*', 'shared/*');
        $script = self::source('public/dist/export.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(5, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'export.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/export.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
    }

    /**
     * Folder titles are stored with HTML entities: each format must write "Données", not "Donn&eacute;es".
     */
    public function testTheFolderNamesAreDecodedInEveryFormat(): void
    {
        $handler = self::source('app/sources/export.queries.php');
        foreach (["\$folders[\$folderId]['title']", "\$rec_parent_tree['title']", '$val->title', '$folder->title'] as $title) {
            self::assertStringContainsString('html_entity_decode((string) ' . $title . ", ENT_QUOTES | ENT_HTML5, 'UTF-8')", $handler);
        }
    }

    public function testTheFoldersFollowTheTree(): void
    {
        $row = static fn (int $id, int $parent, string $title, int $personal = 0): array => ['id' => $id, 'parent_id' => $parent, 'title' => $title, 'personal_folder' => $personal];
        $folders = uiV2FolderList([
            $row(20, 0, '7', 1), $row(21, 20, '7', 1), $row(1, 0, 'Team'), $row(2, 1, 'Servers'), $row(3, 2, 'Linux'),
            // Its parent is not readable: not named, the folder moves up
            $row(5, 4, '2026'),
        ], 'Mine');
        self::assertSame(['Mine', '7', 'Team', 'Servers', 'Linux', '2026'], array_column($folders, 'title'));
        self::assertSame(['', 'Mine', '', 'Team', 'Team › Servers', ''], array_column($folders, 'path'));
        self::assertSame([0, 1, 0, 1, 2, 0], array_column($folders, 'depth'));
        self::assertSame([true, true, false, false, false, false], array_column($folders, 'personal'));
        self::assertSame([], uiV2FolderList([], 'Mine'));
    }
}
