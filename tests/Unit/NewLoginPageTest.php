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

    public function testOneSettingOffersTheInterfaceAndItIsOnByDefault(): void
    {
        self::assertTrue(uiV2IsOffered([]));
        self::assertTrue(uiV2IsOffered(['ui_v2' => '1']));
        foreach (['0', ''] as $off) {
            self::assertFalse(uiV2IsOffered(['ui_v2' => $off]));
            // The administrators choose for themselves
            self::assertTrue(uiV2IsOffered(['ui_v2' => $off], true));
        }
        // The settings of each page are gone
        self::assertTrue(uiV2IsOffered(['ui_v2_login' => '0', 'ui_v2_items' => '0']));
    }

    public function testAPageIsServedWhenItIsOfferedAndBuilt(): void
    {
        self::assertTrue(uiV2PageIsEnabled('login', true, self::DIST));
        self::assertFalse(uiV2PageIsEnabled('login', false, self::DIST));
        self::assertFalse(uiV2PageIsEnabled('login', true, self::ROOT . '/missing'));
    }

    public function testOnlyKnownInterfacesCanBeAskedFor(): void
    {
        self::assertSame('classic', uiV2RequestedInterface('classic'));
        self::assertSame('new', uiV2RequestedInterface('new'));
        foreach (['', 'Classic', '1', ['classic'], null, 0, true] as $value) {
            self::assertSame('', uiV2RequestedInterface($value));
        }
    }

    /** A missing or non-integer session flag must leave the login design alone. */
    public function testOnlyIntegerSessionFlagsCanChangeTheLoginDesign(): void
    {
        self::assertSame(0, uiV2ClassicFlag(0));
        self::assertSame(1, uiV2ClassicFlag(1));
        foreach (['0', '1', false, true, 0.0, [], null] as $value) {
            self::assertNull(uiV2ClassicFlag($value));
            self::assertSame('', uiV2LoginCookie('', uiV2ClassicFlag($value), 'classic'));
        }
    }

    /** The previous visitor on this browser may have chosen the other design. */
    public function testTheNextLoginFollowsTheSignedInAccount(): void
    {
        self::assertSame('new', uiV2LoginCookie('', 0, 'classic'));
        self::assertSame('classic', uiV2LoginCookie('', 1, 'new'));
        self::assertSame('classic', uiV2LoginCookie('', 1, null));
        self::assertSame('classic', uiV2LoginCookie('', 1, ['classic']));

        // No cookie refresh on every page, or when there is no account preference.
        self::assertSame('', uiV2LoginCookie('', 0, 'new'));
        self::assertSame('', uiV2LoginCookie('', 1, 'classic'));
        self::assertSame('', uiV2LoginCookie('', 0, null));
        self::assertSame('', uiV2LoginCookie('', null, 'classic'));
        self::assertSame('', uiV2LoginCookie('', null, 'new'));
    }

    /** An explicit switch wins immediately. A one-off classic page keeps the account choice. */
    public function testSwitchingDesignBeforeAndAfterSignIn(): void
    {
        self::assertSame('new', uiV2LoginCookie('new', null, 'classic'));
        self::assertSame('classic', uiV2LoginCookie('classic', 0, 'new'));
        self::assertSame('new', uiV2LoginCookie('new', 1, 'classic'));
        self::assertSame('', uiV2LoginCookie(uiV2RequestedInterface('classic-once'), 0, 'new'));
    }

    public function testAssetUrlsChangeWithTheFile(): void
    {
        self::assertSame(
            './dist/login.js?v=' . filemtime(self::DIST . '/login.js'),
            uiV2AssetUrl('dist/login.js', self::ROOT . '/public')
        );
        self::assertSame('./dist/none.js?v=0', uiV2AssetUrl('dist/none.js', self::ROOT . '/public'));
    }

    public function testTheInterfaceIsOnAfterAnInstallationAndAnUpgrade(): void
    {
        $install = self::source('public/install/install-steps/run.step5.php');
        $upgrade = self::source('public/install/upgrade_run_3.2.5.php');
        self::assertStringContainsString("array('admin', 'ui_v2', '1'),", $install);
        self::assertMatchesRegularExpression("/INSERT IGNORE INTO `\" \. \\\$pre \. \"misc`[^;]+'ui_v2', '1'\)/", $upgrade);
        self::assertDoesNotMatchRegularExpression("/'ui_v2_(?!feedback)\w+', '[01]'/", $install . $upgrade);
        // The choice of each account
        self::assertStringContainsString("`new_design` tinyint(1) NOT NULL DEFAULT '1'", $install);
        self::assertStringContainsString("'new_design', \"TINYINT(1) NOT NULL DEFAULT '1'\"", $upgrade);
    }

    /** Everyone finds the way to the other design, kept with the account. */
    public function testTheChoiceIsOfferedAndKept(): void
    {
        $index = self::source('public/index.php');
        self::assertSame(1, substr_count($index, 'uiV2RequestedInterface('));
        self::assertStringContainsString('$loginInterface = uiV2LoginCookie(', $index);
        self::assertStringContainsString("uiV2ClassicFlag(\$session->get('ui-classic'))", $index);
        self::assertStringContainsString("setcookie('teampass_ui', \$loginInterface,", $index);
        self::assertStringContainsString("['new_design' => \$requestedInterface === 'new' ? 1 : 0]", $index);
        self::assertStringContainsString('id="ui-new-design"', $index);
        self::assertStringContainsString('id="ui-switch-design"', $index);
        self::assertStringContainsString("set('ui-classic', (int) (\$userInfo['new_design'] ?? 1) === 1 ? 0 : 1)", self::source('app/sources/identify.php'));
        self::assertStringContainsString('index.php?ui=new', self::source('app/core/login.php'));
        self::assertStringContainsString('index.php?ui=classic', self::source('frontend/src/login/App.vue'));
        self::assertStringContainsString('ui_new_design', self::source('frontend/src/frame/AppBar.vue'));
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
        foreach (array_merge($passed[1], ['settings_ui_v2', 'settings_ui_v2_tip', 'ui_new_design', 'ui_switch_to_new_design']) as $key) {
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
        self::assertSame(['THIRD-PARTY.txt', 'admin.css', 'admin.js', 'boot.js', 'dashboard.css', 'dashboard.js', 'export.css', 'export.js', 'favourites.css', 'favourites.js', 'import.css', 'import.js', 'items.css', 'items.js', 'kb.css', 'kb.js', 'linux.css', 'linux.js', 'login.css', 'login.js', 'people.css', 'people.js', 'profile.css', 'profile.js', 'renewal.css', 'renewal.js', 'search.css', 'search.js', 'setup.css', 'setup.js'], $files);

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

    /** The switches of the new interface share one block, in the system settings. */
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
        self::assertStringContainsString("id='ui_v2'", $block);
        self::assertStringContainsString("id='ui_v2_feedback'", $block);
        self::assertSame(2, preg_match_all("/id='ui_v2\w*'(?= data-toggle-on)/", $options));
        foreach (['english', 'french'] as $language) {
            self::assertStringContainsString("'settings_group_new_design' =>", self::source("app/includes/language/{$language}.php"));
        }
    }
}
