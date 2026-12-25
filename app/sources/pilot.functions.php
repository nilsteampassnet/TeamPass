<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * Data and actions of the control centre of the administrators (app/core/admin_v2.php). The rules are in
 * pilot_logic.php.
 *
 * @file      pilot.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_logic.php';
require_once __DIR__ . '/pilot_views_logic.php';
require_once __DIR__ . '/secret_settings_logic.php';
require_once __DIR__ . '/server_info.functions.php';

/** Seconds during which what the logs say is not read again. */
const PILOT_USE_LIFETIME = 900;
/** Displays of passwords read at most. */
const PILOT_MOST_SHOWN = 20000;
/** Settings the journal never holds, besides tpSecretSettingNames(). */
const PILOT_KEPT_OUT = ['bck_script_passkey', 'browser_extension_key', 'duo_ikey', 'duo_skey', 'oauth2_client_token'];
/** Pages of the administration by group, as in the menu of public/index.php: page => language key. */
const PILOT_PAGES = [
    'menu_access' => ['users' => 'users', 'roles' => 'roles', 'folders' => 'folders'],
    'menu_governance' => ['reviews' => 'access_reviews', 'reports' => 'compliance_reports'],
    'menu_configuration' => ['options' => 'options', 'fields' => 'fields', 'emails' => 'emails', 'emails_templates' => 'emails_templates', 'uploads' => 'uploads'],
    'menu_authentication' => ['2fa' => 'mfa_short', 'ldap' => 'ldap', 'oauth' => 'oauth', 'api' => 'api'],
    'menu_operations' => ['tasks' => 'tasks', 'backups' => 'backups', 'utilities.database' => 'database', 'import' => 'import', 'utilities.deletion' => 'deletion', 'admin_lapr' => 'lapr_admin'],
    'menu_supervision' => ['statistics' => 'statistics', 'utilities.logs' => 'logs', 'utilities.health' => 'system_health', 'tools' => 'tools'],
];

/**
 * Statements creating the tables of the control centre, run by the installer and by the upgrade.
 *
 * settings_journal: what a setting held before, who changed it. pilot_state: choices of an administrator
 * (user_id) and what the instance shares (user_id 0).
 *
 * @param string $prefix Prefix of the tables
 *
 * @return array{settings_journal: string, pilot_state: string}
 */
