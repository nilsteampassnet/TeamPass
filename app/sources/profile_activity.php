<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/user_logs_logic.php';
require_once __DIR__ . '/webauthn_login_logic.php';

const PROFILE_ACTIVITY_FILTERS = [
    'all' => 'user_logs_all_activities',
    'connections' => 'user_logs_connections',
    'views' => 'user_logs_views',
    'edits' => 'profile_activity_creations_and_edits',
];

/** Accept only the filters offered by the profile, including on bookmarked links. */
function profileActivityFilter(mixed $value): string
{
    return is_string($value) && isset(PROFILE_ACTIVITY_FILTERS[$value]) ? $value : 'all';
}

/** Build the same translated navigation for both profile pages. */
function profileActivityLinks(string $filter, Language $lang): array
{
    $links = [];
    foreach (PROFILE_ACTIVITY_FILTERS as $name => $key) {
        $links[] = [
            'href' => 'index.php?page=profile&tab=timeline' . ($name === 'all' ? '' : '&activity=' . $name),
            'label' => storedTextSearchDecode($lang->getShipped($key)),
            'active' => $name === $filter,
        ];
    }

    return $links;
}

/**
 * Select the account's last 40 matching events. Limit each journal before merging them:
 * an older row in either journal cannot make the final 40. Keep their text columns
 * separate for installations with different collations. Dates are stored as strings.
 *
 * @param array{log_system: string, log_items: string, items: string} $tables Prefixed table names.
 * @return array{string, list<int|string|list<string>>} MeekroDB query and parameters.
 */
function profileActivityQuery(int $userId, array $tables, string $filter = 'all'): array
{
    // Compare qui as text because it also holds IP addresses.
    $system = 'SELECT CAST(date AS SIGNED) AS event_time, 0 AS is_item, id AS event_id,
            type, label, field_1, NULL AS item_action
        FROM %b WHERE qui = %s';
    $limit = ' ORDER BY event_time DESC, event_id DESC LIMIT 40';
    if ($filter === 'connections') {
        // Other user_connection rows include MFA and account maintenance events.
        return [
            $system . ' AND ((type = %s AND label IN %ls) OR (type = %s AND label = %s))' . $limit,
            [$tables['log_system'], (string) $userId, 'user_connection', ['connection', 'user_connection', 'disconnect'],
                'api', 'user_connection'],
        ];
    }

    $actions = match ($filter) {
        'views' => ['at_shown'],
        'edits' => ['at_creation', 'at_modification'],
        default => ['at_access', 'at_shown', 'at_creation', 'at_modification'],
    };
    $items = 'SELECT CAST(l.date AS SIGNED) AS event_time, 1 AS is_item, l.increment_id AS event_id,
            NULL AS type, NULL AS label, NULL AS field_1, l.action AS item_action
        FROM %b AS l
        INNER JOIN %b AS i ON i.id = l.id_item
        WHERE l.id_user = %i AND l.action IN %ls';
    $itemArgs = [$tables['log_items'], $tables['items'], $userId, $actions];
    if ($filter !== 'edits') {
        // Both editors open the new item after saving. Only fold the creator's
        // immediate first web view. Look up reasons by ID for candidates only.
        $items .= " AND (l.action <> %s OR i.created_at IS NULL
            OR CAST(l.date AS SIGNED) - CAST(i.created_at AS SIGNED) NOT BETWEEN 0 AND 1
            OR NOT EXISTS (
                SELECT 1 FROM %b AS opened
                INNER JOIN %b AS creation ON creation.id_item = opened.id_item AND creation.id_user = opened.id_user
                WHERE opened.increment_id = l.increment_id
                    AND creation.action = %s AND creation.increment_id < opened.increment_id
                    AND CAST(opened.date AS SIGNED) - CAST(creation.date AS SIGNED) BETWEEN 0 AND 1
                    AND COALESCE(creation.raison, '') = '' AND COALESCE(opened.raison, '') = ''
                    AND NOT EXISTS (
                        SELECT 1 FROM %b AS intervening
                        WHERE intervening.id_item = opened.id_item AND intervening.id_user = opened.id_user
                            AND intervening.increment_id > creation.increment_id
                            AND intervening.increment_id < opened.increment_id
                    )
            ))";
        array_push($itemArgs, 'at_shown', $tables['log_items'], $tables['log_items'], 'at_creation', $tables['log_items']);
    }
    $items .= $limit;
    if ($filter === 'views' || $filter === 'edits') {
        return [$items, $itemArgs];
    }

    return [
        'SELECT * FROM (' . $system . ' AND type <> %s' . $limit . ') AS account_events
        UNION ALL
        SELECT * FROM (' . $items . ') AS item_events
        ORDER BY event_time DESC, is_item DESC, event_id DESC LIMIT 40',
        [$tables['log_system'], (string) $userId, 'failed_auth', ...$itemArgs],
    ];
}

