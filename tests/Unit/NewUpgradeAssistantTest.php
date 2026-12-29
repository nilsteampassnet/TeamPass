<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/upgrade_v2_logic.php';

/**
 * Upgrade assistant of the new interface: who gets it, and what it says about the instance.
 */
final class NewUpgradeAssistantTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    public function testThePlanCountsEveryStepOfTheManifest(): void
    {
        $manifest = require self::ROOT . '/public/install/upgrade_manifest.php';
        $plan = upgradeV2Plan($manifest);
        self::assertSame(count($manifest), array_sum(array_column($plan, 'size')));
        $names = array_column($plan, 'name');
        self::assertSame(array_unique($names), $names, 'a version is split into two lines');
        self::assertSame('Version 3.0', $names[0]);
        self::assertContains('Version 3.2.5', $names);
    }

    public function testAnOperationBelongsToTheScriptItFollows(): void
    {
        self::assertSame(
            [['name' => 'Preparation', 'size' => 1], ['name' => 'Version 3.1', 'size' => 2], ['name' => 'Version 3.2.4', 'size' => 2]],
            upgradeV2Plan([
                ['upgrade_operations.php', 'a'], ['upgrade_run_3.1.php', ''], ['upgrade_run_3.1.7.php', ''],
                ['upgrade_run_3.2.4.php', ''], ['upgrade_operations.php', 'b'],
            ])
        );
    }

    public function testOnlyOldVersionsHearAboutTheirSpecialSteps(): void
    {
        self::assertSame(['codes' => false, 'utf8' => false], upgradeV2Legacy(null));
        self::assertSame(['codes' => false, 'utf8' => false], upgradeV2Legacy('3.2.4'));
        self::assertSame(['codes' => true, 'utf8' => false], upgradeV2Legacy('3.0.0'));
        self::assertSame(['codes' => true, 'utf8' => true], upgradeV2Legacy('2.1.20'));
    }

    /**
     * The former assistant stays one address away, and takes over when the build is missing.
     */
    public function testTheFormerAssistantStaysReachable(): void
    {
        $page = self::source('public/install/upgrade.php');
        $switch = substr($page, (int) strpos($page, 'if ($post_step === null'), 400);
        foreach (["uiV2RequestedInterface(\$_GET['ui'] ?? '') !== 'classic'", 'uiV2IsForcedClassic() === false', "uiV2IsBuilt('setup'"] as $condition) {
            self::assertStringContainsString($condition, $switch);
        }
        self::assertStringContainsString('upgrade.php?ui=classic', self::source('app/core/upgrade_v2.php'));
    }

    /**
     * Anyone can open the page: the paths of the server are given after the sign-in only.
     */
    public function testThePageDoesNotDiscloseThePathsOfTheServer(): void
    {
        $page = self::source('app/core/upgrade_v2.php');
        $data = substr($page, (int) strpos($page, '$upgradeV2Data = ['), (int) strpos($page, '$upgradeV2Public =') - (int) strpos($page, '$upgradeV2Data = ['));
        self::assertStringContainsString("'classicUrl'", $data);
        self::assertStringNotContainsString('TEAMPASS_ROOT,', $data);
        self::assertStringNotContainsString('TEAMPASS_SECRETS', $data);
    }

    /**
     * The tokens are given to an administrator only, once the password has been verified.
     */
    public function testTheTokensFollowTheVerificationOfThePassword(): void
    {
        $signIn = self::source('public/install/upgrade_ajax.php');
        $token = (int) strpos($signIn, "\$_SESSION['upgrade_csrf'] = bin2hex(random_bytes(32));");
        self::assertGreaterThan((int) strpos($signIn, "\$superGlobal->put('user_granted', '1', 'SESSION')"), $token);
        self::assertGreaterThan(0, (int) strpos($signIn, "\$superGlobal->put('user_granted', '1', 'SESSION')"));
    }

    public function testEveryCheckOfTheServerHasItsWords(): void
    {
        preg_match_all("/'(upg-chk-[a-z-]+)'/", self::source('public/install/upgrade_ajax.php'), $sent);
        $sent = array_diff(array_unique($sent[1]), ['upg-chk-unknown']);
        $words = self::source('frontend/src/setup/checks.js');
        self::assertGreaterThan(20, count($sent));
        foreach ($sent as $id) {
            self::assertStringContainsString("'" . $id . "': ", $words, $id);
        }
    }

    public function testTheDataBlockIsEncodedForAScriptElement(): void
    {
        $page = self::source('app/core/upgrade_v2.php');
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }

    /**
     * An icon left out of the build would be asked to the Iconify servers by each browser.
     */
    public function testEveryIconOfThePageIsInTheBuild(): void
    {
        $sources = '';
        foreach (glob(self::ROOT . '/frontend/src/setup/*') ?: [] as $file) {
            $sources .= (string) file_get_contents($file);
        }
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        $script = self::source('public/dist/setup.js');
        self::assertGreaterThan(10, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
    }
}
