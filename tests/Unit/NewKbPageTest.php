<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/**
 * Knowledge base page of the new interface: when it is served, and the texts it uses.
 */
final class NewKbPageTest extends TestCase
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
        self::assertTrue(uiV2PageIsEnabled('kb', ['ui_v2_kb' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('kb', ['ui_v2_items' => '1', 'ui_v2_favourites' => '1'], false, false, $dist));

        self::assertStringContainsString("array('admin', 'ui_v2_kb', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("('admin', 'ui_v2_kb', '0')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("id='ui_v2_kb'", self::source('app/pages/options.php'));
    }

    /**
     * The page is served before any output of index.php, and runs the access checks of the classic
     * page.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/kb_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString(
            "if (in_array(\$get['page'], ['search', 'favourites', 'kb', 'dashboard', 'utilities.renewal', 'export', 'import'], true) === true && empty(\$session->get('user-id')) === false && (int) \$session_user_admin !== 1)",
            $index
        );

        $page = self::source('app/core/kb_v2.php');
        self::assertMatchesRegularExpression("/checkSession\(\) === false\s*\|\| \\\$\w+->userAccessPage\('kb'\) === false/", $page);
        self::assertStringContainsString("(int) (\$SETTINGS['enable_kb'] ?? 0) !== 1", $page);
        self::assertStringContainsString("(int) \$session->get('user-admin') === 1", $page);
        // The address of an article survives the change of interface
        self::assertStringContainsString("'&id=' . \$articleId", $index);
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
        $used = $keys(self::sources('kb/*', 'shared/*', 'editor/*'));
        self::assertGreaterThan(50, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$kbV2Key\)/s', self::source('app/core/kb_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_diff($passed[1], $used)), 'passed to the page but not used');

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (array_merge($passed[1], ['settings_ui_v2_kb', 'settings_ui_v2_kb_tip']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
        }
    }

    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::sources('kb/*', 'shared/*', 'editor/*');
        $script = self::source('public/dist/kb.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(15, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'kb.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/kb.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
    }

    /**
     * The editor must not offer what the server would remove, nor the other way round.
     */
    public function testTheEditorKeepsTheTagsTheServerAccepts(): void
    {
        preg_match("/ALLOWED_TAGS: \[(.+?)\]/s", self::source('frontend/src/kb/content.js'), $editor);
        preg_match_all("/'([a-z0-9]+)'/", $editor[1], $kept);
        preg_match("/'HTML\.Allowed',(.+?)\);/s", self::source('app/sources/kb.queries.php'), $server);
        preg_match_all('/([a-z0-9]+)(?:\[[^\]]*\])?(?:,|$)/', (string) preg_replace("/['\s.]/", '', $server[1]), $accepted);
        sort($kept[1]);
        sort($accepted[1]);
        self::assertSame($accepted[1], $kept[1]);
    }

    /**
     * An alignment is kept as an attribute, by the server and by both pages.
     */
    public function testTheAlignmentOfAnArticleIsKept(): void
    {
        preg_match("/'HTML\.Allowed',(.+?)\);/s", self::source('app/sources/kb.queries.php'), $server);
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', (string) preg_replace("/['\s.]/", '', $server[1]));
        $config->set('Cache.DefinitionImpl', null);
        $purifier = new \HTMLPurifier($config);
        $kept = '<p align="center">a</p><h2 align="right">b</h2><div align="justify">c</div>';
        self::assertSame($kept, $purifier->purify($kept));
        self::assertSame('<p>a</p><p>b</p>', $purifier->purify('<p align="x" style="color:red">a</p><p style="text-align:center" onclick="x()">b</p>'));
        foreach (['frontend/src/kb/content.js', 'app/pages/kb.js.php'] as $page) {
            self::assertMatchesRegularExpression("/ALLOWED_ATTR: \[[^\]]*'align'\]/", self::source($page));
        }
    }
}
