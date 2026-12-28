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
 * Installation assistant of the new interface: who gets it, and what it says about the server.
 */
final class NewInstallAssistantTest extends TestCase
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
        $page = self::source('public/install/install.php');
        $switch = substr($page, (int) strpos($page, '$installNewDesign ='), 400);
        foreach (["isset(\$_POST['installStep']) === false", "uiV2RequestedInterface(\$_GET['ui'] ?? '') !== 'classic'", 'uiV2IsForcedClassic() === false', "uiV2IsBuilt('setup'"] as $condition) {
            self::assertStringContainsString($condition, $switch);
        }
        self::assertStringContainsString('install.php?ui=classic', self::source('app/core/install_v2.php'));
        self::assertStringContainsString('install.php?ui=classic', self::source('frontend/src/setup/InstallApp.vue'));
    }

    /**
     * Neither the version, nor a path, nor a token for a visitor of an installed instance.
     */
    public function testAnInstalledInstanceSaysNothingAboutItself(): void
    {
        $root = (string) realpath(self::ROOT);
        $html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
            'define("TEAMPASS_ROOT", ' . var_export($root, true) . '); require TEAMPASS_ROOT . "/app/sources/ui_v2_logic.php";'
            . '$installV2Closed = true; require TEAMPASS_ROOT . "/app/core/install_v2.php";'
        ));
        self::assertSame(1, preg_match('~id="tp-data">(.*?)</script>~s', $html, $data));
        self::assertSame(['assistant' => 'install', 'closed' => true, 'version' => ''], json_decode($data[1], true));
        self::assertStringNotContainsString($root, $html);
    }

    /**
     * Nothing typed in the forms may stay in the browser after an abandoned installation.
     */
    public function testNothingIsKeptByTheBrowser(): void
    {
        foreach (['install.js', 'InstallApp.vue', 'main.js', 'PasswordInput.vue'] as $file) {
            self::assertSame(0, preg_match('/localStorage|sessionStorage|indexedDB|document\.cookie/', self::source('frontend/src/setup/' . $file)), $file);
        }
    }

    /**
     * Escaping "&" or "<" gave another password: refused by the database, or unknown to its owner.
     */
    public function testPasswordsAreUsedAsTyped(): void
    {
        foreach ([3, 4, 5, 6] as $step) {
            $source = self::source('public/install/install-steps/run.step' . $step . '.php');
            $raw = strpos($source, "\$inputData['dbPw'] = (string) filter_input(INPUT_POST, 'dbPw');");
            self::assertGreaterThan((int) strpos($source, '$inputData = dataSanitizerForInstall('), (int) $raw, 'step ' . $step);
        }
        $admin = self::source('public/install/install-steps/run.step4.php');
        self::assertStringContainsString("\$inputData['adminPassword'] = (string) filter_input(INPUT_POST, 'adminPassword');", $admin);
        self::assertStringNotContainsString("filter_var(\$inputData['adminPassword']", $admin);
    }

    public function testTheDataBlockIsEncodedForAScriptElement(): void
    {
        $page = self::source('app/core/install_v2.php');
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }

    public function testEveryLastOperationHasItsName(): void
    {
        require_once self::ROOT . '/app/sources/install_security_logic.php';
        $source = self::source('frontend/src/setup/install.js');
        foreach (installAllowedActions('step6') as $action) {
            self::assertSame(1, preg_match('/^  ' . $action . ": '/m", $source), $action);
        }
    }
}
