<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * @file      InstallEntryPointsAuthorizationTest.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source-contract guard for GHSA-hwm8-qrw4-3q9w.
 *
 * public/install stays reachable over HTTP until an administrator removes it. Its migration
 * scripts used to run for anyone, and a command-line diagnostic printed account data. The
 * runtime gate needs an HTTP session and a database, so it is exercised by
 * tests/Integration/upgrade_wizard_http.php. These tests pin the wiring and make every new
 * file in public/install fail until its authorization model has been decided.
 */
final class InstallEntryPointsAuthorizationTest extends TestCase
{
    private const INSTALL_DIR = __DIR__ . '/../../public/install';

    /** Pages and handlers that check the installer or upgrade wizard session themselves. */
    private const SESSION_CHECKED = [
        'install.php', 'upgrade.php', 'upgrade_ajax.php', 'upgrade_scripts_manager.php',
        'permissions.php', 'cleanup_install.php',
    ];

    /** The disaster recovery page has its own operator session and CSRF token. */
    private const OWN_AUTHORIZATION = ['recovery.php'];

    /** Files included by other scripts that do nothing on their own. */
    private const INCLUDED_ONLY = [
        'tp.functions.php', 'upgrade_manifest.php', 'permissions.view.php', 'recovery.texts.php',
        'kb_dates_migration.php', 'setting_entities_migration.php',
    ];

    /** Legacy endpoint that opens no database connection. */
    private const NO_DATABASE = ['migrate_users_to_v3.php'];

    /** Scripts that refuse every request outside the command line. */
    private const COMMAND_LINE_ONLY = ['diagnose_transparent_recovery.php'];

    private static function read(string $file): string
    {
        $source = file_get_contents(self::INSTALL_DIR . '/' . $file);
        self::assertNotFalse($source, "Unable to read {$file}");

        return str_replace("\r\n", "\n", (string) $source);
    }

    private static function isMigrationScript(string $file): bool
    {
        return str_starts_with($file, 'upgrade_run_') || $file === 'upgrade_operations.php';
    }

    /** @return array<string,array{string}> */
    public static function migrationScripts(): array
    {
        $scripts = [];
        foreach (glob(self::INSTALL_DIR . '/*.php') ?: [] as $path) {
            $file = basename($path);
            if (self::isMigrationScript($file)) {
                $scripts[$file] = [$file];
            }
        }

        return $scripts;
    }

    public function testEveryInstallEntryPointHasADecidedAuthorizationModel(): void
    {
        $known = array_merge(self::SESSION_CHECKED, self::OWN_AUTHORIZATION, self::INCLUDED_ONLY,
            self::NO_DATABASE, self::COMMAND_LINE_ONLY);
        $files = glob(self::INSTALL_DIR . '/*.php') ?: [];
        $this->assertNotEmpty($files, 'public/install has no PHP file');

        foreach ($files as $path) {
            $file = basename($path);
            $this->assertTrue(
                self::isMigrationScript($file) || in_array($file, $known, true),
                "{$file} is reachable over HTTP while public/install exists. Gate it, make it "
                . 'command-line only, or list it here once its authorization has been reviewed.'
            );
        }
    }

    #[DataProvider('migrationScripts')]
    public function testMigrationScriptsLoadTheWizardGateBeforeTheDatabase(string $file): void
    {
        $source = self::read($file);
        $this->assertSame(1, preg_match('/require_once\s[^;]*tp\.functions\.php[\'"]\s*;/', $source, $gate, PREG_OFFSET_CAPTURE),
            "{$file} must load tp.functions.php, which authorizes HTTP calls");
        $this->assertSame(1, preg_match('/mysqli_connect\(|DB::/', $source, $database, PREG_OFFSET_CAPTURE),
            "{$file} no longer opens the database; review this test");
        $this->assertLessThan($database[0][1], $gate[0][1],
            "{$file} must load tp.functions.php before it opens the database");
    }

    public function testTheGateAuthorizesHttpCallsBeforeAnyCheckpointWork(): void
    {
        $source = self::read('tp.functions.php');
        $hook = substr($source, 0, (int) strpos($source, "\nfunction "));

        $this->assertStringContainsString("PHP_SAPI !== 'cli'", $hook);
        $this->assertStringContainsString("str_starts_with(\$wizardScript, 'upgrade_run_')", $hook);
        $this->assertStringContainsString("\$wizardScript === 'upgrade_operations.php'", $hook);
        $authorize = strpos($hook, 'UpgradeWizardCheckpoint::authorize();');
        $this->assertIsInt($authorize, 'the gate must authorize the request at include time');
        $this->assertLessThan((int) strpos($hook, 'UpgradeWizardCheckpoint::connect()'), $authorize);
    }

    /** Only the sign-in may answer a visitor: every other action checks the wizard session first. */
    public function testEveryActionOfTheUpgradeWizardIsAuthorized(): void
    {
        $source = self::read('upgrade_ajax.php');
        $actions = substr($source, (int) strpos($source, 'switch ($post_type) {'));
        // Labels sharing one body stay together
        $count = preg_match_all('/^ {8}case \'([^\']+)\':\n(?! {8}case )(.*?)(?=^ {8}case |\z)/ms', $actions, $cases, PREG_SET_ORDER);
        $this->assertGreaterThan(6, $count);

        foreach ($cases as [, $action, $body]) {
            if ($action === 'step0') {
                continue;
            }
            $guard = $action === 'step1' ? 'if (intval($session_user_granted) !== 1) {' : 'UpgradeWizardCheckpoint::';
            $position = strpos(substr($body, 0, 200), $guard);
            $this->assertIsInt($position, $action . ' runs before the wizard session is checked');
        }
        $this->assertMatchesRegularExpression(
            "/type\s+: \"perform_database_dump\",\s+upgrade_csrf : /",
            self::read('upgrade.php'),
            'the page must send its token with the database dump'
        );
    }

    public function testAuthorizeRequiresTheWizardSessionAndItsCsrfToken(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/upgrade_wizard.php'));
        $start = strpos($source, 'public static function authorize(): void');
        $this->assertIsInt($start);
        $body = substr($source, $start, (int) strpos($source, "\n    }\n", $start) - $start);

        $this->assertStringContainsString("(\$_SESSION['user_granted'] ?? '') !== '1'", $body);
        $this->assertStringContainsString('hash_equals($token, $submitted)', $body);
        $this->assertStringContainsString("\$token === ''", $body);
        $this->assertStringContainsString('self::stop(403', $body);
    }

    public function testTheRecoveryDiagnosticRefusesHttpBeforeLoadingAnything(): void
    {
        $source = self::read('diagnose_transparent_recovery.php');
        $guard = strpos($source, "if (PHP_SAPI !== 'cli') {");

        $this->assertIsInt($guard, 'the diagnostic must refuse HTTP requests');
        $this->assertLessThan((int) strpos($source, 'main.functions.php'), $guard);
    }
}
