<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

/**
 * Restoration assistant of the new interface: who gets it, and what it says about the server.
 */
final class NewRecoveryAssistantTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function source(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(self::ROOT . '/' . $path));
    }

    /**
     * The former assistant stays one address away, and takes over when the build is missing.
     */
    public function testTheFormerAssistantStaysReachable(): void
    {
        $page = self::source('public/install/recovery.php');
        $switch = substr($page, (int) strpos($page, '$recoveryNewDesign ='), 300);
        foreach (["uiV2RequestedInterface(\$_GET['ui'] ?? '') !== 'classic'", 'uiV2IsForcedClassic() === false', "uiV2IsBuilt('setup'"] as $condition) {
            self::assertStringContainsString($condition, $switch);
        }
        self::assertStringContainsString('recovery.php?ui=classic', self::source('app/core/recovery_v2.php'));
        self::assertStringContainsString('recovery.php?ui=classic', self::source('frontend/src/setup/RecoveryApp.vue'));
    }

    /**
     * Both displays send their requests to the same handler, which answers before the choice of the display.
     */
    public function testTheRequestsAreAnsweredBeforeTheDisplayIsChosen(): void
    {
        $page = self::source('public/install/recovery.php');
        self::assertLessThan(
            (int) strpos($page, '$recoveryNewDesign ='),
            (int) strpos($page, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {")
        );
    }

    /**
     * Neither the version, nor a path, nor a token for a visitor of an installed instance.
     */
    public function testAnInstalledInstanceSaysNothingAboutItself(): void
    {
        $root = (string) realpath(self::ROOT);
        $html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
            'define("TEAMPASS_ROOT", ' . var_export($root, true) . '); require TEAMPASS_ROOT . "/app/sources/ui_v2_logic.php";'
            . '$recoveryV2Closed = true; require TEAMPASS_ROOT . "/app/core/recovery_v2.php";'
        ));
        self::assertSame(1, preg_match('~id="tp-data">(.*?)</script>~s', $html, $data));
        self::assertSame(['assistant' => 'recovery', 'closed' => true, 'version' => ''], json_decode($data[1], true));
        self::assertStringNotContainsString($root, $html);
    }

    /**
     * A code that no longer exists would leave the administrator with a sentence nobody can trigger.
     */
    public function testTheExplainedErrorsExistOnTheServer(): void
    {
        $server = self::source('public/install/recovery.php');
        foreach (glob(self::ROOT . '/app/sources/recovery*.php') ?: [] as $file) {
            $server .= (string) file_get_contents($file);
        }
        $words = self::source('frontend/src/setup/recovery.js');
        $list = substr($words, (int) strpos($words, 'const ERRORS = {'));
        preg_match_all('/^  ([A-Z_]+): /m', substr($list, 0, (int) strpos($list, "\n}\n")), $codes);
        self::assertGreaterThan(30, count($codes[1]));
        foreach ($codes[1] as $code) {
            self::assertStringContainsString("'" . $code . "'", $server, $code);
        }
    }

    public function testNothingIsKeptByTheBrowser(): void
    {
        foreach (['recovery.js', 'RecoveryApp.vue'] as $file) {
            self::assertSame(0, preg_match('/localStorage|sessionStorage|indexedDB|document\.cookie/', self::source('frontend/src/setup/' . $file)), $file);
        }
    }

    public function testTheDataBlockIsEncodedForAScriptElement(): void
    {
        $page = self::source('app/core/recovery_v2.php');
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }
}
