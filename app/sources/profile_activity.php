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

/**
 * Select the account's last 40 events. Keep the two journals' text columns separate
 * (older installations may have different collations) and break ties within each journal.
 * Compare qui as text because it also holds IP addresses.
 *
 * @param array{log_system: string, log_items: string, items: string} $tables Prefixed table names.
 * @return array{string, list<int|string>} MeekroDB query and parameters.
 */
function profileActivityQuery(int $userId, array $tables): array
{
    return [
        'SELECT CAST(date AS SIGNED) AS event_time, 0 AS is_item, id AS event_id,
                type, label, field_1, NULL AS item_id
            FROM %b
            WHERE qui = %s AND type <> %s
            UNION ALL
            SELECT CAST(l.date AS SIGNED), 1, l.increment_id, NULL, NULL, NULL, i.id
            FROM %b AS l
            INNER JOIN %b AS i ON i.id = l.id_item
            WHERE l.id_user = %i AND l.action = %s
            ORDER BY event_time DESC, is_item DESC, event_id DESC
            LIMIT 40',
        [$tables['log_system'], (string) $userId, 'failed_auth', $tables['log_items'], $tables['items'], $userId, 'at_access'],
    ];
}

/** Translate a system event without passing journal details or unknown codes to the page. */
function profileActivityText(string $type, string $label, Language $lang): string
{
    // Some historical labels carry a previous address or template details after a colon.
    $action = explode(':', $label, 2)[0];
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

    return storedTextSearchDecode($lang->getShipped('profile_activity_other'));
}

/**
 * Build a plain-text entry for both profile pages. Only sign-ins and sign-outs have
 * a channel. Revoking a session from the profile is a separate account action.
 *
 * @param array<string, mixed> $row Journal row.
 * @param array<int, string> $items Readable item titles, indexed by id.
 * @return array{date: string, text: string, item: string}
 */
function profileActivityEntry(array $row, array $items, Language $lang, string $format): array
{
    $type = (string) $row['type'];
    $label = (string) $row['label'];
    $detail = (string) $row['field_1'];
    $item = '';
    $legacyApi = $type === 'api' && $label === 'user_connection';
    if ((int) $row['is_item'] === 1) {
        $text = storedTextSearchDecode($lang->getShipped('at_access'));
        $item = storedTextSearchDecode($items[(int) $row['item_id']] ?? '');
    } elseif ($legacyApi || ($type === 'user_connection' && in_array($label, ['connection', 'user_connection', 'disconnect'], true))) {
        $api = $legacyApi || logsSystemRowIsApi($type, $label, $detail);
        $key = $label === 'disconnect' ? 'disconnect' : 'connection';
        if (!$api && $key === 'connection' && webauthnLoginConnectionPasskeyId($detail) > 0) {
            $key = 'profile_activity_passkey';
        }
        $text = storedTextSearchDecode($lang->getShipped($key) . ' (' . $lang->getShipped($api ? 'api' : 'logs_channel_web') . ')');
    } else {
        $text = profileActivityText($type, $label, $lang);
    }

    return ['date' => date($format, (int) $row['event_time']), 'text' => $text, 'item' => $item];
}

/** Load the signed-in user's activity, resolving titles only for requests on this page. */
function profileActivityTimeline(int $userId, Language $lang, array $settings): array
{
    if ($userId <= 0) {
        return [];
    }
    [$sql, $args] = profileActivityQuery($userId, [
        'log_system' => prefixTable('log_system'),
        'log_items' => prefixTable('log_items'),
        'items' => prefixTable('items'),
    ]);
    $rows = DB::query($sql, ...$args);
    $itemIds = array_values(array_unique(array_filter(array_column($rows, 'item_id'))));
    $items = [];
    if ($itemIds !== []) {
        foreach (DB::query(
            'SELECT i.id, i.label FROM ' . prefixTable('items') . ' AS i
            WHERE i.id IN %li AND i.inactif = 0 AND i.deleted_at IS NULL AND ' . securityPostureItemAccessSql($userId),
            $itemIds
        ) as $item) {
            $items[(int) $item['id']] = (string) $item['label'];
        }
    }
    $format = ($settings['date_format'] ?? 'd/m/Y') . ' ' . ($settings['time_format'] ?? 'H:i:s');

    return array_map(static fn (array $row): array => profileActivityEntry($row, $items, $lang, $format), $rows);
}
