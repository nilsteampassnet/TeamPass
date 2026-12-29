<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/ItemSummaryModel.php';
require_once __DIR__ . '/UserFavoritesModel.php';
require_once __DIR__ . '/../../sources/secure_send_api_logic.php';
require_once __DIR__ . '/../../sources/offline_vault_api_logic.php';
require_once __DIR__ . '/../../sources/api_device_logic.php';

/** Allow-listed discovery metadata. Object authorization stays with each operation. */
final class ApiCapabilitiesModel
{
    /**
     * Resolve global eligibility from the same settings, grants and policies as the routes.
     * Never merge the settings, JWT, or a full policy into the public response.
     */
    public static function resolve(array $settings, array $user, bool $leases): array
    {
        $items = (int) $user['is_admin'] !== 1;
        $read = $items && checkUSerCRUDRights($user, 'get');
        $create = $items && checkUSerCRUDRights($user, 'create');
        $update = $items && checkUSerCRUDRights($user, 'update');
        $write = $create || $update;
        $fields = (int) ($settings['item_extra_fields'] ?? 0) === 1;
        $users = (int) ($settings['restricted_to'] ?? 0) === 1;
        $roles = $users && (int) ($settings['restricted_to_roles'] ?? 0) === 1;
        $passkeys = (int) ($settings['webauthn_provider_enabled'] ?? 0) === 1;
        $websocket = (int) ($settings['websocket_enabled'] ?? 0) === 1;
        $send = secureSendApiPolicy($settings, $user);
        $sendCreate = checkSecureSendCRUDRights($user, 'create');
        $offline = offlineVaultApiPolicy($settings, $user);
        $offlinePolicy = checkOfflineVaultRights($user, 'policy');
        $canLease = $leases && $update;
        $favorites = UserFavoritesModel::allowed($user, $settings);

        return [
            'teampass_version' => TP_VERSION . '.' . TP_VERSION_MINOR,
            'api_version' => BaseController::API_VERSION,
            'capabilities_version' => 1,
            'supported' => [
                'items' => true,
                'item_summaries' => true,
                'item_summary_label_terms' => true,
                'user_favorites' => true,
                'item_favorite_flag' => true,
                'folders' => true,
                'folder_permissions' => true,
                'totp' => true,
                'passkeys' => true,
                'attachments' => true,
                'attachment_upload' => true,
                'attachment_delete' => true,
                'custom_fields' => true,
                'user_restrictions' => true,
                'role_restrictions' => true,
                'secure_send' => true,
                'offline_vault' => true,
                'item_revisions' => true,
                'optimistic_concurrency' => true,
                'incremental_sync' => true,
                'summary_sync' => true,
                'sync_state' => true,
                'scope_sync' => true,
                'access_scope_tracking' => true,
                'item_leases' => $leases,
                'websocket' => true,
                'websocket_bearer' => true,
                'device_pairing' => true,
            ],
            'enabled' => [
                'user_favorites' => (int) ($settings['enable_favourites'] ?? 0) === 1,
                'passkeys' => $passkeys,
                'custom_fields' => $fields,
                'user_restrictions' => $users,
                'role_restrictions' => $roles,
                'secure_send_create' => $send['enabled'],
                'secure_send_notes' => $send['note_send_allowed'],
                'offline_vault' => $offline['enabled'],
                'websocket' => $websocket,
                'device_pairing' => apiDevicePairingEnabled($settings),
            ],
            'permissions' => [
                'user_favorites' => ['read' => $favorites, 'add' => $favorites, 'remove' => $favorites],
                'items' => [
                    'read' => $read,
                    'summaries' => $items && checkUSerCRUDRights($user, 'summaries'),
                    'create' => $create,
                    'update' => $update,
                    'delete' => $items && checkUSerCRUDRights($user, 'delete'),
                ],
                'folders' => [
                    'read' => checkUSerCRUDRights($user, 'listFolders'),
                    'create' => checkUSerCRUDRights($user, 'create'),
                    'update' => checkUSerCRUDRights($user, 'update'),
                    'delete' => checkUSerCRUDRights($user, 'delete'),
                ],
                'totp' => ['generate' => $items && checkUSerCRUDRights($user, 'getOtp'), 'configure' => $write],
                'passkeys' => [
                    'list' => $passkeys && $items && checkWebauthnCRUDRights($user, 'list'),
                    'assert' => $passkeys && $items && checkWebauthnCRUDRights($user, 'assert'),
                    'create' => $passkeys && $items && checkWebauthnCRUDRights($user, 'create'),
                    'delete' => $passkeys && $items && checkWebauthnCRUDRights($user, 'delete'),
                ],
                'attachments' => ['list' => $read, 'download' => $read, 'upload' => $update, 'delete' => $update],
                'custom_fields' => ['read' => $fields && $read, 'create' => $fields && $create, 'update' => $fields && $update],
                'restrictions' => ['users' => $users && $write, 'roles' => $roles && $write],
                'secure_send' => [
                    'create_item' => $sendCreate && $send['item_send_allowed'],
                    'create_note' => $sendCreate && $send['note_send_allowed'],
                    'list' => checkSecureSendCRUDRights($user, 'list'),
                    'revoke' => checkSecureSendCRUDRights($user, 'revoke'),
                ],
                'offline_vault' => ['allowed' => $offlinePolicy && $offline['allowed']],
                'synchronization' => [
                    'changes' => $items && checkUSerCRUDRights($user, 'changes'),
                    'state' => $read,
                ],
                'item_leases' => ['acquire' => $canLease, 'renew' => $canLease, 'release' => $canLease],
                'websocket' => [
                    'item_events' => $websocket && $read,
                    'user_favorites_changed' => $websocket && $favorites,
                ],
            ],
            'limits' => [
                'requests_per_minute' => max(0, (int) ($settings['api_rate_limit_per_minute'] ?? 0)),
                'attachment_max_bytes' => $update ? min(itemAttachmentUploadLimit($settings), itemAttachmentPhpUploadLimit()) : null,
                'item_summaries_max_page_size' => $read ? ItemSummaryModel::MAX_PAGE_SIZE : null,
                'user_favorites_max_page_size' => $favorites ? ItemSummaryModel::MAX_PAGE_SIZE : null,
                'changes_default_page_size' => $read ? ITEM_REVISION_DEFAULT_LIMIT : null,
                'changes_max_page_size' => $read ? ITEM_REVISION_MAX_LIMIT : null,
                'sync_window_days' => $read ? offlineSyncResolveWindowDays($settings['offline_sync_window_days'] ?? null) : null,
                'password_max_length' => $write && isset($settings['pwd_maximum_length']) ? (int) $settings['pwd_maximum_length'] : null,
            ],
            'policies' => [
                'https_required' => (int) ($settings['api_require_https'] ?? 0) === 1,
                'offline_vault_policy' => $offlinePolicy,
                'secure_send_policy' => checkSecureSendCRUDRights($user, 'policy'),
                'item_create_idempotency' => true,
                'item_delete_idempotency' => true,
                'attachment_upload_idempotency' => true,
                'attachment_delete_idempotency' => true,
                'revision_check_on_update' => true,
                'revision_check_on_delete' => true,
            ],
        ];
    }
}