/** Translate a system event without passing journal details or unknown codes to the page. */
function profileActivityText(string $type, string $action, Language $lang): string
{
    $key = match ($action) {
        'at_2fa_google_code_send_by_email' => 'mfa_code_send_by_email',
        'auto_reencryption_success' => 'profile_activity_reencrypted',
        'auto_reencryption_failed', 'auto_reencryption_critical_failure' => 'profile_activity_reencryption_failed',
        'ldap_password_changed_no_recovery_data', 'ldap_private_key_not_opening' => 'profile_activity_reencryption_required',
        'key_integrity_check_failed', 'ldap_password_changed_integrity_check_failed' => 'profile_activity_integrity_failed',
        'password_migrated_from_sanitized' => 'profile_activity_password_migrated',
        'api_user_readonly' => 'profile_activity_api_rights_changed',
        'restore_missing_sharekeys' => 'log_sharekeys_repair_completed',
        'api_users_bulk_change', 'maintenance_mode_disabled' => $action,
        default => $type === 'pdf_export' ? 'pdf_export' : null,
    };
    if ($key !== null) {
        return storedTextSearchDecode($lang->getShipped($key));
    }

    // Reuse the personal log labels, including those with a different key (e.g. passkeys).
    // The administrative log may fall back to raw text. The profile only shows translations.
    if (in_array($type, ['user_mngt', 'admin_action', 'payment_card'], true)
        && preg_match('/^[a-zA-Z0-9_ ]+$/D', $action) === 1
    ) {
        $text = userLogsActivityText(['is_item' => 0, 'type' => $type, 'label' => $action], $lang);
        if ($text !== '' && $text !== $action && !str_contains($text, '#user_login#')) {
            return $text;
        }
    }

    // The control centre journals its actions under their own translation key.
    if (str_starts_with($action, 'pilot_') && $lang->getShipped($action) !== $action) {
        return storedTextSearchDecode($lang->getShipped($action));
    }

    return storedTextSearchDecode($lang->getShipped('profile_activity_other'));
}

/**
 * Build a plain-text entry for both profile pages. Only item events and sign-ins
 * or sign-outs have a channel. Revoking a session is a separate account action.
 *
 * @param array<string, mixed> $row Journal row.
 * @param array<int, array{title: string, channel: string}> $itemEvents Readable titles and sources by journal entry.
 * @return array{time: string, text: string, item: string, kind: string, channel: string}
 */
