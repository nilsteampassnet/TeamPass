<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/**
 * Profile page of the new interface: when it is served, what it offers, and the texts it uses.
 */
final class NewProfilePageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    private static function pageSources(): string
    {
        return implode("\n", array_map('file_get_contents', array_merge(
            glob(self::ROOT . '/frontend/src/profile/*') ?: [],
            glob(self::ROOT . '/frontend/src/shared/*') ?: []
        )));
    }

    public function testThePageIsOffByDefaultAndIndependentOfTheOthers(): void
    {
        $dist = self::ROOT . '/public/dist';
        self::assertTrue(uiV2PageIsEnabled('profile', ['ui_v2_profile' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('profile', ['ui_v2_login' => '1', 'ui_v2_items' => '1'], false, false, $dist));

        self::assertStringContainsString("array('admin', 'ui_v2_profile', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("('admin', 'ui_v2_profile', '0')\"", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("id='ui_v2_profile'", self::source('app/pages/options.php'));
    }

    public function testTheSectionsFollowTheAccountAndTheSettings(): void
    {
        self::assertSame(
            ['password' => true, 'passkeys' => false, 'newTokens' => false, 'sections' => ['overview', 'security', 'settings', 'timeline', 'advanced']],
            uiV2ProfileSections([], 'local', 0, 0, 0)
        );
        $sections = static fn (array $settings, string $type, int $passkeys = 0, int $tokens = 0, int $devices = 0): array
            => uiV2ProfileSections($settings, $type, $passkeys, $tokens, $devices)['sections'];
        // A directory or a provider keeps the password: nothing to secure here without passkeys
        foreach (['ldap', 'oauth2', ''] as $type) {
            self::assertNotContains('security', $sections([], $type));
            self::assertFalse(uiV2ProfileSections(['webauthn_login_mode' => '1'], $type, 0, 0, 0)['password']);
            self::assertContains('security', $sections(['webauthn_login_mode' => '1'], $type));
        }
        // What remains after a feature was turned off can still be removed
        self::assertTrue(uiV2ProfileSections([], 'ldap', 1, 0, 0)['passkeys']);
        self::assertContains('extension', $sections(['api' => '1'], 'local', 0, 1));
        self::assertFalse(uiV2ProfileSections(['api' => '1'], 'local', 0, 1, 0)['newTokens']);
        self::assertContains('devices', $sections(['device_pairing_schema' => '3'], 'local', 0, 0, 1));

        self::assertNotContains('extension', $sections(['extension_token_all_auth_types' => '1'], 'local', 0, 1));
        self::assertContains('extension', $sections(['api' => '1', 'extension_token_all_auth_types' => '1'], 'local'));
        self::assertNotContains('devices', $sections(['device_pairing_enabled' => '1'], 'local', 0, 0, 1));
        self::assertContains('devices', $sections(['device_pairing_schema' => '3', 'device_pairing_enabled' => '1'], 'local'));
    }

    /**
     * Same gate as the handlers that give an access to the extension.
     */
    public function testTheExtensionIsAllowedLikeOnTheServer(): void
    {
        self::assertTrue(uiV2ExtensionIsAllowed(['api' => '1', 'extension_token_all_auth_types' => '1'], 'local'));
        self::assertTrue(uiV2ExtensionIsAllowed(['api' => '1', 'oauth2_api_enabled' => '1'], 'oauth2'));
        self::assertFalse(uiV2ExtensionIsAllowed(['api' => '1', 'oauth2_api_enabled' => '1'], 'local'));
        self::assertFalse(uiV2ExtensionIsAllowed(['extension_token_all_auth_types' => '1', 'oauth2_api_enabled' => '1'], 'oauth2'));
        self::assertStringContainsString('uiV2ExtensionIsAllowed($SETTINGS', self::source('app/core/items_v2.php'));
    }

    /**
     * The page is served before any output of index.php, and runs the access checks of the classic
     * page.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "include TEAMPASS_APP . '/core/profile_v2.php';");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString("if (\$get['page'] === 'profile' && empty(\$session->get('user-id')) === false)", $index);

        $page = self::source('app/core/profile_v2.php');
        self::assertStringContainsString("checkSession() === false || \$profileV2Access->userAccessPage('profile') === false", $page);
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
        // It holds the API key
        self::assertStringContainsString("header('Cache-Control: no-store');", $page);
        // Compared as an integer, an IP address would match the id of a user
        self::assertStringContainsString("WHERE qui = %s", $page);
    }

    public function testEveryTextOfThePageIsPassedToItAndTranslated(): void
    {
        preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', self::pageSources(), $used);
        $used = array_unique($used[1]);
        self::assertGreaterThan(50, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$profileV2Key\)/s', self::source('app/core/profile_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_diff($passed[1], $used)), 'passed to the page but not used');

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (array_merge($passed[1], ['settings_ui_v2_profile', 'settings_ui_v2_profile_tip']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
        }
    }

    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::pageSources();
        $script = self::source('public/dist/profile.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(20, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'profile.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/profile.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
    }
}
