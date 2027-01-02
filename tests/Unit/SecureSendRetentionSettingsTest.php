<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 * TeamPass is distributed WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See <https://www.gnu.org/licenses/> for the GNU General Public License.
 * @copyright 2009-2026 Teampass.net
 * @license GPL-3.0
 */

namespace TeamPass\Tests\SecureSendRetentionSettings;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TeampassClasses\Encryption\Encryption;

require_once __DIR__ . '/../../app/sources/secure_send_retention.php';
require_once __DIR__ . '/../../app/sources/secret_settings_logic.php';
require_once __DIR__ . '/../../app/sources/storage_folder_logic.php';
require_once __DIR__ . '/../../app/sources/emails_transport_logic.php';
require_once __DIR__ . '/../../app/sources/setting_value_logic.php';
require_once __DIR__ . '/../../app/sources/maintenance_task_schedule.php';
require_once __DIR__ . '/../../app/sources/mfa_settings.functions.php';

/** Observe only persistence calls made by the real save_option_change handler. */
final class DB
{
    public static array $writes = [];
    public static array $queries = [];
    public static array $journal = [];
    public static bool $existing = false;

    /** Record lookup predicates without booting a configured vault. */
    public static function query(string $sql, mixed ...$values): array
    {
        self::$queries[] = [$sql, $values];
        return [];
    }
    /** Exercise both insertion and update paths. */
    public static function count(): int { return self::$existing ? 1 : 0; }
    /** Record the new policy. */
    public static function insert(string $table, array $row): void { self::$writes[] = [$table, $row]; }
    /** Record the updated policy and its scope. */
    public static function update(string $table, array $row, string $where, mixed ...$values): void
    {
        self::$writes[] = [$table, $row, $where, $values];
    }
}

/** Observe the existing configuration invalidation rather than use live APCu. */
final class ConfigManager
{
    public static int $invalidations = 0;
    /** Count invalidations after successful writes only. */
    public static function invalidateCache(): void { ++self::$invalidations; }
}

/** Provide the real exchange wrapper's minimal session contract. */
final class SessionManager
{
    public static bool $encrypted = false;
    /** Return an isolated session adapter. */
    public static function getSession(): object
    {
        return new class {
            public function get(string $key): string|int
            {
                return $key === 'encryptClientServer' ? (int) SessionManager::$encrypted : 'session';
            }
        };
    }
}

/** Use a non-default prefix without installation secrets. */
function prefixTable(string $table): string { return 'retention_settings_' . $table; }

/** Observe what the journal of the settings receives. */
function pilotJournal(string $batch, int $userId, string $source, string $subject, string $field, ?string $old, ?string $new): void
{
    DB::$journal[] = [$source, $field, $old, $new];
}

