<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';
require_once __DIR__ . '/../../app/sources/search.functions.php';

/**
 * Search page of the new interface: when it is served, the data it receives, and the texts it uses.
 */
final class NewSearchPageTest extends TestCase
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
        self::assertTrue(uiV2PageIsEnabled('search', ['ui_v2_search' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('search', ['ui_v2_items' => '1', 'ui_v2_profile' => '1'], false, false, $dist));

        self::assertStringContainsString("array('admin', 'ui_v2_search', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("('admin', 'ui_v2_search', '0')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("id='ui_v2_search'", self::source('app/pages/options.php'));
    }

    public function testTheFiltersFollowTheFeatures(): void
    {
        self::assertSame(
            ['classification' => false, 'health' => false, 'rotation' => false, 'favourites' => false],
            uiV2SearchFeatures([])
        );
        self::assertTrue(uiV2SearchFeatures(['data_classification_enabled' => '1'])['classification']);
        self::assertTrue(uiV2SearchFeatures(['security_dashboard_enabled' => '1'])['health']);
        self::assertTrue(uiV2SearchFeatures(['enable_favourites' => '1'])['favourites']);
        foreach (['leaver_risk_enabled', 'rotation_tracking_enabled'] as $setting) {
            self::assertTrue(uiV2SearchFeatures([$setting => '1'])['rotation']);
        }
    }

    /**
     * The page is served before any output of index.php, and runs the access checks of the classic
     * page.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/search_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString(
            "if (in_array(\$get['page'], ['search', 'favourites', 'kb', 'dashboard', 'utilities.renewal', 'export', 'import'], true) === true && empty(\$session->get('user-id')) === false && (int) \$session_user_admin !== 1)",
            $index
        );

        $page = self::source('app/core/search_v2.php');
        self::assertMatchesRegularExpression("/checkSession\(\) === false\s*\|\| \\\$\w+->userAccessPage\('search'\) === false/", $page);
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }

    public function testAResultIsSentAsText(): void
    {
        $record = [
            'id' => '12', 'id_tree' => '3', 'label' => 'L&#039;acc&egrave;s &lt;b&gt;', 'login' => 'a&amp;b',
            'description' => '<p>One</p><div>two <img src=x onerror=alert(1)></div>', 'tags' => 'prod  web ',
            'url' => '0', 'folder' => 'Infra &amp; Co', 'fa_icon' => null,
        ];
        $row = searchRowData($record, true, false, null, null);
        self::assertSame([
            'id' => 12, 'folder' => 3, 'label' => "L'accès <b>", 'login' => 'a&b', 'description' => 'One two',
            'tags' => ['prod', 'web'], 'url' => '', 'path' => 'Infra & Co', 'icon' => '', 'selectable' => true,
            'overdue' => false, 'favourite' => null, 'new_until' => 0, 'classification' => 0,
        ], $row);

        $row = searchRowData(
            ['tags' => '', 'url' => 'https://a.test/?b=1&amp;c=2', 'classification_level' => '3'] + $record,
            false,
            true,
            true,
            99
        );
        self::assertSame(
            [[], 'https://a.test/?b=1&c=2', 3, false, true, true, 99],
            [$row['tags'], $row['url'], $row['classification'], $row['selectable'], $row['overdue'], $row['favourite'], $row['new_until']]
        );
    }

    /**
     * The rows are built inside the loop that has already left out the items the user may not see.
     */
    public function testTheDataGoesThroughTheChecksOfTheClassicTable(): void
    {
        $handler = self::source('app/sources/search.queries.php');
        $loop = (int) strpos($handler, 'foreach ($rows as $record) {');
        self::assertGreaterThan($loop, strpos($handler, '$data[] = searchRowData('));
        self::assertSame(1, substr_count($handler, 'searchRowData('));
        self::assertStringContainsString("searchVisibleCustomFields((string) \$session->get('user-roles')) === []", $handler);
    }

    public function testEveryTextOfThePageIsPassedToItAndTranslated(): void
    {
        $keys = static function (string $sources): array {
            preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', $sources, $used);
            return array_unique($used[1]);
        };
        $shared = self::sources('items/actions.js');
        $notice = substr($shared, (int) strpos($shared, 'export function manyRenewalNotice'), 400);
        $used = array_merge(
            $keys(self::sources('search/*', 'shared/*')),
            $keys(substr($notice, 0, (int) strpos($notice, "\n}\n")))
        );
        self::assertGreaterThan(80, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$searchV2Key\)/s', self::source('app/core/search_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_diff($passed[1], $used)), 'passed to the page but not used');

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (array_merge($passed[1], ['settings_ui_v2_search', 'settings_ui_v2_search_tip']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
        }
    }

    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::sources('search/*', 'shared/*');
        $script = self::source('public/dist/search.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(20, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'search.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/search.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
    }
}
