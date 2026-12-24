<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/**
 * Favourites page of the new interface: when it is served, and the texts it uses.
 */
final class NewFavouritesPageTest extends TestCase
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
        self::assertTrue(uiV2PageIsEnabled('favourites', ['ui_v2_favourites' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('favourites', ['ui_v2_items' => '1', 'ui_v2_search' => '1'], false, false, $dist));

        self::assertStringContainsString("array('admin', 'ui_v2_favourites', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("('admin', 'ui_v2_favourites', '0')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("id='ui_v2_favourites'", self::source('app/pages/options.php'));
    }

    /**
     * The page is served before any output of index.php, and runs the access checks of the classic
     * page.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/favourites_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString(
            "if (in_array(\$get['page'], ['search', 'favourites', 'kb', 'dashboard', 'utilities.renewal', 'export', 'import'], true) === true && empty(\$session->get('user-id')) === false && (int) \$session_user_admin !== 1)",
            $index
        );

        $page = self::source('app/core/favourites_v2.php');
        self::assertMatchesRegularExpression("/checkSession\(\) === false\s*\|\| \\\$\w+->userAccessPage\('favourites'\) === false/", $page);
        self::assertStringContainsString("(int) (\$SETTINGS['enable_favourites'] ?? 0) !== 1", $page);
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
        $used = $keys(self::sources('favourites/*', 'shared/*'));
        self::assertGreaterThan(50, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$favouritesV2Key\)/s', self::source('app/core/favourites_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_diff($passed[1], $used)), 'passed to the page but not used');

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (array_merge($passed[1], ['settings_ui_v2_favourites', 'settings_ui_v2_favourites_tip']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
        }
    }

    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::sources('favourites/*', 'shared/*');
        $script = self::source('public/dist/favourites.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(15, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'favourites.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/favourites.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
    }
}