function profileActivityEntry(array $row, array $itemEvents, Language $lang, string $timeFormat): array
{
    $type = (string) $row['type'];
    $label = (string) $row['label'];
    $detail = (string) $row['field_1'];
    $item = '';
    $channel = '';
    $legacyApi = $type === 'api' && $label === 'user_connection';
    if ((int) $row['is_item'] === 1) {
        [$kind, $key] = match ($row['item_action']) {
            'at_shown' => ['view', 'user_logs_item_viewed'],
            'at_creation' => ['create', 'profile_activity_created'],
            'at_modification' => ['edit', 'profile_activity_edited'],
            'at_access' => ['request', 'at_access'],
            default => ['activity', 'profile_activity_other'],
        };
        $text = storedTextSearchDecode($lang->getShipped($key));
        $event = $itemEvents[(int) $row['event_id']] ?? null;
        $item = storedTextSearchDecode($event['title'] ?? '');
        $channel = $event['channel'] ?? '';
    } elseif ($legacyApi || ($type === 'user_connection' && in_array($label, ['connection', 'user_connection', 'disconnect'], true))) {
        $api = $legacyApi || logsSystemRowIsApi($type, $label, $detail);
        $channel = $api ? 'api' : 'web';
        $kind = match (true) {
            $label === 'disconnect' => 'disconnect',
            !$api && webauthnLoginConnectionPasskeyId($detail) > 0 => 'passkey',
            default => 'connection',
        };
        $text = storedTextSearchDecode($lang->getShipped($kind === 'passkey' ? 'profile_activity_passkey' : $kind));
    } else {
        // Historical labels may include a previous address or template details after a colon.
        $action = explode(':', $label, 2)[0];
        $kind = match (true) {
            str_starts_with($action, 'at_device_') => 'device',
            str_starts_with($action, 'at_extension_') => 'extension',
            $type === 'security_alert' => 'alert',
            $type === 'user_connection', $type === 'user_password',
                str_starts_with($action, 'at_user_webauthn_'),
                in_array($action, ['at_api_session_revoked', 'at_user_pwd_changed', 'at_user_initial_pwd_changed'], true) => 'security',
            default => 'activity',
        };
        $text = profileActivityText($type, $action, $lang);
    }

    return [
        'time' => date($timeFormat, (int) $row['event_time']),
        'text' => $text, 'item' => $item, 'kind' => $kind, 'channel' => $channel,
    ];
}

/** Group ordered events by calendar day in the same timezone as their displayed times. */
function profileActivityDays(array $rows, array $itemEvents, Language $lang, array $settings): array
{
    $days = [];
    foreach ($rows as $row) {
        $timestamp = (int) $row['event_time'];
        $day = date('Y-m-d', $timestamp);
        $days[$day] ??= [
            'day' => $day,
            'date' => date($settings['date_format'] ?? 'd/m/Y', $timestamp),
            'entries' => [],
        ];
        $days[$day]['entries'][] = profileActivityEntry($row, $itemEvents, $lang, $settings['time_format'] ?? 'H:i:s');
    }

    return array_values($days);
}

/** Resolve sources and currently readable titles for at most 40 selected events. */
function profileActivityTimeline(int $userId, Language $lang, array $settings, string $filter = 'all'): array
{
    if ($userId <= 0) {
        return [];
    }
    [$sql, $args] = profileActivityQuery($userId, [
        'log_system' => prefixTable('log_system'),
        'log_items' => prefixTable('log_items'),
        'items' => prefixTable('items'),
    ], $filter);
    $rows = DB::query($sql, ...$args);
    $eventIds = array_column(array_filter($rows, static fn (array $row): bool => (int) $row['is_item'] === 1), 'event_id');
    $itemEvents = [];
    if ($eventIds !== []) {
        // Keep the event's source even when the user can no longer read the item's current title.
        foreach (DB::query(
            'SELECT l.increment_id, l.raison, i.label FROM ' . prefixTable('log_items') . ' AS l
            LEFT JOIN ' . prefixTable('items') . ' AS i ON i.id = l.id_item
                AND i.inactif = 0 AND i.deleted_at IS NULL AND ' . securityPostureItemAccessSql($userId) . '
            WHERE l.id_user = %i AND l.increment_id IN %li',
            $userId, $eventIds
        ) as $event) {
            $itemEvents[(int) $event['increment_id']] = [
                'title' => (string) $event['label'],
                'channel' => parseItemLogReasonSource($event['raison'])['is_api'] ? 'api' : 'web',
            ];
        }
    }

    return profileActivityDays($rows, $itemEvents, $lang, $settings);
}
