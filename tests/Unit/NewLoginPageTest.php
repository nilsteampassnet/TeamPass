<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';
require_once __DIR__ . '/../../app/sources/file_scope.functions.php';

/**
 * Login page of the new interface: who gets it, how it is wired, and what it is built from.
 */
final class NewLoginPageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const DIST = self::ROOT . '/public/dist';

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    public function testThePageIsServedOnlyWhenTheAdministratorTurnedItOn(): void
    {
        self::assertTrue(uiV2PageIsEnabled('login', ['ui_v2_login' => '1'], false, false, self::DIST));
        foreach ([[], ['ui_v2_login' => '0'], ['ui_v2_login' => ''], ['ui_v2_items' => '1']] as $settings) {
            self::assertFalse(uiV2PageIsEnabled('login', $settings, false, false, self::DIST));
        }
    }

    public function testEveryWayBackWinsOverTheSetting(): void
    {
        $settings = ['ui_v2_login' => '1'];
        self::assertFalse(uiV2PageIsEnabled('login', $settings, true, false, self::DIST));
        self::assertFalse(uiV2PageIsEnabled('login', $settings, false, true, self::DIST));
        self::assertFalse(uiV2PageIsEnabled('login', $settings, false, false, self::ROOT . '/missing'));
    }

    public function testOnlyKnownInterfacesCanBeAskedFor(): void
    {
        self::assertSame('classic', uiV2RequestedInterface('classic'));
        self::assertSame('new', uiV2RequestedInterface('new'));
        foreach (['', 'Classic', '1', ['classic'], null, 0, true] as $value) {
            self::assertSame('', uiV2RequestedInterface($value));
        }
    }

    public function testAssetUrlsChangeWithTheFile(): void
    {
        self::assertSame(
            './dist/login.js?v=' . filemtime(self::DIST . '/login.js'),
            uiV2AssetUrl('dist/login.js', self::ROOT . '/public')
        );
        self::assertSame('./dist/none.js?v=0', uiV2AssetUrl('dist/none.js', self::ROOT . '/public'));
    }

    public function testThePageIsOffAfterAnInstallationAndAnUpgrade(): void
    {
        self::assertStringContainsString("array('admin', 'ui_v2_login', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertMatchesRegularExpression(
            "/INSERT IGNORE INTO `\" \. \\\$pre \. \"misc`[^;]+'ui_v2_login', '0'\)/",
            self::source('public/install/upgrade_run_3.2.5.php')
        );
        self::assertStringContainsString("id='ui_v2_login'", self::source('app/pages/options.php'));
    }

    /**
     * login.php decides nothing: without the flag of index.php it keeps rendering the classic page.
     */
    public function testTheClassicPageStaysTheDefault(): void
    {
        $login = self::source('app/core/login.php');
        self::assertStringContainsString("if ((\$tpUiV2Login ?? false) === true) {", $login);
        self::assertStringContainsString('<div class="login-box">', $login);

        $index = self::source('public/index.php');
        self::assertSame(1, substr_count($index, '$tpUiV2Login = true;'));
        self::assertGreaterThan(strpos($index, 'uiV2PageIsEnabled('), strpos($index, '$tpUiV2Login = true;'));
    }

    /**
     * A session born from the key renewal must know whether the exchanges are encrypted.
     */
    public function testARenewedSessionKnowsHowToReadTheCredentials(): void
    {
        $identify = self::source('app/sources/identify.php');
        $start = (int) strpos($identify, "=== 'refresh_session_key'");
        self::assertGreaterThan(0, $start);
        self::assertStringContainsString("set('encryptClientServer'", substr($identify, $start, 1500));
    }

    public function testEveryTextOfThePageIsPassedToItAndTranslated(): void
    {
        $sources = '';
        foreach (glob(self::ROOT . '/frontend/src/login/*') ?: [] as $file) {
            $sources .= (string) file_get_contents($file);
        }
        preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', $sources, $used);
        $used = array_unique($used[1]);
        self::assertGreaterThan(40, count($used));

        $page = self::source('app/core/login_v2.php');
        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        preg_match('/foreach \(\[(.+?)\] as \$loginV2Key\)/s', $page, $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);

        foreach ($used as $key) {
            self::assertContains($key, $passed[1], $key . ' is used by the page but not passed to it');
        }
        foreach (array_merge($passed[1], ['settings_ui_v2_login', 'settings_ui_v2_login_tip']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
        }
        self::assertStringContainsString('#minutes#', $english['login_duration_summary']);
        self::assertStringContainsString('#minutes#', $french['login_duration_summary']);
    }

    /**
     * The data block sits in a script element: nothing a setting holds may close it.
     */
    public function testTheDataBlockIsEncodedForAScriptElement(): void
    {
        $page = self::source('app/core/login_v2.php');
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }

    /**
     * Stable names and no chunk: an upgrade leaves no orphan, and no module is loaded without its
     * version. The page must also stay usable on an instance without Internet access.
     */
    public function testTheBuildIsCompleteAndSelfContained(): void
    {
        $files = array_values(array_diff(scandir(self::DIST) ?: [], ['.', '..']));
        sort($files);
        self::assertSame(['THIRD-PARTY.txt', 'admin.css', 'admin.js', 'dashboard.css', 'dashboard.js', 'export.css', 'export.js', 'favourites.css', 'favourites.js', 'import.css', 'import.js', 'items.css', 'items.js', 'kb.css', 'kb.js', 'login.css', 'login.js', 'profile.css', 'profile.js', 'renewal.css', 'renewal.js', 'search.css', 'search.js'], $files);

        $script = (string) file_get_contents(self::DIST . '/login.js');
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'login.js loads a chunk');
        self::assertDoesNotMatchRegularExpression(
            '/url\(\s*["\']?(?:https?:)?\/\/|@import/i',
            (string) file_get_contents(self::DIST . '/login.css')
        );
        $notices = (string) file_get_contents(self::DIST . '/THIRD-PARTY.txt');
        foreach (['Name: vue', 'Name: @nuxt/ui', 'Lucide icons'] as $name) {
            self::assertStringContainsString($name, $notices);
        }
    }

    /**
     * An icon left out of the build would be asked to the Iconify servers by each browser.
     */
    public function testEveryIconOfThePageIsInTheBuild(): void
    {
        $sources = '';
        foreach (glob(self::ROOT . '/frontend/src/login/*') ?: [] as $file) {
            $sources .= (string) file_get_contents($file);
        }
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(10, count(array_unique($icons[1])));

        $script = (string) file_get_contents(self::DIST . '/login.js');
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
    }

    public function testOnlyTheBuildBelongsToTheApplication(): void
    {
        self::assertTrue(tpFileScopeIsRepositoryArtifact('frontend/src/login/App.vue'));
        self::assertFalse(tpFileScopeIsRepositoryArtifact('public/dist/login.js'));
    }

    /** The switches of the new pages share one block, in the system settings. */
    public function testTheSwitchesAreGroupedInTheSystemSettings(): void
    {
        $options = self::source('app/pages/options.php');
        $start = strpos($options, "id='settings-tab-system'");
        $end = strpos($options, "id='settings-tab-security'");
        self::assertIsInt($start);
        self::assertIsInt($end);
        $system = substr($options, $start, $end - $start);
        $block = strstr($system, 'settings_group_new_design');
        self::assertIsString($block);
        foreach (['login', 'items', 'profile', 'search', 'favourites', 'kb', 'dashboard', 'renewal', 'export', 'import'] as $page) {
            self::assertSame(1, substr_count($options, "id='ui_v2_{$page}'"));
            self::assertStringContainsString("id='ui_v2_{$page}'", $block);
        }
        foreach (['english', 'french'] as $language) {
            self::assertStringContainsString("'settings_group_new_design' =>", self::source("app/includes/language/{$language}.php"));
        }
    }
}