/** Execute the production setting handler, not a copy of its validation decisions. */
class SecureSendRetentionSettingsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../app/sources/main.functions.php'));
        foreach (['teampassDecodeJsonPayload', 'prepareExchangedData'] as $function) {
            $start = strpos($source, 'function ' . $function . '(');
            self::assertIsInt($start, 'Missing function ' . $function . '( in app/sources/main.functions.php');
            $closingBrace = strpos($source, "\n}", $start);
            self::assertIsInt($closingBrace, 'Missing closing brace for ' . $function . ' in app/sources/main.functions.php');
            $end = $closingBrace + 2;
            eval('namespace ' . __NAMESPACE__ . '; use TeampassClasses\\Encryption\\Encryption;' . substr($source, $start, $end - $start));
        }
    }

    private function request(mixed $value, bool $encrypted = false, string $key = 'session', string $field = 'secure_send_audit_retention_days'): array
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/admin.queries.php');
        $start = strpos($source, "case 'save_option_change':");
        self::assertIsInt($start, "Missing case 'save_option_change': in app/sources/admin.queries.php");
        $end = strpos($source, "case 'get_values_for_statistics':", $start);
        self::assertIsInt($end, "Missing case 'get_values_for_statistics': in app/sources/admin.queries.php");
        self::assertGreaterThan($start, $end, "case 'get_values_for_statistics': must follow save_option_change in app/sources/admin.queries.php");
        $handler = substr($source, $start, $end - $start);
        $handler = str_replace(["require_once 'main.functions.php';", "require_once __DIR__ . '/secure_send_retention.php';", "require_once __DIR__ . '/emails_transport_logic.php';", "require_once __DIR__ . '/setting_value_logic.php';", "require_once __DIR__ . '/maintenance_task_schedule.php';"], '', $handler);
        SessionManager::$encrypted = $encrypted;
        $session = SessionManager::getSession();
        $lang = new class {
            public function get(string $key): string { return $key; }
        };
        $SETTINGS = [];
        $post_key = $key;
        $post_data = json_encode(['field' => $field, 'value' => $value], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($encrypted) {
            $post_data = Encryption::encrypt($post_data, 'session');
        }
        DB::$queries = DB::$writes = DB::$journal = [];
        ConfigManager::$invalidations = 0;
        ob_start();
        try {
            eval('namespace ' . __NAMESPACE__ . '; use InvalidArgumentException; switch (\'save_option_change\') {' . $handler . '}');
            return prepareExchangedData((string) ob_get_contents(), 'decode');
        } finally {
            ob_end_clean();
        }
    }

    public function testValidPoliciesUseExistingPersistenceAndInvalidateCache(): void
    {
        foreach ([false, true] as $encrypted) {
            foreach ([false, true] as $existing) {
                DB::$existing = $existing;
                foreach ([0, '30', '36500', ' 90 '] as $value) {
                    self::assertFalse($this->request($value, $encrypted)['error']);
                    self::assertCount(1, DB::$writes);
                    self::assertSame((string) (int) $value, DB::$writes[0][1]['valeur']);
                    self::assertSame('retention_settings_misc', DB::$writes[0][0]);
                    self::assertSame(1, ConfigManager::$invalidations);
                    self::assertSame([['settings', 'secure_send_audit_retention_days', null, (string) (int) $value]], DB::$journal);
                }
            }
        }
    }

    public function testInvalidRawValuesAndWrongSessionKeyCannotWrite(): void
    {
        foreach ([false, true] as $encrypted) {
            foreach ([null, false, true, [], ['30'], 1.0, -1, '-1', '', '01', '1e2', '36501'] as $value) {
                self::assertTrue($this->request($value, $encrypted)['error']);
                self::assertSame([], DB::$queries);
                self::assertSame([], DB::$writes);
                self::assertSame([], DB::$journal);
                self::assertSame(0, ConfigManager::$invalidations);
            }
            self::assertTrue($this->request('30', $encrypted, 'wrong-key')['error']);
            self::assertSame([], DB::$writes);
        }
    }

    public function testExistingEndpointKeepsSessionAndAdminChecksAheadOfSave(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/admin.queries.php');
        self::assertStringContainsString("\$checkUserAccess->checkSession() === false || \$checkUserAccess->userAccessPage('admin') === false", $source);
        self::assertLessThan(strpos($source, "case 'save_option_change':"), strpos($source, "\$checkUserAccess->userAccessPage('admin')"));
    }

    /** A stale settings page cannot bypass atomic profile validation through generic autosave. */
    public function testEmailProfileFieldsCannotUseGenericAutosave(): void
    {
        foreach (emailTransportSettingNames() as $field) {
            self::assertTrue($this->request('unsafe-value', false, 'session', $field)['error']);
            self::assertSame([], DB::$queries);
            self::assertSame([], DB::$writes);
        }
    }

    /** A schedule read by the command-line scheduler is refused before any write. */
    public function testMaintenanceTaskSchedulesAreValidatedBeforeWriting(): void
    {
        foreach (maintenanceTaskSettingNames() as $field) {
            foreach (['output;$(id)', 'output;10:00', 'daily;', 'monthly;10:00', ['daily;10:00'], null] as $value) {
                $answer = $this->request($value, field: $field);
                self::assertTrue($answer['error']);
                self::assertSame('task_schedule_invalid', $answer['message']);
                self::assertSame([], DB::$writes);
            }
            foreach (['', 'hourly;00:15', 'daily;10:00', 'monthly;10:00;15', 'sunday;23:59'] as $value) {
                self::assertFalse($this->request($value, field: $field)['error']);
                self::assertCount(1, DB::$writes);
            }
        }
    }

    /** Changing diagnostics writes only that setting and preserves transport tokens/revision. */
    public function testEmailDebugAutosavesWithoutWritingTheTransportProfile(): void
    {
        self::assertNotContains('email_debug_level', emailTransportSettingNames());
        foreach ([false, true] as $encrypted) {
            foreach ([false, true] as $existing) {
                DB::$existing = $existing;
                foreach (['0', '1', '2', '3', '4'] as $level) {
                    self::assertFalse($this->request($level, $encrypted, 'session', 'email_debug_level')['error']);
                    self::assertCount(1, DB::$writes);
                    self::assertSame($level, DB::$writes[0][1]['valeur']);
                    self::assertSame(['admin', 'email_debug_level'], DB::$queries[0][1]);
                    self::assertCount(1, DB::$queries);
                    if ($existing) {
                        self::assertSame(['admin', 'email_debug_level'], DB::$writes[0][3]);
                    } else {
                        self::assertSame('email_debug_level', DB::$writes[0][1]['intitule']);
                    }
                    self::assertSame(1, ConfigManager::$invalidations);
                }
            }
        }
    }

    /** Malformed diagnostic levels and the wrong session key cannot reach persistence. */
    public function testEmailDebugRejectsInvalidValuesAndSessionKeys(): void
    {
        foreach ([null, true, false, [], ['1'], -1, '5', '01', 1.5, '1e0'] as $value) {
            self::assertTrue($this->request($value, false, 'session', 'email_debug_level')['error']);
            self::assertSame([], DB::$writes);
            self::assertSame([], DB::$queries);
        }
        self::assertTrue($this->request('2', false, 'wrong-key', 'email_debug_level')['error']);
        self::assertSame([], DB::$writes);
    }
}
