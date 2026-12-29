<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/**
 * Linux servers in the new interface: when the page is served, what guards it, and the texts it uses.
 */
final class NewLinuxPageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    private static function sources(): string
    {
        return implode("\n", array_map('file_get_contents', array_merge(
            (array) glob(self::ROOT . '/frontend/src/linux/*.{vue,js}', GLOB_BRACE),
            [self::ROOT . '/frontend/src/admin/Command.vue']
        )));
    }

    public function testOnePageReplacesTheThreeClassicOnes(): void
    {
        self::assertTrue(uiV2PageIsEnabled('linux', true, self::ROOT . '/public/dist'));
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/linux_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        $condition = substr($index, (int) strrpos(substr($index, 0, $hook), '// New interface:'), 900);
        foreach (["['lapr_endpoints', 'lapr_accounts', 'lapr_policies']", '$session_user_admin !== 1', "'lapr_enabled'", "'user-can_manage_lapr'", "'ui-classic'"] as $check) {
            self::assertStringContainsString($check, $condition);
        }
        $menu = array_merge(...uiV2ItemsMenu(['lapr_enabled' => '1'], [''], false, true));
        self::assertArrayHasKey('lapr_endpoints', $menu);
        self::assertArrayNotHasKey('lapr_accounts', $menu);
        self::assertArrayNotHasKey('lapr_policies', $menu);

        $page = self::source('app/core/linux_v2.php');
        foreach (["userAccessPage('lapr_endpoints') === false", 'checkSession() === false', 'laprCheckPermission($session, $SETTINGS) === false', 'JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $check) {
            self::assertStringContainsString($check, $page);
        }
    }

    public function testEveryTextOfThePageIsPassedToIt(): void
    {
        $sources = self::sources();
        preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', $sources, $used);
        preg_match('/foreach \(\[(.+?)\] as \$linuxV2Key\)/s', self::source('app/core/linux_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        $keys = $used[1];
        // The keys the page completes with an id, or picks between two
        foreach ([
            'tab' => ['servers', 'policies'], 'use' => ['all', 'see', 'paused'], 'key' => ['known', 'presented'], 'step' => ['connecting', 'collecting'],
            'pause' => ['maintenance', 'incident', 'access_change', 'operator_request'], 'set' => ['uppercase', 'lowercase', 'digits', 'symbols'],
        ] as $stem => $ids) {
            array_push($keys, ...array_map(static fn (string $id): string => 'linux_' . $stem . '_' . $id, $ids));
        }
        array_push($keys, 'linux_need_you_one', 'linux_need_you_many', 'linux_late_one', 'linux_late_many');
        preg_match_all("/count\((?:t|texts), '(linux_[a-z_]+)'/", $sources, $counted);
        foreach ($counted[1] as $key) {
            array_push($keys, $key . '_one', $key . '_many');
        }
        self::assertSame([], array_values(array_diff(array_unique($keys), $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_filter(
            array_diff($passed[1], $keys),
            static fn (string $key): bool => str_starts_with($key, 'linux_') && str_starts_with($key, 'linux_why_') === false
        )), 'passed to the page but not used');

        foreach (['english', 'french'] as $language) {
            $texts = include self::ROOT . '/app/includes/language/' . $language . '.php';
            self::assertSame([], array_values(array_filter($passed[1], static fn (string $key): bool => trim((string) ($texts[$key] ?? '')) === '')), $language);
        }
    }

    public function testEachErrorOfTheServerIsPutIntoWords(): void
    {
        $codes = [];
        foreach (['app/includes/libraries/teampassclasses/lapr/src/LAPRSshService.php', 'app/scripts/traits/LAPRSshTestTrait.php', 'app/scripts/traits/LAPRDiscoverTrait.php', 'app/scripts/traits/LAPRRotationTrait.php'] as $file) {
            preg_match_all("/'ERR_([A-Z_]+)'/", self::source($file), $found);
            array_push($codes, ...$found[1]);
        }
        $page = self::source('app/core/linux_v2.php');
        $missing = array_filter(array_unique($codes), static fn (string $code): bool => str_contains($page, "'linux_why_" . strtolower($code) . "'") === false);
        // Nothing the reader can do about these: they are told by their code
        self::assertSame([], array_values(array_diff($missing, ['UNKNOWN', 'ENDPOINT_STATE_CHANGED', 'ENDPOINT_NOT_FOUND', 'ACCOUNT_NOT_FOUND', 'ENDPOINT_DELETED', 'ACCOUNT_DELETED'])));
    }

    public function testTheBuildIsSelfContained(): void
    {
        $script = self::source('public/dist/linux.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', self::sources(), $icons);
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'linux.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/linux.css'));
    }
}