function pilotSchemaSql(string $prefix): array
{
    return [
        'settings_journal' => 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'settings_journal` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `batch` varchar(32) NOT NULL,
            `created_at` int(10) unsigned NOT NULL,
            `user_id` int(10) unsigned NOT NULL,
            `source` varchar(20) NOT NULL,
            `subject` varchar(60) NOT NULL DEFAULT \'\',
            `field` varchar(100) NOT NULL,
            `old_value` mediumtext DEFAULT NULL,
            `new_value` mediumtext DEFAULT NULL,
            `undone_at` int(10) unsigned DEFAULT NULL,
            `undone_by` int(10) unsigned DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_settings_journal_batch` (`batch`),
            KEY `idx_settings_journal_created` (`created_at`)
        ) CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'pilot_state' => 'CREATE TABLE IF NOT EXISTS `' . $prefix . 'pilot_state` (
            `user_id` int(10) unsigned NOT NULL DEFAULT 0,
            `name` varchar(30) NOT NULL,
            `value` mediumtext NOT NULL,
            `updated_at` int(10) unsigned NOT NULL,
            PRIMARY KEY (`user_id`, `name`)
        ) CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ];
}

/**
 * Tell whether the tables exist: files can be updated before the database.
 *
 * @return bool
 */
function pilotIsInstalled(): bool
{
    return (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN %ls',
        [prefixTable('settings_journal'), prefixTable('pilot_state')]
    ) === 2;
}

/**
 * Something kept for an administrator, or for the instance.
 *
 * @param int    $userId Administrator, 0 for the instance
 * @param string $name   Name of the value
 *
 * @return array<string, mixed>
 */
function pilotRemembered(int $userId, string $name): array
{
    $value = json_decode((string) DB::queryFirstField(
        'SELECT value FROM ' . prefixTable('pilot_state') . ' WHERE user_id = %i AND name = %s',
        $userId,
        $name
    ), true);

    return is_array($value) === true ? $value : [];
}

/**
 * Keeps something for an administrator, or for the instance.
 *
 * @param int                  $userId Administrator, 0 for the instance
 * @param string               $name   Name of the value
 * @param array<string, mixed> $value  Forgotten when empty
 */
function pilotRemember(int $userId, string $name, array $value): void
{
    if ($value === []) {
        DB::delete(prefixTable('pilot_state'), 'user_id = %i AND name = %s', $userId, $name);
        return;
    }
    DB::replace(prefixTable('pilot_state'), [
        'user_id' => $userId,
        'name' => $name,
        'value' => (string) json_encode($value),
        'updated_at' => time(),
    ]);
}

/**
 * Counts a page opened by an administrator: this is how the kind of administrator is deduced. Only the
 * number of visits is kept, halved now and then so that habits can change.
 *
 * @param int    $userId Administrator
 * @param string $page   Page
 */
function pilotCountVisit(int $userId, string $page): void
{
    if (in_array($page, array_merge(...array_map('array_keys', array_values(PILOT_PAGES))), true) === false) {
        return;
    }
    try {
        $visits = array_map('intval', pilotRemembered($userId, 'visits'));
        $visits[$page] = ($visits[$page] ?? 0) + 1;
        if (array_sum($visits) > 200) {
            $visits = array_filter(array_map(static fn (int $number): int => intdiv($number, 2), $visits));
        }
        pilotRemember($userId, 'visits', $visits);
    } catch (Throwable) {
        // The page asked for matters more than this count
    }
}

/**
 * Writes in the journal what a setting held. Never a secret, and never at the price of the change itself.
 *
 * @param string      $batch   Changes made together
 * @param int         $userId  Who
 * @param string      $source  'settings', 'pilot'
 * @param string      $subject What it was about: a decision, or empty
 * @param string      $field   Setting, or an action starting with @
 * @param string|null $old     Value before, null when there was none
 * @param string|null $new     Value after
 */
function pilotJournal(string $batch, int $userId, string $source, string $subject, string $field, ?string $old, ?string $new): void
{
    if ($old === $new || in_array($field, array_merge(tpSecretSettingNames(), PILOT_KEPT_OUT), true) === true) {
        return;
    }
    try {
        DB::insert(prefixTable('settings_journal'), [
            'batch' => $batch,
            'created_at' => time(),
            'user_id' => $userId,
            'source' => $source,
            'subject' => mb_substr($subject, 0, 60),
            'field' => mb_substr($field, 0, 100),
            'old_value' => $old,
            'new_value' => $new,
        ]);
    } catch (Throwable) {
        // The table comes with the upgrade of the database
    }
}

/**
 * Value of a setting as stored, null when it does not exist.
 *
 * @param string $field Setting
 *
 * @return string|null
 */
function pilotStoredSetting(string $field): ?string
{
    $row = DB::queryFirstRow('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', $field);

    return $row === null ? null : (string) $row['valeur'];
}

/**
 * Writes a setting, or removes it when it did not exist before.
 *
 * @param string      $field Setting of PILOT_SETTINGS
 * @param string|null $value Value
 */
function pilotStoreSetting(string $field, ?string $value): void
{
    if (in_array($field, PILOT_SETTINGS, true) === false) {
        throw new InvalidArgumentException('Setting out of reach of the control centre: ' . $field);
    }
    if ($value === null) {
        DB::delete(prefixTable('misc'), 'type = %s AND intitule = %s', 'admin', $field);
    } elseif (pilotStoredSetting($field) === null) {
        DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => $field, 'valeur' => $value, 'created_at' => time()]);
    } else {
        DB::update(prefixTable('misc'), ['valeur' => $value, 'updated_at' => time()], 'type = %s AND intitule = %s', 'admin', $field);
    }
    if (str_starts_with($field, 'inactive_users_mgmt_') === true) {
        // The scheduler computes its next run again
        DB::update(prefixTable('misc'), ['valeur' => '0', 'updated_at' => time()], 'type = %s AND intitule = %s', 'admin', 'inactive_users_mgmt_next_run_at');
    }
}

/**
 * Texts in the language of the administrator. `#name#` is replaced by the value of `name`.
 *
 * @param Language $lang Language
 *
 * @return callable(string, array<string, string|int>=): string
 */
function pilotSay(Language $lang): callable
{
    return static function (string $key, array $values = []) use ($lang): string {
        $marks = [];
        foreach ($values as $name => $value) {
            $marks['#' . $name . '#'] = (string) $value;
        }

        return strtr((string) $lang->get($key), $marks);
    };
}

/**
 * What the logs say of the last days, by account id. Read again every quarter of an hour at most.
 *
 * @param int $now Current time
 *
 * @return array<string, mixed>
 */
function pilotUse(int $now): array
{
    $kept = pilotRemembered(0, 'use');
    if ((int) ($kept['at'] ?? 0) > $now - PILOT_USE_LIFETIME && (int) ($kept['at'] ?? 0) <= $now) {
        return $kept;
    }
    $from = $now - PILOT_DAYS * 86400;
    $use = ['at' => $now, 'api' => [], 'prints' => [], 'opened' => []];

    $first = (int) DB::queryFirstField('SELECT MIN(CAST(date AS UNSIGNED)) FROM ' . prefixTable('log_system') . ' WHERE CAST(date AS UNSIGNED) > 0');
    $use['covered'] = $first === 0 ? 0 : min(PILOT_DAYS, (int) ceil(($now - $first) / 86400));

    foreach (DB::query(
        'SELECT qui, type, COUNT(*) AS times, MAX(CAST(date AS UNSIGNED)) AS last
        FROM ' . prefixTable('log_system') . '
        WHERE CAST(date AS UNSIGNED) >= %i AND ((type = %s AND field_1 LIKE %s) OR type = %s)
        GROUP BY qui, type',
        $from,
        'user_connection',
        '%tp_src=api%',
        'pdf_export'
    ) as $row) {
        if ($row['type'] === 'pdf_export') {
            $use['prints'][(int) $row['qui']] = (int) $row['times'];
        } else {
            $use['api'][(int) $row['qui']] = (int) $row['last'];
        }
    }
    // An export writes a line for each item, all at the same time
    foreach (DB::query(
        'SELECT id_user,
            COUNT(DISTINCT CASE WHEN action = %s THEN date END) AS prints,
            MAX(CASE WHEN raison LIKE %s THEN CAST(date AS UNSIGNED) ELSE 0 END) AS api,
            COUNT(DISTINCT CASE WHEN action IN %ls THEN id_item END) AS opened
        FROM ' . prefixTable('log_items') . '
        WHERE CAST(date AS UNSIGNED) >= %i
        GROUP BY id_user',
        'at_export',
        '%tp_src=api%',
        ['at_password_shown', 'at_password_shown_edit_form', 'at_password_copied'],
        $from
    ) as $row) {
        $id = (int) $row['id_user'];
        $use['prints'][$id] = max($use['prints'][$id] ?? 0, (int) $row['prints']);
        $use['api'][$id] = max($use['api'][$id] ?? 0, (int) $row['api']);
        $use['opened'][$id] = (int) $row['opened'];
    }
    foreach (DB::query('SELECT user_id, MAX(COALESCE(last_used_at, created_at)) AS last FROM ' . prefixTable('api_sessions') . ' WHERE COALESCE(last_used_at, created_at) >= %i GROUP BY user_id', $from) as $row) {
        $use['api'][(int) $row['user_id']] = max($use['api'][(int) $row['user_id']] ?? 0, (int) $row['last']);
    }
    $use['api'] = array_filter($use['api']);
    $use['prints'] = array_filter($use['prints']);

    $use['links'] = array_map(static fn (array $row): array => [
        'person' => (int) $row['originator'],
        'at' => (int) $row['created'],
        'hours' => $row['revealed'] === null ? null : round(max(0, (int) $row['revealed'] - (int) $row['created']) / 3600, 2),
        'closed' => (int) $row['closed'] === 1,
    ], DB::query(
        'SELECT originator, created_at AS created,
            MIN(CASE WHEN event = %s THEN occurred_at END) AS revealed,
            MAX(CASE WHEN event IN %ls THEN 1 ELSE 0 END) AS closed
        FROM ' . prefixTable('secure_send_audit') . '
        WHERE created_at >= %i
        GROUP BY send_id, originator, created_at',
        'revealed',
        ['revoked', 'invalidated', 'expired'],
        $from
    ));

    // The most recent ones, then put back in order
    $use['shown'] = pilotShownChains(array_map(static fn (array $row): array => [
        'person' => (int) $row['id_user'],
        'item' => (int) $row['id_item'],
        'at' => (int) $row['at'],
    ], DB::query(
        'SELECT id_user, id_item, at FROM (
            SELECT id_user, id_item, CAST(date AS UNSIGNED) AS at
            FROM ' . prefixTable('log_items') . '
            WHERE action IN %ls AND CAST(date AS UNSIGNED) >= %i AND (raison IS NULL OR raison NOT LIKE %s)
            ORDER BY increment_id DESC
            LIMIT %i
        ) AS recent
        ORDER BY id_user, id_item, at',
        ['at_password_shown', 'at_password_shown_edit_form'],
        $from,
        '%tp_src=api%',
        PILOT_MOST_SHOWN
    )));
    pilotRemember(0, 'use', $use);

    return $use;
}

/**
 * Sign-ins, refusals and events of the last 24 hours, by hour.
 *
 * @param int                                                  $now Current time
 * @param callable(string, array<string, string|int>=): string $say Text of a language key
 *
 * @return array{hours: array<int, array<string, mixed>>, signed: int, signedApi: int, refused: int}
 */
function pilotLastDay(int $now, callable $say): array
{
    $start = (int) strtotime(date('Y-m-d H:00:00', $now)) - 23 * 3600;
    $hours = [];
    for ($index = 0; $index < 24; ++$index) {
        $hours[$index] = ['hour' => (int) date('G', $start + $index * 3600), 'ok' => 0, 'refused' => 0, 'events' => []];
    }
    $day = ['signed' => 0, 'signedApi' => 0, 'refused' => 0];
    foreach (DB::query(
        'SELECT FLOOR((CAST(date AS SIGNED) - %i) / 3600) AS slot, type, (field_1 LIKE %s) AS api, COUNT(*) AS times
        FROM ' . prefixTable('log_system') . '
        WHERE CAST(date AS UNSIGNED) >= %i AND CAST(date AS UNSIGNED) <= %i
            AND (type = %s OR (type = %s AND label NOT LIKE %s))
        GROUP BY slot, type, api',
        $start,
        '%tp_src=api%',
        $start,
        $now,
        'failed_auth',
        'user_connection',
        '%disconnect%'
    ) as $row) {
        $slot = min(23, max(0, (int) $row['slot']));
        $times = (int) $row['times'];
        if ($row['type'] === 'failed_auth') {
            $hours[$slot]['refused'] += $times;
            $day['refused'] += $times;
            continue;
        }
        $hours[$slot]['ok'] += $times;
        $day['signed'] += $times;
        $day['signedApi'] += (int) $row['api'] === 1 ? $times : 0;
    }
    $icons = [
        'database_backup' => ['archive', 'pilot_event_backup'],
        'externalized_backup' => ['cloud-upload', 'pilot_event_copy'],
        'file_integrity_scan' => ['file-check', 'pilot_event_files'],
        'inactive_users_housekeeping' => ['moon', 'pilot_event_away'],
        'lapr_rotation' => ['server-cog', 'pilot_event_rotation'],
        'create_user_keys' => ['key-round', 'pilot_event_keys'],
    ];
    foreach (DB::query(
        'SELECT process_type, CAST(finished_at AS UNSIGNED) AS at, status FROM ' . prefixTable('background_tasks') . '
        WHERE process_type IN %ls AND CAST(finished_at AS UNSIGNED) >= %i AND CAST(finished_at AS UNSIGNED) <= %i
        ORDER BY increment_id DESC LIMIT 200',
        array_keys($icons),
        $start,
        $now
    ) as $row) {
        [$icon, $text] = $icons[$row['process_type']];
        $failed = $row['status'] === 'failed';
        $event = ['icon' => 'i-lucide-' . ($failed ? 'triangle-alert' : $icon), 'text' => $say($text . ($failed ? '_failed' : ''))];
        $slot = min(23, max(0, intdiv((int) $row['at'] - $start, 3600)));
        if (in_array($event, $hours[$slot]['events'], true) === false) {
            $hours[$slot]['events'][] = $event;
        }
    }

    return ['hours' => $hours] + $day;
}

/**
 * Address that failed to sign in the most since yesterday. An address somebody signed in from is never named:
 * behind a proxy, it is everybody's.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param int                  $now      Current time
 *
 * @return array{ip: string, tries: int, logins: int}|null
 */
function pilotAttacker(array $SETTINGS, int $now): ?array
{
    $rules = teampassLoadNetworkAclRules(true);
    foreach (DB::query(
        'SELECT qui, COUNT(*) AS tries, COUNT(DISTINCT field_1) AS logins FROM ' . prefixTable('log_system') . '
        WHERE type = %s AND CAST(date AS UNSIGNED) >= %i
        GROUP BY qui HAVING COUNT(*) >= %i ORDER BY tries DESC LIMIT 10',
        'failed_auth',
        $now - 86400,
        PILOT_MIN_REFUSED
    ) as $row) {
        $ip = (string) $row['qui'];
        if (teampassIsValidIpv4($ip) === false || $ip === getClientIpServer()) {
            continue;
        }
        $known = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE user_ip = %s', $ip) > 0;
        foreach (array_merge($rules['whitelist'], $rules['blacklist']) as $rule) {
            $known = $known || teampassIpv4MatchesRule($ip, (string) $rule['rule_definition']);
        }
        if ($known === false) {
            return ['ip' => $ip, 'tries' => (int) $row['tries'], 'logins' => (int) $row['logins']];
        }
    }

    return null;
}

/**
 * Closed account whose shared passwords were not marked to be changed.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param int                  $now      Current time
 *
 * @return array{id: int, name: string, items: int, flagged: int, ids: array<int, int>}|null
 */
function pilotLeaver(array $SETTINGS, int $now): ?array
{
    if ((int) ($SETTINGS['leaver_risk_enabled'] ?? 0) !== 1) {
        return null;
    }
    require_once __DIR__ . '/leaver.functions.php';
    foreach (DB::query(
        'SELECT id, name, lastname, login FROM ' . prefixTable('users') . '
        WHERE disabled = 1 AND deleted_at IS NULL AND admin = 0 AND CAST(updated_at AS UNSIGNED) >= %i AND id NOT IN %li
        ORDER BY CAST(updated_at AS UNSIGNED) DESC LIMIT 5',
        $now - 60 * 86400,
        teampassGetSystemAccountIds()
    ) as $row) {
        $items = leaverRiskSharedItems((int) $row['id']);
        $left = array_filter($items, static fn (array $item): bool => empty($item['flagged_at']) === true);
        if ($left !== []) {
            return [
                'id' => (int) $row['id'], 'name' => pilotPersonName($row), 'items' => count($left), 'flagged' => count($items) - count($left),
                'ids' => array_values(array_map(static fn (array $item): int => (int) $item['item_id'], $left)),
            ];
        }
    }

    return null;
}

/**
 * Name of an account as plain text: the table holds it escaped.
 *
 * @param array<string, mixed> $row name, lastname, login
 *
 * @return string
 */
function pilotPersonName(array $row): string
{
    $name = trim($row['name'] . ' ' . $row['lastname']);

    return html_entity_decode($name === '' ? (string) $row['login'] : $name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * State of the server and of what works around TeamPass.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 * @param int                  $now      Current time
 *
 * @return array<string, mixed>
 */
function pilotServer(array $SETTINGS, Language $lang, int $now): array
{
    require_once __DIR__ . '/admin_dashboard.functions.php';
    require_once __DIR__ . '/emails_transport_logic.php';
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    $health = teampassGetSystemHealthOverview($SETTINGS, $lang);
    $number = static fn (float $value, int $decimals): string => rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    $bytes = static fn (float $mega): string => $mega >= 1024 ? $number($mega / 1024, 1) . ' GB' : $number($mega, 0) . ' MB';

    $cron = (int) DB::queryFirstField('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'admin', 'last_cron_exec');
    $backup = adminDashboardLastBackupTime();
    $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
    $memory = tpGetMemInfo();
    $disk = tpGetDiskInfo([TEAMPASS_ROOT])[0] ?? null;

    $start = microtime(true);
    $version = (string) DB::queryFirstField('SELECT VERSION()');
    $latency = (microtime(true) - $start) * 1000;
    $size = (float) DB::queryFirstField('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()');

    $tasks = DB::queryFirstRow(
        'SELECT
            SUM(CASE WHEN is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls) THEN 1 ELSE 0 END) AS waiting,
            SUM(CASE WHEN is_in_progress = 0 AND (finished_at IS NULL OR finished_at IN %ls) AND process_type IN %ls THEN 1 ELSE 0 END) AS mails,
            SUM(CASE WHEN status = %s AND CAST(finished_at AS UNSIGNED) >= %i THEN 1 ELSE 0 END) AS failed,
            SUM(CASE WHEN CAST(created_at AS UNSIGNED) >= %i AND CAST(started_at AS UNSIGNED) > CAST(created_at AS UNSIGNED) + 180 AND next_attempt_at = 0 THEN 1 ELSE 0 END) AS waited
        FROM ' . prefixTable('background_tasks'),
        ['', '0'],
        ['', '0'],
        ['send_email', 'secure_send_email'],
        'failed',
        $now - 86400,
        $now - 7 * 86400
    ) ?? [];

    $linux = null;
    $linuxFailed = 0;
    if ($isOn('lapr_enabled') === true) {
        $linux = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . ' WHERE status = %s', 'active');
        $linuxFailed = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . ' WHERE status <> %s AND last_rotation_status = %s', 'deleted', 'failure');
    }

    $files = $health['file_integrity'];
    $pause = adminDashboardMaintenanceState();

    return [
        // Null when TeamPass is open, otherwise what forbids to open it again, '' when nothing does
        'pause' => $pause['enabled'] ? $pause['lock'] : null,
        // The files of a former version are not altered ones
        'altered' => $files['has_result'] && $files['stale'] === false && $files['running'] === false
            ? (int) ($files['counts']['modified'] ?? 0) + (int) ($files['counts']['missing'] ?? 0)
            : 0,
        'online' => (int) $health['sessions']['count'],
        'keyIsFine' => $health['encryption']['status'] !== 'danger',
        'cronAge' => $cron > 0 ? max(0, $now - $cron) : null,
        'backupAt' => $backup,
        'backupDays' => adminDashboardBackupAge($backup, $now)['days'],
        'backupDate' => $backup > 0 ? date(($SETTINGS['date_format'] ?? 'd/m/Y') . ' H:i', $backup) : '',
        'backupPlanned' => (int) DB::queryFirstField('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s', 'settings', 'bck_scheduled_enabled') === 1,
        'cores' => tpGetCpuCores(),
        'load' => $load === false ? '–' : $number((float) $load[0], 2),
        'memory' => $bytes((float) $memory['total_mb']),
        'disk' => $disk === null ? '–' : $bytes((float) $disk['free_gb'] * 1024),
        'fpm' => PHP_SAPI === 'fpm-fcgi',
        'base' => (stripos($version, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . (preg_match('/^\d+\.\d+/', $version, $short) === 1 ? $short[0] : ''),
        'latency' => $number($latency, 1) . ' ms',
        'size' => $bytes($size / 1048576),
        'parallel' => max(1, (int) ($SETTINGS['max_parallel_tasks'] ?? 2)),
        'queue' => (int) ($tasks['waiting'] ?? 0),
        'failed' => (int) ($tasks['failed'] ?? 0),
        'waited' => (int) ($tasks['waited'] ?? 0),
        'mail' => emailTransportIsConfigured($SETTINGS) ? (['smtp' => 'SMTP', 'microsoft_graph' => 'Microsoft Graph', 'gmail_api' => 'Gmail'][(string) ($SETTINGS['email_transport'] ?? 'smtp')] ?? '') : '',
        'mailWaiting' => (int) ($tasks['mails'] ?? 0),
        'directory' => implode(', ', array_filter([$isOn('ldap_mode') ? 'LDAP' : '', $isOn('oauth2_enabled') ? 'OAuth2' : ''])),
        'api' => $isOn('api'),
        'apiHttps' => $isOn('api_require_https'),
        'linux' => $linux,
        'linuxFailed' => $linuxFailed,
        'live' => $health['websocket']['enabled'] === false ? 'off' : ($health['websocket']['status'] === 'success' ? 'on' : 'down'),
        'liveAddress' => ($SETTINGS['websocket_host'] ?? '127.0.0.1') . ':' . ($SETTINGS['websocket_port'] ?? '8080'),
        'redis' => pilotRedisState($SETTINGS),
        'redisAddress' => ($SETTINGS['redis_host'] ?? '127.0.0.1') . ':' . ($SETTINGS['redis_port'] ?? '6379'),
        'gcm' => in_array('aes-256-gcm', openssl_get_cipher_methods(), true),
        'written' => $isOn('aes_v2_write_enabled'),
        'syslog' => $isOn('syslog_enable'),
    ];
}

/**
 * What Redis is to this instance. It must answer without a password: SessionManager sends none.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string 'absent', 'ready' (answers, unused), 'on' or 'down' (chosen, no answer)
 */
function pilotRedisState(array $SETTINGS): string
{
    $chosen = (int) ($SETTINGS['redis_session_enabled'] ?? 0) === 1;
    $answers = false;
    if (extension_loaded('redis') === true) {
        try {
            $redis = new Redis();
            $answers = @$redis->connect((string) ($SETTINGS['redis_host'] ?? '127.0.0.1'), (int) ($SETTINGS['redis_port'] ?? 6379), 0.5)
                && in_array($redis->ping(), [true, '+PONG', 'PONG'], true);
            $redis->close();
        } catch (Throwable) {
            $answers = false;
        }
    }

    return $chosen ? ($answers ? 'on' : 'down') : ($answers ? 'ready' : 'absent');
}

/**
 * Everything the rules rest on.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotFacts(array $SETTINGS, Language $lang): array
{
    require_once __DIR__ . '/webauthn_login_logic.php';
    require_once __DIR__ . '/admin_notices.functions.php';
    $now = time();
    $use = pilotUse($now);

    $roles = [];
    foreach (DB::query('SELECT id, title FROM ' . prefixTable('roles_title') . ' ORDER BY title') as $row) {
        $roles[(int) $row['id']] = html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $held = [];
    foreach (DB::query('SELECT DISTINCT user_id, role_id FROM ' . prefixTable('users_roles')) as $row) {
        if (isset($roles[(int) $row['role_id']])) {
            $held[(int) $row['user_id']][] = (int) $row['role_id'];
        }
    }
    $passkeys = webauthnLoginMode($SETTINGS) === TP_WEBAUTHN_LOGIN_MODE_DISABLED
        ? []
        : array_map('intval', DB::queryFirstColumn('SELECT DISTINCT user_id FROM ' . prefixTable('user_webauthn_credentials')));
    $allowed = array_map('intval', DB::queryFirstColumn('SELECT user_id FROM ' . prefixTable('api') . ' WHERE type = %s AND enabled = 1 AND user_id IS NOT NULL', 'user'));

    $people = [];
    foreach (DB::query(
        'SELECT id, name, lastname, login, admin, mfa_enabled, last_connexion, created_at, auth_type,
            (COALESCE(ga, "") <> "" AND otp_provided = 1) AS has_otp, COALESCE(yubico_user_id, "") <> "" AS has_yubico
        FROM ' . prefixTable('users') . '
        WHERE disabled = 0 AND deleted_at IS NULL AND id NOT IN %li
        ORDER BY id',
        teampassGetSystemAccountIds()
    ) as $row) {
        $id = (int) $row['id'];
        $seen = max((int) $row['last_connexion'], $use['api'][$id] ?? 0) ?: (int) $row['created_at'];
        $people[$id] = [
            'id' => $id,
            'name' => pilotPersonName($row),
            'login' => (string) $row['login'],
            'roles' => $held[$id] ?? [],
            'admin' => (int) $row['admin'] === 1,
            'mfa' => (int) $row['mfa_enabled'] === 1,
            'factor' => in_array($id, $passkeys, true)
                || ((int) ($SETTINGS['google_authentication'] ?? 0) === 1 && (int) $row['has_otp'] === 1)
                || ((int) ($SETTINGS['yubico_authentication'] ?? 0) === 1 && (int) $row['has_yubico'] === 1),
            // Unknown when the account has no date at all
            'away' => $seen > 0 ? max(0, intdiv($now - $seen, 86400)) : 0,
            'auth' => (string) ($row['auth_type'] ?? '') === '' ? 'local' : (string) $row['auth_type'],
            'api' => isset($use['api'][$id]),
            'apiAllowed' => in_array($id, $allowed, true) && (int) $row['admin'] !== 1,
            'prints' => $use['prints'][$id] ?? 0,
        ];
    }

    // The roles whose members opened the most passwords
    $opened = [];
    foreach ($people as $id => $person) {
        foreach ($person['roles'] as $role) {
            $opened[$role] = ($opened[$role] ?? 0) + ($use['opened'][$id] ?? 0);
        }
    }
    arsort($opened);

    $locked = [];
    foreach (DB::queryFirstColumn('SELECT DISTINCT value FROM ' . prefixTable('auth_failures') . ' WHERE source = %s AND unlock_at > NOW()', 'login') as $login) {
        foreach ($people as $person) {
            if (strcasecmp($person['login'], (string) $login) === 0) {
                $locked[] = ['login' => (string) $login, 'name' => $person['name']];
            }
        }
    }

    $review = (int) ($SETTINGS['access_reviews_enabled'] ?? 0) !== 1 ? null : DB::queryFirstRow(
        'SELECT r.label, COUNT(i.id) AS total, SUM(CASE WHEN i.decision = %s THEN 1 ELSE 0 END) AS pending
        FROM ' . prefixTable('access_reviews') . ' AS r
        INNER JOIN ' . prefixTable('access_review_items') . ' AS i ON i.review_id = r.id
        WHERE r.status = %s
        GROUP BY r.id, r.label
        HAVING pending > 0
        ORDER BY r.id DESC LIMIT 1',
        'pending',
        'open'
    );
    $known = static fn (array $entry): bool => isset($people[$entry['person']]);

    return [
        'now' => $now,
        'readAt' => (int) $use['at'],
        'covered' => (int) $use['covered'],
        'people' => $people,
        'roles' => $roles,
        'sensitiveRoles' => array_slice(array_keys(array_filter($opened)), 0, 2),
        'links' => array_values(array_filter($use['links'], $known)),
        'shown' => array_values(array_filter($use['shown'], $known)),
        'locked' => $locked,
        'attacker' => pilotAttacker($SETTINGS, $now),
        'leaver' => pilotLeaver($SETTINGS, $now),
        'review' => $review === null ? null : [
            'label' => html_entity_decode((string) $review['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'total' => (int) $review['total'],
            'pending' => (int) $review['pending'],
        ],
        // What an administrator has to finish. The advice for a new instance is deduced here from its use.
        'chores' => array_values(array_map(
            static fn (array $notice): string => html_entity_decode(strip_tags((string) $notice['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            adminNoticesCollectMaintenance($SETTINGS, $lang)
        )),
        'server' => pilotServer($SETTINGS, $lang, $now),
        'items' => (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('items') . ' WHERE inactif = 0 AND deleted_at IS NULL'),
    ] + pilotLastDay($now, pilotSay($lang));
}

/**
 * Writes the settings of some notches, together.
 *
 * @param array<string, array<string, mixed>> $steps   Rule => notch, from pilotChosenSteps()
 * @param array<string, mixed>                $facts   What pilotFacts() read
 * @param int                                 $userId  Administrator
 * @param string                              $subject Decision it comes from, 'bench' otherwise
 *
 * @return string Batch in the journal
 */
function pilotApplySteps(array $steps, array $facts, int $userId, string $subject): string
{
    $batch = bin2hex(random_bytes(16));
    DB::startTransaction();
    try {
        foreach ($steps as $rule => $step) {
            foreach ($step['settings'] as $field => $value) {
                $old = pilotStoredSetting((string) $field);
                pilotStoreSetting((string) $field, (string) $value);
                pilotJournal($batch, $userId, 'pilot', $subject, (string) $field, $old, (string) $value);
            }
            if ($rule === 'api' && $step['id'] === 'used') {
                $unused = array_values(array_column(array_filter(
                    $facts['people'],
                    static fn (array $person): bool => $person['apiAllowed'] && $person['api'] === false
                ), 'id'));
                if ($unused !== []) {
                    DB::update(prefixTable('api'), ['enabled' => 0], 'type = %s AND user_id IN %li', 'user', $unused);
                    pilotJournal($batch, $userId, 'pilot', $subject, '@api_access', (string) json_encode($unused), '');
                }
            }
        }
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }
    ConfigManager::invalidateCache();

    return $batch;
}

/**
 * Settles a decision that is not a rule of the bench.
 *
 * @param string               $action   What the decision does
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param array<string, mixed> $facts    What pilotFacts() read
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param Language             $lang     Language
 *
 * @return string|null Batch in the journal, null when nothing could be done
 */
function pilotAct(string $action, array $SETTINGS, array $facts, int $userId, string $login, Language $lang): ?string
{
    $settings = [
        'tasks' => ['max_parallel_tasks' => (string) pilotParallelTasks($facts['server']['cores'], $facts['server']['parallel'], $facts['server']['waited'])],
        'redis' => ['redis_session_enabled' => '1'],
        'crypto' => ['aes_v2_write_enabled' => '1'],
        'pause' => ['maintenance_mode' => '0'],
    ];
    // A maintenance held by an operation under way is not for this page to end
    if ($action === 'pause' && $facts['server']['pause'] !== '') {
        return null;
    }
    if (isset($settings[$action])) {
        return pilotApplySteps([$action => ['id' => $action, 'settings' => $settings[$action]]], $facts, $userId, $action);
    }

    $batch = bin2hex(random_bytes(16));
    if ($action === 'block' && $facts['attacker'] !== null) {
        $ip = $facts['attacker']['ip'];
        if (teampassEnsureNetworkAclRule('blacklist', $ip, (string) $lang->get('network_security_auto_comment_failed_login_ip'), $userId) === false) {
            return null;
        }
        pilotJournal($batch, $userId, 'pilot', 'ip', '@blacklist', '', $ip);

        return $batch;
    }
    if ($action === 'unlock' && $facts['locked'] !== []) {
        foreach ($facts['locked'] as $account) {
            DB::delete(prefixTable('auth_failures'), 'source = %s AND value = %s', 'login', $account['login']);
            // Same line as authentication_lockout_remove (admin.queries.php)
            logEvents($SETTINGS, 'admin_action', 'authentication_lockout_removed', (string) $userId, $login, 'source=login; value=' . $account['login'] . '; deleted=' . (int) DB::affectedRows());
        }
        pilotJournal($batch, $userId, 'pilot', 'unlock', '@unlock', '', implode(', ', array_column($facts['locked'], 'login')));

        return $batch;
    }
    if ($action === 'leaver' && $facts['leaver'] !== null) {
        $count = leaverRiskFlagItems($facts['leaver']['ids'], $facts['leaver']['id'], $userId);
        logEvents($SETTINGS, 'user_mngt', 'at_leaver_items_flagged', (string) $userId, $login, (string) $facts['leaver']['id']);
        pilotJournal($batch, $userId, 'pilot', 'leaver', '@leaver', '', (string) $count);

        return $batch;
    }

    return null;
}

/**
 * Brings back what some changes made together replaced. Refused when one of the settings changed since.
 *
 * @param string $batch  Changes made together
 * @param int    $userId Administrator
 *
 * @return string '' when done, otherwise the language key of the refusal
 */
function pilotUndo(string $batch, int $userId): string
{
    DB::startTransaction();
    try {
        $rows = DB::query('SELECT * FROM ' . prefixTable('settings_journal') . ' WHERE batch = %s AND undone_at IS NULL ORDER BY id DESC FOR UPDATE', $batch);
        $refusal = $rows === [] ? 'pilot_undo_gone' : '';
        foreach ($rows as $row) {
            if (pilotCanUndo((string) $row['field']) === false) {
                $refusal = 'pilot_undo_never';
            } elseif ($row['field'][0] !== '@' && pilotStoredSetting((string) $row['field']) !== $row['new_value']) {
                $refusal = 'pilot_undo_changed';
            }
        }
        if ($refusal !== '') {
            DB::rollback();
            return $refusal;
        }
        foreach ($rows as $row) {
            if ($row['field'] === '@api_access') {
                $ids = array_map('intval', json_decode((string) $row['old_value'], true) ?: [0]);
                DB::update(prefixTable('api'), ['enabled' => 1], 'type = %s AND user_id IN %li', 'user', $ids);
            } elseif ($row['field'] === '@blacklist') {
                DB::update(prefixTable('network_acl'), ['enabled' => 0, 'updated_at' => time(), 'updated_by' => $userId], 'type = %s AND rule_definition = %s', 'blacklist', $row['new_value']);
            } else {
                pilotStoreSetting((string) $row['field'], $row['old_value'] === null ? null : (string) $row['old_value']);
            }
        }
        DB::update(prefixTable('settings_journal'), ['undone_at' => time(), 'undone_by' => $userId], 'batch = %s', $batch);
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }
    ConfigManager::invalidateCache();

    return '';
}

/**
 * Last changes, the ones made together as one entry.
 *
 * @param Language $lang Language
 *
 * @return array<int, array<string, mixed>>
 */
function pilotJournalEntries(Language $lang): array
{
    $say = pilotSay($lang);
    $roles = [];
    foreach (DB::query('SELECT id, title FROM ' . prefixTable('roles_title')) as $row) {
        $roles[(int) $row['id']] = html_entity_decode((string) $row['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $entries = [];
    foreach (DB::query(
        'SELECT j.*, u.name, u.lastname, u.login FROM ' . prefixTable('settings_journal') . ' AS j
        LEFT JOIN ' . prefixTable('users') . ' AS u ON u.id = j.user_id
        ORDER BY j.id DESC LIMIT 200'
    ) as $row) {
        $batch = (string) $row['batch'];
        if (isset($entries[$batch]) === false && count($entries) >= 30) {
            break;
        }
        $field = (string) $row['field'];
        $entries[$batch] ??= [
            'batch' => $batch,
            'at' => (int) $row['created_at'],
            'who' => $row['login'] === null ? '' : pilotPersonName($row),
            'source' => (string) $row['source'],
            'subject' => (string) $row['subject'],
            'undone' => $row['undone_at'] !== null,
            'canUndo' => true,
            'changes' => [],
        ];
        $entries[$batch]['canUndo'] = $entries[$batch]['canUndo'] && pilotCanUndo($field);
        if ($field[0] === '@') {
            $entries[$batch]['changes'][] = ['name' => $say('pilot_change_' . substr($field, 1)), 'from' => '', 'to' => $field === '@api_access' ? (string) count(json_decode((string) $row['old_value'], true) ?: []) : (string) $row['new_value']];
            continue;
        }
        $name = '';
        foreach (['pilot_setting_' . $field, $field, 'settings_' . $field] as $key) {
            $text = trim(strip_tags((string) $lang->get($key)));
            // A key without a text is given back as it is
            $name = $name === '' && $text !== $key ? $text : $name;
        }
        $entries[$batch]['changes'][] = [
            'name' => $name === '' ? $field : $name,
            'from' => pilotReadableValue($field, (string) $row['old_value'], $roles, $say),
            'to' => pilotReadableValue($field, (string) $row['new_value'], $roles, $say),
        ];
    }

    return array_values($entries);
}

/**
 * Tell whether a change of the journal can be brought back.
 *
 * @param string $field Setting, or an action starting with @
 *
 * @return bool
 */
function pilotCanUndo(string $field): bool
{
    return in_array($field, PILOT_SETTINGS, true) || in_array($field, ['@api_access', '@blacklist'], true);
}

/**
 * Pages of the administration by group, as in the menu of public/index.php.
 *
 * @param Language $lang Language
 *
 * @return array<int, array{label: string, pages: array<int, array{page: string, label: string}>}>
 */
function pilotPages(Language $lang): array
{
    $groups = [];
    foreach (PILOT_PAGES as $group => $pages) {
        $groups[] = [
            'label' => (string) $lang->get($group),
            'pages' => array_map(static fn (string $page, string $key): array => ['page' => (string) $page, 'label' => (string) $lang->get($key)], array_map('strval', array_keys($pages)), $pages),
        ];
    }

    return $groups;
}

/**
 * Everything the page shows.
 *
 * @param array<string, mixed> $SETTINGS  TeamPass settings
 * @param Language             $lang      Language
 * @param int                  $userId    Administrator
 * @param bool                 $withNames Names of the people on the bench
 *
 * @return array<string, mixed>
 */
function pilotPage(array $SETTINGS, Language $lang, int $userId, bool $withNames): array
{
    $say = pilotSay($lang);
    $facts = pilotFacts($SETTINGS, $lang);
    $faders = pilotFaders($SETTINGS, $facts, $say);
    $decisions = pilotDecisions($SETTINGS, $facts, $faders, $say);
    if ($facts['attacker'] !== null && (int) ($SETTINGS['network_blacklist_enabled'] ?? 0) !== 1) {
        // Turning the list on can shut people out: this is settled on its page
        unset($decisions['ip']['do'], $decisions['ip']['chart']);
        $decisions['ip'] = ['page' => 'options', 'action' => $say('pilot_ip_open'), 'effect' => $say('pilot_ip_off'), 'from' => '', 'to' => ''] + $decisions['ip'];
    }

    $watch = pilotWatch();
    if ($watch !== null && $watch['until'] <= $facts['now']) {
        $decisions['watch'] = [
            'id' => 'watch', 'icon' => 'i-lucide-eye', 'tone' => 'primary', 'kind' => 'decide', 'title' => $say('pilot_watch_title'),
            'why' => $say('pilot_watch_why'), 'effect' => $say('pilot_watch_effect'), 'source' => $say('pilot_watch_source'),
            'action' => $say('pilot_watch_action'), 'from' => '', 'to' => '', 'minutes' => 2, 'bench' => $watch['chosen'],
        ];
    }

    $later = array_filter(pilotRemembered($userId, 'later'), static fn (mixed $until): bool => (int) $until > $facts['now']);
    $waiting = array_diff_key($decisions, $later);
    $details = pilotDetails($facts, $say);
    $profiles = [];
    foreach (PILOT_PROFILES as $id => $profile) {
        $order = array_values(array_unique(array_merge(
            array_intersect($profile['order'], array_keys($waiting)),
            array_keys($waiting)
        )));
        $profiles[$id] = ['view' => $profile['view'], 'order' => $order, 'text' => pilotBriefing($id, $facts, $order, array_keys($details), $say)];
    }

    $pages = pilotPages($lang);
    $titles = [];
    foreach ($pages as $group) {
        $titles += array_column($group['pages'], 'label', 'page');
    }
    $kept = pilotRemembered($userId, 'profile');

    // People are numbers for the browser, unless their names were asked for
    $numbers = array_flip(array_keys($facts['people']));
    $crowd = [];
    foreach ($facts['people'] as $person) {
        $crowd[] = [
            'roles' => $person['roles'], 'admin' => $person['admin'], 'mfa' => $person['mfa'], 'factor' => $person['factor'], 'away' => $person['away'],
            'api' => $person['api'], 'apiAllowed' => $person['apiAllowed'], 'prints' => $person['prints'],
        ] + ($withNames ? ['name' => $person['name']] : []);
    }
    $number = static fn (array $entry): array => ['person' => $numbers[$entry['person']]] + $entry;

    return [
        'now' => $facts['now'],
        'covered' => $facts['covered'],
        'profile' => (string) ($kept['id'] ?? ''),
        'guessed' => pilotGuessProfile(array_map('intval', pilotRemembered($userId, 'visits'))),
        'profiles' => $profiles,
        'decisions' => array_values($waiting),
        'later' => count(array_intersect_key($decisions, $later)),
        'details' => $details,
        'hours' => $facts['hours'],
        'items' => $facts['items'],
        'organs' => pilotOrgans($facts, $titles, $say),
        'bench' => [
            'people' => $crowd,
            'roles' => $facts['roles'],
            'links' => array_map($number, $facts['links']),
            'shown' => array_map($number, $facts['shown']),
            'faders' => array_values(array_map(static fn (array $fader): array => array_merge($fader, [
                'steps' => array_map(static fn (array $step): array => array_diff_key($step, ['settings' => 1]), $fader['steps']),
            ]), $faders)),
            'watch' => $watch,
            'named' => $withNames,
        ],
        'journal' => pilotJournalEntries($lang),
    ];
}

/**
 * Observation in progress: rules whose effect is counted without being applied.
 *
 * @return array{at: int, until: int, chosen: array<string, string>}|null
 */
function pilotWatch(): ?array
{
    $watch = pilotRemembered(0, 'watch');

    return isset($watch['at'], $watch['until'], $watch['chosen']) && is_array($watch['chosen'])
        ? ['at' => (int) $watch['at'], 'until' => (int) $watch['until'], 'chosen' => array_map('strval', $watch['chosen'])]
        : null;
}
