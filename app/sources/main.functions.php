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
 * @file      main.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use LdapRecord\Connection;
use Elegant\Sanitizer\Sanitizer;
use voku\helper\AntiXSS;
use Hackzilla\PasswordGenerator\Generator\ComputerPasswordGenerator;
use Hackzilla\PasswordGenerator\RandomGenerator\Php7RandomGenerator;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\NestedTree\NestedTree;
use Defuse\Crypto\Key;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\KeyProtectedByPassword;
use Defuse\Crypto\File as CryptoFile;
use Defuse\Crypto\Exception as CryptoException;
use TeampassClasses\PasswordManager\PasswordManager;
use Symfony\Component\Process\PhpExecutableFinder;
use TeampassClasses\Encryption\Encryption;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\EmailService\EmailService;
use TeampassClasses\EmailService\EmailSettings;
use TeampassClasses\CryptoManager\CryptoManager;

require_once __DIR__ . '/otp.functions.php';
require_once __DIR__ . '/renewal_logic.php';
require_once __DIR__ . '/item_restriction_logic.php';
require_once __DIR__ . '/custom_field_visibility_logic.php';
require_once __DIR__ . '/security_posture_logic.php';
require_once __DIR__ . '/operational_statistics_logic.php';
require_once __DIR__ . '/log_display_logic.php';
require_once __DIR__ . '/item_revisions_logic.php';
require_once __DIR__ . '/edition_lock.functions.php';
require_once __DIR__ . '/upgrade_requirement_logic.php';
require_once __DIR__ . '/folder_cache_logic.php';
require_once __DIR__ . '/personal_root.functions.php';
require_once __DIR__ . '/api_auth_logic.php';
require_once __DIR__ . '/websocket_auth.functions.php';
require_once __DIR__ . '/ldap_config_logic.php';
require_once __DIR__ . '/branding_logic.php';
require_once __DIR__ . '/user_keys_task_logic.php';
require_once __DIR__ . '/secret_settings_logic.php';
require_once __DIR__ . '/php_binary_logic.php';
require_once __DIR__ . '/emails_queue_logic.php';
require_once __DIR__ . '/emails_transport_logic.php';
require_once __DIR__ . '/sharekeys_repair_logic.php';
require_once __DIR__ . '/main_queries_logic.php';
require_once __DIR__ . '/network_acl_guard.php';
require_once __DIR__ . '/attachment_pending_logic.php';
require_once __DIR__ . '/item_attachment_storage.php';
require_once __DIR__ . '/item_access_logic.php';
require_once __DIR__ . '/role_access_logic.php';
// Directory access shared by the login and by the LDAP settings page test.
require_once __DIR__ . '/ldap.functions.php';
require_once __DIR__ . '/password_strength.functions.php';
require_once __DIR__ . '/roles_scope.functions.php';
require_once __DIR__ . '/file_integrity.functions.php';
require_once __DIR__ . '/runtime_files.functions.php';
require_once __DIR__ . '/private_key_backup_logic.php';
// Owner resolution rules for personal objects, shared with the remediation tooling and its tests.
require_once __DIR__ . '/../scripts/personal_sharekeys_logic.php';

// The recovery CLI needs the existing encryption/migration helpers before an
// installation exists. Only that CLI bootstrap may opt out of the web runtime.
if (PHP_SAPI !== 'cli' || !defined('TEAMPASS_FUNCTIONS_ONLY') || TEAMPASS_FUNCTIONS_ONLY !== true) {
    header('Content-type: text/html; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');

    loadClasses('DB');
    // Installer status checks the advisory lock before reading the session or settings.
    $deferUpgradeState = defined('TEAMPASS_UPGRADE_STATUS')
        && teampassNetworkAclRequestIsExempt((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''), false);
    if (!$deferUpgradeState) {
        $session = SessionManager::getSession();

        $configManager = new ConfigManager();
        $SETTINGS = $configManager->getAllSettings();
        if (PHP_SAPI !== 'cli') {
            teampassEnforceNetworkAccess($SETTINGS);
        }
    }
}

/**
 * Checks if a string is hex encoded
 *
 * @param string $str
 * @return boolean
 */
function isHex(string $str): bool
{
    if (str_starts_with(strtolower($str), '0x')) {
        $str = substr($str, 2);
    }

    return ctype_xdigit($str);
}

/**
 * Defuse cryption function.
 *
 * @param string $message   what to de/crypt
 * @param string $ascii_key key to use
 * @param string $type      operation to perform
 * @param array  $SETTINGS  Teampass settings
 *
 * @return array
 */
function cryption(string $message, string $ascii_key, string $type, ?array $SETTINGS = []): array
{
    $ascii_key = empty($ascii_key) === true ? file_get_contents(TEAMPASS_SECRETS.'/'.SECUREFILE) : $ascii_key;
    $err = false;
    
    // convert KEY
    $key = Key::loadFromAsciiSafeString($ascii_key);
    try {
        if ($type === 'encrypt') {
            $text = Crypto::encrypt($message, $key);
        } elseif ($type === 'decrypt') {
            $text = Crypto::decrypt($message, $key);
        }
    } catch (CryptoException\WrongKeyOrModifiedCiphertextException $ex) {
        error_log('TEAMPASS-Error-Wrong key or modified ciphertext: ' . $ex->getMessage());
        $err = 'wrong_key_or_modified_ciphertext';
    } catch (CryptoException\EnvironmentIsBrokenException $ex) {
        error_log('TEAMPASS-Error-Environment: ' . $ex->getMessage());
        $err = 'environment_error';
    }

    return [
        'string' => $text ?? '',
        'error' => $err,
    ];
}

/**
 * Resolve and validate the Defuse key file used by the running instance.
 *
 * Runtime constants are authoritative. The settings-array fallback is kept for
 * installation and test contexts where the constants may not have been loaded.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings fallback.
 * @return array{status:string, reason:string, path:string}
 */
function teampassGetSecureFileHealth(array $SETTINGS = []): array
{
    $secretsDirectory = defined('TEAMPASS_SECRETS')
        ? (string) constant('TEAMPASS_SECRETS')
        : (string) ($SETTINGS['TEAMPASS_SECRETS'] ?? '');
    $secureFile = defined('SECUREFILE')
        ? (string) constant('SECUREFILE')
        : (string) ($SETTINGS['securefile'] ?? '');

    if ($secretsDirectory === '' || $secureFile === '') {
        return array('status' => 'danger', 'reason' => 'not_configured', 'path' => '');
    }

    $path = rtrim($secretsDirectory, '/\\') . DIRECTORY_SEPARATOR . ltrim($secureFile, '/\\');
    if (is_file($path) === false) {
        return array('status' => 'danger', 'reason' => 'missing', 'path' => $path);
    }
    if (is_readable($path) === false) {
        return array('status' => 'danger', 'reason' => 'not_readable', 'path' => $path);
    }
    if (class_exists('Defuse\\Crypto\\Key') === false) {
        return array('status' => 'danger', 'reason' => 'defuse_unavailable', 'path' => $path);
    }

    try {
        $contents = file_get_contents($path);
        if ($contents === false || trim($contents) === '') {
            throw new RuntimeException('Secure file is empty.');
        }
        Key::loadFromAsciiSafeString(trim($contents));
    } catch (Throwable $e) {
        return array('status' => 'danger', 'reason' => 'invalid', 'path' => $path);
    }

    return array('status' => 'success', 'reason' => 'ok', 'path' => $path);
}

/**
 * Return internal TeamPass accounts excluded from user-facing statistics and migrations.
 *
 * @return array<int>
 */
function teampassGetSystemAccountIds(): array
{
    $ids = array();
    foreach (array('TP_USER_ID', 'OTV_USER_ID', 'SSH_USER_ID', 'API_USER_ID') as $constantName) {
        if (defined($constantName) === true) {
            $ids[] = (int) constant($constantName);
        }
    }

    try {
        $rows = DB::query(
            'SELECT id FROM ' . prefixTable('users') . ' WHERE UPPER(login) IN ("TP","OTV","SSH","API")'
        );
        foreach ($rows as $row) {
            $ids[] = (int) ($row['id'] ?? 0);
        }
    } catch (Throwable $e) {
        // Keep the constants-only list when the users table is unavailable.
    }

    return array_values(array_unique(array_filter(
        $ids,
        static function (int $id): bool {
            return $id > 0;
        }
    )));
}

/**
 * List the human administrators who can act on the instance: enabled, not
 * deleted, with an email. The internal accounts are left out, because TP is an
 * administrator whose placeholder email ('none') is not empty.
 *
 * @param bool $withPassword Keep only the accounts that have a password.
 * @return array<int, array<string, mixed>> Rows holding id and email, oldest account first.
 */
function teampassGetActiveAdministrators(bool $withPassword = false): array
{
    $excludedIds = teampassGetSystemAccountIds();
    $sql = 'SELECT id, email FROM ' . prefixTable('users') . "
        WHERE admin = %i AND disabled = %i AND email != ''
        AND (deleted_at IS NULL OR deleted_at IN ('', '0'))"
        . ($withPassword === true ? " AND pw != ''" : '');

    return count($excludedIds) > 0
        ? DB::query($sql . ' AND id NOT IN %li ORDER BY id', 1, 0, $excludedIds)
        : DB::query($sql . ' ORDER BY id', 1, 0);
}

/**
 * Tell whether disabling or deleting these accounts would leave no human
 * administrator able to sign in. An administrator without an email still counts
 * as remaining: signing in does not need one.
 *
 * @param array<int> $userIds Accounts about to be disabled or deleted.
 * @return bool
 */
function teampassWouldRemoveLastAdministrator(array $userIds): bool
{
    $rows = DB::query(
        'SELECT id FROM ' . prefixTable('users') . "
        WHERE admin = %i AND disabled = %i
        AND (deleted_at IS NULL OR deleted_at IN ('', '0'))",
        1,
        0
    );
    $activeIds = array_diff(array_map('intval', array_column($rows, 'id')), teampassGetSystemAccountIds());

    return $activeIds !== [] && array_diff($activeIds, array_map('intval', $userIds)) === [];
}

/**
 * Build the system-health snapshot shared by the admin dashboard and Health.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings.
 * @param Language             $lang     Language service used for status labels.
 * @return array<string,mixed>
 */
function teampassGetSystemHealthOverview(array $SETTINGS, Language $lang): array
{
    $now = time();
    $secureFile = teampassGetSecureFileHealth($SETTINGS);
    $secureFileTextKeys = array(
        'ok' => 'health_status_ok',
        'not_configured' => 'health_secure_file_not_configured',
        'missing' => 'health_secure_file_missing',
        'not_readable' => 'health_secure_file_not_readable',
        'defuse_unavailable' => 'health_secure_file_invalid',
        'invalid' => 'health_secure_file_invalid',
    );
    $secureFileTextKey = $secureFileTextKeys[(string) $secureFile['reason']] ?? 'health_secure_file_invalid';

    $excludedIds = teampassGetSystemAccountIds();
    $excludedSql = empty($excludedIds) === true
        ? ''
        : ' AND id NOT IN (' . implode(',', array_map('intval', $excludedIds)) . ')';
    $sessionsCount = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . '
        WHERE session_end > %i AND disabled = 0 AND deleted_at IS NULL' . $excludedSql,
        $now
    );

    DB::query(
        'SELECT valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s AND valeur >= %d',
        'admin',
        'last_cron_exec',
        $now - 600
    );

    $cronDelayReason = '';
    if (DB::count() === 0) {
        $cronStatus = 'danger';
        $cronText = $lang->get('error');
    } else {
        $cronStatus = 'success';
        $cronText = $lang->get('health_status_ok');

        $oldestStuck = DB::queryFirstField(
            'SELECT MIN(started_at) FROM ' . prefixTable('background_tasks') . '
            WHERE is_in_progress = 1
            AND started_at IS NOT NULL AND started_at <> "" AND started_at <> 0'
        );
        if ($oldestStuck !== null && ($now - (int) $oldestStuck) > 1800) {
            $cronStatus = 'warning';
            $cronText = $lang->get('health_cron_stuck');
            $cronDelayReason = 'stuck';
        } else {
            $oldestPending = DB::queryFirstField(
                'SELECT MIN(created_at) FROM ' . prefixTable('background_tasks') . '
                WHERE is_in_progress = 0
                AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)'
            );
            if ($oldestPending !== null && ($now - (int) $oldestPending) > 300) {
                $cronStatus = 'warning';
                $cronText = $lang->get('health_cron_delayed');
                $cronDelayReason = 'pending';
            }
        }
    }

    $cronTooltip = '';
    if ($cronStatus === 'danger') {
        $cronTooltip = $lang->get('health_cron_error_help');
    } elseif ($cronDelayReason === 'stuck') {
        $cronTooltip = $lang->get('health_cron_stuck_help');
    } elseif ($cronDelayReason === 'pending') {
        $cronTooltip = $lang->get('health_cron_delayed_help');
    }

    $fileIntegrity = tpFileIntegrityLoadSummary(TEAMPASS_ROOT);
    $fileIntegrityTask = DB::queryFirstRow(
        'SELECT status, is_in_progress, finished_at, error_message
        FROM ' . prefixTable('background_tasks') . '
        WHERE process_type = %s
        ORDER BY increment_id DESC
        LIMIT 1',
        'file_integrity_scan'
    );
    if (is_array($fileIntegrityTask)) {
        $fileIntegrityTaskActive = in_array((int) ($fileIntegrityTask['is_in_progress'] ?? -1), [0, 1], true)
            && empty($fileIntegrityTask['finished_at']);
        if ($fileIntegrityTaskActive) {
            $fileIntegrity['running'] = true;
            $fileIntegrity['status'] = 'running';
        } elseif (
            (string) ($fileIntegrityTask['status'] ?? '') === 'failed'
            && (int) ($fileIntegrityTask['finished_at'] ?? 0) >= (int) ($fileIntegrity['completed_at'] ?? 0)
        ) {
            $fileIntegrity['status'] = 'error';
            $fileIntegrity['last_error'] = (string) ($fileIntegrityTask['error_message'] ?? '');
            $fileIntegrity['failed_at'] = (int) ($fileIntegrityTask['finished_at'] ?? 0);
        }
    }
    $unknownFilesCount = (int) ($fileIntegrity['counts']['unknown'] ?? 0);

    $websocketEnabled = (string) ($SETTINGS['websocket_enabled'] ?? '0') === '1';
    $websocketHost = (string) ($SETTINGS['websocket_host'] ?? '127.0.0.1');
    $websocketPort = (int) ($SETTINGS['websocket_port'] ?? 8080);
    $websocketRunning = false;
    $websocketStatus = 'disabled';
    $websocketText = $lang->get('disabled');

    if ($websocketEnabled === true) {
        $socket = @fsockopen($websocketHost, $websocketPort, $errno, $errstr, 2);
        if (is_resource($socket) === true) {
            fclose($socket);
            $websocketRunning = true;
            $websocketStatus = 'success';
            $websocketText = $lang->get('health_status_ok');
        } else {
            $websocketStatus = 'danger';
            $websocketText = $lang->get('error');
        }
    }

    // A readable instance key is not enough: nothing else reports a TP account key that no longer
    // opens, while it silently leaves every user whose keys are generated without access.
    $encryptionStatus = (string) $secureFile['status'];
    $encryptionText = $lang->get($secureFileTextKey);
    $encryptionReason = (string) $secureFile['reason'];
    if ($encryptionStatus === 'success') {
        $tpKeyStatus = tpUserKeyDiagnosis($SETTINGS)['status'];
        if ($tpKeyStatus !== 'ok') {
            $encryptionStatus = 'danger';
            $encryptionText = $lang->get('health_tp_key_unusable');
            $encryptionReason = 'tp_key_' . $tpKeyStatus;
        }
    }

    return array(
        'encryption' => array(
            'status' => $encryptionStatus,
            'text' => $encryptionText,
            'reason' => $encryptionReason,
        ),
        'sessions' => array('count' => $sessionsCount),
        'cron' => array(
            'status' => $cronStatus,
            'text' => $cronText,
            'tooltip' => $cronTooltip,
        ),
        'unknown_files' => array('count' => $unknownFilesCount),
        'file_integrity' => $fileIntegrity,
        'websocket' => array(
            'status' => $websocketStatus,
            'text' => $websocketText,
            'enabled' => $websocketEnabled,
            'running' => $websocketRunning,
            'host' => $websocketHost,
            'port' => $websocketPort,
        ),
    );
}

/**
 * Generating a defuse key.
 *
 * @return string
 */
function defuse_generate_key()
{
    $key = Key::createNewRandomKey();
    $key = $key->saveToAsciiSafeString();
    return $key;
}

/**
 * Generate a Defuse personal key.
 *
 * @param string $psk psk used
 *
 * @return string
 */
function defuse_generate_personal_key(string $psk): string
{
    $protected_key = KeyProtectedByPassword::createRandomPasswordProtectedKey($psk);
    return $protected_key->saveToAsciiSafeString(); // save this in user table
}

/**
 * Validate persoanl key with defuse.
 *
 * @param string $psk                   the user's psk
 * @param string $protected_key_encoded special key
 *
 * @return string
 */
function defuse_validate_personal_key(string $psk, string $protected_key_encoded): string
{
    try {
        $protected_key_encoded = KeyProtectedByPassword::loadFromAsciiSafeString($protected_key_encoded);
        $user_key = $protected_key_encoded->unlockKey($psk);
        $user_key_encoded = $user_key->saveToAsciiSafeString();
    } catch (CryptoException\EnvironmentIsBrokenException $ex) {
        return 'Error - Major issue as the encryption is broken.';
    } catch (CryptoException\WrongKeyOrModifiedCiphertextException $ex) {
        return 'Error - The saltkey is not the correct one.';
    }

    return $user_key_encoded;
    // store it in session once user has entered his psk
}

/**
 * Decrypt a defuse string if encrypted.
 *
 * @param string $value Encrypted string
 *
 * @return string Decrypted string
 */
function defuseReturnDecrypted(string $value): string
{
    if (substr($value, 0, 3) === 'def') {
        $value = cryption($value, '', 'decrypt')['string'];
    }

    return $value;
}

/**
 * Trims a string depending on a specific string.
 *
 * @param string|array $chaine  what to trim
 * @param string       $element trim on what
 *
 * @return string
 */
function trimElement($chaine, string $element): string
{
    if (! empty($chaine)) {
        if (is_array($chaine) === true) {
            $chaine = implode(';', $chaine);
        }
        $chaine = trim($chaine);
        if (substr($chaine, 0, 1) === $element) {
            $chaine = substr($chaine, 1);
        }
        if (substr($chaine, strlen($chaine) - 1, 1) === $element) {
            $chaine = substr($chaine, 0, strlen($chaine) - 1);
        }
    }

    return $chaine;
}

/**
 * Permits to suppress all "special" characters from string.
 *
 * @param string $string  what to clean
 * @param bool   $special use of special chars?
 *
 * @return string
 */
function cleanString(string $string, bool $special = false): string
{
    // Create temporary table for special characters escape
    $tabSpecialChar = [];
    for ($i = 0; $i <= 31; ++$i) {
        $tabSpecialChar[] = chr($i);
    }
    array_push($tabSpecialChar, '<br />');
    if ((int) $special === 1) {
        $tabSpecialChar = array_merge($tabSpecialChar, ['</li>', '<ul>', '<ol>']);
    }

    return str_replace($tabSpecialChar, "\n", $string);
}

/**
 * Erro manager for DB.
 *
 * @param array $params output from query
 *
 * @return void
 */
function db_error_handler(array $params): void
{
    echo 'Error: ' . $params['error'] . "<br>\n";
    echo 'Query: ' . $params['query'] . "<br>\n";
    throw new Exception('Error - Query', 1);
}

/**
 * Identify user's rights
 *
 * @param string|array $groupesInterditsUser Forbidden folders (from users_groups_forbidden)
 * @param string       $isAdmin              Admin flag
 * @param string|null  $idFonctions          Semicolon-separated role IDs
 *
 * @return bool
 */
function identifyUserRights(
    $groupesInterditsUser,
    $isAdmin,
    ?string $idFonctions,
    $SETTINGS
) {
    $session = SessionManager::getSession();
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

    // Check if user is ADMINISTRATOR
    (int) $isAdmin === 1 ?
        identAdmin(
            $idFonctions ?? ''
        )
        :
        identUser(
            $SETTINGS,
            $tree,
            $groupesInterditsUser,
            $idFonctions
        );

    // update user's timestamp
    DB::update(
        prefixTable('users'),
        [
            'timestamp' => time(),
        ],
        'id=%i',
        $session->get('user-id')
    );

    return true;
}

/**
 * Refresh the current web user's folder and role scope once per request.
 *
 * AJAX handlers do not load core.php. Refresh before authorization shortcuts as
 * well as before uncached dropdown/tree builds, so revoked grants cannot survive
 * in session arrays. A missing/disabled account must not reuse its previous scope.
 *
 * @param array $SETTINGS Application settings
 * @return bool Whether a current, active account was found
 */
function refreshUserFolderPermissionScope(array $SETTINGS): bool
{
    static $refreshed = null;
    if ($refreshed !== null) {
        return $refreshed;
    }
    $session = SessionManager::getSession();
    $userData = DB::queryFirstRow(
        'SELECT u.admin, u.disabled, u.personal_folder, u.read_only, u.can_create_root_folder,
        agg_gforbid.groupes_interdits, agg_roles.fonction_id, agg_roles.roles_from_ad_groups
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN (
            SELECT user_id, GROUP_CONCAT(group_id ORDER BY group_id SEPARATOR ";") AS groupes_interdits
            FROM ' . prefixTable('users_groups_forbidden') . '
            GROUP BY user_id
        ) agg_gforbid ON agg_gforbid.user_id = u.id
        LEFT JOIN (
            SELECT user_id,
                GROUP_CONCAT(DISTINCT CASE WHEN source = "manual" THEN role_id END ORDER BY role_id SEPARATOR ";") AS fonction_id,
                GROUP_CONCAT(DISTINCT CASE WHEN source IN ("ad", "oauth2") THEN role_id END ORDER BY role_id SEPARATOR ";") AS roles_from_ad_groups
            FROM ' . prefixTable('users_roles') . '
            GROUP BY user_id
        ) agg_roles ON agg_roles.user_id = u.id
        WHERE u.id = %i',
        (int) $session->get('user-id')
    );
    if (empty($userData) || (int) $userData['disabled'] === 1) {
        foreach (['user-accessible_folders', 'user-personal_folders', 'user-read_only_folders',
            'user-allowed_folders_by_definition', 'user-roles_array', 'system-array_roles'] as $key) {
            $session->set($key, []);
        }
        $session->set('user-roles', '');
        return $refreshed = false;
    }
    $roles = folderCacheNormalizeIds(array_merge(
        explode(';', (string) ($userData['fonction_id'] ?? '')),
        explode(';', (string) ($userData['roles_from_ad_groups'] ?? ''))
    ));
    $session->set('user-roles', implode(';', $roles));
    // Keep the string IDs used by identify.php and strict role-scope consumers.
    $session->set('user-roles_array', array_map('strval', $roles));
    // Both item restrictions and getRoleBasedAccess() must see the current roles.
    $session->set('system-array_roles', $roles === [] ? [] : DB::query(
        'SELECT id, title FROM ' . prefixTable('roles_title') . ' WHERE id IN %li',
        $roles
    ));
    $session->set('user-personal_folder_enabled', (int) $userData['personal_folder']);
    // Raw value, as identify.php stores it: a cast would activate the strict
    // `=== 1` checks of the item/folder handlers and lock read-only accounts
    // out of their own personal folder.
    $session->set('user-read_only', $userData['read_only']);
    // Recomputed from the current roles, so losing a role also withdraws the right (#5513).
    $session->set('user-can_create_root_folder', getEffectiveRootFolderRight($userData['can_create_root_folder'], $roles));
    $session->set('user-allowed_folders_by_definition', []);
    identifyUserRights(
        $userData['groupes_interdits'] ?? [],
        $userData['admin'],
        implode(';', $roles),
        $SETTINGS
    );
    if ((int) $session->get('user-can_create_root_folder') === 1) {
        SessionManager::addRemoveFromSessionArray('user-accessible_folders', [0], 'add');
    }
    return $refreshed = true;
}

/**
 * Effective "create a folder at root level" right: the user's own flag, or the flag of any
 * role the user holds, set manually or mapped from an LDAP/AD group (#5513).
 *
 * @param mixed $userFlag users.can_create_root_folder
 * @param array $roleIds  Role ids held by the user
 *
 * @return int 1 when granted, 0 otherwise
 */
function getEffectiveRootFolderRight($userFlag, array $roleIds): int
{
    if ((int) $userFlag === 1) {
        return 1;
    }
    $roleIds = array_values(array_unique(array_filter(
        array_map('intval', $roleIds),
        static fn (int $roleId): bool => $roleId > 0
    )));
    if ($roleIds === []) {
        return 0;
    }

    return (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('roles_title') . ' WHERE id IN %li AND can_create_root_folder = 1',
        $roleIds
    ) > 0 ? 1 : 0;
}

/**
 * Identify administrator.
 *
 * @param string $idFonctions Roles of user
 *
 * @return bool
 */
function identAdmin(string $idFonctions)
{
    
    $session = SessionManager::getSession();
    $groupesVisibles = [];
    $session->set('user-personal_folders', []);
    $session->set('user-accessible_folders', []);
    $session->set('user-no_access_folders', []);
    $session->set('user-personal_visible_folders', []);
    $session->set('user-read_only_folders', []);
    $session->set('system-list_folders_editable_by_role', []);
    $session->set('user-forbiden_personal_folders', []);
    
    // Get list of Folders
    $rows = DB::query('SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = %i', 0);
    foreach ($rows as $record) {
        array_push($groupesVisibles, $record['id']);
    }
    $session->set('user-accessible_folders', $groupesVisibles);

    // get complete list of ROLES
    $tmp = array_filter(explode(';', $idFonctions));
    $rows = DB::query(
        'SELECT * FROM ' . prefixTable('roles_title') . '
        ORDER BY title ASC'
    );
    foreach ($rows as $record) {
        if (! empty($record['id']) && ! in_array($record['id'], $tmp)) {
            array_push($tmp, $record['id']);
        }
    }
    $session->set('user-roles', implode(';', $tmp));
    $session->set('user-admin', 1);
    // Check if admin has created Folders and Roles
    DB::query('SELECT * FROM ' . prefixTable('nested_tree') . '');
    $session->set('user-nb_folders', DB::count());
    DB::query('SELECT * FROM ' . prefixTable('roles_title'));
    $session->set('user-nb_roles', DB::count());

    return true;
}

/**
 * Permits to convert an element to array.
 *
 * @param string|array $element Any value to be returned as array
 *
 * @return array
 */
function convertToArray(array|string|null $element): array
{
    if ($element === null) {
        return [];
    }
    if (is_string($element) === true) {
        if (empty($element) === true) {
            return [];
        }
        return explode(
            ';',
            trimElement($element, ';')
        );
    }
    return $element;
}

/**
 * Defines the rights the user has.
 * Access is resolved from roles AND per-user direct grants (users_groups).
 * Priority: denied (users_groups_forbidden) > direct grant (users_groups) > roles.
 * A direct grant always gives full write access and overrides a role-based read-only.
 *
 * @param array        $SETTINGS        Teampass settings
 * @param object       $tree            Tree of folders
 * @param string|array $noAccessFolders Forbidden folders (from users_groups_forbidden)
 * @param string|array $userRoles       Roles of user (semicolon-separated or array)
 *
 * @return bool
 */
function identUser(
    array $SETTINGS,
    object $tree,
    $noAccessFolders = [],
    $userRoles = []
) {
    $session = SessionManager::getSession();
    // Init
    $session->set('user-accessible_folders', []);
    $session->set('user-personal_folders', []);
    $session->set('user-no_access_folders', []);
    $session->set('user-personal_visible_folders', []);
    $session->set('user-read_only_folders', []);
    $session->set('user-user-roles', $userRoles);
    $session->set('user-admin', 0);
    // init
    $personalFolders = [];
    $readOnlyFolders = [];
    $noAccessPersonalFolders = [];
    $allowedFoldersByRoles = [];
    $globalsUserId = $session->get('user-id');
    $globalsPersonalFolders = $session->get('user-personal_folder_enabled');
    // Ensure consistency in array format
    $noAccessFolders = convertToArray($noAccessFolders);
    $userRoles = convertToArray($userRoles);

    // Load per-user direct folder grants (admin-configured "Allowed Folders").
    // These take priority over role-based access: an explicitly granted folder is always
    // fully accessible (write), even if a role would give read-only on it.
    // Denied folders (users_groups_forbidden / $noAccessFolders) still override direct grants.
    $directGrantFolders = array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT group_id FROM ' . prefixTable('users_groups') . ' WHERE user_id = %i',
            $globalsUserId
        )
    );
    $session->set('user-allowed_folders_by_definition', $directGrantFolders);

    // Get list of folders depending on Roles
    $arrays = identUserGetFoldersFromRoles(
        $userRoles,
        $allowedFoldersByRoles,
        $readOnlyFolders
    );
    $allowedFoldersByRoles = $arrays['allowedFoldersByRoles'];
    $readOnlyFolders = $arrays['readOnlyFolders'];

    // Direct grants override role-based read-only: if a folder is explicitly granted,
    // remove it from the read-only list so the user gets full write access.
    if (!empty($directGrantFolders)) {
        $readOnlyFolders = array_values(array_diff($readOnlyFolders, $directGrantFolders));
    }

    // Get list of Personal Folders, merging direct grants as the base allowed set
    $arrays = identUserGetPFList(
        $globalsPersonalFolders,
        $directGrantFolders,
        $globalsUserId,
        $personalFolders,
        $noAccessPersonalFolders,
        $allowedFoldersByRoles,
        $readOnlyFolders,
        $noAccessFolders,
        isset($SETTINGS['enable_pf_feature']) === true ? $SETTINGS['enable_pf_feature'] : 0,
        $tree
    );
    $allowedFolders = $arrays['allowedFolders'];
    $personalFolders = $arrays['personalFolders'];
    $noAccessPersonalFolders = $arrays['noAccessPersonalFolders'];
    
    // Return data
    $session->set('user-accessible_folders', array_unique(array_merge($allowedFolders, $personalFolders), SORT_NUMERIC));
    $session->set('user-read_only_folders', $readOnlyFolders);
    $session->set('user-no_access_folders', $noAccessFolders);
    $session->set('user-personal_folders', $personalFolders);
    //$session->set('user-list_folders_limited', $foldersLimited);
    $session->set('system-list_folders_editable_by_role', $allowedFoldersByRoles, 'SESSION');
    $session->set('user-forbiden_personal_folders', $noAccessPersonalFolders);
    // Folders and Roles numbers
    DB::queryFirstRow('SELECT id FROM ' . prefixTable('nested_tree') . '');
    DB::queryFirstRow('SELECT id FROM ' . prefixTable('nested_tree') . '');
    $session->set('user-nb_folders', DB::count());
    DB::queryFirstRow('SELECT id FROM ' . prefixTable('roles_title'));
    DB::queryFirstRow('SELECT id FROM ' . prefixTable('roles_title'));
    $session->set('user-nb_roles', DB::count());
    // check if change proposals on User's items
    if (isset($SETTINGS['enable_suggestion']) === true && (int) $SETTINGS['enable_suggestion'] === 1) {
        $countNewItems = DB::query(
            'SELECT COUNT(*)
            FROM ' . prefixTable('items_change') . ' AS c
            LEFT JOIN ' . prefixTable('log_items') . ' AS i ON (c.item_id = i.id_item)
            WHERE i.action = %s AND i.id_user = %i',
            'at_creation',
            $globalsUserId
        );
        $session->set('user-nb_item_change_proposals', $countNewItems);
    } else {
        $session->set('user-nb_item_change_proposals', 0);
    }

    return true;
}

/**
 * Multi-role rule chosen by the administrator (Settings > Users > Permissions), read once per request.
 * A missing or unexpected value means 'restrictive'.
 *
 * @return string 'restrictive' or 'permissive'
 */
function roleAccessResolutionMode(): string
{
    static $mode = null;
    if ($mode === null) {
        $mode = roleAccessNormalizeMode((new ConfigManager())->getSetting('roles_access_resolution'));
    }

    return $mode;
}

/**
 * Resolve the effective access type of a user on a folder from every type their roles define on it,
 * with the multi-role rule chosen by the administrator.
 * Always pass the whole set of types, see roleAccessResolveTypes().
 *
 * @param array<int, mixed> $types Types from roles_values for one folder
 *
 * @return string Resolved type, '' when no known type
 */
function resolveFolderAccessTypes(array $types): string
{
    return roleAccessResolveTypes($types, roleAccessResolutionMode());
}

/**
 * Resolve the effective access type of a user on several folders in one query,
 * see resolveFolderAccessTypes(). A folder no role and no grant covers is absent from the result.
 *
 * @param array $folderIds          Folders to resolve
 * @param array $roleIds            Every role of the user, whatever its source
 * @param array $directGrantFolders Folders granted to the user directly: always W, whatever the roles say
 * @param string|null $mode        Multi-role rule, null for the one read once per request
 *
 * @return array<int, string> Folder id => resolved type
 */
function resolveFolderAccessTypesByFolder(array $folderIds, array $roleIds, array $directGrantFolders = [], ?string $mode = null): array
{
    $mode ??= roleAccessResolutionMode();
    $folderIds = folderCacheNormalizeIds($folderIds);
    $roleIds = folderCacheNormalizeIds($roleIds);
    $typesByFolder = [];
    if ($folderIds !== [] && $roleIds !== []) {
        $accessRows = DB::query(
            'SELECT DISTINCT folder_id, type FROM ' . prefixTable('roles_values') . '
            WHERE role_id IN %li AND folder_id IN %li',
            $roleIds,
            $folderIds
        );
        foreach ($accessRows as $accessRow) {
            $typesByFolder[(int) $accessRow['folder_id']][] = (string) $accessRow['type'];
        }
    }
    $grantedFolders = array_intersect($folderIds, array_map('intval', $directGrantFolders));

    return array_fill_keys($grantedFolders, 'W') + array_map(
        static fn (array $types): string => roleAccessResolveTypes($types, $mode),
        $typesByFolder
    );
}

/**
 * Get list of folders depending on Roles
 *
 * @param array $userRoles
 * @param array $allowedFoldersByRoles
 * @param array $readOnlyFolders
 *
 * @return array
 */
function identUserGetFoldersFromRoles(array $userRoles, array $allowedFoldersByRoles = [], array $readOnlyFolders = []) : array
{
    // No roles means no role-based folder access
    if (count($userRoles) === 0) {
        return [
            'readOnlyFolders' => $readOnlyFolders,
            'allowedFoldersByRoles' => $allowedFoldersByRoles
        ];
    }

    $rows = DB::query(
        'SELECT *
        FROM ' . prefixTable('roles_values') . '
        WHERE type IN %ls AND role_id IN %li',
        ['W', 'ND', 'NE', 'NDNE', 'R'],
        $userRoles,
    );
    foreach ($rows as $record) {
        if ($record['type'] === 'R') {
            array_push($readOnlyFolders, $record['folder_id']);
        } else {
            array_push($allowedFoldersByRoles, $record['folder_id']);
        }
    }
    $allowedFoldersByRoles = array_unique($allowedFoldersByRoles);
    $readOnlyFolders = array_unique($readOnlyFolders);
    
    // Same multi-role rule as resolveFolderAccessTypes(), on folders with R and another type
    if (roleAccessResolutionMode() === 'permissive') {
        // Any other type overrides R
        $readOnlyFolders = array_diff($readOnlyFolders, $allowedFoldersByRoles);
    } else {
        // R overrides W/ND/NE/NDNE
        $allowedFoldersByRoles = array_diff($allowedFoldersByRoles, $readOnlyFolders);
    }
    return [
        'readOnlyFolders' => $readOnlyFolders,
        'allowedFoldersByRoles' => $allowedFoldersByRoles
    ];
}

/**
 * Get list of Personal Folders
 * 
 * @param int $globalsPersonalFolders
 * @param array $allowedFolders
 * @param int $globalsUserId
 * @param array $personalFolders
 * @param array $noAccessPersonalFolders
 * @param array $allowedFoldersByRoles
 * @param array $readOnlyFolders
 * @param array $noAccessFolders
 * @param int $enablePfFeature
 * @param object $tree
 * 
 * @return array
 */
function identUserGetPFList(
    $globalsPersonalFolders,
    $allowedFolders,
    $globalsUserId,
    $personalFolders,
    $noAccessPersonalFolders,
    $allowedFoldersByRoles,
    $readOnlyFolders,
    $noAccessFolders,
    $enablePfFeature,
    $tree
)
{
    if (
        (int) $enablePfFeature === 1
        && (int) $globalsPersonalFolders === 1
    ) {
        $personalRootId = personalRootFolderId((int) $globalsUserId);
        if ($personalRootId > 0) {
            array_push($personalFolders, $personalRootId);
            array_push($allowedFolders, $personalRootId);
            // get all descendants
            $ids = $tree->getDescendants($personalRootId, false, false, true);
            foreach ($ids as $id) {
                //array_push($allowedFolders, $id);
                array_push($personalFolders, $id);
            }
        }
    }
    
    // Exclude all other PF
    $where = new WhereClause('and');
    $where->add('personal_folder=%i', 1);
    if (count($personalFolders) > 0) {
        $where->add('id NOT IN ('.implode(',', $personalFolders).')');
    }
    $persoFlds = DB::query(
        'SELECT id
        FROM ' . prefixTable('nested_tree') . '
        WHERE %l',
        $where
    );
    foreach ($persoFlds as $persoFldId) {
        array_push($noAccessPersonalFolders, $persoFldId['id']);
    }

    // All folders visibles
    $allowedFolders = array_unique(array_merge(
        $allowedFolders,
        $allowedFoldersByRoles,
        $readOnlyFolders
    ), SORT_NUMERIC);
    // Exclude from allowed folders all the specific user forbidden folders
    if (count($noAccessFolders) > 0) {
        $allowedFolders = array_diff($allowedFolders, $noAccessFolders);
    }

    return [
        'allowedFolders' => array_diff(array_diff($allowedFolders, $noAccessPersonalFolders), $personalFolders),
        'personalFolders' => $personalFolders,
        'noAccessPersonalFolders' => $noAccessPersonalFolders
    ];
}

/**
 * List every personal folder of the instance (all owners, roots and sub-folders).
 *
 * Folder-level counterpart of the items.perso flag, which is unreliable: an item created while the
 * client sent folder_is_personal = 0 is stored with perso = 0 in a personal folder, and the flag is
 * only repaired later, on folder listing. Any process that must leave personal objects alone has to
 * filter on this list rather than on items.perso.
 *
 * @return int[] Folder ids flagged personal (empty when the feature was never used).
 */
function getAllPersonalFolderIds(): array
{
    loadClasses('DB');

    return array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = %i',
            1
        )
    );
}

/**
 * List every folder sitting in a personal tree, whatever its own personal_folder flag says.
 *
 * getAllPersonalFolderIds() only returns the folders whose flag is set, which is not enough for
 * the administration screens: a sub-folder created under a personal root keeps personal_folder = 0
 * when the flag was never written (legacy data, copy_folder, import). Those rows then leak into
 * every list filtered on the raw flag. Same containment rule as
 * getFolderIdentityWithPersonalFlag(), applied to the whole tree in a single query.
 *
 * @return int[] Folder ids inside a personal tree (empty when the feature was never used).
 */
function getPersonalFolderIdsWithDescendants(): array
{
    loadClasses('DB');

    return array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT DISTINCT folder.id
            FROM ' . prefixTable('nested_tree') . ' AS folder
            INNER JOIN ' . prefixTable('nested_tree') . ' AS personal_root
                ON personal_root.personal_folder = %i
                AND folder.nleft >= personal_root.nleft
                AND folder.nright <= personal_root.nright',
            1
        )
    );
}

/**
 * Definition of the object scopes handled by the "Restore missing sharekeys" tool.
 *
 * Each scope maps an object source (always aliased "o", its parent item aliased "i" when a join is
 * needed) to its sharekeys table, plus the WHERE clause selecting the objects to work on. Callers
 * build their own SELECT on top: the Tools page counts, the background task paginates.
 *
 * It lives here rather than next to one of its callers because both must agree: the analysis is
 * read by an administrator as a prediction of what the repair will do, so a scope the analysis
 * counts and the task skips shows up as a number that never reaches zero.
 *
 * Shared and personal objects need opposite treatments - a shared object key goes to every eligible
 * user, a personal one to its owner alone (SEC-8 invariant I1) - so they are two scopes, selected
 * by one predicate and its negation. That is deliberate: it makes them a partition, and an object
 * can never fall outside both and become invisible to the tool.
 *
 * The predicate is containment first: a sub-folder created under a personal root keeps
 * personal_folder = 0 when the flag was never written (legacy data, copy_folder, import). items.perso
 * is kept as a second, independent signal because it is 0 on items created while the client sent
 * folder_is_personal = 0, and 1 on the rare item flagged personal outside any personal tree - which
 * the personal pass then reports as "owner unresolved" instead of silently redistributing.
 *
 * @param bool $personal false = shared objects only (default), true = personal objects only.
 *
 * 'objectWhere' is the object-type condition alone, without the scope test - what a caller needs
 * when it scopes the objects itself, as the personal self-repair does on one user's own tree.
 *
 * 'ciphertext' and 'meta' name the encrypted value and its AES v2 metadata, so an object key can be
 * checked against what it must open. They are empty for files, whose content lives on disk.
 *
 * @return array<string, array{table: string, from: string, where: string, itemAlias: string, objectWhere: string, ciphertext: string, meta: string}>
 */
function restoreSharekeysScopeDefs(bool $personal = false): array
{
    $personalFolders = getPersonalFolderIdsWithDescendants();

    $scopeTest = static function (string $alias) use ($personal, $personalFolders): string {
        // COALESCE, because an item whose folder was deleted carries id_tree = NULL: without it
        // the IN() yields NULL, the predicate and its negation are both NULL, and the object
        // silently belongs to neither scope. Folder id 0 is the tree root, never a personal folder.
        $isPersonal = $alias . '.perso = 1';
        if (count($personalFolders) > 0) {
            $isPersonal = '(' . $isPersonal . ' OR COALESCE(' . $alias . '.id_tree, 0) IN (' . implode(',', $personalFolders) . '))';
        }

        return $personal === true ? '(' . $isPersonal . ')' : 'NOT (' . $isPersonal . ')';
    };

    $objectWhere = [
        'items' => '',
        'fields' => 'o.encryption_type = "' . TP_ENCRYPTION_NAME . '"',
        'files' => 'o.status = "' . TP_ENCRYPTION_NAME . '"',
        'webauthn' => '',
    ];
    $where = static function (string $scope, string $alias) use ($objectWhere, $scopeTest): string {
        return $objectWhere[$scope] === ''
            ? $scopeTest($alias)
            : $objectWhere[$scope] . ' AND ' . $scopeTest($alias);
    };

    return [
        'items' => [
            'table' => 'sharekeys_items',
            'from' => prefixTable('items') . ' AS o',
            'itemAlias' => 'o',
            'objectWhere' => $objectWhere['items'],
            'where' => $where('items', 'o'),
            'ciphertext' => 'o.pw',
            'meta' => 'o.pw_iv',
        ],
        'fields' => [
            'table' => 'sharekeys_fields',
            'from' => prefixTable('categories_items') . ' AS o INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = o.item_id)',
            'itemAlias' => 'i',
            'objectWhere' => $objectWhere['fields'],
            'where' => $where('fields', 'i'),
            'ciphertext' => 'o.data',
            'meta' => 'o.data_iv',
        ],
        'files' => [
            'table' => 'sharekeys_files',
            'from' => prefixTable('files') . ' AS o INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = o.id_item)',
            'itemAlias' => 'i',
            'objectWhere' => $objectWhere['files'],
            'where' => $where('files', 'i'),
            'ciphertext' => '',
            'meta' => '',
        ],
        'webauthn' => [
            'table' => 'sharekeys_webauthn',
            'from' => prefixTable('webauthn_credentials') . ' AS o INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = o.item_id)',
            'itemAlias' => 'i',
            'objectWhere' => $objectWhere['webauthn'],
            'where' => $where('webauthn', 'i'),
            'ciphertext' => 'o.private_key',
            'meta' => 'o.private_key_meta',
        ],
    ];
}

/**
 * SQL select fragment returning, for a "Restore missing sharekeys" scope, the object's ciphertext
 * and AES v2 metadata aliased "ciphertext" and "meta" - two empty strings for a scope whose content
 * cannot be checked (files).
 *
 * @param array{ciphertext: string, meta: string} $def Scope definition from restoreSharekeysScopeDefs()
 *
 * @return string Fragment starting with a comma, to append to a column list
 */
function restoreSharekeysCipherColumns(array $def): string
{
    if ($def['ciphertext'] === '') {
        return ', "" AS ciphertext, "" AS meta';
    }

    return ', ' . $def['ciphertext'] . ' AS ciphertext, COALESCE(' . $def['meta'] . ', "") AS meta';
}

/**
 * Check an object key against the object it is stored for. A sharekey only proves a key was
 * encrypted for a user, not that the object is still encrypted with it.
 *
 * 'opens' is true when the ciphertext decrypts (valid padding, or authenticated AES v2), 'proves'
 * when the plaintext is also plausible - see sharekeyRepairDecryptionProvesKey(). A scope without
 * ciphertext (files) cannot be checked: any non-empty key is accepted there.
 *
 * @param string $objectKey  Object key decrypted from a sharekey (base64)
 * @param string $ciphertext Stored ciphertext
 * @param string $meta       Stored AES v2 metadata
 * @param bool   $checkable  False for a scope without ciphertext
 *
 * @return array{opens: bool, proves: bool}
 */
function restoreSharekeysCheckObjectKey(string $objectKey, string $ciphertext, string $meta, bool $checkable): array
{
    if ($objectKey === '') {
        return ['opens' => false, 'proves' => false];
    }
    if ($checkable === false || $ciphertext === '') {
        return ['opens' => true, 'proves' => true];
    }

    $decryption = doDataDecryptionWithStatus($ciphertext, $objectKey, $meta);

    return [
        'opens' => (bool) $decryption['success'],
        'proves' => sharekeyRepairDecryptionProvesKey(
            (bool) $decryption['success'],
            (string) $decryption['string'],
            $ciphertext,
            $meta
        ),
    ];
}

/**
 * Open the key pair of the internal TP account, which needs no human password: its password is
 * stored encrypted with the instance key. When that fails, say which link of the chain broke
 * (tpUserKeyStatus()).
 *
 * The rest of the instance can keep working for years without this key - a new item reaches every
 * user through their public keys alone - while every key generation for a user, and every repair,
 * depends on it.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return array{status: string, private_key: string, public_key: string} private_key is empty
 *                                                                          unless status is 'ok'
 */
function tpUserKeyDiagnosis(array $SETTINGS): array
{
    $userTpInfo = DB::queryFirstRow(
        'SELECT u.pw, u.public_key, pk.private_key
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
        WHERE u.id = %i',
        TP_USER_ID
    );
    if ($userTpInfo === null) {
        return ['status' => tpUserKeyStatus(false, false, false, false), 'private_key' => '', 'public_key' => ''];
    }

    // A wrong or unreadable instance key throws before cryption() can report it
    try {
        $decryptedData = cryption((string) ($userTpInfo['pw'] ?? ''), '', 'decrypt', $SETTINGS);
        $password = $decryptedData['error'] === false ? (string) $decryptedData['string'] : '';
    } catch (Throwable $e) {
        $password = '';
    }
    $storedPrivateKey = (string) ($userTpInfo['private_key'] ?? '');
    $privateKey = $password !== '' && $storedPrivateKey !== ''
        ? (string) decryptPrivateKey($password, $storedPrivateKey)
        : '';

    return [
        'status' => tpUserKeyStatus(true, $password !== '', $storedPrivateKey !== '', $privateKey !== ''),
        'private_key' => $privateKey,
        'public_key' => (string) ($userTpInfo['public_key'] ?? ''),
    ];
}

/**
 * Give the internal TP account a new key pair, once its current one can no longer be opened.
 *
 * Every sharekey the account holds was encrypted for the previous pair, so none of them opens
 * anything any more. They are deleted: the objects then count as missing their reference key
 * wherever that matters - the Tools analysis, its reference-key pass, which recreates the key of
 * every shared object a chosen user can open, and each owner's own repair of their personal
 * items, which only fills a missing key. The previous private key stays in the history of
 * user_private_keys (is_current = 0); the account's key recovery columns are left alone.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return int Number of sharekeys deleted
 *
 * @throws RuntimeException When the instance key cannot encrypt the new password
 */
function rebuildTpUserKeyPair(array $SETTINGS): int
{
    $password = GenerateCryptKey(25, true, true, true, true);
    $encryptedPassword = cryption($password, '', 'encrypt', $SETTINGS);
    if ($encryptedPassword['error'] !== false || (string) $encryptedPassword['string'] === '') {
        throw new RuntimeException('The instance key cannot encrypt the password of the internal TP account.');
    }
    $userKeys = generateUserKeys($password, $SETTINGS);

    $accountData = [
        'pw' => (string) $encryptedPassword['string'],
        'public_key' => $userKeys['public_key'],
        'private_key' => $userKeys['private_key'],
        'encryption_version' => 3,
        'phpseclibv3_migration_completed' => 1,
    ];

    $deleted = 0;
    DB::startTransaction();
    try {
        $accountExists = (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE id = %i',
            TP_USER_ID
        ) > 0;
        if ($accountExists === true) {
            DB::update(prefixTable('users'), $accountData, 'id = %i', TP_USER_ID);
        } else {
            // Same row as the installer creates
            DB::insert(
                prefixTable('users'),
                array_merge(
                    [
                        'id' => TP_USER_ID,
                        'login' => 'TP',
                        'derniers' => '',
                        'key_tempo' => '',
                        'last_pw_change' => '',
                        'last_pw' => '',
                        'admin' => 1,
                        'last_connexion' => '',
                        'gestionnaire' => 0,
                        'email' => 'none',
                        'user_ip' => 'none',
                        'personal_folder' => 0,
                        'is_ready_for_usage' => 1,
                        'otp_provided' => 0,
                        'created_at' => time(),
                    ],
                    $accountData
                )
            );
        }

        // Inline rather than insertPrivateKeyWithCurrentFlag(), which opens its own transaction
        DB::update(
            prefixTable('user_private_keys'),
            ['is_current' => false],
            'user_id = %i AND is_current = %i',
            TP_USER_ID,
            true
        );
        DB::insert(
            prefixTable('user_private_keys'),
            [
                'user_id' => TP_USER_ID,
                'private_key' => $userKeys['private_key'],
                'is_current' => true,
            ]
        );

        foreach (['sharekeys_items', 'sharekeys_fields', 'sharekeys_files', 'sharekeys_logs', 'sharekeys_suggestions', 'sharekeys_webauthn'] as $table) {
            DB::delete(prefixTable($table), 'user_id = %i', TP_USER_ID);
            $deleted += DB::affectedRows();
        }

        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }

    return $deleted;
}

/**
 * Load a user whose keys the "Restore missing sharekeys" tool may open objects with: an existing,
 * non-deleted account holding a key pair, never one of the internal system accounts.
 *
 * @param int $userId User id
 *
 * @return array{id: int, login: string, public_key: string, private_key: string}|null
 */
function restoreSharekeysSourceUser(int $userId): ?array
{
    $systemIds = array_map('intval', [TP_USER_ID, OTV_USER_ID, SSH_USER_ID, API_USER_ID]);
    if ($userId <= 0 || in_array($userId, $systemIds, true) === true) {
        return null;
    }

    $user = DB::queryFirstRow(
        'SELECT u.id, u.login, u.public_key, pk.private_key
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
        WHERE u.id = %i AND u.deleted_at IS NULL AND u.public_key != ""',
        $userId
    );
    if ($user === null || empty($user['private_key']) === true) {
        return null;
    }

    return [
        'id' => (int) $user['id'],
        'login' => (string) $user['login'],
        'public_key' => (string) $user['public_key'],
        'private_key' => (string) $user['private_key'],
    ];
}

/**
 * Map every folder of every personal tree to the user who owns it.
 *
 * The owner is the numeric title of the personal root above the folder - the same signal as
 * identUserGetPFList() and resolvePersonalFolderOwner(). It is resolved here for the whole tree in
 * a single query because the callers walk thousands of objects, and climbing the hierarchy per
 * object costs one query per level.
 *
 * Only the ABSOLUTE root counts (parent_id = 0), as in resolvePersonalFolderOwner(), which climbs
 * until it runs out of parents. Sub-folders of a personal tree carry personal_folder = 1 as well, so
 * matching every flagged ancestor would report several owners for the same folder and lose it as
 * ambiguous.
 *
 * The decision itself stays in personalRootOwnerId(): a root that is not flagged personal, or whose
 * title is not a plain user id, or is a system account, yields no owner. A folder still contained in
 * more than one personal root is ambiguous and deliberately left out of the map - callers must read
 * an absent owner as "do not touch", never as "guess".
 *
 * @return array<int, int> Folder id => owner user id.
 */
function personalFolderOwnersMap(): array
{
    loadClasses('DB');

    $rows = DB::query(
        'SELECT folder.id AS folder_id, personal_root.title AS owner_title
        FROM ' . prefixTable('nested_tree') . ' AS folder
        INNER JOIN ' . prefixTable('nested_tree') . ' AS personal_root
            ON personal_root.personal_folder = %i
            AND personal_root.parent_id = %i
            AND folder.nleft >= personal_root.nleft
            AND folder.nright <= personal_root.nright',
        1,
        0
    );

    $systemUserIds = [(int) TP_USER_ID, (int) API_USER_ID, (int) OTV_USER_ID, (int) SSH_USER_ID];
    $owners = [];
    $ambiguous = [];

    foreach ($rows as $row) {
        $folderId = (int) $row['folder_id'];
        $ownerId = personalRootOwnerId(
            ['personal_folder' => 1, 'title' => (string) $row['owner_title']],
            $systemUserIds
        );
        if ($ownerId === null || (isset($owners[$folderId]) === true && $owners[$folderId] !== $ownerId)) {
            $ambiguous[$folderId] = true;
            continue;
        }
        $owners[$folderId] = $ownerId;
    }

    return array_diff_key($owners, $ambiguous);
}

/**
 * List the personal folders that do NOT belong to the given user.
 *
 * Since the SEC-8 fix, TP_USER holds a recovery sharekey on every personal object. Any process
 * redistributing keys from TP_USER (user creation, password change, key regeneration) must
 * therefore exclude the other users' personal trees explicitly: the historical "the owner has no
 * sharekey on a foreign personal item" assumption no longer holds, and without this list the
 * target user inherits a valid sharekey on everybody's personal items.
 *
 * The ownership test is folder based (root of the personal tree titled with the user id), which is
 * the same signal as identUserGetPFList(); the items.perso column is not used as it is known to be
 * unreliable on items created before the folder flag was repaired.
 *
 * The full list is resolved by containment, not by the personal_folder flag: a sub-folder created
 * under someone else's personal root keeps the flag at 0 when it was never written, and a
 * flag-based list would leave that sub-folder out of the exclusion - handing the target user a
 * valid sharekey on another user's personal items.
 *
 * @param int $userId User whose own personal tree must stay in scope.
 *
 * @return int[] Folder ids belonging to another user's personal tree (empty when there is none).
 */
function getForeignPersonalFolderIds(int $userId): array
{
    $allPersonalFolders = getPersonalFolderIdsWithDescendants();
    if (count($allPersonalFolders) === 0) {
        return [];
    }

    return array_values(
        array_diff(
            array_map('intval', $allPersonalFolders),
            getOwnPersonalFolderIds($userId)
        )
    );
}

/**
 * List the personal folders belonging to the given user (root + descendants).
 *
 * The ownership test is folder based (root of the personal tree titled with the user id), the same
 * signal as identUserGetPFList(); items.perso is not used as it is known to be unreliable.
 *
 * @param int $userId Owner of the personal tree.
 *
 * @return int[] Folder ids of the user's own personal tree (empty when there is none).
 */
function getOwnPersonalFolderIds(int $userId): array
{
    loadClasses('DB');

    return array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT DISTINCT folder.id, folder.nleft
            FROM ' . prefixTable('nested_tree') . ' AS folder
            INNER JOIN ' . prefixTable('nested_tree') . ' AS personal_root
                ON personal_root.personal_folder = %i
                AND personal_root.parent_id = %i
                AND personal_root.title = %s
                AND folder.nleft >= personal_root.nleft
                AND folder.nright <= personal_root.nright
            ORDER BY folder.nleft ASC',
            1,
            0,
            (string) $userId
        )
    );
}

/**
 * Resolve the minimum password length used by the password-health classification.
 *
 * Admin setting `security_dashboard_min_password_length` (Options > Security posture), falling back
 * to TP_SECURITY_PASSWORD_MIN_LENGTH when the row is absent — which is the case on every instance
 * upgraded from a release that did not ship the setting. No upgrade script is therefore required:
 * save_option_change() upserts the row the first time an administrator changes the value.
 *
 * @return int Minimum length in characters (always >= 1).
 */
function securityPostureMinPasswordLength(): int
{
    static $minLength = null;
    if ($minLength !== null) {
        return $minLength;
    }

    $configManager = new ConfigManager();
    $settings = $configManager->getAllSettings();
    $configured = (int) ($settings['security_dashboard_min_password_length'] ?? 0);

    $minLength = $configured > 0 ? $configured : (int) TP_SECURITY_PASSWORD_MIN_LENGTH;

    return $minLength;
}

/**
 * Classify password health from the metadata stored with an item.
 *
 * Thin adapter over securityPasswordHealthClassify() (security_posture_logic.php) which holds the
 * DB-free truth table; this wrapper only injects the two configured thresholds.
 *
 * @param int|string|null $complexityLevel   Stored zxcvbn-derived complexity level.
 * @param int|null        $passwordLength    Stored (or live) password length.
 * @param bool            $hasStoredPassword Whether the item contains password ciphertext.
 *
 * @return string One of: empty, unassessed, weak, healthy.
 */
function securityPasswordHealthStatus(
    int|string|null $complexityLevel,
    ?int $passwordLength,
    bool $hasStoredPassword
): string
{
    return securityPasswordHealthClassify(
        $complexityLevel,
        $passwordLength,
        $hasStoredPassword,
        (int) TP_PW_STRENGTH_3,
        securityPostureMinPasswordLength()
    );
}

/**
 * Build canonical SQL expressions for password-health metadata.
 *
 * @param string $itemAlias SQL alias of the items table in the caller's query.
 *
 * @return array{weak:string,unassessed:string} CASE expressions returning zero or one.
 */
function securityPasswordHealthSql(string $itemAlias = 'i'): array
{
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $itemAlias) !== 1) {
        return [
            'weak' => '(CASE WHEN 1 = 0 THEN 1 ELSE 0 END)',
            'unassessed' => '(CASE WHEN 1 = 1 THEN 1 ELSE 0 END)',
        ];
    }

    // Mirrors securityPasswordHealthClassify() state by state, in the same order. An item holding
    // a passkey stores its empty password encrypted: without a length it is empty, not unassessed.
    $emptySql = '((' . $itemAlias . '.pw_len IS NULL OR CAST(' . $itemAlias . '.pw_len AS SIGNED) = 0)'
        . ' AND (COALESCE(' . $itemAlias . '.pw, \'\') = \'\''
        . ' OR EXISTS (SELECT 1 FROM ' . prefixTable('webauthn_credentials') . ' AS health_passkey'
        . ' WHERE health_passkey.item_id = ' . $itemAlias . '.id)))';

    $assessedSql = '(NOT ' . $emptySql
        . ' AND ' . $itemAlias . '.complexity_level IS NOT NULL'
        . ' AND ' . $itemAlias . '.complexity_level <> \'\''
        . ' AND ' . $itemAlias . '.complexity_level REGEXP \'^-?[0-9]+$\''
        . ' AND CAST(' . $itemAlias . '.complexity_level AS SIGNED) >= 0'
        . ' AND ' . $itemAlias . '.pw_len IS NOT NULL'
        . ' AND CAST(' . $itemAlias . '.pw_len AS SIGNED) > 0'
        . ')';

    return [
        'weak' => '(CASE WHEN ' . $assessedSql
            . ' AND (CAST(' . $itemAlias . '.complexity_level AS SIGNED) < ' . (int) TP_PW_STRENGTH_3
            . ' OR CAST(' . $itemAlias . '.pw_len AS SIGNED) < ' . securityPostureMinPasswordLength()
            . ') THEN 1 ELSE 0 END)',
        // An empty password is a known state, not a finding: excluded from both flags.
        'unassessed' => '(CASE WHEN NOT ' . $emptySql . ' AND NOT ' . $assessedSql . ' THEN 1 ELSE 0 END)',
    ];
}

/**
 * Resolve the role ids held by a user.
 *
 * Both manual and AD/LDAP sourced roles count, exactly like identUser(): filtering on the source
 * would hide folders granted through a directory group.
 *
 * @param int $userId User whose roles are read.
 * @param bool $fresh Bypass the request cache when rechecking a write.
 *
 * @return int[] Role ids, empty when the user holds none.
 */
function securityPostureUserRoleIds(int $userId, bool $fresh = false): array
{
    static $cache = [];
    if (!$fresh && array_key_exists($userId, $cache) === true) {
        return $cache[$userId];
    }

    loadClasses('DB');

    $roleIds = array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT role_id FROM ' . prefixTable('users_roles') . ' WHERE user_id = %i',
            $userId
        )
    );

    if (!$fresh) {
        $cache[$userId] = $roleIds;
    }
    return $roleIds;
}

/**
 * Resolve the folders whose items Security Posture may report for a user.
 *
 * Reads the grant/denial sets from the database — no session — so it works identically in a web
 * request and in a CLI background worker, then delegates every decision to the DB-free
 * securityPostureResolveAuthorizedFolders() (security_posture_logic.php).
 *
 * Memoized per user: get_score alone resolves this three times per page load.
 *
 * @param int $userId User whose read scope is resolved.
 * @param array|null $liveSettings Settings for an uncached authorization check.
 *
 * @return int[] Readable folder ids, unique and sorted ascending.
 */
function securityPostureAuthorizedFolderIds(int $userId, ?array $liveSettings = null): array
{
    static $cache = [];
    if ($liveSettings !== null) {
        return securityPostureReadFolderScope($userId, $liveSettings)['folders'];
    }

    return $cache[$userId] ??= securityPostureReadFolderScope($userId, null)['folders'];
}

/**
 * Resolve folder grants and the caller's personal tree in one pass.
 * Supplying settings requests fresh role membership for a live access check.
 *
 * @return array{folders: int[], personal: int[]} Intersect personal IDs with the grants before use.
 */
function securityPostureReadFolderScope(int $userId, ?array $liveSettings): array
{
    loadClasses('DB');

    $directGrantFolders = array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT group_id FROM ' . prefixTable('users_groups') . ' WHERE user_id = %i',
            $userId
        )
    );
    $deniedFolders = array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT group_id FROM ' . prefixTable('users_groups_forbidden') . ' WHERE user_id = %i',
            $userId
        )
    );

    // Readable role types, identical to identUserGetFoldersFromRoles().
    $roleGrantFolders = [];
    $userRoleIds = securityPostureUserRoleIds($userId, $liveSettings !== null);
    if (count($userRoleIds) > 0) {
        $roleGrantFolders = array_map(
            'intval',
            DB::queryFirstColumn(
                'SELECT folder_id FROM ' . prefixTable('roles_values') . '
                WHERE role_id IN %li AND type IN %ls',
                $userRoleIds,
                ['W', 'ND', 'NE', 'NDNE', 'R']
            )
        );
    }

    // Personal tree: only when the feature is enabled globally AND for this user, as in
    // identUserGetPFList().
    $ownPersonalFolders = [];
    $postureSettings = $liveSettings ?? (new ConfigManager())->getAllSettings();
    if ((int) ($postureSettings['enable_pf_feature'] ?? 0) === 1) {
        $userPersonalFolderEnabled = (int) DB::queryFirstField(
            'SELECT personal_folder FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
        if ($userPersonalFolderEnabled === 1) {
            $ownPersonalFolders = getOwnPersonalFolderIds($userId);
        }
    }

    $allPersonalFolders = getPersonalFolderIdsWithDescendants();
    if ($liveSettings !== null) {
        $folders = itemAccessScopeFolderIds(
            array_merge($directGrantFolders, $roleGrantFolders),
            $ownPersonalFolders,
            $deniedFolders,
            array_diff($allPersonalFolders, $ownPersonalFolders)
        );
    } else {
        $folders = securityPostureResolveAuthorizedFolders(
            $directGrantFolders,
            $roleGrantFolders,
            $deniedFolders,
            $ownPersonalFolders,
            // Use containment even for personal descendants missing the personal_folder flag.
            $allPersonalFolders
        );
    }

    return ['folders' => $folders, 'personal' => $ownPersonalFolders];
}

/**
 * Resolve the folders in which a user may edit items, for the Security Posture "Fix" shortcuts.
 *
 * Reads the grant sets from the database — no session — and delegates the decision to the DB-free
 * securityPostureResolveEditableFolders() (security_posture_logic.php), which mirrors the edit
 * check update_item enforces (getCurrentAccessRights()).
 *
 * Memoized per user.
 *
 * @param int $userId User whose edit scope is resolved.
 * @param array|null $liveSettings Settings for an uncached authorization check.
 *
 * @return int[] Editable folder ids, unique and sorted ascending.
 */
function securityPostureEditableFolderIds(int $userId, ?array $liveSettings = null): array
{
    static $cache = [];
    if ($liveSettings === null && array_key_exists($userId, $cache) === true) {
        return $cache[$userId];
    }

    loadClasses('DB');

    $account = DB::queryFirstRow(
        'SELECT admin, read_only FROM ' . prefixTable('users') . ' WHERE id = %i',
        $userId
    );
    $authorizedFolders = securityPostureAuthorizedFolderIds($userId, $liveSettings);
    if (is_array($account) === false || count($authorizedFolders) === 0) {
        if ($liveSettings === null) {
            $cache[$userId] = [];
        }
        return [];
    }

    $directGrantFolders = array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT group_id FROM ' . prefixTable('users_groups') . ' WHERE user_id = %i',
            $userId
        )
    );

    // Access type per folder, same multi-role rule as getRoleBasedAccess().
    $mode = $liveSettings === null ? null : roleAccessNormalizeMode($liveSettings['roles_access_resolution'] ?? null);
    $userRoleIds = securityPostureUserRoleIds($userId, $liveSettings !== null);
    $roleAccessByFolder = resolveFolderAccessTypesByFolder($authorizedFolders, $userRoleIds, [], $mode);

    // The read scope only holds the user's own personal tree, never another owner's.
    $ownPersonalFolders = array_values(array_intersect(
        $authorizedFolders,
        getPersonalFolderIdsWithDescendants()
    ));

    $editableFolders = securityPostureResolveEditableFolders(
        $authorizedFolders,
        $directGrantFolders,
        $roleAccessByFolder,
        $ownPersonalFolders,
        (int) $account['admin'] === 1,
        (int) $account['read_only'] === 1
    );

    if ($liveSettings === null) {
        $cache[$userId] = $editableFolders;
    }
    return $editableFolders;
}

/**
 * Resolve the folders whose items a Security Posture "Fix" shortcut may target for a user.
 *
 * Empty when none of the user's roles allows the shortcuts (roles_title.allow_security_posture_fix),
 * otherwise the folders in which the user may edit items. The shortcuts are only an incentive:
 * this never changes what the user may edit from the vault itself.
 *
 * Memoized per user.
 *
 * @param int $userId User whose shortcut scope is resolved.
 *
 * @return int[] Folder ids, unique and sorted ascending.
 */
function securityPostureFixableFolderIds(int $userId): array
{
    static $cache = [];
    if (array_key_exists($userId, $cache) === true) {
        return $cache[$userId];
    }

    loadClasses('DB');

    $roleFlags = [];
    $userRoleIds = securityPostureUserRoleIds($userId);
    if (count($userRoleIds) > 0) {
        $roleFlags = DB::queryFirstColumn(
            'SELECT allow_security_posture_fix FROM ' . prefixTable('roles_title') . ' WHERE id IN %li',
            $userRoleIds
        );
    }

    $cache[$userId] = securityPostureFixAllowedByRoles($roleFlags) === true
        ? securityPostureEditableFolderIds($userId)
        : [];

    return $cache[$userId];
}

/**
 * Build the SQL predicate limiting Security Posture data to items the user may read.
 *
 * A sharekey proves that the user can cryptographically unwrap an item key, but it is not an
 * authorization grant: keys survive role changes and are distributed more broadly than the set of
 * users currently allowed to browse a folder. This predicate adds the missing authorization half.
 *
 * Shape: the readable folders are resolved once in PHP and embedded as an `id_tree IN (...)` set,
 * so the only correlated work left per row is the item's own restriction check against the small,
 * item_id-indexed restriction_to_roles table. An earlier form used six correlated EXISTS
 * (including two nested_tree self-joins) evaluated for every scanned row; this one runs on hot
 * paths — get_score fires on every page load, get_folder_flags on every folder open, and the
 * item_health prune on every password save.
 *
 * Two deliberate exclusions, both narrower than the item browser and both fail-closed:
 *  - **administrators**: identAdmin() grants folder browsing, but show_details_item returns
 *    show_details = 0 for every non-personal item, so an administrator never reads item content.
 *    Listing those items here would disclose labels and folder paths they cannot open. They
 *    resolve to their own personal tree only; their organisation-wide view is the admin-only
 *    compliance report, which is global by design.
 *  - **the manager_edit derogation** on per-item restrictions: Security Posture reports the
 *    credentials a user holds in their own right, not the ones reachable through a management
 *    override.
 *
 * The caller must already join the items table with the alias supplied in $itemAlias.
 *
 * @param int    $userId    User whose read access is evaluated.
 * @param string $itemAlias SQL alias of the items table in the caller's query.
 *
 * @return string Parenthesized SQL predicate without a leading AND.
 */
function securityPostureItemAccessSql(int $userId, string $itemAlias = 'i'): string
{
    if ($userId <= 0 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $itemAlias) !== 1) {
        return '(1 = 0)';
    }

    $authorizedFolders = securityPostureAuthorizedFolderIds($userId);
    if (count($authorizedFolders) === 0) {
        return '(1 = 0)';
    }

    // The per-item restriction half is the canonical predicate shared with the REST API
    // (item_restriction_logic.php); only the folder set below is posture-specific.
    return '(' . $itemAlias . '.id_tree IN (' . implode(',', $authorizedFolders) . ')'
        . ' AND ' . itemRestrictionSqlPredicate(
            $userId,
            securityPostureUserRoleIds($userId),
            $itemAlias,
            prefixTable('restriction_to_roles')
        )
        . ')';
}


/**
 * Update the CACHE table.
 *
 * @param string $action   What to do
 * @param int    $ident    Ident format
 * @param int    $authorId User id to store as cache author. Useful outside web sessions.
 *
 * @return void
 */
function updateCacheTable(string $action, ?int $ident = null, ?int $authorId = null): void
{
    if ($action === 'reload') {
        // Rebuild full cache table
        cacheTableRefresh();
    } elseif ($action === 'update_value' && is_null($ident) === false) {
        // UPDATE an item
        cacheTableUpdate($ident, $authorId);
    } elseif ($action === 'add_value' && is_null($ident) === false) {
        // ADD an item
        cacheTableAdd($ident, $authorId);
    } elseif ($action === 'delete_value' && is_null($ident) === false) {
        // DELETE an item
        DB::delete(prefixTable('cache'), 'id = %i', $ident);
    }
}

/**
 * Cache table - refresh.
 *
 * @return void
 */
function cacheTableRefresh(): void
{
    // Load class DB
    loadClasses('DB');

    //Load Tree
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    // truncate table
    DB::query('TRUNCATE TABLE ' . prefixTable('cache'));
    // reload date
        $rows = DB::query(
            'SELECT i.*,
                IFNULL(c.id_user, 0) AS id_user,
                IFNULL(l.date, IFNULL(c.date, 0)) AS date
            FROM ' . prefixTable('items') . ' as i
            LEFT JOIN ' . prefixTable('log_items') . ' as c
                ON (c.id_item = i.id AND c.action = %s)
            LEFT JOIN (
                SELECT id_item, MAX(CAST(date AS UNSIGNED)) AS date
                FROM ' . prefixTable('log_items') . '
                WHERE action = %s
                OR (action = %s AND raison LIKE %s)
                GROUP BY id_item
            ) AS l ON (l.id_item = i.id)
            WHERE i.inactif = %i',
            'at_creation',
            'at_creation',
            'at_modification',
            'at_pw%',
            0
        );

    foreach ($rows as $record) {
        if (empty($record['id_tree']) === false) {
            // Get all TAGS
            $tags = '';
            $itemTags = DB::query(
                'SELECT tag
                FROM ' . prefixTable('tags') . '
                WHERE item_id = %i AND tag != ""',
                $record['id']
            );
            foreach ($itemTags as $itemTag) {
                $tags .= $itemTag['tag'] . ' ';
            }

            // Get renewal period
            $resNT = DB::queryFirstRow(
                'SELECT renewal_period
                FROM ' . prefixTable('nested_tree') . '
                WHERE id = %i',
                $record['id_tree']
            );
            // form id_tree to full foldername
            $folder = [];
            $arbo = $tree->getPath($record['id_tree'], true);
            foreach ($arbo as $elem) {
                // Check if title is the ID of a user
                if (is_numeric($elem->title) === true) {
                    // Is this a User id?
                    $user = DB::queryFirstRow(
                        'SELECT login
                        FROM ' . prefixTable('users') . '
                        WHERE id = %i',
                        $elem->title
                    );
                    if ($user !== null) {
                        $elem->title = $user['login'];
                    }
                }
                // Build path
                array_push($folder, stripslashes($elem->title));
            }
            // store data
            DB::insert(
                prefixTable('cache'),
                [
                    'id' => $record['id'],
                    'label' => $record['label'],
                    'description' => $record['description'] ?? '',
                    'url' => isset($record['url']) && ! empty($record['url']) ? $record['url'] : '0',
                    'tags' => $tags,
                    'id_tree' => $record['id_tree'],
                    'perso' => $record['perso'],
                    'restricted_to' => isset($record['restricted_to']) && ! empty($record['restricted_to']) ? $record['restricted_to'] : '0',
                    'login' => $record['login'] ?? '',
                    'folder' => implode(' » ', $folder),
                    'author' => $record['id_user'],
                    'renewal_period' => $resNT['renewal_period'] ?? '0',
                    'timestamp' => $record['date'],
                ]
            );
        }
    }
}

/**
 * Cache table - update existing value.
 *
 * @param int    $ident    Ident format
 * @param int    $authorId User id to store as cache author. Useful outside web sessions.
 * 
 * @return void
 */
function cacheTableUpdate(?int $ident = null, ?int $authorId = null): void
{
    $cacheAuthorId = $authorId;
    if ($cacheAuthorId === null) {
        $session = SessionManager::getSession();
        $cacheAuthorId = (int) $session->get('user-id');
    }

    loadClasses('DB');

    //Load Tree
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    // get new value from db
    $data = DB::queryFirstRow(
        'SELECT i.label, i.description, i.id_tree, i.perso, i.restricted_to, i.login, i.url,
            n.renewal_period,
            IFNULL(l.date, NULLIF(CAST(i.created_at AS UNSIGNED), 0)) AS date
        FROM ' . prefixTable('items') . ' AS i
        LEFT JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)
        LEFT JOIN (
            SELECT id_item, MAX(CAST(date AS UNSIGNED)) AS date
            FROM ' . prefixTable('log_items') . '
            WHERE action = %s
            OR (action = %s AND raison LIKE %s)
            GROUP BY id_item
        ) AS l ON (l.id_item = i.id)
        WHERE i.id=%i',
        'at_creation',
        'at_modification',
        'at_pw%',
        $ident
    );
    // Get all TAGS
    $tags = '';
    $itemTags = DB::query(
        'SELECT tag
            FROM ' . prefixTable('tags') . '
            WHERE item_id = %i AND tag != ""',
        $ident
    );
    foreach ($itemTags as $itemTag) {
        $tags .= $itemTag['tag'] . ' ';
    }
    // form id_tree to full foldername
    $folder = [];
    $arbo = $tree->getPath($data['id_tree'], true);
    foreach ($arbo as $elem) {
        // Check if title is the ID of a user
        if (is_numeric($elem->title) === true) {
            // Is this a User id?
            $user = DB::queryFirstRow(
                'SELECT id, login
                FROM ' . prefixTable('users') . '
                WHERE id = %i',
                $elem->title
            );
            if ($user !== null) {
                $elem->title = $user['login'];
            }
        }
        // Build path
        array_push($folder, stripslashes($elem->title));
    }
    // finaly update
    DB::update(
        prefixTable('cache'),
        [
            'label' => $data['label'],
            'description' => $data['description'],
            'tags' => $tags,
            'url' => isset($data['url']) && ! empty($data['url']) ? $data['url'] : '0',
            'id_tree' => $data['id_tree'],
            'perso' => $data['perso'],
            'restricted_to' => isset($data['restricted_to']) && ! empty($data['restricted_to']) ? $data['restricted_to'] : '0',
            'login' => $data['login'] ?? '',
            'folder' => implode(' » ', $folder),
            'author' => $cacheAuthorId,
            'renewal_period' => $data['renewal_period'] ?? '0',
            'timestamp' => $data['date'] ?? '0',
        ],
        'id = %i',
        $ident
    );

    // Self-heal: recreate the cache row when it is missing (e.g. an item created
    // through the API before it synchronized the cache). DB::affectedRows() is 0
    // both when no row matched and when the row exists but no cache column changed.
    // The COUNT (an index lookup on the unique cache.id) only runs when the update
    // changed nothing and merely avoids the heavier rebuild for an unchanged row;
    // correctness against a concurrent insert is guaranteed by the UNIQUE(id)
    // constraint, since cacheTableAdd() uses INSERT IGNORE.
    if (DB::affectedRows() === 0
        && (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('cache') . ' WHERE id = %i',
            $ident
        ) === 0
    ) {
        cacheTableAdd($ident, $cacheAuthorId);
    }
}

/**
 * Cache table - add new value.
 *
 * @param int    $ident    Ident format
 * @param int    $authorId User id to store as cache author. Useful outside web sessions.
 * 
 * @return void
 */
function cacheTableAdd(?int $ident = null, ?int $authorId = null): void
{
    $cacheAuthorId = $authorId;
    if ($cacheAuthorId === null) {
        $session = SessionManager::getSession();
        $cacheAuthorId = (int) $session->get('user-id');
    }

    // Load class DB
    loadClasses('DB');

    //Load Tree
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    // get new value from db
    $data = DB::queryFirstRow(
        'SELECT i.label, i.description, i.id_tree as id_tree, i.perso, i.restricted_to, i.id, i.login, i.url,
            n.renewal_period,
            IFNULL(l.date, NULLIF(CAST(i.created_at AS UNSIGNED), 0)) AS date
        FROM ' . prefixTable('items') . ' as i
        LEFT JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)
        LEFT JOIN (
            SELECT id_item, MAX(CAST(date AS UNSIGNED)) AS date
            FROM ' . prefixTable('log_items') . '
            WHERE action = %s
            OR (action = %s AND raison LIKE %s)
            GROUP BY id_item
        ) AS l ON (l.id_item = i.id)
        WHERE i.id = %i',
        'at_creation',
        'at_modification',
        'at_pw%',
        $ident
    );
    // Get all TAGS
    $tags = '';
    $itemTags = DB::query(
        'SELECT tag
            FROM ' . prefixTable('tags') . '
            WHERE item_id = %i AND tag != ""',
        $ident
    );
    foreach ($itemTags as $itemTag) {
        $tags .= $itemTag['tag'] . ' ';
    }
    // form id_tree to full foldername
    $folder = [];
    $arbo = $tree->getPath($data['id_tree'], true);
    foreach ($arbo as $elem) {
        // Check if title is the ID of a user
        if (is_numeric($elem->title) === true) {
            // Is this a User id?
            $user = DB::queryFirstRow(
                'SELECT id, login
                FROM ' . prefixTable('users') . '
                WHERE id = %i',
                $elem->title
            );
            if ($user !== null) {
                $elem->title = $user['login'];
            }
        }
        // Build path
        array_push($folder, stripslashes($elem->title));
    }
    // finaly insert. INSERT IGNORE relies on the UNIQUE(id) constraint to stay a
    // no-op when a concurrent request already created the row, so a self-heal from
    // two parallel updates can never produce a duplicate cache entry.
    DB::insertIgnore(
        prefixTable('cache'),
        [
            'id' => $data['id'],
            'label' => $data['label'],
            'description' => $data['description'],
            'tags' => empty($tags) === false ? $tags : 'None',
            'url' => isset($data['url']) && ! empty($data['url']) ? $data['url'] : '0',
            'id_tree' => $data['id_tree'],
            'perso' => isset($data['perso']) && empty($data['perso']) === false && $data['perso'] !== 'None' ? $data['perso'] : '0',
            'restricted_to' => isset($data['restricted_to']) && empty($data['restricted_to']) === false ? $data['restricted_to'] : '0',
            'login' => $data['login'] ?? '',
            'folder' => implode(' » ', $folder),
            'author' => $cacheAuthorId,
            'renewal_period' => $data['renewal_period'] ?? '0',
            'timestamp' => $data['date'],
        ]
    );
}

/**
 * Do statistics.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return array
 */
function getStatisticsData(array $SETTINGS): array
{
    DB::query(
        'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = %i',
        0
    );
    $counter_folders = DB::count();
    DB::query(
        'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = %i',
        1
    );
    $counter_folders_perso = DB::count();
    DB::query(
        'SELECT id FROM ' . prefixTable('items') . ' WHERE perso = %i',
        0
    );
    $counter_items = DB::count();
        DB::query(
        'SELECT id FROM ' . prefixTable('items') . ' WHERE perso = %i',
        1
    );
    $counter_items_perso = DB::count();
        DB::query(
        'SELECT id FROM ' . prefixTable('users') . ' WHERE login NOT IN (%s, %s, %s)',
        'OTV', 'TP', 'API'
    );
    $counter_users = DB::count();
        DB::query(
        'SELECT id FROM ' . prefixTable('users') . ' WHERE admin = %i',
        1
    );
    $admins = DB::count();
    DB::query(
        'SELECT id FROM ' . prefixTable('users') . ' WHERE gestionnaire = %i',
        1
    );
    $managers = DB::count();
    DB::query(
        'SELECT id FROM ' . prefixTable('users') . ' WHERE read_only = %i',
        1
    );
    $readOnly = DB::count();
    // list the languages
    $usedLang = [];
    $tp_languages = DB::query(
        'SELECT name FROM ' . prefixTable('languages')
    );
    foreach ($tp_languages as $tp_language) {
        DB::query(
            'SELECT * FROM ' . prefixTable('users') . ' WHERE user_language = %s',
            $tp_language['name']
        );
        $usedLang[$tp_language['name']] = round((DB::count() * 100 / $counter_users), 0);
    }

    // get list of ips
    $usedIp = [];
    $tp_ips = DB::query(
        'SELECT user_ip FROM ' . prefixTable('users')
    );
    foreach ($tp_ips as $ip) {
        if (array_key_exists($ip['user_ip'], $usedIp)) {
            $usedIp[$ip['user_ip']] += $usedIp[$ip['user_ip']];
        } elseif (! empty($ip['user_ip']) && $ip['user_ip'] !== 'none') {
            $usedIp[$ip['user_ip']] = 1;
        }
    }

    return [
        'error' => '',
        'stat_phpversion' => phpversion(),
        'stat_folders' => $counter_folders,
        'stat_folders_shared' => intval($counter_folders) - intval($counter_folders_perso),
        'stat_items' => $counter_items,
        'stat_items_shared' => intval($counter_items) - intval($counter_items_perso),
        'stat_users' => $counter_users,
        'stat_admins' => $admins,
        'stat_managers' => $managers,
        'stat_ro' => $readOnly,
        'stat_kb' => $SETTINGS['enable_kb'],
        'stat_pf' => $SETTINGS['enable_pf_feature'],
        'stat_fav' => $SETTINGS['enable_favourites'],
        'stat_teampassversion' => TP_VERSION,
        'stat_ldap' => $SETTINGS['ldap_mode'],
        'stat_agses' => $SETTINGS['agses_authentication_enabled'],
        'stat_duo' => $SETTINGS['duo'],
        'stat_suggestion' => $SETTINGS['enable_suggestion'],
        'stat_api' => $SETTINGS['api'],
        'stat_customfields' => $SETTINGS['item_extra_fields'],
        'stat_syslog' => $SETTINGS['syslog_enable'],
        'stat_2fa' => $SETTINGS['google_authentication'],
        'stat_stricthttps' => $SETTINGS['enable_sts'],
        'stat_mysqlversion' => DB::serverVersion(),
        'stat_languages' => $usedLang,
        'stat_country' => $usedIp,
    ];
}

/**
 * Permits to prepare the way to send the email
 * 
 * @param string $subject       email subject
 * @param string $body          email message
 * @param string $email         email
 * @param string $receiverName  Receiver name
 * @param string $encryptedUserPassword      encryptedUserPassword
 *
 * @return bool True when the email task was queued and the handler was notified
 */
function prepareSendingEmail(
    $subject,
    $body,
    $email,
    $receiverName = '',
    $encryptedUserPassword = ''
): bool
{
    try {
        DB::insert(
            prefixTable('background_tasks'),
            array(
                'created_at' => time(),
                'process_type' => 'send_email',
                'arguments' => json_encode(emailQueueSeal([
                    'subject' => html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'receivers' => $email,
                    'body' => $body,
                    'receiver_name' => $receiverName,
                    'encryptedUserPassword' => $encryptedUserPassword,
                ]), JSON_THROW_ON_ERROR),
            )
        );

        // Wake the handler up. This task is very often created from inside a worker that the
        // handler is already draining (typically create_user_keys step99). Without the trigger
        // the handler only picks it up if it is still in its launching window: once
        // tasks_max_drain_time is exceeded, drainTaskPool() stops launching and exits, leaving
        // the email queued until the next cron tick - or forever when no cron is configured.
        // Touching the trigger file makes a running handler extend its drain window
        // (checkAndConsumeTrigger) and relaunches a stopped one. Concurrent launches are
        // harmless: the handler holds an exclusive flock and surplus instances exit at once.
        triggerBackgroundHandler();
        return true;
    } catch (Throwable $error) {
        // Notification failures must not abort sign-in or expose credentials in diagnostics.
        error_log('Email queue failure: ' . get_class($error));
        return false;
    }
}

/**
 * Compute the four actionable security-posture counts for a single user (F8).
 *
 * Mirrors the metadata SQL of the Security Posture Dashboard (`dashboard.queries.php`):
 * weak / overdue / breached are derived live from non-encrypted columns (no decryption),
 * while reused comes from the persisted per-user `item_health` table (populated by the
 * in-session deep scan). It therefore runs both in the user's web session and in the CLI
 * background worker (which has no private key). It never decrypts and never returns any
 * plaintext — only counts and the worst flagged item's identifiers for a deep-link.
 * The counts cover every readable item; the worst item is picked among the items the "Fix"
 * shortcuts may target (securityPostureFixableFolderIds()), and is null when there is none.
 *
 * @param int $userId User to compute the posture for.
 *
 * @return array{weak:int,unassessed:int,overdue:int,breached:int,reused:int,total_flagged:int,last_scan:int,worst_item:array{id:int,folder_id:int}|null}
 */
function securityNudgeComputeCounts(int $userId): array
{
    $SETTINGS = (new ConfigManager())->getAllSettings();
    $nowTs = time();
    $accessScopeSql = securityPostureItemAccessSql($userId);
    $passwordHealthSql = securityPasswordHealthSql();

    // Metadata-only flag expressions (identical semantics to the dashboard).
    $lastRelevantSql = renewalBaseDateSql();
    $effectivePeriodSql = renewalApplicablePeriodSql($SETTINGS);
    $flagWeakSql = $passwordHealthSql['weak'];
    $flagUnassessedSql = $passwordHealthSql['unassessed'];
    $flagOverdueSql = '(CASE WHEN ' . $effectivePeriodSql . ' > 0 AND ' . $lastRelevantSql . ' > 0 AND (' . $lastRelevantSql . ' + ' . $effectivePeriodSql . ' * ' . TP_ONE_DAY_SECONDS . ') <= ' . (int) $nowTs . ' THEN 1 ELSE 0 END)';
    $flagBreachedSql = '(CASE WHEN i.hibp_status = 2 THEN 1 ELSE 0 END)';

    $logJoinSql = '
        LEFT JOIN (
            SELECT id_item, MAX(CAST(date AS UNSIGNED)) AS last_relevant_date
            FROM ' . prefixTable('log_items') . '
            WHERE action = %s OR (action = %s AND raison LIKE %s)
            GROUP BY id_item
        ) AS l ON (l.id_item = i.id)';

    // Per-item view of the four actionable triggers (weak/overdue/breached live, reused persisted).
    // Placeholder order: %i (sharekeys user) · %s %s %s (log) · %i (item_health user).
    $innerSql =
        'SELECT i.id, i.id_tree,
            ' . $flagWeakSql . ' AS flag_weak,
            ' . $flagUnassessedSql . ' AS flag_unassessed,
            ' . $flagOverdueSql . ' AS flag_overdue,
            ' . $flagBreachedSql . ' AS flag_breached,
            COALESCE(ih.flag_reused, 0) AS flag_reused
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('sharekeys_items') . ' AS sk ON (sk.object_id = i.id AND sk.user_id = %i)
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)' .
        $logJoinSql . '
        LEFT JOIN ' . prefixTable('item_health') . ' AS ih ON (ih.item_id = i.id AND ih.user_id = %i)
        WHERE i.inactif = 0 AND i.deleted_at IS NULL
            AND ' . $accessScopeSql;

    $agg = DB::queryFirstRow(
        'SELECT
            COALESCE(SUM(t.flag_weak), 0) AS weak,
            COALESCE(SUM(t.flag_unassessed), 0) AS unassessed,
            COALESCE(SUM(t.flag_overdue), 0) AS overdue,
            COALESCE(SUM(t.flag_breached), 0) AS breached,
            COALESCE(SUM(t.flag_reused), 0) AS reused,
            COALESCE(SUM(CASE WHEN (t.flag_weak + t.flag_overdue + t.flag_breached + t.flag_reused) > 0 THEN 1 ELSE 0 END), 0) AS total_flagged
        FROM (' . $innerSql . ') AS t',
        $userId, 'at_creation', 'at_modification', 'at_pw%', $userId
    );

    // Worst flagged item (severity: breached > reused > weak > overdue) for the "fix it now" deep-link.
    // Only among the items the user may edit: a shortcut to an editor that refuses the save is a dead
    // end. None at all when the user's roles switch the shortcuts off.
    $worstItem = null;
    $fixableFolders = securityPostureFixableFolderIds($userId);
    if ((int) ($agg['total_flagged'] ?? 0) > 0 && count($fixableFolders) > 0) {
        $worst = DB::queryFirstRow(
            'SELECT t.id, t.id_tree
            FROM (' . $innerSql . ') AS t
            WHERE (t.flag_weak + t.flag_overdue + t.flag_breached + t.flag_reused) > 0
                AND t.id_tree IN (' . implode(',', array_map('intval', $fixableFolders)) . ')
            ORDER BY t.flag_breached DESC, t.flag_reused DESC, t.flag_weak DESC, t.flag_overdue DESC, t.id DESC
            LIMIT 1',
            $userId, 'at_creation', 'at_modification', 'at_pw%', $userId
        );
        if (is_array($worst) === true && isset($worst['id']) === true) {
            $worstItem = ['id' => (int) $worst['id'], 'folder_id' => (int) $worst['id_tree']];
        }
    }

    $lastScan = (int) DB::queryFirstField(
        'SELECT COALESCE(MAX(ih.last_scan_at), 0)
        FROM ' . prefixTable('item_health') . ' AS ih
        INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = ih.item_id)
        INNER JOIN ' . prefixTable('sharekeys_items') . ' AS sk
            ON (sk.object_id = i.id AND sk.user_id = ih.user_id)
        WHERE ih.user_id = %i
            AND i.inactif = 0
            AND i.deleted_at IS NULL
            AND ' . $accessScopeSql,
        $userId
    );

    return [
        'weak' => (int) ($agg['weak'] ?? 0),
        'unassessed' => (int) ($agg['unassessed'] ?? 0),
        'overdue' => (int) ($agg['overdue'] ?? 0),
        'breached' => (int) ($agg['breached'] ?? 0),
        'reused' => (int) ($agg['reused'] ?? 0),
        'total_flagged' => (int) ($agg['total_flagged'] ?? 0),
        'last_scan' => $lastScan,
        'worst_item' => $worstItem,
    ];
}

/**
 * SQL counterpart of laprGetItemRelations for metadata queries that must filter before paging.
 * Both managed accounts and endpoint credentials are excluded while LAPR is enabled.
 * The alias is a trusted source-code reference, never request input.
 */
function renewalEligibleItemSql(array $settings, string $alias = 'i'): string
{
    if ((int) ($settings['lapr_enabled'] ?? 0) !== 1) {
        return '1 = 1';
    }
    return '(NOT EXISTS (SELECT 1 FROM ' . prefixTable('lapr_accounts') . ' AS renewal_la'
        . ' WHERE renewal_la.item_id = ' . $alias . ".id AND renewal_la.status != 'deleted')"
        . ' AND NOT EXISTS (SELECT 1 FROM ' . prefixTable('lapr_endpoints') . ' AS renewal_le'
        . ' WHERE renewal_le.ssh_credential_source = ' . $alias . ".id AND renewal_le.status != 'deleted'))";
}

/** Effective period for ordinary renewal; LAPR-linked items have no ordinary deadline. */
function renewalApplicablePeriodSql(array $settings, string $item = 'i.renewal_period', string $folder = 'n.renewal_period', string $itemAlias = 'i'): string
{
    $period = renewalPeriodSql((int) ($settings['activate_expiration'] ?? 0) === 1, $item, $folder);
    return (int) ($settings['lapr_enabled'] ?? 0) === 1
        ? '(CASE WHEN ' . renewalEligibleItemSql($settings, $itemAlias) . ' THEN ' . $period . ' ELSE 0 END)'
        : $period;
}

/** Read the effective deadline after the caller has authorized access to this item. */
function renewalItemDueAt(int $itemId, array $settings): ?int
{
    return renewalItemStatus($itemId, $settings)['due_at'];
}

/** Read display metadata after the caller has authorized access to this item. */
function renewalItemStatus(int $itemId, array $settings): array
{
    $periodSql = renewalApplicablePeriodSql($settings);
    $row = DB::queryFirstRow(
        'SELECT ' . $periodSql . ' AS days, ' . renewalBaseDateSql() . ' AS base_date
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON n.id = i.id_tree
        LEFT JOIN (
            SELECT MAX(CAST(date AS UNSIGNED)) AS last_relevant_date
            FROM ' . prefixTable('log_items') . '
            WHERE id_item = %i AND (action = %s OR (action = %s AND raison LIKE %s))
        ) AS l ON 1 = 1
        WHERE i.id = %i AND i.inactif = 0 AND i.deleted_at IS NULL',
        $itemId, 'at_creation', 'at_modification', 'at_pw%', $itemId
    );
    $days = (int) ($row['days'] ?? 0);
    return renewalStatus($days, renewalDueAt($days, (int) ($row['base_date'] ?? 0)), $settings);
}

/**
 * Re-derive the per-user `reused` flags in item_health from the stored reuse buckets.
 *
 * Prunes rows for stale or currently unauthorized items, resets flag_reused for the user, then
 * sets it back to 1 for every item whose reuse_group has more than one member. Shared by the
 * dashboard deep scan (`dashboard.queries.php` `finalize_scan`) and the save-time incremental
 * refresh (`refreshItemHealthAfterSave`) so both use one canonical definition of "reused" and
 * never drift.
 *
 * @param int $userId User whose reuse flags are recomputed.
 *
 * @return void
 */
function finalizeUserReuseFlags(int $userId): void
{
    $accessScopeSql = securityPostureItemAccessSql($userId);

    // Remove stale or unauthorized rows before deriving reuse groups. Otherwise an inaccessible
    // item could make an accessible item appear reused until a later scan.
    DB::query(
        'DELETE ih
        FROM ' . prefixTable('item_health') . ' AS ih
        LEFT JOIN ' . prefixTable('items') . ' AS i ON (i.id = ih.item_id)
        LEFT JOIN ' . prefixTable('sharekeys_items') . ' AS sk
            ON (sk.object_id = ih.item_id AND sk.user_id = ih.user_id)
        WHERE ih.user_id = %i
            AND (
                i.id IS NULL
                OR sk.increment_id IS NULL
                OR i.inactif <> 0
                OR i.deleted_at IS NOT NULL
                OR NOT ' . $accessScopeSql . '
            )',
        $userId
    );

    // Reset, then flag every item whose bucket has more than one member.
    DB::query(
        'UPDATE ' . prefixTable('item_health') . ' SET flag_reused = 0 WHERE user_id = %i',
        $userId
    );
    DB::query(
        'UPDATE ' . prefixTable('item_health') . ' SET flag_reused = 1
        WHERE user_id = %i AND reuse_group <> %s AND reuse_group IN (
            SELECT rg FROM (
                SELECT reuse_group AS rg
                FROM ' . prefixTable('item_health') . '
                WHERE user_id = %i AND reuse_group <> %s
                GROUP BY reuse_group
                HAVING COUNT(*) > 1
            ) AS d
        )',
        $userId,
        '',
        $userId,
        ''
    );
}

/**
 * Refresh the per-user security posture (item_health) for one item right after its
 * password is created/updated, so the "needs attention" shield reflects the new
 * password without waiting for a manual dashboard deep scan.
 *
 * Mirrors the per-item logic of the dashboard deep scan (`dashboard.queries.php`
 * `deep_scan_chunk`) for a single (item_id, user_id) row, then re-derives the user's
 * `reused` flags via finalizeUserReuseFlags(). No decryption is needed: the caller
 * passes the plaintext password it already holds, hashed into the same reuse bucket the
 * scan uses. The item's cached HIBP status is reset so the client-side async check
 * re-evaluates the new password (stale "breached" clears).
 *
 * The HIBP reset runs whatever the Security Posture Dashboard setting: the stored status
 * belongs to breach detection, and describes a password that no longer exists. Everything
 * else is skipped when the dashboard is disabled.
 *
 * @param int    $itemId            Item whose posture is refreshed.
 * @param int    $userId            User the posture row belongs to (the editor).
 * @param string $plaintextPassword The new cleartext password (may be empty).
 * @param array  $SETTINGS          Application settings.
 *
 * @return void
 */
function refreshItemHealthAfterSave(int $itemId, int $userId, string $plaintextPassword, array $SETTINGS): void
{
    if ($itemId <= 0 || $userId <= 0) {
        return;
    }

    // Reset the item's cached HIBP status so the stale "breached" flag clears and the
    // client-side async check re-evaluates the new password (items.js.php re-checks when
    // hibp_status === 0). hibp_status is a per-item column shared by all holders, which is
    // correct here: the password changed for everyone.
    DB::update(
        prefixTable('items'),
        [
            'hibp_status' => 0,
            'hibp_count' => 0,
            'hibp_checked_at' => '',
        ],
        'id = %i',
        $itemId
    );

    // Dashboard off → item_health is unused, nothing else to refresh.
    if ((int) ($SETTINGS['security_dashboard_enabled'] ?? 0) !== 1) {
        return;
    }

    $nowTs = time();
    $oversharedThreshold = (int) ($SETTINGS['security_dashboard_overshared_threshold'] ?? 10);
    if ($oversharedThreshold <= 0) {
        $oversharedThreshold = 10;
    }

    // Recompute the metadata flags for this single item (no decryption). Same fragments as
    // the dashboard scan, scoped to one item.
    $lastRelevantSql = renewalBaseDateSql();
    $effectivePeriodSql = renewalApplicablePeriodSql($SETTINGS);
    $logJoinSql = '
        LEFT JOIN (
            SELECT id_item, MAX(CAST(date AS UNSIGNED)) AS last_relevant_date
            FROM ' . prefixTable('log_items') . '
            WHERE action = %s OR (action = %s AND raison LIKE %s)
            GROUP BY id_item
        ) AS l ON (l.id_item = i.id)';
    $shareCountJoinSql = '
        LEFT JOIN (
            SELECT object_id, COUNT(*) AS share_count
            FROM ' . prefixTable('sharekeys_items') . '
            GROUP BY object_id
        ) AS sc ON (sc.object_id = i.id)';

    $row = DB::queryFirstRow(
        'SELECT i.complexity_level,
            ' . $effectivePeriodSql . ' AS renewal_period,
            ' . renewalEligibleItemSql($SETTINGS) . ' AS renewal_eligible,
            COALESCE(sc.share_count, 0) AS share_count,
            ' . $lastRelevantSql . ' AS last_relevant_date
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)' .
        $logJoinSql . $shareCountJoinSql . '
        WHERE i.id = %i',
        'at_creation',
        'at_modification',
        'at_pw%',
        $itemId
    );
    if (is_array($row) === false) {
        // Item vanished (deleted mid-flight) — nothing to store.
        return;
    }

    $cl = (string) $row['complexity_level'];
    $passwordHealthStatus = securityPasswordHealthStatus(
        $cl,
        strlen($plaintextPassword),
        $plaintextPassword !== ''
    );
    $flagWeak = $passwordHealthStatus === 'weak' ? 1 : 0;
    $renewal = (int) $row['renewal_period'];
    $flagNoExpiry = ((int) $row['renewal_eligible'] === 1 && $renewal <= 0) ? 1 : 0;
    $base = (int) $row['last_relevant_date'];
    $flagOverdue = ($renewal > 0 && $base > 0 && ($base + $renewal * TP_ONE_DAY_SECONDS) <= $nowTs) ? 1 : 0;
    $flagOvershared = ((int) $row['share_count'] > $oversharedThreshold) ? 1 : 0;
    // HIBP was just reset (unknown) → not breached until the async check runs.
    $flagBreached = 0;
    // The saving user holds a valid sharekey (they just re-encrypted) → not orphaned.
    $flagOrphaned = 0;

    // Same per-install, per-user reuse bucket the scan uses (deep_scan_chunk). The stored
    // password decrypts to exactly this plaintext, so an identical HMAC matches the scan.
    $reuseGroup = '';
    if ($plaintextPassword !== '') {
        $reuseSalt = (string) @file_get_contents(TEAMPASS_SECRETS . '/' . SECUREFILE) . '|item-health|' . $userId;
        $reuseGroup = substr(hash_hmac('sha256', $plaintextPassword, $reuseSalt), 0, 32);
    }

    // Upsert the row. flag_reused is left to finalizeUserReuseFlags(); last_scan_at is NOT
    // bumped (insert 0, omit from the update) so the dashboard's "last full scan" /
    // staleness (MAX(last_scan_at)) stays honest for a single-item refresh.
    DB::query(
        'INSERT INTO ' . prefixTable('item_health') . '
            (item_id, user_id, flag_weak, flag_breached, flag_overdue, flag_no_expiry, flag_overshared, flag_orphaned, reuse_group, last_scan_at)
            VALUES (%i, %i, %i, %i, %i, %i, %i, %i, %s, 0)
        ON DUPLICATE KEY UPDATE
            flag_weak = VALUES(flag_weak),
            flag_breached = VALUES(flag_breached),
            flag_overdue = VALUES(flag_overdue),
            flag_no_expiry = VALUES(flag_no_expiry),
            flag_overshared = VALUES(flag_overshared),
            flag_orphaned = VALUES(flag_orphaned),
            reuse_group = VALUES(reuse_group)',
        $itemId,
        $userId,
        $flagWeak,
        $flagBreached,
        $flagOverdue,
        $flagNoExpiry,
        $flagOvershared,
        $flagOrphaned,
        $reuseGroup
    );

    // Re-derive `reused` across the user's buckets so both the old bucket (now possibly a
    // singleton → its sibling un-flags) and the new bucket are corrected.
    finalizeUserReuseFlags($userId);
}

/**
 * Compute the per-user Personal Security Score (F10) — light gamification.
 *
 * Pure presentation layer over the F8 posture counts (securityNudgeComputeCounts):
 * a single 0–100 score, a qualitative band, and the worst three issue categories to
 * fix. Severity-weighted (breached > reused > weak > overdue) and normalised by the
 * number of credentials the user can read. Metadata only — it never decrypts and never
 * returns any plaintext — so it runs in the user's web session and in the CLI worker alike.
 *
 * Score model: penalty = Σ weight·count, score = 100 − min(100, round(100·penalty /
 * (total_items · MAX_WEIGHT))). See securityPostureScore() for the weights.
 *
 * The progress delta (`delta`) is the score change frozen at the most recent scan
 * relative to the previous scan (persisted in `user_nudges` by `finalize_scan`), so it
 * gives the "+N since last scan" gamification feedback without recomputing history.
 *
 * @param int $userId User to score.
 *
 * @return array{score:int,band:string,total_items:int,scanned:bool,last_scan:int,delta:int|null,delta_at:int,counts:array{breached:int,reused:int,weak:int,unassessed:int,overdue:int,total:int},weights:array{breached:int,reused:int,weak:int,overdue:int},top3:array<int,array{key:string,count:int}>,worst_item:array{id:int,folder_id:int}|null}
 */
function securityScoreCompute(int $userId): array
{
    $weights = securityPostureScoreWeights();

    $counts = securityNudgeComputeCounts($userId);
    $accessScopeSql = securityPostureItemAccessSql($userId);

    // Total credentials the user can read — the score denominator.
    $totalItems = (int) DB::queryFirstField(
        'SELECT COUNT(*)
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('sharekeys_items') . ' AS sk ON (sk.object_id = i.id AND sk.user_id = %i)
        WHERE i.inactif = 0 AND i.deleted_at IS NULL
            AND ' . $accessScopeSql,
        $userId
    );

    $score = securityPostureScore($counts, $totalItems);

    // Qualitative band (constructive, never shaming).
    if ($score >= 90) {
        $band = 'excellent';
    } elseif ($score >= 70) {
        $band = 'good';
    } elseif ($score >= 40) {
        $band = 'fair';
    } else {
        $band = 'poor';
    }

    // Worst three issue categories by weighted contribution (count > 0 only).
    $contrib = [
        ['key' => 'breached', 'count' => (int) $counts['breached'], 'w' => $weights['breached'] * (int) $counts['breached']],
        ['key' => 'reused', 'count' => (int) $counts['reused'], 'w' => $weights['reused'] * (int) $counts['reused']],
        ['key' => 'weak', 'count' => (int) $counts['weak'], 'w' => $weights['weak'] * (int) $counts['weak']],
        ['key' => 'overdue', 'count' => (int) $counts['overdue'], 'w' => $weights['overdue'] * (int) $counts['overdue']],
        // Unknown metadata is surfaced for remediation but does not reduce the score.
        ['key' => 'unassessed', 'count' => (int) $counts['unassessed'], 'w' => 0],
    ];
    usort($contrib, static function (array $a, array $b): int {
        return $b['w'] <=> $a['w'];
    });
    $top3 = [];
    foreach ($contrib as $c) {
        if ($c['count'] > 0 && count($top3) < 3) {
            $top3[] = ['key' => (string) $c['key'], 'count' => (int) $c['count']];
        }
    }

    // Progress delta, frozen at the last scan by finalize_scan (NULL before the first scan).
    $nudgeRow = DB::queryFirstRow(
        'SELECT last_score_delta, last_score_at FROM ' . prefixTable('user_nudges') . ' WHERE user_id = %i',
        $userId
    );
    $delta = (is_array($nudgeRow) === true && $nudgeRow['last_score_delta'] !== null)
        ? (int) $nudgeRow['last_score_delta']
        : null;
    $deltaAt = (is_array($nudgeRow) === true) ? (int) ($nudgeRow['last_score_at'] ?? 0) : 0;

    return [
        'score' => $score,
        'band' => $band,
        'total_items' => $totalItems,
        'scanned' => ($counts['last_scan'] > 0),
        'last_scan' => (int) $counts['last_scan'],
        'delta' => $delta,
        'delta_at' => $deltaAt,
        'counts' => [
            'breached' => (int) $counts['breached'],
            'reused' => (int) $counts['reused'],
            'weak' => (int) $counts['weak'],
            'unassessed' => (int) $counts['unassessed'],
            'overdue' => (int) $counts['overdue'],
            'total' => (int) $counts['total_flagged'],
        ],
        // Surfaced so the dashboard help text always matches the algorithm (no drift).
        'weights' => [
            'breached' => (int) $weights['breached'],
            'reused' => (int) $weights['reused'],
            'weak' => (int) $weights['weak'],
            'overdue' => (int) $weights['overdue'],
        ],
        'top3' => $top3,
        'worst_item' => $counts['worst_item'],
    ];
}

/**
 * Returns the email body wrapped in the layout shared by all TeamPass emails.
 *
 * @param string $textMail  Text for the email
 * @param string $subject   Subject, shown as the title of the message
 * @param string $recipient Recipient list, used to pick the language of the footer
 * @param string $language  Fallback language of the footer
 */
function emailBody(string $textMail, string $subject = '', string $recipient = '', string $language = 'english'): string
{
    require_once __DIR__ . '/email_layout_logic.php';

    $footer = '';
    $instanceUrl = '';
    try {
        $settings = (new ConfigManager())->getAllSettings();
        foreach (['email_server_url', 'cpassman_url'] as $setting) {
            $url = trim((string) ($settings[$setting] ?? ''));
            if (preg_match('~^https?://~i', $url) === 1 && parse_url($url, PHP_URL_USER) === null) {
                $instanceUrl = $url;
                break;
            }
        }

        // The footer follows the recipient's own language when it can be told apart
        if ($recipient !== '' && str_contains($recipient, ',') === false) {
            $languages = DB::queryFirstColumn(
                'SELECT DISTINCT user_language FROM ' . prefixTable('users') . ' WHERE email = %s',
                $recipient
            );
            if (count($languages) === 1 && empty($languages[0]) === false && $languages[0] !== '0') {
                $language = (string) $languages[0];
            }
        }
        $footer = (string) (new Language($language))->get('email_layout_footer');
    } catch (Throwable $error) {
        // A decoration must never prevent the message from leaving.
        error_log('Email layout context failure: ' . get_class($error));
    }

    return emailLayoutRender($textMail, $subject, $footer, $instanceUrl);
}

/**
 * Convert date to timestamp.
 *
 * @param string $date        The date
 * @param string $date_format Date format
 *
 * @return int
 */
function dateToStamp(string $date, string $date_format): int
{
    $date = date_parse_from_format($date_format, $date);
    if ((int) $date['warning_count'] === 0 && (int) $date['error_count'] === 0) {
        return mktime(
            $date['hour'] !== false ? $date['hour'] : 23,
            $date['minute'] !== false ? $date['minute'] : 59,
            $date['second'] !== false ? $date['second'] : 59,
            $date['month'],
            $date['day'],
            $date['year']
        );
    }
    return 0;
}

/**
 * Is this a date.
 *
 * @param string $date Date
 *
 * @return bool
 */
function isDate(string $date): bool
{
    return strtotime($date) !== false;
}

/**
 * Check if isUTF8().
 *
 * @param string|array $string Is the string
 *
 * @return int is the string in UTF8 format
 */
function isUTF8($string): int
{
    if (is_array($string) === true) {
        $string = $string['string'];
    }

    return preg_match(
        '%^(?:
        [\x09\x0A\x0D\x20-\x7E] # ASCII
        | [\xC2-\xDF][\x80-\xBF] # non-overlong 2-byte
        | \xE0[\xA0-\xBF][\x80-\xBF] # excluding overlongs
        | [\xE1-\xEC\xEE\xEF][\x80-\xBF]{2} # straight 3-byte
        | \xED[\x80-\x9F][\x80-\xBF] # excluding surrogates
        | \xF0[\x90-\xBF][\x80-\xBF]{2} # planes 1-3
        | [\xF1-\xF3][\x80-\xBF]{3} # planes 4-15
        | \xF4[\x80-\x8F][\x80-\xBF]{2} # plane 16
        )*$%xs',
        $string
    );
}

/**
 * Prepare an array to UTF8 format before JSON_encode.
 *
 * @param array $array Array of values
 *
 * @return array
 */
function utf8Converter(array $array): array
{
    array_walk_recursive(
        $array,
        static function (&$item): void {
            if (mb_detect_encoding((string) $item, 'utf-8', true) === false) {
                $item = mb_convert_encoding($item, 'ISO-8859-1', 'UTF-8');
            }
        }
    );
    return $array;
}

/**
 * Permits to prepare data to be exchanged.
 *
 * @param array|string $data Text
 * @param string       $type Parameter
 * @param string       $key  Optional key
 *
 * @return string|array
 */
function prepareExchangedData($data, string $type, ?string $key = null)
{
    $session = SessionManager::getSession();
    $key = empty($key) ? $session->get('key') : $key;
    
    // Perform
    if ($type === 'encode' && is_array($data) === true) {
        // json encoding
        $data = json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        );
        
        // Now encrypt
        if ((int) $session->get('encryptClientServer') === 1) {
            $data = Encryption::encrypt(
                $data,
                $key
            );
        }

        return $data;
    }

    if ($type === 'decode' && is_array($data) === false) {
        // Decrypt if needed
        if ((int) $session->get('encryptClientServer') === 1) {
            $data = (string) Encryption::decrypt(
                (string) $data,
                $key
            );
        } else {
            // Recover the JSON envelope without decoding literal entities inside
            // field values such as "&lt;".
            $data = teampassDecodeJsonPayload((string) $data);
        }

        // Check if $data is not empty before json_decode
        if (!empty($data)) {
            // Return data array
            return json_decode($data, true);
        }
    }

    return '';
}


/**
 * Resize and optimize an uploaded avatar image.
 *
 * @param string $src Source image
 * @param string $destWithoutExtension Destination path without extension
 * @param int $maxDimension Maximum width or height
 * @param int $jpegQuality JPEG output quality
 *
 * @return array|string|bool
 */
function resizeAvatarImage(string $src, string $destWithoutExtension, int $maxDimension = 256, int $jpegQuality = 85)
{
    if (is_file($src) === false) {
        return 'Error: Source image not found.';
    }

    $imageInfo = getimagesize($src);
    if ($imageInfo === false || empty($imageInfo[0]) === true || empty($imageInfo[1]) === true) {
        return 'Error: Not a valid image file.';
    }

    $mimeType = (string) mime_content_type($src);
    $outputExtension = 'jpg';
    switch ($mimeType) {
        case 'image/png':
            $source_image = imagecreatefrompng($src);
            $outputExtension = 'png';
            break;
        case 'image/jpeg':
            $source_image = imagecreatefromjpeg($src);
            $outputExtension = 'jpg';
            break;
        default:
            return 'Error: Unsupported image format. Allowed formats are PNG, JPG and JPEG. Detected type is ' . $mimeType;
    }

    if ($source_image === false) {
        return 'Error: Not a valid image file. Detected type is ' . $mimeType;
    }

    $width = (int) $imageInfo[0];
    $height = (int) $imageInfo[1];
    $ratio = min($maxDimension / $width, $maxDimension / $height, 1);
    $targetWidth = max(1, (int) floor($width * $ratio));
    $targetHeight = max(1, (int) floor($height * $ratio));

    $virtual_image = imagecreatetruecolor($targetWidth, $targetHeight);
    if ($virtual_image === false) {
        imagedestroy($source_image);
        return false;
    }

    if ($outputExtension === 'png') {
        imagealphablending($virtual_image, false);
        imagesavealpha($virtual_image, true);
        $transparent = imagecolorallocatealpha($virtual_image, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefill($virtual_image, 0, 0, $transparent);
        }
    }

    if (imagecopyresampled($virtual_image, $source_image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height) === false) {
        imagedestroy($source_image);
        imagedestroy($virtual_image);
        return false;
    }

    $dest = $destWithoutExtension . '.' . $outputExtension;
    if ($outputExtension === 'png') {
        $saved = imagepng($virtual_image, $dest, 8);
    } else {
        $saved = imagejpeg($virtual_image, $dest, $jpegQuality);
    }

    imagedestroy($source_image);
    imagedestroy($virtual_image);

    if ($saved === false) {
        return false;
    }

    return [
        'path' => $dest,
        'extension' => $outputExtension,
    ];
}

/**
 * Create a thumbnail.
 *
 * @param string  $src           Source
 * @param string  $dest          Destination
 * @param int $desired_width Size of width
 * 
 * @return void|string|bool
 */
function makeThumbnail(string $src, string $dest, int $desired_width)
{
    if (is_file($src) === false) {
        return 'Error: Source image not found.';
    }

    $mimeType = (string) mime_content_type($src);
    $thumbnailType = 'jpeg';
    switch ($mimeType) {
        case 'image/png':
            $source_image = imagecreatefrompng($src);
            $thumbnailType = 'png';
            break;
        case 'image/jpeg':
            $source_image = imagecreatefromjpeg($src);
            $thumbnailType = 'jpeg';
            break;
        default:
            return 'Error: Unsupported image format. Allowed formats are PNG, JPG and JPEG. Detected type is ' . $mimeType;
    }

    if ($source_image === false) {
        return 'Error: Not a valid image file. Detected type is ' . $mimeType;
    }

    // Get height and width
    $width = imagesx($source_image);
    $height = imagesy($source_image);
    /* find the "desired height" of this thumbnail, relative to the desired width  */
    $desired_height = (int) floor($height * $desired_width / $width);
    /* create a new, "virtual" image */
    $virtual_image = imagecreatetruecolor($desired_width, $desired_height);
    if ($virtual_image === false) {
        return false;
    }
    if ($thumbnailType === 'png') {
        imagealphablending($virtual_image, false);
        imagesavealpha($virtual_image, true);
        $transparent = imagecolorallocatealpha($virtual_image, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefill($virtual_image, 0, 0, $transparent);
        }
    }
    /* copy source image at a resized size */
    if (imagecopyresampled($virtual_image, $source_image, 0, 0, 0, 0, $desired_width, $desired_height, $width, $height) === false) {
        imagedestroy($source_image);
        imagedestroy($virtual_image);
        return false;
    }
    $saved = $thumbnailType === 'png'
        ? imagepng($virtual_image, $dest)
        : imagejpeg($virtual_image, $dest, 90);

    imagedestroy($source_image);
    imagedestroy($virtual_image);
    if (!$saved || !is_file($dest) || !filesize($dest)) {
        return false;
    }
}

/**
 * Resolve the web URL of a user avatar from a list of candidate file names.
 *
 * Each candidate is reduced to its basename, so a path stored in database or
 * session is never honored, and must exist in the avatars directory, so a stale
 * reference does not produce a broken image. The first usable candidate wins,
 * which lets a caller ask for the thumbnail first and fall back to the full
 * image.
 *
 * @param array<int, string|null> $fileNames Candidate file names, most wanted first
 *
 * @return string Web URL of the avatar, or an empty string when none is usable
 */
function getUserAvatarUrl(array $fileNames): string
{
    foreach ($fileNames as $fileName) {
        $safeFileName = basename(trim((string) $fileName));
        if ($safeFileName === '') {
            continue;
        }

        if (is_file(TEAMPASS_ROOT . '/public/assets/avatars/' . $safeFileName) === true) {
            return './assets/avatars/' . rawurlencode($safeFileName);
        }
    }

    return '';
}

/**
 * Check table prefix in SQL query.
 *
 * @param string $table Table name
 * 
 * @return string
 */
function prefixTable(string $table): string
{
    $safeTable = htmlspecialchars(DB_PREFIX . $table);
    return $safeTable;
}

/**
 * GenerateCryptKey
 *
 * @param int     $size      Length
 * @param bool $secure Secure
 * @param bool $numerals Numerics
 * @param bool $uppercase Uppercase letters
 * @param bool $symbols Symbols
 * @param bool $lowercase Lowercase
 * 
 * @return string
 */
function GenerateCryptKey(
    int $size = 20,
    bool $secure = false,
    bool $numerals = false,
    bool $uppercase = false,
    bool $symbols = false,
    bool $lowercase = false
): string {
    $generator = new ComputerPasswordGenerator();
    $generator->setRandomGenerator(new Php7RandomGenerator());
    
    // Manage size
    $generator->setLength((int) $size);
    if ($secure === true) {
        $generator->setSymbols(true);
        $generator->setLowercase(true);
        $generator->setUppercase(true);
        $generator->setNumbers(true);
    } else {
        $generator->setLowercase($lowercase);
        $generator->setUppercase($uppercase);
        $generator->setNumbers($numerals);
        $generator->setSymbols($symbols);
    }

    return $generator->generatePasswords()[0];
}

/**
 * GenerateGenericPassword
 *
 * @param int     $size      Length
 * @param bool $secure Secure
 * @param bool $numerals Numerics
 * @param bool $capitalize Uppercase letters
 * @param bool $symbols Symbols
 * @param bool $lowercase Lowercase
 * @param array   $SETTINGS  SETTINGS
 * 
 * @return string
 */
function generateGenericPassword(
    int $size,
    bool $secure,
    bool $lowercase,
    bool $capitalize,
    bool $numerals,
    bool $symbols,
    array $SETTINGS
): string
{
    if ((int) $size > (int) $SETTINGS['pwd_maximum_length']) {
        return prepareExchangedData(
            array(
                'error_msg' => 'Password length is too long! ',
                'error' => 'true',
            ),
            'encode'
        );
    }
    // Load libraries
    $generator = new ComputerPasswordGenerator();
    $generator->setRandomGenerator(new Php7RandomGenerator());

    // Manage size
    $generator->setLength(($size <= 0) ? 10 : $size);

    if ($secure === true) {
        $generator->setSymbols(true);
        $generator->setLowercase(true);
        $generator->setUppercase(true);
        $generator->setNumbers(true);
    } else {
        $generator->setLowercase($lowercase);
        $generator->setUppercase($capitalize);
        $generator->setNumbers($numerals);
        $generator->setSymbols($symbols);
    }

    return prepareExchangedData(
        array(
            'key' => $generator->generatePasswords(),
            'error' => '',
        ),
        'encode'
    );
}

/**
 * Send sysLOG message
 *
 * @param string    $message
 * @param string    $host
 * @param int       $port
 * @param string    $component
 * 
 * @return void
*/
function send_syslog($message, $host, $port, $component = 'teampass'): void
{
    $sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    $syslog_message = '<123>' . date('M d H:i:s ') . $component . ': ' . $message;
    socket_sendto($sock, (string) $syslog_message, strlen($syslog_message), 0, (string) $host, (int) $port);
    socket_close($sock);
}

/**
 * Extract internal source markers from an item log reason.
 *
 * @param string|null $reason Reason stored in log_items.raison.
 *
 * @return array{reason: string, is_api: bool}
 */
function parseItemLogReasonSource(?string $reason): array
{
    $sourceMarker = 'tp_src=api';
    $reason = $reason === null ? '' : trim($reason);

    if ($reason === '') {
        return [
            'reason' => '',
            'is_api' => false,
        ];
    }

    $isApi = false;
    $displayParts = [];
    $parts = array_map('trim', explode('|', $reason));
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }

        if ($part === $sourceMarker) {
            $isApi = true;
            continue;
        }

        $displayParts[] = $part;
    }

    return [
        'reason' => implode(' | ', $displayParts),
        'is_api' => $isApi,
    ];
}

/**
 * Parse a TeamPass user timestamp into epoch seconds.
 *
 * User timestamps are historically stored as epoch seconds, epoch milliseconds,
 * or SQL datetime strings depending on the code path.
 */
function teampassParseUserActivityTimestamp(mixed $value): int
{
    if ($value === null) {
        return 0;
    }

    $value = trim((string) $value);
    if ($value === '' || $value === '0') {
        return 0;
    }

    if (preg_match('/^[0-9]{13}$/', $value) === 1) {
        return (int) floor(((int) $value) / 1000);
    }
    if (preg_match('/^[0-9]{1,10}$/', $value) === 1) {
        return (int) $value;
    }

    $timestamp = strtotime($value);
    return $timestamp === false ? 0 : (int) $timestamp;
}

/**
 * Mark a real user activity for inactivity management.
 *
 * This intentionally represents functional usage, not technical API session
 * maintenance. It reuses users.last_connexion so no schema migration is needed.
 */
function markUserFunctionalActivity(
    int $userId,
    ?int $timestamp = null,
    int $minInterval = 300
): void {
    if ($userId <= 0) {
        return;
    }

    loadClasses('DB');

    $timestamp = $timestamp ?? time();
    if ($timestamp <= 0) {
        return;
    }

    try {
        $user = DB::queryFirstRow(
            'SELECT last_connexion, inactivity_warned_at
            FROM ' . prefixTable('users') . '
            WHERE id = %i
            AND disabled = 0
            AND (deleted_at IS NULL OR deleted_at = "" OR deleted_at = 0)',
            $userId
        );
    } catch (\Throwable $e) {
        return;
    }

    if ($user === null) {
        return;
    }

    $lastActivityTs = teampassParseUserActivityTimestamp($user['last_connexion'] ?? null);
    $warnedAt = teampassParseUserActivityTimestamp($user['inactivity_warned_at'] ?? null);
    $effectiveActivityTs = max($lastActivityTs, $timestamp);

    $shouldRefreshActivity = $timestamp > $lastActivityTs
        && (
            $lastActivityTs <= 0
            || $timestamp - $lastActivityTs >= $minInterval
            || $warnedAt > 0
        );
    $shouldResetInactivity = $warnedAt > 0 && $effectiveActivityTs > $warnedAt;

    if ($shouldRefreshActivity === false && $shouldResetInactivity === false) {
        return;
    }

    $updateData = [];
    if ($shouldRefreshActivity === true) {
        $updateData['last_connexion'] = (string) $timestamp;
    }
    if ($shouldResetInactivity === true) {
        $updateData['inactivity_warned_at'] = null;
        $updateData['inactivity_action_at'] = null;
        $updateData['inactivity_action'] = null;
        $updateData['inactivity_no_email'] = 0;
    }

    try {
        DB::update(prefixTable('users'), $updateData, 'id = %i', $userId);
    } catch (\Throwable $e) {
        return;
    }
}

/**
 * Item log actions that reflect a user-visible API activity.
 */
function teampassApiFunctionalActivityActions(): array
{
    return ['at_shown', 'at_creation', 'at_modification', 'at_delete', 'at_import'];
}

/**
 * Permits to log events into DB
 *
 * @param array  $SETTINGS Teampass settings
 * @param string $type     Type
 * @param string $label    Label
 * @param string $who      Who
 * @param string $login    Login
 * @param string|null $field_1  Field
 * 
 * @return void
 */
function logEvents(
    array $SETTINGS,
    string $type,
    string $label,
    string $who,
    ?string $login = null,
    string|null $field_1 = null
): void
{
    if (empty($who)) {
        $who = getClientIpServer();
    }

    // Load class DB
    loadClasses('DB');

    // Detect API context (official browser extension uses API)
    $isApiContext = defined('API_ROOT_PATH')
        || (isset($_SERVER['SCRIPT_NAME']) && strpos((string) $_SERVER['SCRIPT_NAME'], '/api/') !== false)
        || (isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], '/api/index.php') !== false);

    // Mark API-originated connection events (extension / API) so the logs UI can distinguish sources
    if ($type === 'user_connection' && $isApiContext) {
        $field_1_str = $field_1 === null ? '' : (string) $field_1;
        if (strpos($field_1_str, 'tp_src=api') === false) {
            $field_1_str = trim($field_1_str);
            $field_1_str = $field_1_str === '' ? 'tp_src=api' : $field_1_str . ' | tp_src=api';
        }
        $field_1 = $field_1_str;
    }

    try {
        DB::insert(
            prefixTable('log_system'),
            [
                'type' => $type,
                'date' => time(),
                'label' => $label,
                'qui' => $who,
                'field_1' => $field_1 === null ? '' : $field_1,
            ]
        );
    } catch (\Throwable $e) {
        // Logging must never break API or UI flows
        return;
    }

    // If SYSLOG
    if (isset($SETTINGS['syslog_enable']) === true && (int) $SETTINGS['syslog_enable'] === 1) {
        if ($type === 'user_mngt') {
            send_syslog(
                'action=' . str_replace('at_', '', $label) . ' attribute=user user=' . $who . ' userid="' . $login . '" change="' . $field_1 . '" ',
                $SETTINGS['syslog_host'],
                $SETTINGS['syslog_port'],
                'teampass'
            );
        } else {
            send_syslog(
                'action=' . $type . ' attribute=' . $label . ' user=' . $who . ' userid="' . $login . '" ',
                $SETTINGS['syslog_host'],
                $SETTINGS['syslog_port'],
                'teampass'
            );
        }
    }
}

/**
 * Log events.
 *
 * @param array  $SETTINGS        Teampass settings
 * @param int    $item_id         Item id
 * @param string $item_label      Item label
 * @param int    $id_user         User id
 * @param string $action          Code for reason
 * @param string $login           User login
 * @param string $raison          Code for reason
 * @param string $encryption_type Encryption on
 * @param string $time Encryption Time
 * @param string $old_value       Old value
 * @param bool   $emitSyslog      Emit the external syslog datagram immediately
 * @param bool   $failOnDatabaseError Re-throw audit/revision failures for transactional callers
 * 
 * @return void
 * @throws Throwable When strict database-error handling is requested
 */
function logItems(
    array $SETTINGS,
    int $item_id,
    string $item_label,
    int $id_user,
    string $action,
    ?string $login = null,
    ?string $raison = null,
    ?string $encryption_type = null,
    ?string $time = null,
    ?string $old_value = null,
    bool $emitSyslog = true,
    bool $failOnDatabaseError = false
): void {
    // Load class DB
    loadClasses('DB');

    // Normalize event timestamp
    $eventTime = is_null($time) === true ? time() : (int) $time;

    // Detect API context (official browser extension uses API) and tag logs accordingly
    $isApiContext = defined('API_ROOT_PATH')
        || (isset($_SERVER['SCRIPT_NAME']) && strpos((string) $_SERVER['SCRIPT_NAME'], '/api/') !== false)
        || (isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], '/api/index.php') !== false);
    $sourceMarker = 'tp_src=api';

    if ($isApiContext) {
        // Add marker to reason to allow UI filtering/display
        $raison = $raison === null ? '' : (string) $raison;
        if (strpos($raison, $sourceMarker) === false) {
            $raison = trim($raison);
            $raison = $raison === '' ? $sourceMarker : $raison . ' | ' . $sourceMarker;
        }

        // Avoid duplicate "shown" logs caused by multiple API calls within a short window
        if ($action === 'at_shown') {
            try {
                $existing = DB::queryFirstField(
                    'SELECT increment_id FROM ' . prefixTable('log_items') . '
                    WHERE id_item = %i AND id_user = %i AND action = %s AND date >= %i AND raison LIKE %ss
                    ORDER BY date DESC
                    LIMIT 1',
                    $item_id,
                    $id_user,
                    $action,
                    $eventTime - 5,
                    $sourceMarker
                );
            } catch (\Throwable $e) {
                $existing = null; // Never block API calls because of logging
            }
            if (!empty($existing)) {
                return;
            }
        }

        if (in_array($action, teampassApiFunctionalActivityActions(), true)) {
            markUserFunctionalActivity($id_user, $eventTime);
        }
    }

    $raisonForDb = $raison === null ? '' : (string) $raison;

    // Insert log in DB
    try {
        DB::insert(
            prefixTable('log_items'),
            [
                'id_item' => $item_id,
                'date' => $eventTime,
                'id_user' => $id_user,
                'action' => $action,
                'raison' => $raisonForDb,
                'old_value' => $old_value,
                'encryption_type' => is_null($encryption_type) === true ? TP_ENCRYPTION_NAME : $encryption_type,
            ]
        );
    } catch (\Throwable $e) {
        if ($failOnDatabaseError === true) {
            throw $e;
        }
        // Logging must never break API or UI flows
        return;
    }

    // Timestamp the last change
    if (in_array($action, ['at_creation', 'at_modification', 'at_delete', 'at_import'], true)) {
        try {
            DB::update(
                prefixTable('misc'),
                [
                    'valeur' => time(),
                    'updated_at' => time(),
                ],
                'type = %s AND intitule = %s',
                'timestamp',
                'last_item_change'
            );
        } catch (\Throwable $e) {
            if ($failOnDatabaseError === true) {
                throw $e;
            }
            // ignore logging-related DB errors
        }
    }

    // Allocate a revision for the offline synchronization feed. logItems() is the choke
    // point every content change already goes through, satellites included: custom fields,
    // tags, attachments and OTP all log at_modification with a dedicated reason.
    if (itemRevisionShouldBump($action) === true) {
        $revision = bumpItemRevision(
            $item_id,
            itemRevisionJournalAction($action, $raison),
            $id_user
        );
        if ($failOnDatabaseError === true && $revision <= 0) {
            throw new RuntimeException('Unable to allocate the item revision.');
        }
    }

    // Prepare reason for syslog: remove internal source marker if present
    $raisonForSyslog = $raison === null ? null : (string) $raison;
    if ($isApiContext) {
        $parsedReason = parseItemLogReasonSource($raisonForSyslog);
        $raisonForSyslog = $parsedReason['reason'] === '' ? null : $parsedReason['reason'];
    }

    if ($emitSyslog === true) {
        emitItemSyslog($SETTINGS, $item_id, $item_label, $action, $login, $raisonForSyslog);
    }

    // send notification if enabled
    //notifyOnChange($item_id, $action, $SETTINGS);
}

/**
 * Emit the external syslog representation of an item audit event.
 *
 * Kept separate from the database audit so transactional API mutations can commit first. A
 * failed datagram must never turn an already committed item mutation into an HTTP failure.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param int $itemId Item identifier
 * @param string $itemLabel Item label, resolved from the database when empty
 * @param string $action Audit action
 * @param string|null $login Actor login
 * @param string|null $reason Audit reason without the API source marker
 * @return void
 */
function emitItemSyslog(
    array $SETTINGS,
    int $itemId,
    string $itemLabel,
    string $action,
    ?string $login = null,
    ?string $reason = null
): void {
    if (isset($SETTINGS['syslog_enable']) === false || (int) $SETTINGS['syslog_enable'] !== 1) {
        return;
    }

    try {
        $attribute = $reason === null ? [''] : explode(' : ', $reason);
        if ($itemLabel === '') {
            $dataItem = DB::queryFirstRow(
                'SELECT label FROM ' . prefixTable('items') . ' WHERE id = %i',
                $itemId
            );
            $itemLabel = is_array($dataItem) ? (string) ($dataItem['label'] ?? '') : '';
        }

        send_syslog(
            'action=' . str_replace('at_', '', $action) .
                ' attribute=' . str_replace('at_', '', $attribute[0]) .
                ' itemno=' . $itemId .
                ' user=' . ($login === null ? '' : addslashes($login)) .
                ' itemname="' . addslashes($itemLabel) . '"',
            $SETTINGS['syslog_host'],
            $SETTINGS['syslog_port'],
            'teampass'
        );
    } catch (\Throwable $exception) {
        error_log('[API] Unable to emit item syslog event: ' . $exception->getMessage());
    }
}

/**
 * Per-process store of the revisions already allocated, keyed by item id.
 *
 * update_item() calls logItems() once per changed attribute — around fifteen times for a
 * single save. They all describe the same logical change, so they must share one revision
 * instead of writing fifteen journal rows.
 *
 * @return array<int, int> Item id => allocated revision
 */
function &itemRevisionMemoStore(): array
{
    static $memo = [];
    return $memo;
}

/**
 * Forget the revisions allocated so far.
 *
 * Web requests are short-lived and never need this. Long-running CLI processes do:
 * background_tasks___worker.php handles many subtasks in a row, and a later change to an
 * item it already touched must get its own revision.
 *
 * @return void
 */
function resetItemRevisionMemo(): void
{
    $memo = &itemRevisionMemoStore();
    $memo = [];
}

/**
 * Allocate a revision for an item and record it in the change journal.
 *
 * The journal primary key is the globally monotonic revision sequence, so a client can both
 * compare two revisions of one item and scan every change after a given cursor.
 *
 * @param int      $itemId           Item id
 * @param string   $action           Journal action: created|updated|deleted|restored|moved|purged
 * @param int      $userId           Author of the change
 * @param int|null $folderId         Folder holding the item, resolved from the item when null
 * @param int|null $previousFolderId Source folder, on a move only
 *
 * @return int The allocated revision, 0 when the journal could not be written
 */
function bumpItemRevision(
    int $itemId,
    string $action,
    int $userId,
    ?int $folderId = null,
    ?int $previousFolderId = null
): int {
    if ($itemId <= 0) {
        return 0;
    }

    $memo = &itemRevisionMemoStore();

    try {
        loadClasses('DB');

        // Already allocated in this request: reuse it, and rewrite the stored row when this
        // call knows something it did not — a deletion, or the folder a move came from.
        if (isset($memo[$itemId]) === true) {
            $revision = (int) $memo[$itemId];

            if (itemRevisionShouldUpgradeEntry($action, $previousFolderId) === true) {
                $upgrade = ['action' => $action];
                if ($previousFolderId !== null && $previousFolderId > 0) {
                    $upgrade['previous_folder_id'] = $previousFolderId;
                }
                if ($folderId !== null && $folderId > 0) {
                    $upgrade['folder_id'] = $folderId;
                }

                DB::update(
                    prefixTable('items_revisions'),
                    $upgrade,
                    'revision = %i',
                    $revision
                );
            }

            return $revision;
        }

        // A purge deletes the item row, so the folder must be read while it still exists.
        if ($folderId === null) {
            $folderId = getItemFolderIdFromDb($itemId);
        }

        $changedAt = time();

        DB::insert(
            prefixTable('items_revisions'),
            [
                'item_id' => $itemId,
                'folder_id' => $folderId === null ? 0 : (int) $folderId,
                'previous_folder_id' => $previousFolderId === null ? 0 : (int) $previousFolderId,
                'action' => $action,
                'changed_by' => $userId,
                'changed_at' => $changedAt,
            ]
        );
        $revision = (int) DB::insertId();

        // Denormalized on the item so a client can compare revisions without touching the
        // journal. A purge leaves no row to update, which is expected.
        DB::update(
            prefixTable('items'),
            [
                'revision' => $revision,
                'revision_changed_at' => $changedAt,
            ],
            'id = %i',
            $itemId
        );

        $memo[$itemId] = $revision;

        return $revision;
    } catch (\Throwable $e) {
        // Revision tracking must never break a save.
        return 0;
    }
}

/**
 * Drop change journal entries older than the offline synchronization window.
 *
 * Nothing is lost: a client whose cursor falls outside the window is answered
 * full_sync_required and rebuilds its cache. This only bounds how long a device may stay
 * offline and still catch up incrementally.
 *
 * @param int $windowDays Window in days, 0 to never trim
 *
 * @return int Number of entries removed
 */
function pruneItemRevisionsJournal(int $windowDays): int
{
    $cutoff = offlineSyncPruneCutoff($windowDays, time());
    if ($cutoff === null) {
        return 0;
    }

    try {
        loadClasses('DB');

        DB::delete(
            prefixTable('items_revisions'),
            'changed_at < %i',
            $cutoff
        );

        return (int) DB::affectedRows();
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Remove expired API idempotency metadata without touching an active processing lease.
 *
 * Each row carries the expiry derived from the configured offline-sync window. A stale processing
 * row is eligible only after both its lease and replay window expired, so an in-flight request is
 * never removed. Reservations are locked before item rows to match mutation lock ordering.
 *
 * @return int Number of idempotency records removed
 */
function pruneApiIdempotencyRecords(): int
{
    $now = time();
    $transactionStarted = false;

    try {
        loadClasses('DB');
        DB::startTransaction();
        $transactionStarted = true;

        $expiredRecords = DB::query(
            'SELECT id
             FROM ' . prefixTable('api_idempotency') . '
             WHERE expires_at > 0
               AND expires_at < %i
               AND (status = %s OR (status = %s AND locked_until < %i))
             ORDER BY id
             FOR UPDATE',
            $now,
            'completed',
            'processing',
            $now
        );
        $expiredIds = array_values(array_filter(array_map(
            static fn (array $record): int => (int) ($record['id'] ?? 0),
            $expiredRecords
        )));

        if (count($expiredIds) === 0) {
            DB::commit();
            return 0;
        }

        DB::update(
            prefixTable('items'),
            ['api_idempotency_id' => null],
            'api_idempotency_id IN %li',
            $expiredIds
        );

        DB::delete(
            prefixTable('api_idempotency'),
            'id IN %li',
            $expiredIds
        );
        $removed = (int) DB::affectedRows();

        DB::commit();

        return $removed;
    } catch (Throwable $exception) {
        if ($transactionStarted === true) {
            DB::rollback();
        }

        return 0;
    }
}

/**
 * Read the current revision of an item.
 *
 * Lets a write path report the revision it just produced without re-reading the whole item.
 *
 * @param int $itemId Item id
 *
 * @return int Current revision, 0 when unknown
 */
function getItemRevision(int $itemId): int
{
    return getItemRevisionMetadata($itemId)['revision'];
}

/**
 * Read the current revision and its functional change timestamp.
 *
 * @param int $itemId Item id
 *
 * @return array{revision: int, revision_changed_at: int|null}
 */
function getItemRevisionMetadata(int $itemId): array
{
    if ($itemId <= 0) {
        return itemRevisionMetadataFromRow(null);
    }

    try {
        loadClasses('DB');

        $row = DB::queryFirstRow(
            'SELECT revision, revision_changed_at
            FROM ' . prefixTable('items') . '
            WHERE id = %i',
            $itemId
        );

        return itemRevisionMetadataFromRow($row);
    } catch (\Throwable $e) {
        return itemRevisionMetadataFromRow(null);
    }
}

/**
 * Allocate a revision for every item holding a value of a custom field.
 *
 * Deleting a field or a category strips its values from every item at once, with no audit
 * log and no touch on the items themselves. Without this, every client would keep serving a
 * value the server no longer has, until its next full resynchronization.
 *
 * Must be called *before* the values are deleted — afterwards there is no way to know which
 * items were concerned.
 *
 * @param int $fieldId Custom field id
 * @param int $userId  Author of the change
 *
 * @return int Number of items journalled
 */
function bumpItemRevisionsForField(int $fieldId, int $userId): int
{
    if ($fieldId <= 0) {
        return 0;
    }

    try {
        loadClasses('DB');

        $rows = DB::query(
            'SELECT DISTINCT item_id
            FROM ' . prefixTable('categories_items') . '
            WHERE field_id = %i',
            $fieldId
        );

        $count = 0;
        foreach ($rows as $row) {
            if (bumpItemRevision((int) $row['item_id'], 'updated', $userId) > 0) {
                ++$count;
            }
        }

        return $count;
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Prepare notification email to subscribers.
 *
 * @param int    $item_id  Item id
 * @param string $label    Item label
 * @param array  $changes  List of changes
 * @param array  $SETTINGS Teampass settings
 * 
 * @return void
 */
function notifyChangesToSubscribers(int $item_id, string $label, array $changes, array $SETTINGS): void
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');
    $globalsUserId = $session->get('user-id');
    $globalsLastname = $session->get('user-lastname');
    $globalsName = $session->get('user-name');

    $subscribers = DB::query(
        'SELECT u.id, u.email, u.name, u.lastname, u.login
        FROM ' . prefixTable('notification') . ' AS n
        INNER JOIN ' . prefixTable('users') . ' AS u ON (n.user_id = u.id)
        WHERE n.item_id = %i
        AND n.user_id != %i
        AND u.email IS NOT NULL
        AND u.email != %s',
        $item_id,
        $globalsUserId,
        ''
    );

    if (DB::count() === 0) {
        return;
    }

    $item = DB::queryFirstRow(
        'SELECT id_tree FROM ' . prefixTable('items') . ' WHERE id = %i',
        $item_id
    );
    $folderId = (int) ($item['id_tree'] ?? 0);
    $folderName = geItemReadablePath($folderId, '', $SETTINGS);
    $baseUrl = rtrim((string) ($SETTINGS['cpassman_url'] ?? ''), '/');

    $htmlChanges = '';
    if (count($changes) > 0) {
        $htmlChanges = '<ul>';
        foreach ($changes as $change) {
            $htmlChanges .= '<li>' . htmlspecialchars((string) $change, ENT_QUOTES, 'UTF-8') . '</li>';
        }
        $htmlChanges .= '</ul>';
    }

    $body = html_entity_decode((string) $lang->get('email_body_item_updated'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $body = str_replace(
        ['#item_label#', '#folder_name#', '#item_id#', '#item_category#', '#url#', '#name#', '#lastname#', '#changes#'],
        [
            htmlspecialchars($label, ENT_QUOTES, 'UTF-8'),
            $folderName,
            (string) $item_id,
            (string) $folderId,
            htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string) $globalsName, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string) $globalsLastname, ENT_QUOTES, 'UTF-8'),
            $htmlChanges,
        ],
        $body
    );
    $body = str_replace('<br >', '<br>', $body);

    $emailQueued = false;
    foreach ($subscribers as $subscriber) {
        $email = trim((string) ($subscriber['email'] ?? ''));
        if ($email === '') {
            continue;
        }

        // A subscription is not a grant: it may predate a restriction or a role change, or have
        // been taken without access. Notify only users who may read the item now (GHSA-9375-g3m3-9jvg).
        $canRead = DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('items') . ' AS i
            WHERE i.id = %i AND ' . securityPostureItemAccessSql((int) $subscriber['id'], 'i'),
            $item_id
        );
        if ((int) $canRead === 0) {
            continue;
        }

        $receiverName = trim((string) ($subscriber['name'] ?? '') . ' ' . (string) ($subscriber['lastname'] ?? ''));
        if ($receiverName === '') {
            $receiverName = (string) ($subscriber['login'] ?? '');
        }

        prepareSendingEmail(
            $lang->get('email_subject_item_updated'),
            $body,
            $email,
            $receiverName
        );
        $emailQueued = true;
    }

    if ($emailQueued === true) {
        triggerBackgroundHandler();
    }
}

/**
 * Returns the Item + path.
 *
 * @param int    $id_tree  Node id
 * @param string $label    Label
 * @param array  $SETTINGS TP settings
 * 
 * @return string
 */
function geItemReadablePath(int $id_tree, string $label, array $SETTINGS): string
{
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    $arbo = $tree->getPath($id_tree, true);
    $path = '';
    foreach ($arbo as $elem) {
        if (empty($path) === true) {
            $path = htmlspecialchars(stripslashes(html_entity_decode($elem->title, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES) . ' ';
        } else {
            $path .= '&#8594; ' . htmlspecialchars(stripslashes(html_entity_decode($elem->title, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES);
        }
    }

    // Build text to show user
    if (empty($label) === false) {
        return empty($path) === true ? addslashes($label) : addslashes($label) . ' (' . $path . ')';
    }
    return empty($path) === true ? '' : $path;
}

/**
 * Get the client ip address.
 *
 * The value feeds the per-IP bruteforce counter, the authentication lock and the audit log,
 * so a client able to choose it can forge log entries and rotate the header to escape
 * `nb_bad_authentication_by_ip` entirely.
 *
 * Two resolutions coexist, and the strict one is **opt-in**:
 *
 *  - `network_security_mode = 'reverse_proxy'` (Settings → Network) — delegates to
 *    teampassGetClientIpForSecurity(), which reads the proxy header only when REMOTE_ADDR
 *    matches `network_trusted_proxies`. This is the resolution the API already uses.
 *  - `network_security_mode = 'direct'` (default) — the historical behaviour, unchanged.
 *
 * The default deliberately stays on the historical path: an installation that really sits
 * behind a proxy but has not declared it would otherwise attribute every request to the
 * proxy address, and a handful of failed logins would lock the whole organisation out on a
 * single shared counter. Switching the mode is the admin's call, not an upgrade side effect.
 *
 * @return string IP address, or 'UNKNOWN' when nothing yields a valid address
 */
function getClientIpServer(): string
{
    // The address cannot change within a request; resolving it once keeps the settings
    // lookup off the ~8 calls a single login attempt makes.
    static $resolvedIp = null;
    if ($resolvedIp !== null) {
        return $resolvedIp;
    }

    $configManager = new ConfigManager();
    $settings = $configManager->getAllSettings();

    if (strtolower(trim((string) ($settings['network_security_mode'] ?? 'direct'))) === 'reverse_proxy') {
        $context = teampassGetClientIpForSecurity($settings);
        $detectedIp = $context['detected_ip'] ?? null;

        $resolvedIp = is_string($detectedIp) && $detectedIp !== '' ? $detectedIp : 'UNKNOWN';

        return $resolvedIp;
    }

    // Candidate sources, in order of preference. Proxy headers are attacker-controllable and may
    // carry a comma-separated list, so every candidate is validated as a real IP before being used.
    $sources = [
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
        'HTTP_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'REMOTE_ADDR',
    ];

    foreach ($sources as $source) {
        $value = getenv($source);
        if ($value === false || $value === '') {
            continue;
        }

        foreach (explode(',', (string) $value) as $candidate) {
            $candidate = trim($candidate);
            // Return the first candidate that is a valid IPv4/IPv6 address.
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $resolvedIp = $candidate;

                return $resolvedIp;
            }
        }
    }

    $resolvedIp = 'UNKNOWN';

    return $resolvedIp;
}

/**
 * Return an integer admin setting while preserving backward-compatible defaults.
 *
 * @param array<string, mixed> $settings Settings array.
 * @param string               $key      Setting key to look up.
 * @param int                  $default  Value returned when key is missing or empty.
 * @param int                  $minimum  Minimum accepted value (clamped via max()).
 *
 * @return int
 */
function getBruteforceIntegerSetting(array $settings, string $key, int $default, int $minimum = 0): int
{
    if (array_key_exists($key, $settings) === false) {
        return $default;
    }

    $rawValue = trim((string) $settings[$key]);
    if ($rawValue == '') {
        return $default;
    }

    return max($minimum, (int) $rawValue);
}

/**
 * Return the date until which a login or an IP address is locked by anti brute force.
 * Any endpoint accepting credentials must call it before verifying them, otherwise it
 * becomes an oracle bypassing the lockout enforced on the regular login page.
 *
 * @param string $username Login being tried.
 * @param string $ip       Remote address of the caller.
 *
 * @return string|null unlock_at timestamp when locked, null when not locked.
 */
function getAuthenticationLockUntil(string $username, string $ip): ?string
{
    $unlockAt = DB::queryFirstField(
        'SELECT MAX(unlock_at)
         FROM ' . prefixTable('auth_failures') . '
         WHERE unlock_at > %s
         AND ((source = %s AND value = %s) OR (source = %s AND value = %s))',
        date('Y-m-d H:i:s', time()),
        'login',
        $username,
        'remote_ip',
        $ip
    );

    return $unlockAt ?: null;
}

/**
 * Add a failed authentication attempt to the database.
 * If the number of failed attempts exceeds the limit, a lock is triggered.
 *
 * @param string $source              Source of the failed attempt (login or remote_ip).
 * @param string $value               Value for this source (username or IP address).
 * @param int    $limit               Failure attempt limit after which the source is locked.
 * @param int    $lockDurationMinutes Fixed lock duration in minutes.
 */
function handleFailedAttempts(string $source, string $value, int $limit, int $lockDurationMinutes): void
{
    if ($limit <= 0 || trim($value) === '') {
        return;
    }
    // Count failed attempts from this source
    $count = DB::queryFirstField(
        'SELECT COUNT(*)
        FROM ' . prefixTable('auth_failures') . '
        WHERE source = %s AND value = %s',
        $source,
        $value
    );

    // Add this attempt
    $count++;

    // Calculate unlock time if number of attempts exceeds limit
    $unlock_at = $count >= $limit
        ? date('Y-m-d H:i:s', time() + ($lockDurationMinutes * 60))
        : null;

    // Unlock account one time code
    $unlock_code = ($count >= $limit && $source === 'login')
        ? generateQuickPassword(30, false)
        : null;

    // Insert the new failure into the database
    DB::insert(
        prefixTable('auth_failures'),
        [
            'source' => $source,
            'value' => $value,
            'unlock_at' => $unlock_at,
            'unlock_code' => $unlock_code,
        ]
    );

    if ($unlock_at !== null && $source === 'login') {
        $configManager = new ConfigManager();
        $SETTINGS = $configManager->getAllSettings();
        $lang = new Language($SETTINGS['default_language'] ?? 'english');

        // Get user details
        $userInfos = DB::queryFirstRow(
            'SELECT email, name
            FROM ' . prefixTable('users') . '
            WHERE login = %s',
            $value
        );

        // Notify all administrators about the locked account
        notifyAdminsAboutLockedAccount(
            $SETTINGS,
            $lang,
            $value,
            is_array($userInfos) === true ? $userInfos : [],
            getClientIpServer(),
            $unlock_at
        );

        if (is_array($userInfos) === false || !filter_var($userInfos['email'] ?? null, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $unlock_url = $SETTINGS['cpassman_url'] . '/self-unlock.php?login=' . $value . '&otp=' . $unlock_code;

        sendMailToUser(
            $userInfos['email'],
            $lang->get('bruteforce_reset_mail_body'),
            $lang->get('bruteforce_reset_mail_subject'),
            [
                '#name#' => (string) ($userInfos['name'] ?? ''),
                '#reset_url#' => $unlock_url,
                '#unlock_at#' => $unlock_at,
            ],
            true
        );
    }
}

/**
 * Tells whether local password recovery may be offered for a user.
 * Lives here rather than in identify.php so that both the request handler and the
 * recovery endpoint (reset-password.php) share one definition of eligibility.
 *
 * @param array<string, mixed>|null $userInfo Complete user data, null when the login is unknown
 * @param array<string, mixed>      $SETTINGS
 *
 * @return array{available: bool}
 */
function getForgotLocalPasswordContext(?array $userInfo, array $SETTINGS): array
{
    $emailConfigured = emailTransportIsConfigured($SETTINGS);
    $featureEnabled  = isset($SETTINGS['enable_local_password_recovery']) === true
        ? (int) $SETTINGS['enable_local_password_recovery'] === 1
        : (int) ($SETTINGS['disable_show_forgot_pwd_link'] ?? 0) !== 1;
    $hasOngoingProcess = is_array($userInfo) === true
        && empty($userInfo['ongoing_process_id']) === false;

    return [
        'available' => is_array($userInfo) === true
            && ($userInfo['auth_type'] ?? '') === 'local'
            && $featureEnabled === true
            && $emailConfigured === true
            && empty(trim((string) ($userInfo['email'] ?? ''))) === false
            && (int) ($userInfo['disabled'] ?? 0) !== 1
            && $hasOngoingProcess === false,
    ];
}

/**
 * Creates a single-use local password recovery token for a user.
 * Only the SHA-256 hash of the token is stored, so a database dump cannot be replayed
 * against the recovery endpoint. Any previous token of the user is dropped, which keeps
 * the most recent link the only usable one.
 *
 * @param integer $userId
 *
 * @return string The clear token, to be sent to the registered email address only
 */
function createForgotLocalPasswordToken(int $userId): string
{
    // Opportunistic purge of expired tokens, then of any previous token of this user
    DB::delete(
        prefixTable('tokens'),
        'reason = %s AND end_timestamp < %i',
        TP_FORGOT_PWD_TOKEN_REASON,
        time()
    );
    DB::delete(
        prefixTable('tokens'),
        'reason = %s AND user_id = %i',
        TP_FORGOT_PWD_TOKEN_REASON,
        $userId
    );

    $token = bin2hex(random_bytes(32));
    DB::insert(
        prefixTable('tokens'),
        [
            'user_id' => $userId,
            'token' => hash('sha256', $token),
            'reason' => TP_FORGOT_PWD_TOKEN_REASON,
            'creation_timestamp' => (string) time(),
            'end_timestamp' => (string) (time() + TP_FORGOT_PWD_TOKEN_VALIDITY),
        ]
    );

    return $token;
}

/**
 * Returns the recovery token row matching a clear token, or null when it is unknown,
 * of another kind, or expired. Possession of the token is the only proof accepted by
 * the recovery endpoint, so nothing else about the request is trusted here.
 *
 * @param string $token Clear token taken from the recovery link
 *
 * @return array<string, mixed>|null
 */
function getForgotLocalPasswordTokenRow(string $token): ?array
{
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return null;
    }

    $row = DB::queryFirstRow(
        'SELECT id, user_id, end_timestamp
        FROM ' . prefixTable('tokens') . '
        WHERE token = %s AND reason = %s',
        hash('sha256', $token),
        TP_FORGOT_PWD_TOKEN_REASON
    );

    if (DB::count() === 0 || is_array($row) === false || (int) $row['end_timestamp'] < time()) {
        return null;
    }

    return $row;
}

/**
 * Consumes a recovery token so a link can never be replayed.
 *
 * @param integer $tokenId
 */
function deleteForgotLocalPasswordToken(int $tokenId): void
{
    DB::delete(prefixTable('tokens'), 'id = %i', $tokenId);
}

/**
 * Notify all administrators when a user account is locked by anti brute force.
 *
 * @param array<string, mixed> $SETTINGS
 * @param array<string, mixed> $userInfos
 */
function notifyAdminsAboutLockedAccount(
    array $SETTINGS,
    Language $lang,
    string $login,
    array $userInfos,
    string $sourceIp,
    string $unlockAt
): void {
    $adminUsers = DB::query(
        'SELECT email, name
         FROM ' . prefixTable('users') . '
         WHERE admin = %i
            AND disabled = %i
            AND deleted_at IS NULL
            AND email IS NOT NULL
            AND email != %s',
        1,
        0,
        ''
    );

    if (empty($adminUsers) === true) {
        return;
    }

    $userName = trim((string) ($userInfos['name'] ?? ''));
    $userEmail = trim((string) ($userInfos['email'] ?? ''));
    $userDisplayName = $userName === '' ? $lang->get('undefined') : $userName;
    $userDisplayEmail = $userEmail === '' ? $lang->get('no_email_set') : $userEmail;

    $unlockAtTimestamp = strtotime($unlockAt);
    $formattedUnlockAt = $unlockAtTimestamp === false
        ? $unlockAt
        : date(
            ($SETTINGS['date_format'] ?? 'Y-m-d') . ' ' . ($SETTINGS['time_format'] ?? 'H:i:s'),
            $unlockAtTimestamp
        );

    $mailBody = str_replace(
        [
            '#tp_user#',
            '#tp_name#',
            '#tp_email#',
            '#tp_ip#',
            '#tp_date#',
            '#tp_time#',
            '#tp_unlock_at#',
        ],
        [
            $login,
            $userDisplayName,
            $userDisplayEmail,
            $sourceIp,
            date($SETTINGS['date_format'] ?? 'Y-m-d', (int) time()),
            date($SETTINGS['time_format'] ?? 'H:i:s', (int) time()),
            $formattedUnlockAt,
        ],
        $lang->get('email_body_on_user_lock')
    );

    foreach ($adminUsers as $adminUser) {
        if (filter_var($adminUser['email'] ?? null, FILTER_VALIDATE_EMAIL) === false) {
            continue;
        }

        prepareSendingEmail(
            $lang->get('email_subject_on_user_lock'),
            $mailBody,
            (string) $adminUser['email'],
            empty($adminUser['name']) === false ? (string) $adminUser['name'] : $lang->get('administrator')
        );
    }
}

/**
 * Add failed authentication attempts for both user login and IP address.
 * This function checks the number of attempts for both the username and IP,
 * and triggers a lock if the number exceeds the configured limits.
 * Old technical entries are purged after 24 hours once unlocked.
 *
 * @param array<string, mixed> $settings Settings array.
 */
function addFailedAuthentication(string $username, string $ip, array $settings): void
{
    $userLimit = getBruteforceIntegerSetting($settings, 'nb_bad_authentication', 10, 0);
    $ipLimit = getBruteforceIntegerSetting($settings, 'nb_bad_authentication_by_ip', 30, 0);
    $lockDurationMinutes = getBruteforceIntegerSetting($settings, 'bruteforce_lock_duration', 10, 1);

    if ($userLimit <= 0 && $ipLimit <= 0) {
        return;
    }

    // Remove old logs (more than 24 hours) once the related lock is over.
    DB::delete(
        prefixTable('auth_failures'),
        'date < %s AND (unlock_at < %s OR unlock_at IS NULL)',
        date('Y-m-d H:i:s', time() - (24 * 3600)),
        date('Y-m-d H:i:s', time())
    );

    handleFailedAttempts('login', $username, $userLimit, $lockDurationMinutes);
    handleFailedAttempts('remote_ip', $ip, $ipLimit, $lockDurationMinutes);
}


/**
 * Returns true if the network ACL table exists.
 *
 * @return bool
 */
function teampassNetworkAclTableExists(): bool
{
    try {
        DB::query('SHOW TABLES LIKE %s', prefixTable('network_acl'));

        return DB::count() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Returns true if the value is a valid IPv4.
 *
 * @param string $value Value to check.
 *
 * @return bool
 */
function teampassIsValidIpv4(string $value): bool
{
    return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
}

/**
 * Returns the IPv4 as an unsigned integer.
 *
 * @param string $ip IPv4.
 *
 * @return int|null
 */
function teampassIpv4ToUnsignedInt(string $ip): ?int
{
    $converted = ip2long($ip);
    if ($converted === false) {
        return null;
    }

    return (int) sprintf('%u', $converted);
}

/**
 * Normalize a network ACL rule.
 * Supports IPv4 and IPv4 CIDR only.
 *
 * @param string $rule Raw rule.
 *
 * @return string|null
 */
function teampassNormalizeIpv4Rule(string $rule): ?string
{
    $rule = trim($rule);
    if ($rule === '') {
        return null;
    }

    if (strpos($rule, '/') === false) {
        return teampassIsValidIpv4($rule) ? $rule : null;
    }

    [$ipPart, $maskPart] = array_pad(explode('/', $rule, 2), 2, '');
    $ipPart = trim($ipPart);
    $maskPart = trim($maskPart);

    if (teampassIsValidIpv4($ipPart) === false) {
        return null;
    }

    if ($maskPart === '' || ctype_digit($maskPart) === false) {
        return null;
    }

    $mask = (int) $maskPart;
    if ($mask < 0 || $mask > 32) {
        return null;
    }

    $ipLong = teampassIpv4ToUnsignedInt($ipPart);
    if ($ipLong === null) {
        return null;
    }

    $maskLong = $mask === 0 ? 0 : ((~0 << (32 - $mask)) & 0xFFFFFFFF);
    $networkLong = $ipLong & $maskLong;
    $networkIp = long2ip((int) $networkLong);
    if ($networkIp == false) {
        return null;
    }

    return $networkIp . '/' . $mask;
}

/**
 * Returns true if the IP matches the rule.
 *
 * @param string $ip   IPv4.
 * @param string $rule IPv4 or IPv4 CIDR.
 *
 * @return bool
 */
function teampassIpv4MatchesRule(string $ip, string $rule): bool
{
    $normalizedRule = teampassNormalizeIpv4Rule($rule);
    if ($normalizedRule === null || teampassIsValidIpv4($ip) === false) {
        return false;
    }

    if (strpos($normalizedRule, '/') === false) {
        return hash_equals($normalizedRule, $ip);
    }

    [$networkIp, $maskPart] = explode('/', $normalizedRule, 2);
    $mask = (int) $maskPart;

    $ipLong = teampassIpv4ToUnsignedInt($ip);
    $networkLong = teampassIpv4ToUnsignedInt($networkIp);
    if ($ipLong === null || $networkLong === null) {
        return false;
    }

    $maskLong = $mask === 0 ? 0 : ((~0 << (32 - $mask)) & 0xFFFFFFFF);

    return ($ipLong & $maskLong) === ($networkLong & $maskLong);
}

/**
 * Returns the trusted proxy rules from settings.
 *
 * @param array $settings TeamPass settings.
 *
 * @return array<int, string>
 */
function teampassGetTrustedProxyRules(array $settings): array
{
    $rawValue = isset($settings['network_trusted_proxies']) === true ? (string) $settings['network_trusted_proxies'] : '';
    if ($rawValue === '') {
        return [];
    }

    $parts = preg_split('/[\r\n,;]+/', $rawValue);
    if ($parts === false) {
        return [];
    }

    $rules = [];
    foreach ($parts as $part) {
        $normalizedRule = teampassNormalizeIpv4Rule((string) $part);
        if ($normalizedRule !== null) {
            $rules[] = $normalizedRule;
        }
    }

    return array_values(array_unique($rules));
}

/**
 * Returns true if the remote address is a trusted proxy.
 *
 * @param string $remoteAddr        Remote address.
 * @param array  $trustedProxyRules Rules list.
 *
 * @return bool
 */
function teampassIsTrustedProxy(string $remoteAddr, array $trustedProxyRules): bool
{
    if (teampassIsValidIpv4($remoteAddr) === false) {
        return false;
    }

    foreach ($trustedProxyRules as $rule) {
        if (teampassIpv4MatchesRule($remoteAddr, (string) $rule) === true) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve the last untrusted IPv4 in a forwarded chain, starting at the trusted peer.
 *
 * @param string $headerValue Header value.
 * @param array $trustedProxyRules Trusted intermediary addresses, never client networks.
 *
 * @return string|null
 */
function teampassExtractClientIpv4FromHeader(string $headerValue, array $trustedProxyRules = []): ?string
{
    if (strlen($headerValue) > 8192) {
        return null;
    }
    $parts = array_map('trim', explode(',', $headerValue));
    if (count($parts) > 100) {
        return null;
    }
    $reversed = array_reverse($parts);
    foreach ($reversed as $part) {
        // Never skip an invalid hop to accept an earlier, potentially forged address.
        if (teampassIsValidIpv4($part) === false) {
            return null;
        }
        if (teampassIsTrustedProxy($part, $trustedProxyRules) === false) {
            return $part;
        }
    }

    // Every hop is trusted: the nearest entry was written by the trusted peer itself.
    return $reversed[0];
}

/**
 * Returns the configured security header name.
 *
 * @param array $settings Settings.
 *
 * @return string
 */
function teampassGetSecurityHeaderName(array $settings): string
{
    $header = strtolower(trim((string) ($settings['network_security_header'] ?? 'x-forwarded-for')));
    $allowedHeaders = ['x-forwarded-for', 'x-real-ip'];

    return in_array($header, $allowedHeaders, true) === true ? $header : 'x-forwarded-for';
}

/**
 * Returns a candidate IPv4 for the TeamPass server.
 *
 * @return string|null
 */
function teampassGetServerIpv4Candidate(): ?string
{
    $serverAddr = isset($_SERVER['SERVER_ADDR']) === true ? trim((string) $_SERVER['SERVER_ADDR']) : '';
    if (teampassIsValidIpv4($serverAddr) === true) {
        return $serverAddr;
    }

    $hostname = gethostname();
    if ($hostname === false || $hostname === '') {
        return null;
    }

    $resolvedIp = gethostbyname($hostname);

    return teampassIsValidIpv4($resolvedIp) === true ? $resolvedIp : null;
}

/**
 * Returns the client IPv4 used for security decisions.
 *
 * @param array $settings Settings.
 *
 * @return array<string, mixed>
 */
function teampassGetClientIpForSecurity(array $settings): array
{
    $mode = strtolower(trim((string) ($settings['network_security_mode'] ?? 'direct')));
    if (in_array($mode, ['direct', 'reverse_proxy'], true) === false) {
        $mode = 'direct';
    }

    $remoteAddr = isset($_SERVER['REMOTE_ADDR']) === true ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
    $headerName = teampassGetSecurityHeaderName($settings);
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
    $headerValue = isset($_SERVER[$serverKey]) === true ? trim((string) $_SERVER[$serverKey]) : '';
    $trustedProxyRules = teampassGetTrustedProxyRules($settings);
    $isTrustedProxy = $mode === 'reverse_proxy' && teampassIsTrustedProxy($remoteAddr, $trustedProxyRules) === true;
    $headerIp = null;
    if ($isTrustedProxy === true) {
        $headerIp = $headerName === 'x-real-ip'
            ? (teampassIsValidIpv4($headerValue) ? $headerValue : null)
            : teampassExtractClientIpv4FromHeader($headerValue, $trustedProxyRules);
    }
    // A trusted proxy without a usable client header must not authorize every client as itself.
    $detectedIp = $isTrustedProxy === true ? $headerIp
        : (teampassIsValidIpv4($remoteAddr) === true ? $remoteAddr : null);

    return [
        'detected_ip' => $detectedIp,
        'remote_addr' => $remoteAddr,
        'mode' => $mode,
        'header_name' => $headerName,
        'header_value' => $headerValue,
        'trusted_proxy_used' => $isTrustedProxy,
        'trusted_proxy_rules' => $trustedProxyRules,
        'server_ip' => teampassGetServerIpv4Candidate(),
    ];
}

/**
 * Loads network ACL rules.
 *
 * @param bool $onlyEnabled Only enabled rules.
 * @param bool $required Refuse an unavailable table when enforcing an enabled policy.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function teampassLoadNetworkAclRules(bool $onlyEnabled = false, bool $required = false): array
{
    $result = [
        'whitelist' => [],
        'blacklist' => [],
    ];

    if (teampassNetworkAclTableExists() === false) {
        if ($required === true) {
            throw new RuntimeException('network_acl_unavailable');
        }
        return $result;
    }

    $query = 'SELECT id, type, rule_definition, comment, enabled, created_at, updated_at, created_by, updated_by '
        . 'FROM ' . prefixTable('network_acl') . ' '
        . 'WHERE type IN (%s, %s)';

    $params = ['whitelist', 'blacklist'];
    if ($onlyEnabled === true) {
        $query .= ' AND enabled = %i';
        $params[] = 1;
    }
    $query .= ' ORDER BY type ASC, rule_definition ASC, id ASC';

    $rows = DB::query($query, ...$params);
    foreach ($rows as $row) {
        $type = (string) ($row['type'] ?? '');
        if (isset($result[$type]) === false) {
            continue;
        }

        $result[$type][] = [
            'id' => (int) ($row['id'] ?? 0),
            'type' => $type,
            'rule_definition' => (string) ($row['rule_definition'] ?? ''),
            'comment' => (string) ($row['comment'] ?? ''),
            'enabled' => (int) ($row['enabled'] ?? 0),
            'created_at' => (int) ($row['created_at'] ?? 0),
            'updated_at' => (int) ($row['updated_at'] ?? 0),
            'created_by' => (int) ($row['created_by'] ?? 0),
            'updated_by' => (int) ($row['updated_by'] ?? 0),
        ];
    }

    return $result;
}

/**
 * Evaluate access against the current ACL.
 *
 * @param array       $settings Settings.
 * @param string|null $clientIp Client IP.
 * @param array       $rules    ACL rules.
 * @param bool        $storageVerified Whether a required rule load already verified storage.
 *
 * @return array<string, mixed>
 */
function teampassEvaluateNetworkAclAccess(array $settings, ?string $clientIp, array $rules, bool $storageVerified = false): array
{
    $blacklistEnabled = (int) ($settings['network_blacklist_enabled'] ?? 0) === 1;
    $whitelistEnabled = (int) ($settings['network_whitelist_enabled'] ?? 0) === 1;
    $result = [
        'checked' => $blacklistEnabled || $whitelistEnabled,
        'allowed' => true,
        'reason' => 'allowed',
        'matched_rule' => null,
    ];

    if ($result['checked'] === false) {
        return $result;
    }

    if ($storageVerified === false && teampassNetworkAclTableExists() === false) {
        $result['allowed'] = false;
        $result['reason'] = 'acl_unavailable';
        return $result;
    }

    if ($clientIp === null || teampassIsValidIpv4($clientIp) === false) {
        if ($blacklistEnabled === true || $whitelistEnabled === true) {
            $result['allowed'] = false;
            $result['reason'] = 'invalid_client_ip';
        }

        return $result;
    }

    if ($blacklistEnabled === true) {
        foreach (($rules['blacklist'] ?? []) as $rule) {
            if ((int) ($rule['enabled'] ?? 0) !== 1) {
                continue;
            }
            if (teampassIpv4MatchesRule($clientIp, (string) ($rule['rule_definition'] ?? '')) === true) {
                $result['allowed'] = false;
                $result['reason'] = 'blacklist_match';
                $result['matched_rule'] = $rule;

                return $result;
            }
        }
    }

    if ($whitelistEnabled === true) {
        foreach (($rules['whitelist'] ?? []) as $rule) {
            if ((int) ($rule['enabled'] ?? 0) !== 1) {
                continue;
            }
            if (teampassIpv4MatchesRule($clientIp, (string) ($rule['rule_definition'] ?? '')) === true) {
                return $result;
            }
        }

        $result['allowed'] = false;
        $result['reason'] = 'whitelist_no_match';
    }

    return $result;
}

/**
 * Resolve the current network policy without allowing storage failures to disable it.
 *
 * @param array $settings Current administrator settings.
 * @return array<string, mixed> Decision and the client context, null when filtering is disabled.
 */
function teampassGetNetworkAccessDecision(array $settings): array
{
    $enabled = (int) ($settings['network_blacklist_enabled'] ?? 0) === 1
        || (int) ($settings['network_whitelist_enabled'] ?? 0) === 1;
    if ($enabled === false) {
        return ['checked' => false, 'allowed' => true, 'reason' => 'allowed',
            'matched_rule' => null, 'context' => null];
    }

    $context = teampassGetClientIpForSecurity($settings);
    try {
        $rules = teampassLoadNetworkAclRules(true, true);
        return teampassEvaluateNetworkAclAccess($settings, $context['detected_ip'], $rules, true)
            + ['context' => $context];
    } catch (Throwable $e) {
        // Database exceptions can contain SQL or connection details; never expose their message.
        error_log('TEAMPASS network ACL evaluation unavailable (' . get_class($e) . ')');
        return ['checked' => true, 'allowed' => false, 'reason' => 'acl_unavailable',
            'matched_rule' => null, 'context' => $context];
    }
}

/**
 * Save an admin setting in teampass_misc.
 *
 * @param string $field Field name.
 * @param string $value Field value.
 *
 * @return void
 */
function teampassSaveAdminSetting(string $field, string $value): void
{
    DB::query(
        'SELECT * FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
        'admin',
        $field
    );

    if (DB::count() === 0) {
        DB::insert(
            prefixTable('misc'),
            [
                'valeur' => $value,
                'type' => 'admin',
                'intitule' => $field,
                'created_at' => time(),
            ]
        );

        return;
    }

    DB::update(
        prefixTable('misc'),
        [
            'valeur' => $value,
            'updated_at' => time(),
        ],
        'type = %s AND intitule = %s',
        'admin',
        $field
    );
}

/**
 * Ensure that a rule exists in the ACL table.
 *
 * @param string $type           whitelist|blacklist.
 * @param string $ruleDefinition IPv4 or CIDR.
 * @param string $comment        Optional comment.
 * @param int    $userId         User id.
 *
 * @return bool
 */
function teampassEnsureNetworkAclRule(string $type, string $ruleDefinition, string $comment, int $userId): bool
{
    if (teampassNetworkAclTableExists() === false) {
        return false;
    }

    $normalizedType = in_array($type, ['whitelist', 'blacklist'], true) === true ? $type : '';
    $normalizedRule = teampassNormalizeIpv4Rule($ruleDefinition);
    if ($normalizedType === '' || $normalizedRule === null) {
        return false;
    }

    $existingRow = DB::queryFirstRow(
        'SELECT id, comment, enabled FROM ' . prefixTable('network_acl') . ' WHERE type = %s AND rule_definition = %s',
        $normalizedType,
        $normalizedRule
    );

    if (empty($existingRow) === true) {
        DB::insert(
            prefixTable('network_acl'),
            [
                'type' => $normalizedType,
                'rule_definition' => $normalizedRule,
                'comment' => trim($comment),
                'enabled' => 1,
                'created_at' => time(),
                'updated_at' => time(),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]
        );

        return true;
    }

    $updateData = [
        'enabled' => 1,
        'updated_at' => time(),
        'updated_by' => $userId,
    ];
    if (trim((string) ($existingRow['comment'] ?? '')) === '' && trim($comment) !== '') {
        $updateData['comment'] = trim($comment);
    }

    DB::update(
        prefixTable('network_acl'),
        $updateData,
        'id = %i',
        (int) $existingRow['id']
    );

    return true;
}

/**
 * Build a network context for admin pages.
 *
 * @param array $settings Settings.
 *
 * @return array<string, mixed>
 */
function teampassGetNetworkContextForAdmin(array $settings): array
{
    $context = teampassGetClientIpForSecurity($settings);
    $rules = teampassLoadNetworkAclRules(true);
    $evaluation = teampassEvaluateNetworkAclAccess($settings, $context['detected_ip'], $rules);

    $context['acl_checked'] = $evaluation['checked'];
    $context['acl_allowed'] = $evaluation['allowed'];
    $context['acl_reason'] = $evaluation['reason'];

    return $context;
}

/**
 * Escape all HTML, JavaScript, and CSS.
 *
 * @param string $input    The input string
 * @param string $encoding Which character encoding are we using?
 * 
 * @return string
 */
function noHTML(string $input, string $encoding = 'UTF-8'): string
{
    return htmlspecialchars($input, ENT_QUOTES | ENT_XHTML, $encoding, false);
}

/**
 * Rebuilds the Teampass config file.
 *
 * @param string $configFilePath Path to the config file.
 * @param array  $settings       Teampass settings.
 *
 * @return string|bool
 */
function rebuildConfigFile(string $configFilePath, array $settings)
{
    // Perform a copy if the file exists
    if (file_exists($configFilePath)) {
        $backupFilePath = $configFilePath . '.' . date('Y_m_d_His', time());
        if (!copy($configFilePath, $backupFilePath)) {
            return "ERROR: Could not copy file '$configFilePath'";
        }
    }

    // Regenerate the config file
    $data = ["<?php\n", "global \$SETTINGS;\n", "\$SETTINGS = array (\n"];
    $rows = DB::query('SELECT * FROM ' . prefixTable('misc') . ' WHERE type=%s', 'admin');
    foreach ($rows as $record) {
        $value = getEncryptedValue($record['valeur'], $record['is_encrypted']);
        $data[] = "    '{$record['intitule']}' => '". htmlspecialchars_decode($value, ENT_COMPAT) . "',\n";
    }
    $data[] = ");\n";
    $data = array_unique($data);

    // Update the file
    file_put_contents($configFilePath, implode('', $data));

    return true;
}

/**
 * Returns the encrypted value if needed.
 *
 * @param string $value       Value to encrypt.
 * @param int   $isEncrypted Is the value encrypted?
 *
 * @return string
 */
function getEncryptedValue(string $value, int $isEncrypted): string
{
    return $isEncrypted ? cryption($value, '', 'encrypt')['string'] : $value;
}

/**
 * Return the clear value of a credential setting (see secret_settings_logic.php).
 *
 * A value stored before these settings were encrypted is returned unchanged, so existing
 * installations keep working until the value is saved again or migrated. A ciphertext that does
 * not decrypt gives an empty string: the credential is then refused, never replaced by the
 * ciphertext itself.
 *
 * @param array  $settings Teampass settings
 * @param string $name     Setting name
 *
 * @return string
 */
function tpGetSecretSetting(array $settings, string $name): string
{
    $value = (string) ($settings[$name] ?? '');
    if ($value === '' || tpIsInstanceKeyCiphertext($value) === false) {
        return $value;
    }

    try {
        $decrypted = cryption($value, '', 'decrypt', $settings);
    } catch (Throwable $e) {
        error_log('TEAMPASS Error - tpGetSecretSetting: cannot decrypt ' . $name . ': ' . $e->getMessage());
        return '';
    }
    if (($decrypted['error'] ?? false) !== false) {
        error_log('TEAMPASS Error - tpGetSecretSetting: cannot decrypt ' . $name . ': ' . $decrypted['error']);
        return '';
    }

    return (string) ($decrypted['string'] ?? '');
}

/**
 * Encrypt the credential settings still stored in plaintext, and flag them is_encrypted = 1.
 *
 * Idempotent: a value that is already ciphertext only gets its flag set. Each new ciphertext is
 * decrypted back and compared before it replaces the plaintext, so a broken instance key leaves
 * the credential as it was. Run by the upgrade.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return array{encrypted: int, flagged: int, failed: int}
 */
function tpEncryptStoredSecretSettings(array $SETTINGS): array
{
    $stats = ['encrypted' => 0, 'flagged' => 0, 'failed' => 0];

    foreach (tpSecretSettingNames() as $name) {
        $row = DB::queryFirstRow(
            'SELECT valeur, is_encrypted FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
            'admin',
            $name
        );
        $value = (string) ($row['valeur'] ?? '');
        if ($value === '') {
            continue;
        }

        if (tpIsInstanceKeyCiphertext($value) === true) {
            if ((int) $row['is_encrypted'] !== 1) {
                DB::update(prefixTable('misc'), ['is_encrypted' => 1], 'type = %s AND intitule = %s', 'admin', $name);
                $stats['flagged']++;
            }
            continue;
        }

        try {
            $encrypted = cryption($value, '', 'encrypt', $SETTINGS);
            $check = cryption((string) $encrypted['string'], '', 'decrypt', $SETTINGS);
        } catch (Throwable $e) {
            $stats['failed']++;
            continue;
        }
        if ($encrypted['error'] !== false || $check['error'] !== false || $check['string'] !== $value) {
            $stats['failed']++;
            continue;
        }

        DB::update(
            prefixTable('misc'),
            ['valeur' => (string) $encrypted['string'], 'is_encrypted' => 1, 'updated_at' => time()],
            'type = %s AND intitule = %s',
            'admin',
            $name
        );
        $stats['encrypted']++;
    }

    if ($stats['encrypted'] + $stats['flagged'] > 0) {
        ConfigManager::invalidateCache();
    }

    return $stats;
}

/**
 * Permits to replace &#92; to permit correct display
 *
 * @param string $input Some text
 * 
 * @return string
 */
function handleBackslash(string $input): string
{
    return str_replace('&amp;#92;', '&#92;', $input);
}

/**
 * Permits to load settings
 * 
 * @return void
*/
function loadSettings(): void
{
    global $SETTINGS;
    /* LOAD CPASSMAN SETTINGS */
    if (! isset($SETTINGS['loaded']) || $SETTINGS['loaded'] !== 1) {
        $SETTINGS = [];
        $SETTINGS['duplicate_folder'] = 0;
        //by default, this is set to 0;
        $SETTINGS['duplicate_item'] = 0;
        //by default, this is set to 0;
        $SETTINGS['number_of_used_pw'] = 5;
        //by default, this value is set to 5;
        $settings = [];
        $rows = DB::query(
            'SELECT * FROM ' . prefixTable('misc') . ' WHERE type=%s_type OR type=%s_type2',
            [
                'type' => 'admin',
                'type2' => 'settings',
            ]
        );
        foreach ($rows as $record) {
            if ($record['type'] === 'admin') {
                $SETTINGS[$record['intitule']] = $record['valeur'];
            } else {
                $settings[$record['intitule']] = $record['valeur'];
            }
        }
        $SETTINGS['loaded'] = 1;
        $SETTINGS['default_session_expiration_time'] = 5;
    }
}

/**
 * check if folder has custom fields.
 * Ensure that target one also has same custom fields
 * 
 * @param int $source_id
 * @param int $target_id 
 * 
 * @return bool
*/
function checkCFconsistency(int $source_id, int $target_id): bool
{
    $source_cf = [];
    $rows = DB::query(
        'SELECT id_category
            FROM ' . prefixTable('categories_folders') . '
            WHERE id_folder = %i',
        $source_id
    );
    foreach ($rows as $record) {
        array_push($source_cf, $record['id_category']);
    }

    $target_cf = [];
    $rows = DB::query(
        'SELECT id_category
            FROM ' . prefixTable('categories_folders') . '
            WHERE id_folder = %i',
        $target_id
    );
    foreach ($rows as $record) {
        array_push($target_cf, $record['id_category']);
    }

    $cf_diff = array_diff($source_cf, $target_cf);
    if (count($cf_diff) > 0) {
        return false;
    }

    return true;
}

/**
 * Will encrypte/decrypt a fil eusing Defuse.
 *
 * @param string $type        can be either encrypt or decrypt
 * @param string  $source_file path to source file
 * @param string  $target_file path to target file
 * @param string|null $password    A password
 *
 * @return string|bool
 */
function prepareFileWithDefuse(
    string $type,
    string $source_file,
    string $target_file,
    ?string $password = null
) {
    // Load AntiXSS
    $antiXss = new AntiXSS();
    // Sanitize
    $source_file = $antiXss->xss_clean($source_file);
    $target_file = $antiXss->xss_clean($target_file);
    if ($password === null || $password === '') {
        // get KEY to define password
        $ascii_key = file_get_contents(TEAMPASS_SECRETS.'/'.SECUREFILE);
        $password = Key::loadFromAsciiSafeString($ascii_key);
    }

    $err = '';
    if ($type === 'decrypt') {
        // Decrypt file
        $err = defuseFileDecrypt(
            $source_file,
            $target_file,
            $password
        );
    } elseif ($type === 'encrypt') {
        // Encrypt file
        $err = defuseFileEncrypt(
            $source_file,
            $target_file,
            $password
        );
    }

    // return error
    return $err === true ? $err : '';
}

/**
 * Encrypt a file with Defuse.
 *
 * @param string  $source_file path to source file
 * @param string  $target_file path to target file
 * @param string|null $password    A password
 *
 * @return string|bool
 */
function defuseFileEncrypt(
    string $source_file,
    string $target_file,
    ?string $password = null
) {
    $err = '';
    try {
        CryptoFile::encryptFileWithPassword(
            $source_file,
            $target_file,
            $password
        );
    } catch (CryptoException\EnvironmentIsBrokenException $ex) {
        error_log('TEAMPASS-Error-Environment: ' . $ex->getMessage());
        $err = 'environment_error';
    } catch (CryptoException\IOException $ex) {
        error_log('TEAMPASS-Error-General: ' . $ex->getMessage());
        $err = 'general_error';
    }

    // return error
    return empty($err) === false ? $err : true;
}

/**
 * Decrypt a file with Defuse.
 *
 * @param string $source_file path to source file
 * @param string $target_file path to target file
 * @param string $password    A password
 *
 * @return string|bool
 */
function defuseFileDecrypt(
    string $source_file,
    string $target_file,
    ?string $password = null
) {
    $err = '';
    try {
        CryptoFile::decryptFileWithPassword(
            $source_file,
            $target_file,
            $password
        );
    } catch (CryptoException\WrongKeyOrModifiedCiphertextException $ex) {
        $err = 'wrong_key';
    } catch (CryptoException\EnvironmentIsBrokenException $ex) {
        error_log('TEAMPASS-Error-Environment: ' . $ex->getMessage());
        $err = 'environment_error';
    } catch (CryptoException\IOException $ex) {
        error_log('TEAMPASS-Error-General: ' . $ex->getMessage());
        $err = 'general_error';
    }

    // return error
    return empty($err) === false ? $err : true;
}

/*
* NOT TO BE USED
*/
/**
 * Undocumented function.
 *
 * @param string $text Text to debug
 */
function debugTeampass(string $text): void
{
    $debugFile = fopen('D:/wamp64/www/TeamPass/debug.txt', 'r+');
    if ($debugFile !== false) {
        fputs($debugFile, $text);
        fclose($debugFile);
    }
}

/**
 * DELETE the file with expected command depending on server type.
 *
 * @param string $file     Path to file
 * @param array  $SETTINGS Teampass settings
 *
 * @return void
 */
function fileDelete(string $file, array $SETTINGS): void
{
    // Load AntiXSS
    $antiXss = new AntiXSS();
    $file = $antiXss->xss_clean($file);
    if (is_file($file)) {
        unlink($file);
    }
}

/**
 * Permits to extract the file extension.
 *
 * @param string $file File name
 *
 * @return string
 */
function getFileExtension(string $file): string
{
    if (strpos($file, '.') === false) {
        return $file;
    }

    return substr($file, strrpos($file, '.') + 1);
}

/**
 * Chmods files and folders with different permissions.
 *
 * This is an all-PHP alternative to using: \n
 * <tt>exec("find ".$path." -type f -exec chmod 644 {} \;");</tt> \n
 * <tt>exec("find ".$path." -type d -exec chmod 755 {} \;");</tt>
 *
 * @author Jeppe Toustrup (tenzer at tenzer dot dk)
  *
 * @param string $path      An either relative or absolute path to a file or directory which should be processed.
 * @param int    $filePerm The permissions any found files should get.
 * @param int    $dirPerm  The permissions any found folder should get.
 *
 * @return bool Returns TRUE if the path if found and FALSE if not.
 *
 * @warning The permission levels has to be entered in octal format, which
 * normally means adding a zero ("0") in front of the permission level. \n
 * More info at: http://php.net/chmod.
*/

function recursiveChmod(
    string $path,
    int $filePerm = 0640,
    int  $dirPerm = 0750
) {
    // Check if the path exists
    if (! file_exists($path)) {
        return false;
    }

    // See whether this is a file
    if (is_file($path)) {
        // Chmod the file with our given filepermissions
        try {
            chmod($path, $filePerm);
        } catch (Exception $e) {
            return false;
        }
    // If this is a directory...
    } elseif (is_dir($path)) {
        // Then get an array of the contents
        $foldersAndFiles = scandir($path);
        // Remove "." and ".." from the list
        $entries = array_slice($foldersAndFiles, 2);
        // Parse every result...
        foreach ($entries as $entry) {
            // And call this function again recursively, with the same permissions
            recursiveChmod($path.'/'.$entry, $filePerm, $dirPerm);
        }

        // Chmod the directory itself with directory permissions (not file permissions)
        try {
            chmod($path, $dirPerm);
        } catch (Exception $e) {
            return false;
        }
    }

    // Everything seemed to work out well, return true
    return true;
}

/**
 * Check if user can access to this item.
 *
 * @param int   $item_id ID of item
 * @param array $SETTINGS
 *
 * @return bool|string
 */
function accessToItemIsGranted(int $item_id, array $SETTINGS)
{
    
    $session = SessionManager::getSession();
    $session_groupes_visibles = $session->get('user-accessible_folders');
    // Load item data
    $data = DB::queryFirstRow(
        'SELECT id_tree
        FROM ' . prefixTable('items') . '
        WHERE id = %i',
        $item_id
    );
    // Check if user can access this folder
    if (in_array($data['id_tree'], $session_groupes_visibles) === false) {
        return 'ERR_FOLDER_NOT_ALLOWED';
    }

    return true;
}

/**
 * Creates a unique key.
 *
 * @param int $lenght Key lenght
 *
 * @return string
 */
function uniqidReal(int $lenght = 13): string
{
    if (function_exists('random_bytes')) {
        $bytes = random_bytes(intval(ceil($lenght / 2)));
    } elseif (function_exists('openssl_random_pseudo_bytes')) {
        $bytes = openssl_random_pseudo_bytes(intval(ceil($lenght / 2)));
    } else {
        throw new Exception('no cryptographically secure random function available');
    }

    return substr(bin2hex($bytes), 0, $lenght);
}

/**
 * Obfuscate an email.
 *
 * @param string $email Email address
 *
 * @return string
 */
function obfuscateEmail(string $email): string
{
    $email = explode("@", $email);
    $name = $email[0];
    if (strlen($name) > 3) {
        $name = substr($name, 0, 2);
        for ($i = 0; $i < strlen($email[0]) - 3; $i++) {
            $name .= "*";
        }
        $name .= substr($email[0], -1, 1);
    }
    $host = explode(".", $email[1])[0];
    if (strlen($host) > 3) {
        $host = substr($host, 0, 1);
        for ($i = 0; $i < strlen(explode(".", $email[1])[0]) - 2; $i++) {
            $host .= "*";
        }
        $host .= substr(explode(".", $email[1])[0], -1, 1);
    }
    $email = $name . "@" . $host . "." . explode(".", $email[1])[1];
    return $email;
}

/**
 * Get id and title from role_titles table.
 *
 * @return array
 */
function getRolesTitles(): array
{
    // Load class DB
    loadClasses('DB');
    
    // Insert log in DB
    return DB::query(
        'SELECT id, title
        FROM ' . prefixTable('roles_title')
    );
}

/**
 * Undocumented function.
 *
 * @param int $bytes Size of file
 *
 * @return string
 */
function formatSizeUnits(int $bytes): string
{
    if ($bytes >= 1073741824) {
        $bytes = number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        $bytes = number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        $bytes = number_format($bytes / 1024, 2) . ' KB';
    } elseif ($bytes > 1) {
        $bytes .= ' bytes';
    } elseif ($bytes === 1) {
        $bytes .= ' byte';
    } else {
        $bytes = '0 bytes';
    }

    return $bytes;
}

/**
 * Generate user pair of keys.
 *
 * @param string $userPwd User password
 *
 * @return array
 */
function generateUserKeys(string $userPwd, ?array $SETTINGS = null): array
{
    // NOTE: xss_clean() is intentionally NOT applied to $userPwd here.
    // Passwords used as AES key material must be treated as raw binary strings,
    // not as HTML content. Applying xss_clean() causes a mismatch between the
    // password stored in users.pw (raw, Defuse-encrypted) and the actual AES key
    // derivation input, breaking decryption for any migration path that uses the
    // stored password directly (see private_key_xss_migration column).

    // Generate RSA key pair using CryptoManager (phpseclib v3)
    $res = \TeampassClasses\CryptoManager\CryptoManager::generateRSAKeyPair(4096);

    // Encrypt the private key with user password using AES (SHA-256 for v3)
    $privatekey = \TeampassClasses\CryptoManager\CryptoManager::aesEncrypt($res['privatekey'], $userPwd, 'cbc', 'sha256');

    $result = [
        'private_key' => base64_encode($privatekey),
        'public_key' => base64_encode($res['publickey']),
        'private_key_clear' => base64_encode($res['privatekey']),
    ];

    // Generate transparent recovery data
    // Generate unique seed for this user
    $userSeed = bin2hex(openssl_random_pseudo_bytes(32));

    // Encrypt private key backup (SHA-256 for v3)
    $privatekeyBackup = encryptPrivateKeyBackup($res['privatekey'], $userSeed, $result['public_key'], $SETTINGS);

    // Generate integrity hash
    $serverSecret = getServerSecret();
    $integrityHash = generateKeyIntegrityHash($userSeed, $result['public_key'], $serverSecret);

    $result['user_seed'] = $userSeed;
    $result['private_key_backup'] = $privatekeyBackup;
    $result['key_integrity_hash'] = $integrityHash;

    return $result;
}

/**
 * Permits to decrypt the user's privatekey.
 *
 * @param string $userPwd        User password
 * @param string $userPrivateKey User private key
 *
 * @return string
 */
function decryptPrivateKey(string $userPwd, string $userPrivateKey)
{
    // NOTE: xss_clean() is intentionally NOT applied to $userPwd here.
    // See generateUserKeys() for the rationale.
    //
    // This function tries decryption in two passes to support the transition period
    // while the private_key_xss_migration is in progress:
    //   Pass 1 — raw password: correct for all users migrated (or newly created)
    //             after the xss_clean removal fix.
    //   Pass 2 — xss_clean'd password: backward-compat fallback for users whose
    //             private key was encrypted with the sanitized password (pre-fix).
    //             This pass is skipped when xss_clean() does not modify the password
    //             (i.e. no <, > or HTML-special chars present).
    //
    // The transparent login-time migration in decryptPrivateKeyWithMigration()
    // detects Pass 2 success and re-encrypts the key with the raw password,
    // making future logins use Pass 1 only.

    if (empty($userPwd) === false) {
        // AES v2 (authenticated GCM): value is "v2:<base64(meta)>:<base64(ciphertext)>".
        // v2 keys are always written with the raw password (post xss-fix) and the GCM tag
        // authenticates, so a single attempt is enough (no PKCS7 false-positive guard needed).
        if (strncmp($userPrivateKey, 'v2:', 3) === 0) {
            $parts = explode(':', $userPrivateKey, 3);
            if (count($parts) === 3) {
                try {
                    $decrypted = (string) \TeampassClasses\CryptoManager\CryptoManager::aesGcmDecrypt(
                        base64_decode($parts[2]),
                        base64_decode($parts[1]),
                        $userPwd,
                        '',
                        'pbkdf2'
                    );
                    if (strpos($decrypted, '-----BEGIN') !== false) {
                        return base64_encode($decrypted);
                    }
                } catch (Exception $e) {
                    if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                        error_log('TEAMPASS decryptPrivateKey v2 failed: ' . $e->getMessage());
                    }
                }
            }
            return '';
        }

        $keyRaw = base64_decode($userPrivateKey);

        /**
         * Decrypt $keyRaw with $pwd and return the PEM string, or '' on failure.
         * Also handles the SHA-256 false-positive PKCS7 padding (~0.4% probability).
         */
        $tryDecrypt = static function (string $pwd) use ($keyRaw): string {
            try {
                $result    = \TeampassClasses\CryptoManager\CryptoManager::aesDecryptWithVersionDetection($keyRaw, $pwd, 'cbc');
                $decrypted = (string) $result['data'];

                // PKCS7 false-positive guard: SHA-256 can silently "succeed" with
                // garbage. RSA private keys always begin with '-----BEGIN'.
                if ($result['version_used'] === 3 && strpos($decrypted, '-----BEGIN') === false) {
                    if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                        error_log('TEAMPASS decryptPrivateKey: SHA-256 produced invalid PEM (false positive PKCS7), retrying with SHA-1');
                    }
                    $decrypted = (string) \TeampassClasses\CryptoManager\CryptoManager::aesDecrypt($keyRaw, $pwd, 'cbc', 'sha1');
                }

                return (strpos($decrypted, '-----BEGIN') !== false) ? $decrypted : '';
            } catch (Exception $e) {
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log('TEAMPASS decryptPrivateKey attempt failed: ' . $e->getMessage());
                }
                return '';
            }
        };

        // Pass 1: raw password (correct for migrated / new users)
        $decrypted = $tryDecrypt($userPwd);
        if ($decrypted !== '') {
            return base64_encode($decrypted);
        }

        // Pass 2: xss_clean'd password (backward-compat for pre-fix users)
        $antiXss      = new AntiXSS();
        $cleanedPwd   = $antiXss->xss_clean($userPwd);
        if ($cleanedPwd !== $userPwd) {
            $decrypted = $tryDecrypt($cleanedPwd);
            if ($decrypted !== '') {
                return base64_encode($decrypted);
            }
        }

        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Error - decryptPrivateKey: both raw and xss_clean passes failed');
        }
    }
    return '';
}

/**
 * Permits to encrypt the user's privatekey.
 *
 * Every caller stores the result as the user's private key, so this function never returns
 * anything else: an empty password, an empty key or an encryption failure throws instead.
 *
 * @param string $userPwd        User password
 * @param string $userPrivateKey User private key (base64 encoded)
 *
 * @return string
 *
 * @throws RuntimeException When the password or the key is empty, or when the encryption fails
 */
function encryptPrivateKey(string $userPwd, string $userPrivateKey): string
{
    // NOTE: xss_clean() is intentionally NOT applied to $userPwd here.
    // See generateUserKeys() for the rationale.
    // $userPrivateKey is base64-encoded binary — xss_clean is a no-op on base64
    // chars but is removed for consistency and to avoid confusion.
    $privateKeyBinary = base64_decode($userPrivateKey);
    if ($userPwd === '' || $privateKeyBinary === '') {
        // Stored, an empty value or the ciphertext of nothing replaces the user's only copy of the key
        throw new RuntimeException('Refusing to encrypt a private key with an empty password or an empty key.');
    }

    try {
        if (aesV2WriteEnabled() === true) {
            // AES v2 (authenticated GCM, PBKDF2-SHA256 600k). users.private_key has no
            // companion column, so the metadata is encoded in the value with a "v2:" prefix.
            $v2 = CryptoManager::aesGcmEncrypt($privateKeyBinary, $userPwd, '', 'pbkdf2');
            return 'v2:' . base64_encode($v2['meta']) . ':' . base64_encode($v2['ciphertext']);
        }

        // Legacy format (AES-CBC, SHA-256) — unchanged
        $encrypted = CryptoManager::aesEncrypt(
            $privateKeyBinary,
            $userPwd,
            'cbc',
            'sha256'
        );
        return base64_encode($encrypted);
    } catch (Exception $e) {
        // The message used to be returned, and stored by the caller as the encrypted key
        throw new RuntimeException('Private key encryption failed.', 0, $e);
    }
}

/**
 * Decrypt user's private key with automatic migration from v1 to v3
 *
 * This function handles the migration of user private keys from phpseclib v1 (SHA-1)
 * to v3 (SHA-256) transparently during login.
 *
 * Uses aesDecryptWithVersionDetection() to automatically try SHA-256 (v3) first,
 * then fallback to SHA-1 (v1). More robust than relying on encryption_version in DB.
 *
 * Logic:
 * - Try decryption with version detection (SHA-256 then SHA-1)
 * - If v1 was used: Trigger migration to v3
 * - If v3 was used: No migration needed
 * - If error: Set migration_error flag
 *
 * @param string $userPwd User's password (clear text)
 * @param string $userPrivateKey Encrypted private key (base64)
 * @param int $userId User ID for migration
 * @param int $encryptionVersion Current encryption version from DB (for logging only)
 * @return array ['private_key_clear' => string, 'migration_error' => bool, 'needs_migration' => bool]
 */
function decryptPrivateKeyWithMigration(
    string $userPwd,
    string $userPrivateKey,
    int $userId,
    int $encryptionVersion
): array {
    // NOTE: xss_clean() is NOT applied to $userPwd upfront (see generateUserKeys()).
    //
    // This function implements two-pass decryption to support the transparent
    // migration of users whose private key was historically encrypted with
    // xss_clean($password) instead of the raw password:
    //
    //   Pass 1 — raw password:       correct for all migrated / new users.
    //   Pass 2 — xss_clean'd pass:   backward-compat for pre-fix users.
    //             Triggered only when xss_clean() actually modifies the password.
    //             On success, sets needs_xss_migration=true so the caller can
    //             re-encrypt the key with the raw password and set the DB flag.
    //
    // Return array includes:
    //   'needs_xss_migration' (bool) — true when Pass 2 was needed (re-encrypt required)

    // AES v2 (authenticated GCM): self-describing "v2:" prefix — already the current format,
    // so no migration is needed. The GCM tag authenticates the password (clean failure on a
    // wrong password). version_used stays 3 (the RSA sharekey layer is v3, unaffected).
    if (strncmp($userPrivateKey, 'v2:', 3) === 0) {
        $parts = explode(':', $userPrivateKey, 3);
        if (count($parts) === 3) {
            try {
                $decrypted = (string) CryptoManager::aesGcmDecrypt(
                    base64_decode($parts[2]),
                    base64_decode($parts[1]),
                    $userPwd,
                    '',
                    'pbkdf2'
                );
                if (strpos($decrypted, '-----BEGIN') !== false) {
                    return [
                        'private_key_clear'   => base64_encode($decrypted),
                        'migration_error'     => false,
                        'needs_migration'     => false,
                        'needs_xss_migration' => false,
                        'version_used'        => 3,
                    ];
                }
            } catch (Exception $e) {
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log('TEAMPASS Migration Error - User ' . $userId . ' v2 private key decryption failed: ' . $e->getMessage());
                }
            }
        }
        return [
            'private_key_clear'   => '',
            'migration_error'     => true,
            'needs_migration'     => false,
            'needs_xss_migration' => false,
        ];
    }

    $keyRaw = base64_decode($userPrivateKey);

    /**
     * Attempt to decrypt $keyRaw with $pwd (SHA-256 first, then SHA-1 fallback).
     * Returns ['decrypted' => string PEM, 'version_used' => int] or null on failure.
     *
     * @return array{decrypted: string, version_used: int}|null
     */
    $attemptDecrypt = static function (string $pwd) use ($keyRaw, $userId): ?array {
        try {
            $result      = CryptoManager::aesDecryptWithVersionDetection($keyRaw, $pwd, 'cbc');
            $decrypted   = (string) $result['data'];
            $versionUsed = (int) $result['version_used'];

            // PKCS7 false-positive guard: SHA-256 can silently "succeed" with garbage.
            // RSA private keys always begin with '-----BEGIN'.
            if ($versionUsed === 3 && strpos($decrypted, '-----BEGIN') === false) {
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log('TEAMPASS Migration Notice - User ' . $userId . ': SHA-256 produced invalid PEM (false positive PKCS7 padding), retrying with SHA-1');
                }
                $decrypted   = (string) CryptoManager::aesDecrypt($keyRaw, $pwd, 'cbc', 'sha1');
                $versionUsed = 1;
            }

            if (!empty($decrypted) && strpos($decrypted, '-----BEGIN') !== false) {
                return ['decrypted' => $decrypted, 'version_used' => $versionUsed];
            }
        } catch (Exception $e) {
            if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                error_log('TEAMPASS Migration Error - User ' . $userId . ' decryption attempt failed: ' . $e->getMessage());
            }
        }
        return null;
    };

    // ── Pass 1: raw password ──────────────────────────────────────────────────
    $passResult     = $attemptDecrypt($userPwd);
    $xssMigNeeded   = false;

    // ── Pass 2: xss_clean'd password (backward-compat fallback) ──────────────
    if ($passResult === null) {
        $antiXss    = new AntiXSS();
        $cleanedPwd = $antiXss->xss_clean($userPwd);

        if ($cleanedPwd !== $userPwd) {
            // Password was modified by xss_clean — try the sanitized form
            $passResult = $attemptDecrypt($cleanedPwd);
            if ($passResult !== null) {
                $xssMigNeeded = true;
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log('TEAMPASS Migration Notice - User ' . $userId . ': private key decrypted with xss_clean password; needs_xss_migration=true');
                }
            }
        }
    }

    if ($passResult === null) {
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Migration Error - User ' . $userId . ': private key decryption failed with both raw and xss_clean passwords');
        }
        return [
            'private_key_clear'    => '',
            'migration_error'      => true,
            'needs_migration'      => false,
            'needs_xss_migration'  => false,
        ];
    }

    $privateKeyClear = base64_encode($passResult['decrypted']);
    $versionUsed     = $passResult['version_used'];
    $needsMigration  = ($versionUsed === 1);

    if ($versionUsed !== $encryptionVersion && defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
        error_log('TEAMPASS Migration Notice - User ' . $userId . ' encryption_version mismatch: DB says ' . $encryptionVersion . ' but v' . $versionUsed . ' was used for decryption');
    }

    return [
        'private_key_clear'   => $privateKeyClear,
        'migration_error'     => false,
        'needs_migration'     => $needsMigration,
        'needs_xss_migration' => $xssMigNeeded,
        'version_used'        => $versionUsed,
    ];
}

/**
 * Migrate all user keys from v1 (SHA-1) to v3 (SHA-256)
 *
 * This function re-encrypts:
 * - private_key (with user password)
 * - private_key_backup (with derived key from seed, if exists)
 *
 * And updates encryption_version to 3 in the database.
 *
 * @param int $userId User ID
 * @param string $userPwd User's password (clear text)
 * @param string $privateKeyClear User's private key (decrypted, base64)
 * @param array $userInfo User information from database (must include user_derivation_seed if backup exists)
 * @return bool True if migration successful, false otherwise
 */
function migrateAllUserKeysToV3(
    int $userId,
    string $userPwd,
    string $privateKeyClear,
    array $userInfo
): bool {
    try {
        $updateData = [];

        // Re-encrypt private_key with SHA-256
        $encrypted = \TeampassClasses\CryptoManager\CryptoManager::aesEncrypt(
            base64_decode($privateKeyClear),
            $userPwd,
            'cbc',
            'sha256' // v3 uses SHA-256
        );
        $updateData['private_key'] = base64_encode($encrypted);

        // Re-encrypt private_key_backup if it exists
        if (!empty($userInfo['private_key_backup']) && !empty($userInfo['user_derivation_seed'])) {
            try {
                $configManager = new ConfigManager();
                $SETTINGS = $configManager->getAllSettings();

                // Re-encrypt backup with SHA-256
                $updateData['private_key_backup'] = encryptPrivateKeyBackup(
                    base64_decode($privateKeyClear),
                    $userInfo['user_derivation_seed'],
                    $userInfo['public_key'],
                    $SETTINGS
                );
            } catch (Exception $e) {
                // Log error but don't fail the whole migration
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log('TEAMPASS Migration Warning - User ' . $userId . ' private_key_backup migration failed: ' . $e->getMessage());
                }
            }
        }

        // Update encryption_version to 3
        $updateData['encryption_version'] = 3;

        // Update database
        DB::update(
            prefixTable('users'),
            $updateData,
            'id = %i',
            $userId
        );

        // Store migrated private key in dedicated table
        insertPrivateKeyWithCurrentFlag($userId, $updateData['private_key']);

        // Log successful migration
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Migration Success - User ' . $userId . ' keys migrated to v3 (SHA-256)');
        }

        return true;
    } catch (Exception $e) {
        // Log migration error
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Migration Error - User ' . $userId . ' - ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * Derives a backup encryption key from user seed and public key.
 * Uses PBKDF2 with 100k iterations for strong key derivation.
 *
 * Every input is read from the users row, so this key alone protects nothing against a
 * database dump: only call it through encryptPrivateKeyBackup() / decryptPrivateKeyBackup(),
 * which seal the backup with the instance key (GHSA-fv78-jwjv-pj25).
 *
 * @param string $userSeed User's unique derivation seed (64 hex chars)
 * @param string $publicKey User's public RSA key (base64 encoded)
 * @param array $SETTINGS Teampass settings
 *
 * @return string Derived key (32 bytes, raw binary)
 */
function deriveBackupKey(string $userSeed, string $publicKey, ?array $SETTINGS = null): string
{
    // Sanitize inputs
    $antiXss = new AntiXSS();
    $userSeed = $antiXss->xss_clean($userSeed);
    $publicKey = $antiXss->xss_clean($publicKey);

    // Use public key hash as salt for key derivation
    $salt = hash('sha256', $publicKey, true);

    // Get PBKDF2 iterations from settings (default 100000)
    $iterations = isset($SETTINGS['transparent_key_recovery_pbkdf2_iterations'])
        ? (int) $SETTINGS['transparent_key_recovery_pbkdf2_iterations']
        : 100000;

    // PBKDF2 key derivation with SHA256
    return hash_pbkdf2(
        'sha256',
        hex2bin($userSeed),
        $salt,
        $iterations,
        32, // 256 bits key length
        true // raw binary output
    );
}

/**
 * Encrypts a private key into the value stored in users.private_key_backup.
 *
 * The AES layer uses the key derived from the seed, then the result is sealed with the
 * instance key. Every writer of private_key_backup must go through this function.
 *
 * @param string     $privateKeyPem Private key (raw PEM)
 * @param string     $userSeed      User derivation seed (users.user_derivation_seed)
 * @param string     $publicKey     User public key (base64 encoded)
 * @param array|null $SETTINGS      Teampass settings
 * @param string     $hash          PBKDF2 hash of the AES layer ('sha256' for v3, 'sha1' for v1)
 *
 * @return string Sealed backup
 */
function encryptPrivateKeyBackup(
    string $privateKeyPem,
    string $userSeed,
    string $publicKey,
    ?array $SETTINGS = null,
    string $hash = 'sha256'
): string {
    $backup = base64_encode(
        \TeampassClasses\CryptoManager\CryptoManager::aesEncrypt(
            $privateKeyPem,
            deriveBackupKey($userSeed, $publicKey, $SETTINGS),
            'cbc',
            $hash
        )
    );

    return privateKeyBackupSeal($backup, getServerSecret());
}

/**
 * Decrypts users.private_key_backup back to the private key.
 *
 * Accepts a backup the upgrade has not sealed yet (see privateKeyBackupUnseal()).
 *
 * @param string     $storedBackup Value of users.private_key_backup
 * @param string     $userSeed     User derivation seed (users.user_derivation_seed)
 * @param string     $publicKey    User public key (base64 encoded)
 * @param array|null $SETTINGS     Teampass settings
 *
 * @return string Private key (raw PEM)
 *
 * @throws Exception When the backup cannot be decrypted
 */
function decryptPrivateKeyBackup(
    string $storedBackup,
    string $userSeed,
    string $publicKey,
    ?array $SETTINGS = null
): string {
    $derivedKey = deriveBackupKey($userSeed, $publicKey, $SETTINGS);
    $backupCiphertext = base64_decode(privateKeyBackupUnseal($storedBackup, getServerSecret()));

    // Use version detection since backup may be encrypted with SHA-1 (v1) or SHA-256 (v3)
    $decryptResult = \TeampassClasses\CryptoManager\CryptoManager::aesDecryptWithVersionDetection(
        $backupCiphertext,
        $derivedKey,
        'cbc'
    );
    $recoveredPem = $decryptResult['data'];

    // Guard against SHA-256 false-positive: AES-CBC with wrong key can silently produce
    // valid-UTF-8 garbage (~0.4% probability). RSA private keys always start with '-----BEGIN'.
    // If version detection returned a SHA-256 result that does not look like a PEM key,
    // explicitly retry with SHA-1 (which is how the backup was originally encrypted for
    // non-migrated legacy users).
    if (strpos($recoveredPem, '-----BEGIN') === false) {
        $recoveredPem = \TeampassClasses\CryptoManager\CryptoManager::aesDecrypt(
            $backupCiphertext,
            $derivedKey,
            'cbc',
            'sha1'
        );
        if (strpos($recoveredPem, '-----BEGIN') === false) {
            throw new Exception('Recovered data is not a valid RSA private key (both SHA-256 and SHA-1 produced non-PEM output)');
        }
    }

    return $recoveredPem;
}

/**
 * Generates key integrity hash to detect tampering.
 *
 * @param string $userSeed User derivation seed
 * @param string $publicKey User public key
 * @param string $serverSecret Server-wide secret key
 *
 * @return string HMAC hash (64 hex chars)
 */
function generateKeyIntegrityHash(string $userSeed, string $publicKey, string $serverSecret): string
{
    return hash_hmac('sha256', $userSeed . $publicKey, $serverSecret);
}

/**
 * Verifies key integrity to detect SQL injection or tampering.
 *
 * @param array $userInfo User information from database
 * @param string $serverSecret Server-wide secret key
 *
 * @return bool True if integrity is valid
 */
function verifyKeyIntegrity(array $userInfo, string $serverSecret): bool
{
    // Skip check if no integrity hash stored (legacy users)
    if (empty($userInfo['key_integrity_hash'])) {
        return true;
    }

    if (empty($userInfo['user_derivation_seed']) || empty($userInfo['public_key'])) {
        return false;
    }

    $expectedHash = generateKeyIntegrityHash(
        $userInfo['user_derivation_seed'],
        $userInfo['public_key'],
        $serverSecret
    );

    return hash_equals($expectedHash, $userInfo['key_integrity_hash']);
}

/**
 * Gets server secret for integrity checks.
 * Reads from file or generates if not exists.
 * *
 * @return string Server secret key
 */
function getServerSecret(): string
{
    $ascii_key = file_get_contents(TEAMPASS_SECRETS.'/'.SECUREFILE);
    $key = Key::loadFromAsciiSafeString($ascii_key);
    return $key->saveToAsciiSafeString();
}

/**
 * Attempts transparent recovery when password change is detected.
 *
 * @param array $userInfo User information from database
 * @param string $newPassword New password (clear)
 * @param array $SETTINGS Teampass settings
 *
 * @return array Result with private key or error
 */
function attemptTransparentRecovery(array $userInfo, string $newPassword, array $SETTINGS): array
{
    $session = SessionManager::getSession();
    try {
        // Check if user has recovery data
        if (empty($userInfo['user_derivation_seed']) || empty($userInfo['private_key_backup'])) {
            return [
                'success' => false,
                'error' => 'no_recovery_data',
                'private_key_clear' => '',
            ];
        }

        // Verify key integrity
        $serverSecret = getServerSecret();
        if (!verifyKeyIntegrity($userInfo, $serverSecret)) {
            // Critical security event - integrity check failed
            logEvents(
                $SETTINGS,
                'security_alert',
                'key_integrity_check_failed',
                (string) $userInfo['id'],
                'User: ' . $userInfo['login']
            );
            return [
                'success' => false,
                'error' => 'integrity_check_failed',
                'private_key_clear' => '',
            ];
        }

        // Decrypt private key from the backup
        $recoveredPem = decryptPrivateKeyBackup(
            (string) $userInfo['private_key_backup'],
            $userInfo['user_derivation_seed'],
            $userInfo['public_key'],
            $SETTINGS
        );

        $privateKeyClear = base64_encode($recoveredPem);

        // Re-encrypt with new password
        $newPrivateKeyEncrypted = encryptPrivateKey($newPassword, $privateKeyClear);

        // Re-encrypt backup (SHA-256 for v3); this also seals a backup the upgrade has not converted
        $newPrivateKeyBackup = encryptPrivateKeyBackup(
            $recoveredPem,
            $userInfo['user_derivation_seed'],
            $userInfo['public_key'],
            $SETTINGS
        );

        // Update database
        DB::update(
            prefixTable('users'),
            [
                'private_key' => $newPrivateKeyEncrypted,
                'private_key_backup' => $newPrivateKeyBackup,
                'last_pw_change' => time(),
                'special' => 'none',
            ],
            'id = %i',
            $userInfo['id']
        );

        // Store recovered private key in dedicated table
        insertPrivateKeyWithCurrentFlag((int) $userInfo['id'], $newPrivateKeyEncrypted);

        // Log success
        logEvents(
            $SETTINGS,
            'user_connection',
            'auto_reencryption_success',
            (string) $userInfo['id'],
            'User: ' . $userInfo['login']
        );

        // Store in session for immediate use
        $session->set('user-private_key', $privateKeyClear);
        $session->set('user-private_key_recovered', true);

        return [
            'success' => true,
            'error' => '',
            'private_key_clear' => $privateKeyClear,
        ];

    } catch (Exception $e) {
        // Log failure
        logEvents(
            $SETTINGS,
            'security_alert',
            'auto_reencryption_failed',
            (string) $userInfo['id'],
            'User: ' . $userInfo['login'] . ' - Error: ' . $e->getMessage()
        );

        return [
            'success' => false,
            'error' => 'decryption_failed: ' . $e->getMessage(),
            'private_key_clear' => '',
        ];
    }
}

/**
 * Handles external password change (LDAP/OAuth2) with automatic re-encryption.
 *
 * Returns an array with:
 * - 'success' (bool): true if the private key was transparently re-encrypted, or if the
 *   account has no private key yet (nothing to re-encrypt: the login generates the keys)
 * - 'reason' (string): '' on success, 'no_recovery_data' for legacy users without a backup
 *   seed or backup ciphertext, 'integrity_check_failed' when the stored integrity hash
 *   does not match, 'recovery_failed' when the backup does not give the key back.
 *   In every case the account stays enabled and the re-encryption modal is shown.
 *
 * @param int    $userId      User ID
 * @param string $newPassword New password (clear)
 * @param array  $userInfo    User information from database
 * @param array  $SETTINGS    Teampass settings
 *
 * @return array{success: bool, reason: string}
 */
function handleExternalPasswordChange(int $userId, string $newPassword, array $userInfo, array $SETTINGS): array
{
    // No private key yet (account written into the users table by a directory synchronization,
    // or legacy 'none' placeholder): there is nothing to re-encrypt, and decryptPrivateKey()
    // would throw a TypeError on NULL. prepareUserEncryptionKeys() generates the keys later in
    // the same login (#5451).
    if (userKeyIsMissing($userInfo['private_key'] ?? null) === true) {
        return ['success' => true, 'reason' => ''];
    }

    // Check if password was changed recently (< 20s) to avoid duplicate processing
    if (!empty($userInfo['last_pw_change'])) {
        $timeSinceChange = time() - (int) $userInfo['last_pw_change'];
        if ($timeSinceChange < 20) {
            return ['success' => true, 'reason' => ''];
        }
    }

    // Try to decrypt with new password first (maybe already synced)
    try {
        $testDecrypt = decryptPrivateKey($newPassword, $userInfo['private_key']);
        if (!empty($testDecrypt)) {
            // Password already works, just update timestamp
            DB::update(
                prefixTable('users'),
                [
                    'last_pw_change' => time(),
                    'otp_provided' => 1,
                    'special' => 'none',
                ],
                'id = %i',
                $userId
            );
            return ['success' => true, 'reason' => ''];
        }
    } catch (Exception $e) {
        // Expected - old password doesn't match, continue with recovery
    }

    // Attempt transparent recovery using the backup seed
    $result = attemptTransparentRecovery($userInfo, $newPassword, $SETTINGS);

    if ($result['success']) {
        return ['success' => true, 'reason' => ''];
    }

    // Legacy user: no backup seed/recovery data available.
    // Do NOT disable the account — the LDAP password change is legitimate and
    // was already verified by the LDAP bind. Update the pw hash to the new LDAP
    // password and flag the account so the UI shows the re-encryption modal, where
    // the user can provide their old password to decrypt the stored private key.
    if ($result['error'] === 'no_recovery_data') {
        $passwordManager = new PasswordManager();
        DB::update(
            prefixTable('users'),
            [
                'pw'             => $passwordManager->hashPassword($newPassword),
                'special'        => 'recrypt-private-key',
                'last_pw_change' => time(),
            ],
            'id = %i',
            $userId
        );

        logEvents(
            $SETTINGS,
            'user_connection',
            'ldap_password_changed_no_recovery_data',
            (string) $userId,
            'User: ' . $userInfo['login'] . ' - manual re-encryption required via modal'
        );

        return ['success' => false, 'reason' => 'no_recovery_data'];
    }

    // integrity_check_failed: the stored integrity hash does not match.
    // This can happen legitimately when the server key file was restored from backup or
    // the public key was updated separately. Treat like no_recovery_data: update the
    // password hash (LDAP bind already verified it) and display the re-encryption modal.
    if ($result['error'] === 'integrity_check_failed') {
        $passwordManager = new PasswordManager();
        DB::update(
            prefixTable('users'),
            [
                'pw'             => $passwordManager->hashPassword($newPassword),
                'special'        => 'recrypt-private-key',
                'last_pw_change' => time(),
            ],
            'id = %i',
            $userId
        );

        logEvents(
            $SETTINGS,
            'security_alert',
            'ldap_password_changed_integrity_check_failed',
            (string) $userId,
            'User: ' . $userInfo['login'] . ' - integrity check failed, manual re-encryption required via modal'
        );

        return ['success' => false, 'reason' => 'integrity_check_failed'];
    }

    // Recovery data exists but does not give the key back, typically a backup 3.1.5 created from an
    // empty key (#5494). Treat like the two cases above: the directory has just verified the password,
    // and the stored key still opens with the previous one, which the modal asks for. Disabling the
    // account locked it again at every attempt, since the password hash was never updated.
    $passwordManager = new PasswordManager();
    DB::update(
        prefixTable('users'),
        [
            'pw'             => $passwordManager->hashPassword($newPassword),
            'special'        => 'recrypt-private-key',
            'last_pw_change' => time(),
        ],
        'id = %i',
        $userId
    );

    logEvents(
        $SETTINGS,
        'security_alert',
        'auto_reencryption_critical_failure',
        (string) $userId,
        'User: ' . $userInfo['login'] . ' - key recovery failure, manual re-encryption required via modal'
    );

    return ['success' => false, 'reason' => 'recovery_failed'];
}

/**
 * Whether new item/field/file data must be written in the AES v2 (authenticated
 * GCM) format. Gated by the admin setting `aes_v2_write_enabled` (default 0).
 *
 * When OFF, doDataEncryption() keeps emitting the legacy CBC format (meta='')
 * so behaviour is unchanged. Turning it ON is the rollback switch for Phase 2.
 *
 * @return bool
 */
function aesV2WriteEnabled(): bool
{
    if (class_exists('TeampassClasses\ConfigManager\ConfigManager') === true) {
        $configManager = new ConfigManager();
        return (int) ($configManager->getSetting('aes_v2_write_enabled') ?? 0) === 1;
    }
    return false;
}

/**
 * Returns the AES v2 migration progress for the three encrypted stores.
 *
 * For each store it counts how many encrypted values still use the legacy CBC
 * format (companion meta column empty / no "v2:" prefix) versus the v2 GCM
 * format, plus a completion percentage. Used by the admin Security tab to track
 * the lazy migration triggered by the aes_v2_write_enabled flag.
 *
 * @return array<string, array{legacy:int, v2:int, total:int, percent:int, applicable:bool, complete:bool}>
 */
function getAesV2MigrationStatus(): array
{
    // Only non-empty encrypted values are part of the migration denominator.
    $itemsV2 = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('items') . "
        WHERE pw != '' AND pw_iv IS NOT NULL AND pw_iv != ''"
    );
    $itemsLegacy = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('items') . "
        WHERE pw != '' AND (pw_iv IS NULL OR pw_iv = '')"
    );

    // Custom fields: only encrypted values are concerned (encryption_type set).
    $fieldsV2 = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('categories_items') . "
        WHERE encryption_type = %s AND data != ''
        AND data_iv IS NOT NULL AND data_iv != ''",
        TP_ENCRYPTION_NAME
    );
    $fieldsLegacy = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('categories_items') . "
        WHERE encryption_type = %s AND data != ''
        AND (data_iv IS NULL OR data_iv = '')",
        TP_ENCRYPTION_NAME
    );

    // Private keys: v2 carries the "v2:" prefix. Skip all TeamPass internal
    // accounts, including the TP recovery account which owns a real private key,
    // and placeholder keys ('none', '') that never undergo password re-encryption.
    $serviceAccountIds = teampassGetSystemAccountIds();
    $serviceAccountFilter = empty($serviceAccountIds) === true ? '' : ' AND id NOT IN %ls';

    $keysV2 = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . "
        WHERE private_key LIKE 'v2:%'" . $serviceAccountFilter,
        ...($serviceAccountFilter === '' ? array() : array($serviceAccountIds))
    );
    $keysLegacy = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users') . "
        WHERE private_key NOT LIKE 'v2:%'
        AND private_key != '' AND private_key != 'none'
        " . $serviceAccountFilter,
        ...($serviceAccountFilter === '' ? array() : array($serviceAccountIds))
    );

    $build = static function (int $legacy, int $v2): array {
        $total = $legacy + $v2;
        return [
            'legacy'  => $legacy,
            'v2'      => $v2,
            'total'   => $total,
            'percent' => $total === 0 ? 0 : (int) round($v2 / $total * 100),
            'applicable' => $total > 0,
            'complete' => $total > 0 && $legacy === 0,
        ];
    };

    return [
        'items'        => $build($itemsLegacy, $itemsV2),
        'fields'       => $build($fieldsLegacy, $fieldsV2),
        'private_keys' => $build($keysLegacy, $keysV2),
    ];
}

/**
 * Encrypts a string using AES.
 *
 * Emits the AES v2 (authenticated GCM, random IV + salt) format when
 * aesV2WriteEnabled() is true, otherwise the legacy CBC format. The returned
 * 'meta' MUST be stored in the companion column (pw_iv / data_iv): it is empty
 * for legacy data and carries the v2 nonce/salt otherwise.
 *
 * @param string      $data              String to encrypt
 * @param string|null $key               Reuse an existing object key (base64) instead of generating one
 * @param bool        $forceLegacyFormat Force the legacy CBC format even when v2 writes are enabled.
 *                                       Use only for storage targets that have no companion meta column
 *                                       (e.g. items_change.pw) and never go through doDataDecryption($meta).
 *
 * @return array{encrypted: string, objectKey: string, meta: string}
 */
function doDataEncryption(string $data, ?string $key = null, bool $forceLegacyFormat = false): array
{
    // Passwords are secrets: do NOT sanitize before encryption or HTML-sensitive chars get corrupted.
    // XSS protection applies at output (HTML rendering), never at the encryption boundary.
    $antiXss = new AntiXSS();

    // Generate an object key
    $objectKey = is_null($key) === true ? uniqidReal(KEY_LENGTH) : $antiXss->xss_clean($key);

    if ($forceLegacyFormat === false && aesV2WriteEnabled() === true) {
        // AES v2: authenticated GCM with random nonce + salt; meta carries nonce/salt.
        // Key material is the raw objectKey string (same value the legacy path feeds to aesEncrypt).
        $v2 = \TeampassClasses\CryptoManager\CryptoManager::aesGcmEncrypt($data, $objectKey);

        return [
            'encrypted' => base64_encode($v2['ciphertext']),
            'objectKey' => base64_encode($objectKey),
            'meta' => base64_encode($v2['meta']),
        ];
    }

    // Legacy format (AES-CBC) — unchanged
    $encrypted = \TeampassClasses\CryptoManager\CryptoManager::aesEncrypt($data, $objectKey, 'cbc');

    return [
        'encrypted' => base64_encode($encrypted),
        'objectKey' => base64_encode($objectKey),
        'meta' => '',
    ];
}

/**
 * Decrypts a string using AES.
 *
 * Dispatches on $meta (the pw_iv / data_iv column value):
 *   - $meta === '' → legacy format (AES-CBC, fixed IV/salt) — behaviour unchanged.
 *   - $meta !== '' → AES v2 (authenticated GCM); nonce + salt are carried in $meta.
 *
 * @param string $data Encrypted data (base64)
 * @param string $key  Object key to decrypt with (base64)
 * @param string $meta Base64 v2 metadata (pw_iv / data_iv); empty for legacy data
 *
 * @return string Empty string on decryption failure
 */
function doDataDecryption(string $data, string $key, string $meta = ''): string
{
    return doDataDecryptionWithStatus($data, $key, $meta)['string'];
}

/**
 * Decrypts a string using AES and reports whether the operation actually succeeded.
 *
 * doDataDecryption() returns an empty string in two very different situations: the
 * decryption failed, and the stored value legitimately decrypts to an empty string.
 * A caller that acts on that difference must use this variant instead (#5342):
 * the item card otherwise flags a perfectly readable field as undecryptable, and
 * update_item otherwise refuses to let the user clear it.
 *
 * @param string $data Encrypted data (base64)
 * @param string $key  Object key to decrypt with (base64)
 * @param string $meta Base64 v2 metadata (pw_iv / data_iv); empty for legacy data
 *
 * @return array{string: string, success: bool} 'string' is base64 encoded, as doDataDecryption()
 */
function doDataDecryptionWithStatus(string $data, string $key, string $meta = ''): array
{
    // Sanitize
    $antiXss = new AntiXSS();
    $data = $antiXss->xss_clean($data);
    $key = $antiXss->xss_clean($key);
    // $meta is base64 of binary (version|nonce|salt) — not user-facing text, left untouched.

    // Guard: empty key means upstream decryption failed - return empty rather than attempt decrypt
    if (empty($key)) {
        return ['string' => '', 'success' => false];
    }

    try {
        if ($meta === '') {
            // Legacy format (AES-CBC) — unchanged
            $decrypted = \TeampassClasses\CryptoManager\CryptoManager::aesDecrypt(
                base64_decode($data),
                base64_decode($key)
            );
        } else {
            // AES v2 (authenticated GCM) — nonce/salt carried in $meta (pw_iv/data_iv)
            $decrypted = \TeampassClasses\CryptoManager\CryptoManager::aesGcmDecrypt(
                base64_decode($data),
                base64_decode($meta),
                base64_decode($key)
            );
        }

        return ['string' => base64_encode((string) $decrypted), 'success' => true];
    } catch (Exception $e) {
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS doDataDecryption failed: ' . $e->getMessage());
        }
        return ['string' => '', 'success' => false];
    }
}

/**
 * Lazily upgrade a legacy (AES-CBC) encrypted value to the AES v2 (authenticated
 * GCM) format on read, reusing the existing object key so the RSA sharekey layer
 * stays untouched. Mirrors the phpseclib v1→v3 lazy migration pattern.
 *
 * No-op (returns false) unless ALL of these hold:
 *   - aesV2WriteEnabled() is true (the admin rollback switch),
 *   - the value is still legacy ($currentMeta === ''),
 *   - we have a row id, a ciphertext and an object key in hand.
 *
 * The object key is reused verbatim (same key material doDataDecryption() feeds
 * back on the next read), so every existing sharekey keeps decrypting the value
 * and no sharekey/RSA work is needed. Failures never bubble up to the read path:
 * the row is left in the legacy format and retried on the next access.
 *
 * @param string $table        Logical table name ('items' / 'categories_items')
 * @param string $dataColumn   Ciphertext column ('pw' / 'data')
 * @param string $metaColumn   Companion meta column ('pw_iv' / 'data_iv')
 * @param int    $rowId        Row id to update
 * @param string $encryptedB64 Current ciphertext (base64) read from $dataColumn
 * @param string $currentMeta  Current meta read from $metaColumn ('' = legacy)
 * @param string $objectKeyB64 Object key (base64) already decrypted from the sharekey
 *
 * @return bool True when the row was upgraded to v2, false otherwise
 */
function doDataReEncryption(
    string $table,
    string $dataColumn,
    string $metaColumn,
    int $rowId,
    string $encryptedB64,
    string $currentMeta,
    string $objectKeyB64
): bool {
    // Only migrate legacy values, and only while v2 writes are enabled.
    if ($currentMeta !== '' || $rowId <= 0 || $encryptedB64 === '' || $objectKeyB64 === ''
        || aesV2WriteEnabled() !== true
    ) {
        return false;
    }

    // The raw object key is the exact key material both the legacy decrypt and the
    // v2 re-encrypt must use (no xss_clean, to guarantee a byte-exact round-trip).
    $rawObjectKey = base64_decode($objectKeyB64, true);
    if ($rawObjectKey === false || $rawObjectKey === '') {
        return false;
    }

    try {
        // Recover the exact original bytes (doDataDecryption returns base64 of the
        // raw plaintext); re-encrypt those same bytes with the same object key.
        $plaintextB64 = doDataDecryption($encryptedB64, $objectKeyB64, '');
        if ($plaintextB64 === '') {
            return false;
        }
        $plaintext = base64_decode($plaintextB64, true);
        if ($plaintext === false) {
            return false;
        }

        $v2 = \TeampassClasses\CryptoManager\CryptoManager::aesGcmEncrypt($plaintext, $rawObjectKey);

        DB::update(
            prefixTable($table),
            [
                $dataColumn => base64_encode($v2['ciphertext']),
                $metaColumn => base64_encode($v2['meta']),
            ],
            'id = %i',
            $rowId
        );

        return true;
    } catch (Exception $e) {
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS doDataReEncryption failed: ' . $e->getMessage());
        }
        return false;
    }
}

/**
 * Normalize legacy passwords that were historically entity-encoded before
 * encryption. We only decode when the decoded length matches the stored
 * pw_len, which avoids altering legitimate new passwords such as "&lt;".
 */
function teampassNormalizeLegacyPassword(string $password, ?int $storedLength = null): string
{
    if ($password === '' || $storedLength === null || $storedLength < 0 || strpos($password, '&') === false) {
        return $password;
    }

    $decodedPassword = html_entity_decode($password, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($decodedPassword === $password || strlen($password) === $storedLength) {
        return $password;
    }

    return strlen($decodedPassword) === $storedLength ? $decodedPassword : $password;
}

/**
 * Decode an HTML-encoded JSON payload conservatively.
 *
 * We first try the raw payload, then one HTML entity decode, then a second
 * decode only if JSON is still invalid. This preserves literal values such as
 * "&lt;" inside JSON strings while still supporting request payloads that were
 * HTML-escaped before reaching PHP.
 */
function teampassDecodeJsonPayload(string $data): string
{
    if ($data === '') {
        return '';
    }

    $candidates = [$data];

    $decodedOnce = html_entity_decode($data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($decodedOnce !== $data) {
        $candidates[] = $decodedOnce;

        $decodedTwice = html_entity_decode($decodedOnce, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decodedTwice !== $decodedOnce) {
            $candidates[] = $decodedTwice;
        }
    }

    foreach ($candidates as $candidate) {
        json_decode($candidate, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $candidate;
        }
    }

    return end($candidates) ?: $data;
}

/**
 * Decode a secret transported as base64 when the caller explicitly marks it
 * as such.
 *
 * This keeps passwords stable even when client/server exchange encryption is
 * disabled and the surrounding request payload passes through legacy request
 * sanitization layers.
 */
function teampassDecodeTransportSecret(string $value, bool $isBase64Encoded = false): string
{
    if ($value === '' || $isBase64Encoded !== true) {
        return $value;
    }

    $decodedValue = base64_decode($value, true);

    return $decodedValue === false ? $value : $decodedValue;
}

/**
 * Decrypt an item password and normalize legacy entity-encoded values when
 * pw_len proves that the decoded form is the original one.
 *
 * @param string   $encryptedPassword Encrypted password (base64)
 * @param string   $objectKey         Object key (base64)
 * @param int|null $storedLength      Stored pw_len for legacy entity normalization
 * @param string   $meta              Base64 v2 metadata (items.pw_iv); empty for legacy data
 */
function teampassDecryptPasswordValue(string $encryptedPassword, string $objectKey, ?int $storedLength = null, string $meta = ''): string
{
    $decryptedB64 = doDataDecryption($encryptedPassword, $objectKey, $meta);
    if ($decryptedB64 === '') {
        return '';
    }

    $password = base64_decode($decryptedB64, true);
    if ($password === false) {
        return '';
    }

    return teampassNormalizeLegacyPassword($password, $storedLength);
}

/**
 * Encrypts using RSA a string using a public key.
 *
 * @param string $key       Key to be encrypted
 * @param string $publicKey User public key
 *
 * @return string
 */
function encryptUserObjectKey(string $key, string $publicKey): string
{
    // Empty password
    if (empty($key)) return '';

    // Sanitize
    $antiXss = new AntiXSS();
    $publicKey = $antiXss->xss_clean($publicKey);

    // Encrypt using CryptoManager (phpseclib v3)
    try {
        $encrypted = \TeampassClasses\CryptoManager\CryptoManager::rsaEncrypt(
            base64_decode($key),
            $publicKey
        );
        if (empty($encrypted)) {  // Check if key is empty or null
            throw new RuntimeException("Error while encrypting key.");
        }
        // Return
        return base64_encode($encrypted);
    } catch (Exception $e) {
        throw new RuntimeException("Error while encrypting key: " . $e->getMessage());
    }
}

/**
 * Decrypts using RSA an encrypted string using a private key.
 *
 * @param string $key        Encrypted key
 * @param string $privateKey User private key
 *
 * @return string
 */
function decryptUserObjectKey(string $key, string $privateKey): string
{
    // Sanitize
    $antiXss = new AntiXSS();
    $privateKey = $antiXss->xss_clean($privateKey);

    // Decrypt using CryptoManager with backward compatibility (phpseclib v3)
    try {
        $decodedKey = base64_decode($key, true);
        if ($decodedKey === false) {
            throw new InvalidArgumentException("Error while decoding key.");
        }

        // Use CryptoManager with automatic v1 fallback (SHA-1)
        $decrypted = \TeampassClasses\CryptoManager\CryptoManager::rsaDecrypt(
            $decodedKey,
            $privateKey,
            true  // Enable legacy v1 compatibility
        );

        if (!empty($decrypted)) {
            return base64_encode($decrypted);
        } else {
            return '';
        }
    } catch (Exception $e) {
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Error - decrypt - '.$e->getMessage());
        }
        // Return empty string (not an error string) so callers can safely detect failure
        // via empty() check without accidentally using the string as an encryption key
        return '';
    }
}

/**
 * Decrypt user object key with automatic v1→v3 migration
 *
 * This function decrypts a sharekey and automatically re-encrypts it with phpseclib v3
 * if it was encrypted with v1 (detected during decryption).
 *
 * @param string $encryptedKey Base64 encoded encrypted sharekey
 * @param string $privateKey User's private key (PEM format)
 * @param string $publicKey User's public key (PEM format) - required for migration
 * @param int $sharekeyId Increment ID from sharekeys_* table - required for migration
 * @param string $sharekeyTable Table name (e.g., 'sharekeys_items') - required for migration
 * @return string Base64 encoded decrypted sharekey
 * @throws Exception
 */
function decryptUserObjectKeyWithMigration(
    string $encryptedKey,
    string $privateKey,
    string $publicKey,
    int $sharekeyId,
    string $sharekeyTable
): string {
    // Sanitize
    $antiXss = new AntiXSS();
    $privateKey = $antiXss->xss_clean($privateKey);

    try {
        $decodedKey = base64_decode($encryptedKey, true);
        if ($decodedKey === false) {
            throw new InvalidArgumentException("Error while decoding key.");
        }

        // Decrypt with version detection
        $result = \TeampassClasses\CryptoManager\CryptoManager::rsaDecryptWithVersionDetection(
            $decodedKey,
            $privateKey
        );

        $decryptedKey = $result['data'];
        $versionUsed = $result['version_used'];

        // Automatic migration: if v1 was used, re-encrypt with v3
        if ($versionUsed === 1) {
            try {
                migrateSharekeyToV3(
                    $sharekeyId,
                    $sharekeyTable,
                    $decryptedKey,
                    $publicKey
                );
            } catch (Exception $migrationError) {
                // Log migration error but don't fail the decryption
                if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                    error_log("TEAMPASS Migration Error - {$sharekeyTable}:{$sharekeyId} - " . $migrationError->getMessage());
                }
            }
        }

        if (!empty($decryptedKey)) {
            return base64_encode($decryptedKey);
        } else {
            return '';
        }
    } catch (Exception $e) {
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Error - decryptWithMigration - ' . $e->getMessage());
        }
        // Return empty string (not an error string) so callers can safely detect failure
        // via empty() check without accidentally using the string as an encryption key
        return '';
    }
}

/**
 * Migrate a sharekey from phpseclib v1 to v3 encryption
 *
 * Re-encrypts the sharekey with phpseclib v3 (SHA-256) and updates the database
 *
 * @param int $sharekeyId Increment ID from sharekeys_* table
 * @param string $sharekeyTable Table name (e.g., 'sharekeys_items')
 * @param string $decryptedKey Decrypted sharekey (raw binary)
 * @param string $publicKey User's public key (PEM format)
 * @return void
 * @throws Exception
 */
function migrateSharekeyToV3(
    int $sharekeyId,
    string $sharekeyTable,
    string $decryptedKey,
    string $publicKey
): void {
    // Re-encrypt with v3 (uses SHA-256 by default)
    $reencryptedKey = \TeampassClasses\CryptoManager\CryptoManager::rsaEncrypt(
        $decryptedKey,
        $publicKey
    );

    // Update database with new v3 encrypted key
    DB::update(
        prefixTable($sharekeyTable),
        [
            'share_key' => base64_encode($reencryptedKey),
            'encryption_version' => 3,
        ],
        'increment_id = %i',
        $sharekeyId
    );
}

/**
 * Update migration statistics for a sharekeys table
 *
 * DISABLED: This function has been disabled to improve performance.
 * It was causing slowdowns by executing COUNT queries on large tables
 * for each item access. Statistics can be calculated manually if needed
 * using: SELECT encryption_version, COUNT(*) FROM sharekeys_* GROUP BY encryption_version
 *
 * @param string $sharekeyTable Table name (e.g., 'sharekeys_items')
 * @return void
 */
/*
function updateMigrationStatistics(string $sharekeyTable): void
{
    try {
        // Calculate current statistics
        $stats = DB::queryFirstRow(
            'SELECT
                COUNT(*) as total,
                SUM(CASE WHEN encryption_version = 1 THEN 1 ELSE 0 END) as v1,
                SUM(CASE WHEN encryption_version = 3 THEN 1 ELSE 0 END) as v3
             FROM ' . prefixTable($sharekeyTable)
        );

        // Update statistics table
        DB::query(
            'INSERT INTO ' . prefixTable('encryption_migration_stats') . '
             (table_name, total_records, v1_records, v3_records)
             VALUES (%s, %i, %i, %i)
             ON DUPLICATE KEY UPDATE
                total_records = %i,
                v1_records = %i,
                v3_records = %i',
            $sharekeyTable,
            $stats['total'],
            $stats['v1'],
            $stats['v3'],
            $stats['total'],
            $stats['v1'],
            $stats['v3']
        );
    } catch (Exception $e) {
        // Statistics update failed, but don't throw - this is not critical
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Statistics Error - ' . $e->getMessage());
        }
    }
}
*/

/**
 * Encrypts a file.
 *
 * @param string $fileInName File name
 * @param string $fileInPath Path to file
 *
 * @return array{fileHash: string, objectKey: string}
 */
function encryptFile(string $fileInName, string $fileInPath): array
{
    $reference = bin2hex(random_bytes(16));
    $source = $fileInPath . '/' . $fileInName;
    $destination = $fileInPath . '/' . TP_FILE_PREFIX . $reference;
    $partial = $destination . '.part';

    $objectKey = itemAttachmentEncryptPart($source, $partial);
    if (!@rename($partial, $destination)) {
        @unlink($partial);
        throw new RuntimeException('Cannot publish encrypted attachment');
    }

    if (!@unlink($source)) {
        @unlink($destination);
        throw new RuntimeException('Cannot remove attachment plaintext');
    }

    return [
        'fileHash' => base64_encode($reference),
        'objectKey' => $objectKey,
    ];
}

/**
 * Decrypt a file.
 *
 * @param string $fileName File name
 * @param string $filePath Path to file
 * @param string $key      Key to use
 * @param int    $fileSize Size of the original file (files.size), 0 when unknown. Tells which release
 *                         encrypted the file when its content alone cannot.
 *
 * @return string|array Content (base64), empty when it cannot be decrypted, or an error when the file is missing
 */
function decryptFile(string $fileName, string $filePath, string $key, int $fileSize = 0): string|array
{
    $antiXSS = new AntiXSS();

    // Get file name
    $safeFileName = $antiXSS->xss_clean(base64_decode($fileName));

    // Get file content
    $safeFilePath = realpath($filePath . '/' . TP_FILE_PREFIX . $safeFileName);
    if ($safeFilePath !== false && file_exists($safeFilePath)) {
        $ciphertext = file_get_contents(filter_var($safeFilePath, FILTER_SANITIZE_URL));
    } else {
        // Handle the error: file doesn't exist or path is invalid
        return [
            'error' => true,
            'message' => 'This file has not been found.',
        ];
    }

    if (WIP) error_log('DEBUG: File image url -> '.filter_var($safeFilePath, FILTER_SANITIZE_URL));

    // Decrypt file content and return.
    // Attachments uploaded before the phpseclib v1 -> v3 migration use another key derivation
    // for the same object key: CryptoManager finds which one applies.
    try {
        return base64_encode(
            \TeampassClasses\CryptoManager\CryptoManager::decryptAttachment(
                (string) $ciphertext,
                base64_decode($key),
                $fileSize > 0 ? $fileSize : null
            )
        );
    } catch (Exception $e) {
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS decryptFile failed: ' . $e->getMessage());
        }
        return '';
    }
}

/**
 * Generate a simple password
 *
 * @param int $length Length of string
 * @param bool $symbolsincluded Allow symbols
 *
 * @return string
 */
function generateQuickPassword(int $length = 16, bool $symbolsincluded = true): string
{
    // Generate new user password
    $small_letters = range('a', 'z');
    $big_letters = range('A', 'Z');
    $digits = range(0, 9);
    $symbols = $symbolsincluded === true ?
        ['#', '_', '-', '@', '$', '+', '!'] : [];
    $res = array_merge($small_letters, $big_letters, $digits, $symbols);
    $count = count($res);
    // first variant

    $random_string = '';
    for ($i = 0; $i < $length; ++$i) {
        $random_string .= $res[random_int(0, $count - 1)];
    }

    return $random_string;
}

/**
 * Permit to store the sharekey of an object for users.
 *
 * When $post_folder_is_personal === 1, the object is personal: the sharekey is created only for
 * the owner and for TP_USER_ID (server-side recovery). Otherwise, it is created for every eligible
 * user (all active users with a public key, except the OTV/SSH/API system accounts).
 *
 * @param string $object_name             Type for table selection
 * @param int    $post_folder_is_personal 1 = personal object (owner + TP_USER_ID only), 0 = public
 * @param int    $post_object_id          Object
 * @param string $objectKey               Object key
 * @param bool   $onlyForUser             DEPRECATED — ignored. Callers pass true on public paths too,
 *                                        so it is unreliable; $post_folder_is_personal is the signal.
 * @param bool   $deleteAll               If is TRUE, then stale/foreign entries are deleted
 * @param array  $objectKeyArray          Array of objects
 * @param int    $all_users_except_id     All users except this one
 * @param int    $apiUserId               API User ID
 * @param int    $callerOnlyUserId        FUNC-1 — when >= 0 (and the object is public), the sharekey
 *                                        is created ONLY for this user (the editor) and nothing is
 *                                        deleted. The full fan-out to all other users and the stale-key
 *                                        cleanup (deleteAll) are deferred to the background task. Lets
 *                                        the editor read his change immediately without N×RSA in the
 *                                        HTTP thread. Ignored for personal objects.
 *
 * @return void
 */
function storeUsersShareKey(
    string $object_name,
    int $post_folder_is_personal,
    int $post_object_id,
    string $objectKey,
    bool $onlyForUser = false,
    bool $deleteAll = true,
    array $objectKeyArray = [],
    int $all_users_except_id = -1,
    int $apiUserId = -1,
    int $callerOnlyUserId = -1
): void {

    $session = SessionManager::getSession();
    loadClasses('DB');

    // Get the user ID
    $userId = ($apiUserId === -1) ? (int) $session->get('user-id') : $apiUserId;

    // SEC-8 — Personal object: distribute the sharekey ONLY to the owner and to TP_USER_ID
    // (server-side recovery key). $onlyForUser is intentionally NOT used as the decision signal:
    // callers historically pass it as true on public paths too, so it is unreliable. The personal
    // folder flag is the authoritative signal. See encryption-improvement-roadmap.md §5.1.
    if ($post_folder_is_personal === 1) {
        $personalRecipients = [$userId, (int) TP_USER_ID];
        $recipients = DB::query(
            'SELECT id, public_key
            FROM ' . prefixTable('users') . '
            WHERE id IN %li
            AND public_key != ""',
            $personalRecipients
        );

        // FUNC-3 — isolate each recipient: a single invalid public key must not
        // abort the whole batch. On failure we log and skip that recipient only.
        $rows = [];
        foreach ($recipients as $recipient) {
            $recipientId = (int) $recipient['id'];
            if (count($objectKeyArray) === 0) {
                try {
                    $rows[] = [
                        'object_id'          => $post_object_id,
                        'user_id'            => $recipientId,
                        'share_key'          => encryptUserObjectKey($objectKey, $recipient['public_key']),
                        'encryption_version' => 3,
                    ];
                } catch (Throwable $e) {
                    error_log('TEAMPASS Error - storeUsersShareKey: RSA encrypt failed for user ' . $recipientId . ' on ' . $object_name . ' (object ' . $post_object_id . '): ' . $e->getMessage());
                }
            } else {
                foreach ($objectKeyArray as $object) {
                    try {
                        $rows[] = [
                            'object_id'          => (int) $object['objectId'],
                            'user_id'            => $recipientId,
                            'share_key'          => encryptUserObjectKey($object['objectKey'], $recipient['public_key']),
                            'encryption_version' => 3,
                        ];
                    } catch (Throwable $e) {
                        error_log('TEAMPASS Error - storeUsersShareKey: RSA encrypt failed for user ' . $recipientId . ' on ' . $object_name . ' (object ' . (int) $object['objectId'] . '): ' . $e->getMessage());
                    }
                }
            }
        }
        batchUpsertSharekeys(prefixTable($object_name), $rows);

        // Remove any foreign sharekey left on this personal object (legacy over-distribution).
        if ($deleteAll === true && count($objectKeyArray) === 0) {
            DB::delete(
                prefixTable($object_name),
                'object_id = %i AND user_id NOT IN %li',
                $post_object_id,
                [$userId, (int) TP_USER_ID, (int) API_USER_ID, (int) OTV_USER_ID, (int) SSH_USER_ID]
            );
        }
        return;
    }

    // FUNC-1 — caller-only synchronous distribution (public objects).
    // create_item / update_item use this so the editing user can read his change
    // immediately (1×RSA) while the full fan-out to all other users — and the
    // deleteAll stale-key cleanup — is deferred to the background task. This branch
    // is purely additive: it never deletes an existing sharekey (the background
    // fan-out owns deletion). Reached only for public objects (personal returns above).
    if ($callerOnlyUserId !== -1) {
        $caller = DB::queryFirstRow(
            'SELECT id, public_key
            FROM ' . prefixTable('users') . '
            WHERE id = %i
            AND public_key != ""',
            $callerOnlyUserId
        );
        if (empty($caller) === false) {
            $rows = [];
            if (count($objectKeyArray) === 0) {
                try {
                    $rows[] = [
                        'object_id'          => $post_object_id,
                        'user_id'            => (int) $caller['id'],
                        'share_key'          => encryptUserObjectKey($objectKey, $caller['public_key']),
                        'encryption_version' => 3,
                    ];
                } catch (Throwable $e) {
                    error_log('TEAMPASS Error - storeUsersShareKey: RSA encrypt failed for caller ' . (int) $caller['id'] . ' on ' . $object_name . ' (object ' . $post_object_id . '): ' . $e->getMessage());
                }
            } else {
                foreach ($objectKeyArray as $object) {
                    try {
                        $rows[] = [
                            'object_id'          => (int) $object['objectId'],
                            'user_id'            => (int) $caller['id'],
                            'share_key'          => encryptUserObjectKey($object['objectKey'], $caller['public_key']),
                            'encryption_version' => 3,
                        ];
                    } catch (Throwable $e) {
                        error_log('TEAMPASS Error - storeUsersShareKey: RSA encrypt failed for caller ' . (int) $caller['id'] . ' on ' . $object_name . ' (object ' . (int) $object['objectId'] . '): ' . $e->getMessage());
                    }
                }
            }
            batchUpsertSharekeys(prefixTable($object_name), $rows);
        }
        return;
    }

    // Create sharekey for each user
    $user_ids = [OTV_USER_ID, SSH_USER_ID, API_USER_ID];
    if ($all_users_except_id !== -1) {
        array_push($user_ids, (int) $all_users_except_id);
    }
    $users = DB::query(
        'SELECT id, public_key
        FROM ' . prefixTable('users') . '
        WHERE id NOT IN %li
        AND public_key != ""',
        $user_ids
    );

    // Collect all (objectId, userId, encryptedKey) rows first, then batch-insert.
    // FUNC-3 — each user is isolated: a failing RSA encryption (invalid public key)
    // is logged and skipped instead of aborting the whole batch. A user is added to
    // $processedUserIds only when at least one of his sharekeys was produced, so the
    // deleteAll pass below never wipes a key it could not regenerate.
    $rows = [];
    $processedUserIds = [];
    foreach ($users as $user) {
        $loopUserId = (int) $user['id'];
        $userProcessed = false;
        if (count($objectKeyArray) === 0) {
            if (WIP === true) {
                error_log('TEAMPASS Debug - storeUsersShareKey case1 - ' . $object_name . ' - ' . $post_object_id . ' - ' . $user['id']);
            }
            try {
                $rows[] = [
                    'object_id'          => $post_object_id,
                    'user_id'            => $loopUserId,
                    'share_key'          => encryptUserObjectKey($objectKey, $user['public_key']),
                    'encryption_version' => 3,
                ];
                $userProcessed = true;
            } catch (Throwable $e) {
                error_log('TEAMPASS Error - storeUsersShareKey: RSA encrypt failed for user ' . $loopUserId . ' on ' . $object_name . ' (object ' . $post_object_id . '): ' . $e->getMessage());
            }
        } else {
            foreach ($objectKeyArray as $object) {
                if (WIP === true) {
                    error_log('TEAMPASS Debug - storeUsersShareKey case2 - ' . $object_name . ' - ' . $object['objectId'] . ' - ' . $user['id']);
                }
                try {
                    $rows[] = [
                        'object_id'          => (int) $object['objectId'],
                        'user_id'            => $loopUserId,
                        'share_key'          => encryptUserObjectKey($object['objectKey'], $user['public_key']),
                        'encryption_version' => 3,
                    ];
                    $userProcessed = true;
                } catch (Throwable $e) {
                    error_log('TEAMPASS Error - storeUsersShareKey: RSA encrypt failed for user ' . $loopUserId . ' on ' . $object_name . ' (object ' . (int) $object['objectId'] . '): ' . $e->getMessage());
                }
            }
        }
        if ($userProcessed === true) {
            $processedUserIds[] = $loopUserId;
        }
    }

    // Single batched upsert instead of N individual queries
    batchUpsertSharekeys(prefixTable($object_name), $rows);

    // Remove stale sharekeys for users who no longer qualify
    // This replaces the previous DELETE-all-then-INSERT pattern which
    // created a race condition window where all sharekeys were absent.
    if ($deleteAll === true) {
        if (!empty($processedUserIds)) {
            DB::delete(
                prefixTable($object_name),
                'object_id = %i AND user_id NOT IN %li',
                $post_object_id,
                $processedUserIds
            );
        } elseif (empty($users)) {
            // No eligible users at all: remove all sharekeys for this object
            DB::delete(
                prefixTable($object_name),
                'object_id = %i',
                $post_object_id
            );
        } else {
            // FUNC-3 — eligible users existed but every RSA encryption failed.
            // Do NOT wipe the existing sharekeys: that would orphan the object
            // (invariant I4 — no encrypted object without a live key). Keep them
            // for retry/repair and surface the anomaly in the log.
            error_log('TEAMPASS Error - storeUsersShareKey: all RSA encryptions failed for object ' . $post_object_id . ' on ' . $object_name . '; skipping deleteAll to avoid orphaning the object.');
        }
    }
}

/**
 * Resolve a folder identity together with a personal-tree aware `personal_folder` flag.
 *
 * Mirrors ItemModel::getFolderSettings(): a folder counts as personal when its own
 * `personal_folder` column is set OR when it sits inside a personal root. The second case
 * rescues legacy personal subfolders whose own flag was never written, and prevents callers
 * and callees from disagreeing on what a "personal" folder is.
 *
 * @param int $folderId Folder to resolve
 *
 * @return array{id: int, title: string, personal_folder: int}|null Null when the folder does not exist
 */
function getFolderIdentityWithPersonalFlag(int $folderId): ?array
{
    loadClasses('DB');

    $folder = DB::queryFirstRow(
        'SELECT folder.id, folder.title,
            CASE WHEN COUNT(personal_root.id) > 0 THEN 1 ELSE folder.personal_folder END AS personal_folder
        FROM ' . prefixTable('nested_tree') . ' AS folder
        LEFT JOIN ' . prefixTable('nested_tree') . ' AS personal_root
            ON personal_root.personal_folder = 1
            AND folder.nleft >= personal_root.nleft
            AND folder.nright <= personal_root.nright
        WHERE folder.id = %i
        GROUP BY folder.id, folder.title, folder.personal_folder',
        $folderId
    );

    if (is_array($folder) === false) {
        return null;
    }

    return [
        'id' => (int) $folder['id'],
        'title' => (string) $folder['title'],
        'personal_folder' => (int) $folder['personal_folder'],
    ];
}

/**
 * Move a personal item to a shared folder and synchronously distribute its object keys.
 *
 * Source object keys are recovered BEFORE the transaction opens: decryption is the slow part
 * and keeping it out of the transaction keeps the item row lock as short as possible. The
 * state read during that phase is then revalidated under the lock, so a concurrent move or
 * password rotation can never be silently overwritten with stale object keys.
 *
 * The sharekey fan-out stays INSIDE the transaction on purpose: an aborted move must not leave
 * foreign sharekeys on an item that is still personal (invariant I1 — see SEC-8).
 *
 * Historical log sharekeys intentionally keep the existing Web move behaviour and are not
 * redistributed by this implementation.
 *
 * SECURITY — this helper performs NO authorization check. Callers MUST have verified that the
 * user may remove the item from its source folder and write into the destination folder
 * (Web: getCurrentAccessRights() + `user-accessible_folders`; API: FolderAccessModel).
 *
 * @param int    $itemId         Item to move
 * @param int    $targetFolderId Shared destination folder
 * @param int    $userId         User performing the move
 * @param string $userPrivateKey Decrypted private key of the user performing the move
 *
 * @return array{
 *     item_id: int,
 *     label: string,
 *     source_folder_id: int,
 *     source_folder_title: string,
 *     target_folder_id: int,
 *     target_folder_title: string,
 *     fields_count: int,
 *     files_count: int,
 *     webauthn_count: int
 * }
 *
 * @throws InvalidArgumentException When the requested transition is not a personal-to-shared move
 * @throws UnexpectedValueException When a required source encryption key is missing or unusable
 * @throws RuntimeException         When the item changed while the move was being prepared
 * @throws Throwable                When the database operation cannot be completed
 *
 * Note for callers: UnexpectedValueException extends RuntimeException, so a `catch` for the
 * concurrency case must always come AFTER the `catch` for the key case.
 */
function movePersonalItemToSharedFolderSynchronously(
    int $itemId,
    int $targetFolderId,
    int $userId,
    string $userPrivateKey
): array {
    if ($itemId <= 0 || $targetFolderId <= 0 || $userId <= 0 || $userPrivateKey === '') {
        throw new InvalidArgumentException('Invalid personal item move parameters.');
    }

    loadClasses('DB');

    // -----------------------------------------------------------------------------------
    // Phase 1 — read-only preparation, deliberately outside the transaction.
    // -----------------------------------------------------------------------------------
    $item = DB::queryFirstRow(
        'SELECT id, id_tree, label, updated_at, pw, revision
        FROM ' . prefixTable('items') . '
        WHERE id = %i',
        $itemId
    );
    if (is_array($item) === false) {
        throw new InvalidArgumentException('Item not found.');
    }

    $sourceFolder = getFolderIdentityWithPersonalFlag((int) $item['id_tree']);
    if ($sourceFolder === null) {
        throw new InvalidArgumentException('Source folder not found.');
    }

    $targetFolder = getFolderIdentityWithPersonalFlag($targetFolderId);
    if ($targetFolder === null) {
        throw new InvalidArgumentException('Target folder not found.');
    }

    if ($sourceFolder['personal_folder'] !== 1 || $targetFolder['personal_folder'] !== 0) {
        throw new InvalidArgumentException('Only personal-to-shared item moves are supported by this operation.');
    }

    $user = DB::queryFirstRow(
        'SELECT public_key
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $userId
    );
    if (is_array($user) === false || empty($user['public_key'])) {
        throw new UnexpectedValueException(
            'The item cannot be moved because the user encryption keys are unavailable.'
        );
    }
    $userPublicKey = (string) $user['public_key'];

    /**
     * Decrypt one caller sharekey while preserving the migration-on-read contract.
     *
     * @param array<string, mixed> $sharekeyRow
     */
    $decryptSourceKey = static function (
        array $sharekeyRow,
        string $sharekeysTable,
        string $objectType,
        int $objectId
    ) use ($userPrivateKey, $userPublicKey): string {
        if (
            empty($sharekeyRow['share_key'])
            || (int) ($sharekeyRow['increment_id'] ?? 0) <= 0
        ) {
            error_log(
                'TEAMPASS Error - personal-to-shared move: missing ' . $objectType
                . ' sharekey for object ' . $objectId
            );
            throw new UnexpectedValueException(
                'The item cannot be moved because one or more encryption keys are missing or invalid.'
            );
        }

        try {
            $objectKey = decryptUserObjectKeyWithMigration(
                (string) $sharekeyRow['share_key'],
                $userPrivateKey,
                $userPublicKey,
                (int) $sharekeyRow['increment_id'],
                $sharekeysTable
            );
        } catch (Throwable $exception) {
            error_log(
                'TEAMPASS Error - personal-to-shared move: unable to decrypt ' . $objectType
                . ' key for object ' . $objectId . ' - ' . $exception->getMessage()
            );
            throw new UnexpectedValueException(
                'The item cannot be moved because one or more encryption keys are missing or invalid.',
                0,
                $exception
            );
        }

        if ($objectKey === '') {
            throw new UnexpectedValueException(
                'The item cannot be moved because one or more encryption keys are missing or invalid.'
            );
        }

        return $objectKey;
    };

    $itemSharekey = DB::queryFirstRow(
        'SELECT share_key, increment_id
        FROM ' . prefixTable('sharekeys_items') . '
        WHERE user_id = %i AND object_id = %i',
        $userId,
        $itemId
    );
    $itemObjectKey = $decryptSourceKey(
        is_array($itemSharekey) ? $itemSharekey : [],
        'sharekeys_items',
        'item',
        $itemId
    );

    $fieldObjectKeys = [];
    $fields = DB::query(
        'SELECT custom_field.id, custom_field.encryption_type, sharekey.share_key, sharekey.increment_id
        FROM ' . prefixTable('categories_items') . ' AS custom_field
        LEFT JOIN ' . prefixTable('sharekeys_fields') . ' AS sharekey
            ON sharekey.object_id = custom_field.id AND sharekey.user_id = %i
        WHERE custom_field.item_id = %i',
        $userId,
        $itemId
    );
    foreach ($fields as $field) {
        // Plain custom fields have no object key to distribute.
        if ((string) $field['encryption_type'] === 'not_set') {
            continue;
        }

        $fieldId = (int) $field['id'];
        $fieldObjectKeys[] = [
            'object_id' => $fieldId,
            'object_key' => $decryptSourceKey(
                $field,
                'sharekeys_fields',
                'custom field',
                $fieldId
            ),
        ];
    }

    $fileObjectKeys = [];
    $files = DB::query(
        'SELECT attachment.id, sharekey.share_key, sharekey.increment_id
        FROM ' . prefixTable('files') . ' AS attachment
        LEFT JOIN ' . prefixTable('sharekeys_files') . ' AS sharekey
            ON sharekey.object_id = attachment.id AND sharekey.user_id = %i
        WHERE attachment.id_item = %i',
        $userId,
        $itemId
    );
    foreach ($files as $file) {
        $fileId = (int) $file['id'];
        $fileObjectKeys[] = [
            'object_id' => $fileId,
            'object_key' => $decryptSourceKey(
                $file,
                'sharekeys_files',
                'file',
                $fileId
            ),
        ];
    }

    // Passkeys attached to the item. A missing key aborts the move like any other object: the
    // passkey stays usable by its owner instead of being published without keys.
    $webauthnObjectKeys = [];
    $credentials = DB::query(
        'SELECT credential.id, sharekey.share_key, sharekey.increment_id
        FROM ' . prefixTable('webauthn_credentials') . ' AS credential
        LEFT JOIN ' . prefixTable('sharekeys_webauthn') . ' AS sharekey
            ON sharekey.object_id = credential.id AND sharekey.user_id = %i
        WHERE credential.item_id = %i',
        $userId,
        $itemId
    );
    foreach ($credentials as $credential) {
        $credentialId = (int) $credential['id'];
        $webauthnObjectKeys[] = [
            'object_id' => $credentialId,
            'object_key' => $decryptSourceKey(
                $credential,
                'sharekeys_webauthn',
                'passkey',
                $credentialId
            ),
        ];
    }

    // -----------------------------------------------------------------------------------
    // Phase 2 — atomic publication: lock, revalidate, distribute, move.
    // -----------------------------------------------------------------------------------
    $transactionStarted = false;
    try {
        DB::startTransaction();
        $transactionStarted = true;

        // Lock the item row alone. Joining nested_tree here would also lock the folder row
        // and needlessly block unrelated folder operations for the whole fan-out.
        $lockedItem = DB::queryFirstRow(
            'SELECT id_tree, updated_at, pw, revision
            FROM ' . prefixTable('items') . '
            WHERE id = %i
            FOR UPDATE',
            $itemId
        );
        if (is_array($lockedItem) === false) {
            throw new InvalidArgumentException('Item not found.');
        }

        // Another request moved the item or rotated its object keys while phase 1 was running:
        // the keys in hand may already be stale, so abort rather than distribute them.
        // Attachment writes advance the revision independently of updated_at.
        // `updated_at` has a one-second resolution, hence the ciphertext comparison as well:
        // rotating the object key always rewrites `pw`, even within the same second.
        if (
            (int) $lockedItem['id_tree'] !== (int) $item['id_tree']
            || (int) $lockedItem['revision'] !== (int) $item['revision']
            || (string) $lockedItem['updated_at'] !== (string) $item['updated_at']
            || (string) $lockedItem['pw'] !== (string) $item['pw']
        ) {
            throw new RuntimeException(
                'The item was modified by another request while the move was being prepared.'
            );
        }

        // Reuse the canonical recipient selection and sharekey-upsert implementation.
        storeUsersShareKey(
            'sharekeys_items',
            0,
            $itemId,
            $itemObjectKey,
            false,
            true,
            [],
            -1,
            $userId
        );
        foreach ($fieldObjectKeys as $fieldObjectKey) {
            storeUsersShareKey(
                'sharekeys_fields',
                0,
                (int) $fieldObjectKey['object_id'],
                (string) $fieldObjectKey['object_key'],
                false,
                true,
                [],
                -1,
                $userId
            );
        }
        foreach ($fileObjectKeys as $fileObjectKey) {
            storeUsersShareKey(
                'sharekeys_files',
                0,
                (int) $fileObjectKey['object_id'],
                (string) $fileObjectKey['object_key'],
                false,
                true,
                [],
                -1,
                $userId
            );
        }
        foreach ($webauthnObjectKeys as $webauthnObjectKey) {
            storeUsersShareKey(
                'sharekeys_webauthn',
                0,
                (int) $webauthnObjectKey['object_id'],
                (string) $webauthnObjectKey['object_key'],
                false,
                true,
                [],
                -1,
                $userId
            );
        }

        // Publish the item in the shared folder only after every source object key was recovered.
        DB::update(
            prefixTable('items'),
            [
                'id_tree' => $targetFolderId,
                'perso' => 0,
                'updated_at' => time(),
            ],
            'id = %i',
            $itemId
        );

        DB::commit();
        $transactionStarted = false;

        return [
            'item_id' => $itemId,
            'label' => (string) $item['label'],
            'source_folder_id' => $sourceFolder['id'],
            'source_folder_title' => $sourceFolder['title'],
            'target_folder_id' => $targetFolder['id'],
            'target_folder_title' => $targetFolder['title'],
            'fields_count' => count($fieldObjectKeys),
            'files_count' => count($fileObjectKeys),
            'webauthn_count' => count($webauthnObjectKeys),
        ];
    } catch (Throwable $exception) {
        if ($transactionStarted === true) {
            DB::rollback();
        }
        throw $exception;
    }
}

/**
 * Apply the shared post-commit effects of an item move.
 *
 * The audit log and the WebSocket notifications are always emitted. Cache refresh and folder
 * counters are optional so the mass-move path can batch them once for the whole selection
 * instead of paying them per item.
 *
 * @param array<string, mixed> $settings         TeamPass settings
 * @param bool                 $refreshCache     Refresh the item cache row for this item
 * @param bool                 $adjustCounters   Apply the -1/+1 folder item counters
 */
function finalizeItemMoveSideEffects(
    array $settings,
    int $itemId,
    string $itemLabel,
    int $userId,
    string $userLogin,
    int $sourceFolderId,
    string $sourceFolderTitle,
    int $targetFolderId,
    string $targetFolderTitle,
    bool $refreshCache = true,
    bool $adjustCounters = true
): void {
    logItems(
        $settings,
        $itemId,
        $itemLabel,
        $userId,
        'at_modification',
        $userLogin,
        'at_moved : ' . $sourceFolderTitle . ' -> ' . $targetFolderTitle
    );

    // logItems() has journalled the move, but it cannot know where the item came from.
    // The source folder is what lets the delta feed tell a client the item left its
    // visible scope, so record it on the revision that was just allocated.
    bumpItemRevision($itemId, 'moved', $userId, $targetFolderId, $sourceFolderId);

    if ($refreshCache === true) {
        updateCacheTable('update_value', $itemId, $userId);
    }

    if ($adjustCounters === true) {
        adjustFolderItemsCounter($sourceFolderId, -1);
        adjustFolderItemsCounter($targetFolderId, 1);
    }

    $movePayload = [
        'item_id' => $itemId,
        'from_folder_id' => $sourceFolderId,
        'to_folder_id' => $targetFolderId,
        'label' => $itemLabel,
        'moved_by' => $userLogin,
    ];
    emitWebSocketEvent('item_moved', 'folder', $sourceFolderId, $movePayload, $userId);
    emitWebSocketEvent('item_moved', 'folder', $targetFolderId, $movePayload, $userId);
}

/**
 * Insert or update sharekey for a user
 * Handles duplicate key errors gracefully
 * 
 * @param string $tableName Table name (with prefix)
 * @param int $objectId Object ID
 * @param int $userId User ID
 * @param string $shareKey Encrypted share key
 * @return bool Success status
 */
function insertOrUpdateSharekey(
    string $tableName,
    int $objectId,
    int $userId,
    string $shareKey
): bool {
    try {
        DB::query(
            'INSERT INTO ' . $tableName . '
            (object_id, user_id, share_key, encryption_version)
            VALUES (%i, %i, %s, %i)
            ON DUPLICATE KEY UPDATE share_key = VALUES(share_key), encryption_version = VALUES(encryption_version)',
            $objectId,
            $userId,
            $shareKey,
            3
        );
        return true;
    } catch (Exception $e) {
        error_log('TEAMPASS Error - insertOrUpdateSharekey: ' . $e->getMessage());
        return false;
    }
}

/**
 * Batch upsert sharekeys using a single INSERT ... ON DUPLICATE KEY UPDATE.
 * Processes rows in chunks of $chunkSize to stay within max_allowed_packet.
 *
 * @param string $tableName  Table name (with prefix)
 * @param array  $rows       Array of ['object_id', 'user_id', 'share_key', 'encryption_version']
 * @param int    $chunkSize  Max rows per query (default 100)
 *
 * @return void
 */
function batchUpsertSharekeys(string $tableName, array $rows, int $chunkSize = 100): void
{
    if (empty($rows) === true) {
        return;
    }

    foreach (array_chunk($rows, $chunkSize) as $chunk) {
        $placeholders = [];
        $bindings = [];
        foreach ($chunk as $row) {
            $placeholders[] = '(%i, %i, %s, %i)';
            $bindings[] = $row['object_id'];
            $bindings[] = $row['user_id'];
            $bindings[] = $row['share_key'];
            $bindings[] = $row['encryption_version'];
        }
        $sql = 'INSERT INTO ' . $tableName . ' (object_id, user_id, share_key, encryption_version) VALUES '
            . implode(', ', $placeholders)
            . ' ON DUPLICATE KEY UPDATE share_key = VALUES(share_key), encryption_version = VALUES(encryption_version)';
        DB::query($sql, ...$bindings);
    }
}

/**
 * Is this string base64 encoded?
 *
 * @param string $str Encoded string?
 *
 * @return bool
 */
function isBase64(string $str): bool
{
    $str = (string) trim($str);
    if (! isset($str[0])) {
        return false;
    }

    $base64String = (string) base64_decode($str, true);
    if ($base64String && base64_encode($base64String) === $str) {
        return true;
    }

    return false;
}

/**
 * Undocumented function
 *
 * @param string $field Parameter
 *
 * @return array|bool|string
 */
function filterString(string $field)
{
    // Sanitize string
    $field = filter_var(trim($field), FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    if (empty($field) === false) {
        // Load AntiXSS
        $antiXss = new AntiXSS();
        // Return
        return $antiXss->xss_clean($field);
    }

    return false;
}

/**
 * Convert the stored LDAP TLS certificate check setting to its integer constant.
 *
 * The admin form (pages/ldap.php) stores the constant name as a string, e.g.
 * 'LDAP_OPT_X_TLS_NEVER', while ldap_set_option() requires the matching integer
 * value for LDAP_OPT_X_TLS_REQUIRE_CERT. Passing the raw string raises a
 * TypeError on PHP 8.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return int One of the LDAP_OPT_X_TLS_* values
 */
function tpLdapTlsRequireCertValue(array $SETTINGS): int
{
    $allowedValues = [
        'LDAP_OPT_X_TLS_NEVER'  => LDAP_OPT_X_TLS_NEVER,
        'LDAP_OPT_X_TLS_HARD'   => LDAP_OPT_X_TLS_HARD,
        'LDAP_OPT_X_TLS_DEMAND' => LDAP_OPT_X_TLS_DEMAND,
        'LDAP_OPT_X_TLS_ALLOW'  => LDAP_OPT_X_TLS_ALLOW,
        'LDAP_OPT_X_TLS_TRY'    => LDAP_OPT_X_TLS_TRY,
    ];

    $value = $SETTINGS['ldap_tls_certificate_check'] ?? '';

    // Older installations may already store the integer value
    if (is_int($value) === true || (is_string($value) === true && ctype_digit($value) === true)) {
        $intValue = (int) $value;
        return in_array($intValue, $allowedValues, true) === true ? $intValue : LDAP_OPT_X_TLS_HARD;
    }

    return $allowedValues[(string) $value] ?? LDAP_OPT_X_TLS_HARD;
}

/**
 * CHeck if provided credentials are allowed on server
 *
 * @param string $login    User Login
 * @param string $password User Pwd
 * @param array  $SETTINGS Teampass settings
 *
 * @return bool
 */
function ldapCheckUserPassword(string $login, string $password, array $SETTINGS): bool
{
    // Build ldap configuration array
    $config = [
        // Mandatory Configuration Options
        'hosts' => [$SETTINGS['ldap_hosts']],
        'base_dn' => $SETTINGS['ldap_bdn'],
        'username' => $SETTINGS['ldap_username'],
        'password' => tpGetSecretSetting($SETTINGS, 'ldap_password'),

        // Optional Configuration Options
        'port' => $SETTINGS['ldap_port'],
        'use_ssl' => (int) $SETTINGS['ldap_ssl'] === 1 ? true : false,
        'use_tls' => (int) $SETTINGS['ldap_tls'] === 1 ? true : false,
        'version' => 3,
        'timeout' => 5,
        'follow_referrals' => false,

        // Custom LDAP Options
        'options' => [
            // See: http://php.net/ldap_set_option
            LDAP_OPT_X_TLS_REQUIRE_CERT => tpLdapTlsRequireCertValue($SETTINGS),
        ],
    ];
    
    $connection = new Connection($config);
    // Connect to LDAP
    try {
        $connection->connect();
    } catch (\LdapRecord\Auth\BindException $e) {
        $error = $e->getDetailedError();
        if ($error && defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Error - LDAP - '.$error->getErrorCode()." - ".$error->getErrorMessage(). " - ".$error->getDiagnosticMessage());
        }
        // deepcode ignore ServerLeak: No important data is sent
        echo 'An error occurred.';
        return false;
    }

    // Authenticate user
    try {
        if ($SETTINGS['ldap_type'] === 'ActiveDirectory') {
            $connection->auth()->attempt($login, $password, $stayAuthenticated = true);
        } else {
            $connection->auth()->attempt(ldapResolveUserAttribute($SETTINGS).'='.$login.','.(isset($SETTINGS['ldap_dn_additional_user_dn']) && !empty($SETTINGS['ldap_dn_additional_user_dn']) ? $SETTINGS['ldap_dn_additional_user_dn'].',' : '').$SETTINGS['ldap_bdn'], $password, $stayAuthenticated = true);
        }
    } catch (\LdapRecord\Auth\BindException $e) {
        $error = $e->getDetailedError();
        if ($error && defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log('TEAMPASS Error - LDAP - '.$error->getErrorCode()." - ".$error->getErrorMessage(). " - ".$error->getDiagnosticMessage());
        }
        // deepcode ignore ServerLeak: No important data is sent
        echo 'An error occurred.';
        return false;
    }

    return true;
}

/**
 * Removes from DB all sharekeys of this user
 *
 * @param int $userId User's id
 * @param array   $SETTINGS Teampass settings
 *
 * @return false
 */
function deleteUserObjetsKeys(int $userId, array $SETTINGS = []): false
{
    // Return if technical accounts
    if ($userId === (int) OTV_USER_ID
        || $userId === (int) SSH_USER_ID
        || $userId === (int) API_USER_ID
        || $userId === (int) TP_USER_ID
    ) {
        return false;
    }

    // Load class DB
    loadClasses('DB');

    // Remove all item sharekeys items except personal items
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_items') . '
        WHERE user_id = %i AND object_id NOT IN (SELECT i.id FROM ' . prefixTable('items') . ' AS i WHERE i.perso = 1)',
        $userId
    );
    // Remove all item sharekeys files except personal items
    // object_id references files.id, so we join through the files table to get item IDs
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_files') . '
        WHERE user_id = %i AND object_id NOT IN (
            SELECT f.id FROM ' . prefixTable('files') . ' AS f
            INNER JOIN ' . prefixTable('items') . ' AS i ON f.id_item = i.id
            WHERE i.perso = 1
        )',
        $userId
    );
    // Remove all item sharekeys fields except personal items
    // object_id references categories_items.id, so we join through that table to get item IDs
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_fields') . '
        WHERE user_id = %i AND object_id NOT IN (
            SELECT c.id FROM ' . prefixTable('categories_items') . ' AS c
            INNER JOIN ' . prefixTable('items') . ' AS i ON c.item_id = i.id
            WHERE i.perso = 1
        )',
        $userId
    );
    // Remove all item sharekeys logs except personal items
    // object_id references log_items.increment_id, so we join through that table to get item IDs
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_logs') . '
        WHERE user_id = %i AND object_id NOT IN (
            SELECT l.increment_id FROM ' . prefixTable('log_items') . ' AS l
            INNER JOIN ' . prefixTable('items') . ' AS i ON l.id_item = i.id
            WHERE i.perso = 1
        )',
        $userId
    );
    // Remove all item sharekeys suggestions except personal items
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_suggestions') . '
        WHERE user_id = %i AND object_id NOT IN (SELECT i.id FROM ' . prefixTable('items') . ' AS i WHERE i.perso = 1)',
        $userId
    );
    // Remove all passkey sharekeys except personal items
    // object_id references webauthn_credentials.id, so we join through it to get item IDs
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_webauthn') . '
        WHERE user_id = %i AND object_id NOT IN (
            SELECT w.id FROM ' . prefixTable('webauthn_credentials') . ' AS w
            INNER JOIN ' . prefixTable('items') . ' AS i ON w.item_id = i.id
            WHERE i.perso = 1
        )',
        $userId
    );
    return false;
}

/**
 * Manage list of timezones   $SETTINGS Teampass settings
 *
 * @return array
 */
function timezone_list()
{
    static $timezones = null;
    if ($timezones === null) {
        $timezones = [];
        $offsets = [];
        $now = new DateTime('now', new DateTimeZone('UTC'));
        foreach (DateTimeZone::listIdentifiers() as $timezone) {
            $now->setTimezone(new DateTimeZone($timezone));
            $offsets[] = $offset = $now->getOffset();
            $timezones[$timezone] = '(' . format_GMT_offset($offset) . ') ' . format_timezone_name($timezone);
        }

        array_multisort($offsets, $timezones);
    }

    return $timezones;
}

/**
 * Provide timezone offset
 *
 * @param int $offset Timezone offset
 *
 * @return string
 */
function format_GMT_offset($offset): string
{
    $hours = intval($offset / 3600);
    $minutes = abs(intval($offset % 3600 / 60));
    return 'GMT' . ($offset ? sprintf('%+03d:%02d', $hours, $minutes) : '');
}

/**
 * Provides timezone name
 *
 * @param string $name Timezone name
 *
 * @return string
 */
function format_timezone_name($name): string
{
    $name = str_replace('/', ', ', $name);
    $name = str_replace('_', ' ', $name);

    return str_replace('St ', 'St. ', $name);
}

/**
 * Provides info if user should use MFA based on roles
 *
 * @param string $userRolesIds  User roles ids
 * @param string $mfaRoles      Roles for which MFA is requested
 *
 * @return bool
 */
function mfa_auth_requested_roles(string $userRolesIds, string $mfaRoles): bool
{
    if (empty($mfaRoles) === true) {
        return true;
    }

    $mfaRoles = array_values(json_decode($mfaRoles, true));
    $userRolesIds = array_filter(explode(';', $userRolesIds));
    if (count($mfaRoles) === 0 || count(array_intersect($mfaRoles, $userRolesIds)) > 0) {
        return true;
    }

    return false;
}

/**
 * Permits to clean a string for export purpose
 *
 * @param string $text
 * @param bool $emptyCheckOnly
 * 
 * @return string
 */
function cleanStringForExport(string $text, bool $emptyCheckOnly = false): string
{
    if (empty($text) === true) {
        return '';
    }
    // only expected to check if $text was empty
    elseif ($emptyCheckOnly === true) {
        return $text;
    }

    return strip_tags(
        cleanString(
            html_entity_decode($text, ENT_QUOTES | ENT_XHTML, 'UTF-8'),
            true)
        );
}

/**
 * Permits to check if user ID is valid
 *
 * @param mixed $userId
 * @return bool
 */
function isUserIdValid($userId): bool
{
    if (is_null($userId) === false
        && empty($userId) === false
    ) {
        return true;
    }
    return false;
}

/**
 * Check if a key exists and if its value equal the one expected
 *
 * @param string $key
 * @param integer|string $value
 * @param array $array
 * 
 * @return boolean
 */
function isKeyExistingAndEqual(
    string $key,
    /*PHP8 - integer|string*/$value,
    array $array
): bool
{
    if (isset($array[$key]) === true
        && (is_int($value) === true ?
            (int) $array[$key] === $value :
            (string) $array[$key] === $value)
    ) {
        return true;
    }
    return false;
}

/**
 * Check if a variable is not set or equal to a value
 *
 * @param string|null $var
 * @param integer|string $value
 * 
 * @return boolean
 */
function isKeyNotSetOrEqual(
    /*PHP8 - string|null*/$var,
    /*PHP8 - integer|string*/$value
): bool
{
    if (isset($var) === false
        || (is_int($value) === true ?
            (int) $var === $value :
            (string) $var === $value)
    ) {
        return true;
    }
    return false;
}

/**
 * Check if a key exists and if its value < to the one expected
 *
 * @param string $key
 * @param integer $value
 * @param array $array
 * 
 * @return boolean
 */
function isKeyExistingAndInferior(string $key, int $value, array $array): bool
{
    if (isset($array[$key]) === true && (int) $array[$key] < $value) {
        return true;
    }
    return false;
}

/**
 * Check if a key exists and if its value > to the one expected
 *
 * @param string $key
 * @param integer $value
 * @param array $array
 * 
 * @return boolean
 */
function isKeyExistingAndSuperior(string $key, int $value, array $array): bool
{
    if (isset($array[$key]) === true && (int) $array[$key] > $value) {
        return true;
    }
    return false;
}

/**
 * Check if values in array are set
 * Return true if all set
 * Return false if one of them is not set
 *
 * @param array $arrayOfValues
 * @return boolean
 */
function isSetArrayOfValues(array $arrayOfValues): bool
{
    foreach($arrayOfValues as $value) {
        if (isset($value) === false) {
            return false;
        }
    }
    return true;
}

/**
 * Check if values in array are set
 * Return true if all set
 * Return false if one of them is not set
 *
 * @param array $arrayOfVars
 * @param integer|string $value
 * @return boolean
 */
function isArrayOfVarsEqualToValue(
    array $arrayOfVars,
    /*PHP8 - integer|string*/$value
) : bool
{
    foreach($arrayOfVars as $variable) {
        if ($variable !== $value) {
            return false;
        }
    }
    return true;
}

/**
 * Checks if at least one variable in array is equal to value
 *
 * @param array $arrayOfVars
 * @param integer|string $value
 * @return boolean
 */
function isOneVarOfArrayEqualToValue(
    array $arrayOfVars,
    /*PHP8 - integer|string*/$value
) : bool
{
    foreach($arrayOfVars as $variable) {
        if ($variable === $value) {
            return true;
        }
    }
    return false;
}

/**
 * Checks is value is null, not set OR empty
 *
 * @param string|int|null $value
 * @return boolean
 */
function isValueSetNullEmpty(string|int|null $value) : bool
{
    if (is_null($value) === true || empty($value) === true) {
        return true;
    }
    return false;
}

/**
 * Checks if value is set and if empty is equal to passed boolean
 *
 * @param string|int $value
 * @param boolean $boolean
 * @return boolean
 */
function isValueSetEmpty($value, $boolean = true) : bool
{
    if (empty($value) === $boolean) {
        return true;
    }
    return false;
}

/**
 * Ensure Complexity is translated
 *
 * @return void
 */
function defineComplexity() : void
{
    // REST folder creation can populate the cache without starting a browser session.
    $lang = new Language(session_status() === PHP_SESSION_ACTIVE
        ? SessionManager::getSession()->get('user-language') ?? 'english'
        : 'english');
    
    if (defined('TP_PW_COMPLEXITY') === false) {
        define(
            'TP_PW_COMPLEXITY',
            [
                TP_PW_STRENGTH_1 => array(TP_PW_STRENGTH_1, $lang->get('complex_level1'), 'fas fa-thermometer-empty text-danger'),
                TP_PW_STRENGTH_2 => array(TP_PW_STRENGTH_2, $lang->get('complex_level2'), 'fas fa-thermometer-quarter text-warning'),
                TP_PW_STRENGTH_3 => array(TP_PW_STRENGTH_3, $lang->get('complex_level3'), 'fas fa-thermometer-half text-warning'),
                TP_PW_STRENGTH_4 => array(TP_PW_STRENGTH_4, $lang->get('complex_level4'), 'fas fa-thermometer-three-quarters text-success'),
                TP_PW_STRENGTH_5 => array(TP_PW_STRENGTH_5, $lang->get('complex_level5'), 'fas fa-thermometer-full text-success'),
            ]
        );
    }
}

/**
 * Uses Sanitizer to perform data sanitization
 *
 * @param array     $data
 * @param array     $filters
 * @return array
 */
function dataSanitizer(array $data, array $filters): array
{
    // Load Sanitizer library
    $sanitizer = new Sanitizer($data, $filters);

    // Load AntiXSS
    $antiXss = new AntiXSS();

    // Sanitize post and get variables
    return $antiXss->xss_clean($sanitizer->sanitize());
}

/**
 * Recursively cleans data using AntiXSS library
 * Handles strings, arrays, and objects
 *
 * @param mixed $data The data to clean (string, array, or object)
 * @param AntiXSS $antiXss The AntiXSS instance to use
 * @return mixed The cleaned data
 */
function secureStringWithAntiXss(mixed $data, AntiXSS $antiXss): mixed
{
    if (is_string($data)) {
        return $antiXss->xss_clean($data);
    }

    if (is_array($data)) {
        foreach ($data as $key => $value) {
            $data[$key] = secureStringWithAntiXss($value, $antiXss);
        }
        return $data;
    }

    if (is_object($data)) {
        foreach (get_object_vars($data) as $key => $value) {
            $data->$key = secureStringWithAntiXss($value, $antiXss);
        }
        return $data;
    }

    return $data;
}

/**
 * Clean output data to prevent XSS attacks
 * Applies htmlspecialchars with UTF-8 encoding
 *
 * @param mixed $data The data to secure (array or string)
 * @param array $fields Fields to sanitize (for arrays only)
 * @return mixed The secured data
 */
function secureOutput(mixed $data, array $fields = []): mixed
{
    if (is_array($data)) {
        foreach ($fields as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = htmlspecialchars($data[$field], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        return $data;
    }

    if (is_string($data)) {
        return htmlspecialchars($data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    return $data;
}

/**
 * Permits to manage the cache tree for a user
 *
 * @param integer $user_id
 * @param string $data
 * @param array $SETTINGS
 * @param string $field_update
 * @param string $visible_folders Dropdown JSON built with the tree
 * @param array{cache_id: int, started_at: int, invalidated_at: int, built_at: int}|null $build Identity captured before the build
 * @return bool Whether a row was changed (false also for an identical write)
 */
function cacheTreeUserHandler(int $user_id, string $data, array $SETTINGS, string $field_update = '', string $visible_folders = '', ?array $build = null): bool
{
    // Never recreate a row deleted during the build, or stamp data with write time.
    if ($build === null || $user_id <= 0 || $build['cache_id'] <= 0) {
        return false;
    }
    loadClasses('DB');
    // Read here rather than before the build, so that a change made meanwhile is not missed.
    $treeIsStale = $field_update !== '' && folderCacheTreeIsStale(
        $build['built_at'],
        $build['invalidated_at'],
        (int) DB::queryFirstField(
            'SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
            'timestamp',
            'last_folder_change'
        )
    );
    DB::update(
        prefixTable('cache_tree'),
        folderCacheWriteFields($data, $field_update, $visible_folders, $build['started_at'], $treeIsStale),
        'user_id = %i AND increment_id = %i AND IFNULL(invalidated_at, 0) < %i
        AND IFNULL(invalidated_at, 0) = %i AND CAST(timestamp AS UNSIGNED) <= %i',
        $user_id,
        $build['cache_id'],
        $build['started_at'],
        $build['invalidated_at'],
        $build['started_at']
    );
    return DB::affectedRows() > 0;
}

/**
 * Capture a cache row before reading the permissions/data used by a build.
 *
 * Empty rows make concurrent invalidation observable even on a first load.
 * Pinning the row ID makes a deletion during the build reject the later write.
 * Pinning its invalidation marker also detects an invalidation committed during
 * the build, even if that transaction assigned its timestamp before we started.
 * The legacy schema permits duplicate user rows: consistently select the first.
 * No transaction is held while building the tree.
 *
 * @param int $userId Cache owner (no web session required)
 * @return array{cache_id: int, started_at: int, invalidated_at: int, built_at: int} Build identity, start time and previous build time
 */
function beginUserFolderCacheBuild(int $userId): array
{
    loadClasses('DB');
    if ($userId <= 0) {
        return ['cache_id' => 0, 'started_at' => time(), 'invalidated_at' => 0, 'built_at' => 0];
    }
    $query = 'SELECT increment_id, timestamp, IFNULL(invalidated_at, 0) AS invalidated_at FROM ' . prefixTable('cache_tree') . '
        WHERE user_id = %i ORDER BY increment_id LIMIT 1';
    $row = DB::queryFirstRow($query, $userId);
    if (empty($row)) {
        DB::insert(prefixTable('cache_tree'), folderCacheEmptyRow($userId));
        $row = DB::queryFirstRow($query, $userId);
    }
    return [
        'cache_id' => (int) ($row['increment_id'] ?? 0),
        'started_at' => time(),
        'invalidated_at' => (int) ($row['invalidated_at'] ?? 0),
        'built_at' => (int) ($row['timestamp'] ?? 0),
    ];
}

/**
 * Discard every representation of the folder cache for the given users.
 *
 * A partial writer (API folder IDs or dropdowns) must not make an old tree valid
 * by advancing the shared timestamp. Empty payloads also invalidate changes
 * made in the same second as the last build. The normal readers rebuild them
 * using their existing permission checks, without requiring a WebSocket event.
 *
 * @param array $userIds User IDs whose cached folders must be rebuilt
 * @return void
 */
function invalidateUserFolderCache(array $userIds): void
{
    $userIds = folderCacheNormalizeIds($userIds);
    if (empty($userIds)) {
        return;
    }

    loadClasses('DB');
    DB::update(
        prefixTable('cache_tree'),
        [
            'data' => '[]',
            'visible_folders' => '[]',
            'folders' => '[]',
            'timestamp' => 0,
            'invalidated_at' => time(),
        ],
        'user_id IN %li',
        $userIds
    );
}

/**
 * Invalidate tree cache for all users who have access to a specific folder.
 * Replaces global last_folder_change with targeted per-user invalidation.
 *
 * @param int $folderId The folder that was changed (0 if folder deleted)
 * @param array $additionalUserIds Optional extra user IDs to invalidate
 * @return void
 */
function invalidateCacheForFolderUsers(int $folderId, array $additionalUserIds = []): void
{
    loadClasses('DB');

    $affectedUsers = [];

    // Find users who have access to this folder via roles
    if ($folderId > 0) {
        $affectedUsers = DB::queryFirstColumn(
            'SELECT DISTINCT ur.user_id
            FROM ' . prefixTable('users_roles') . ' ur
            JOIN ' . prefixTable('roles_values') . ' rv ON ur.role_id = rv.role_id
            WHERE rv.folder_id = %i',
            $folderId
        );
        $affectedUsers = array_merge($affectedUsers, DB::queryFirstColumn(
            'SELECT user_id FROM ' . prefixTable('users_groups') . ' WHERE group_id = %i',
            $folderId
        ));
    }

    // Merge with additional users (personal folder owner, etc.)
    if (!empty($additionalUserIds)) {
        $affectedUsers = array_merge($affectedUsers, $additionalUserIds);
    }

    // Include admin users (they see all folders)
    $adminUsers = DB::queryFirstColumn(
        'SELECT id FROM ' . prefixTable('users') . ' WHERE admin = 1'
    );
    $affectedUsers = array_unique(array_merge($affectedUsers, $adminUsers));

    invalidateUserFolderCache($affectedUsers);

    // Keep global last_folder_change as fallback for backward compatibility
    DB::update(
        prefixTable('misc'),
        [
            'valeur' => time(),
            'updated_at' => time(),
        ],
        'type = %s AND intitule = %s',
        'timestamp',
        'last_folder_change'
    );
}

/**
 * Incrementally adjust the folder tree item counters after a single item is
 * added to or removed from a folder, then invalidate the tree cache so the
 * change shows up immediately instead of waiting for the do_calculation
 * background task (which stays the periodic source of truth and corrects any
 * drift).
 *
 * Counters are stored columns in nested_tree:
 *   - nb_items_in_folder     on the folder itself
 *   - nb_items_in_subfolders on every ancestor folder
 *
 * @param int $folderId Folder the item belongs to
 * @param int $delta    +1 when an item is added, -1 when an item is removed
 * @return void
 */
function adjustFolderItemsCounter(int $folderId, int $delta): void
{
    if ($folderId <= 0 || $delta === 0) {
        return;
    }

    loadClasses('DB');

    // The folder itself: number of items directly inside it
    DB::query(
        'UPDATE ' . prefixTable('nested_tree') . '
        SET nb_items_in_folder = GREATEST(0, CAST(nb_items_in_folder AS SIGNED) + %i)
        WHERE id = %i',
        $delta,
        $folderId
    );

    // Every ancestor: number of items located in its subfolders
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    $ancestors = $tree->getPath($folderId, false);
    if (empty($ancestors) === false) {
        DB::query(
            'UPDATE ' . prefixTable('nested_tree') . '
            SET nb_items_in_subfolders = GREATEST(0, CAST(nb_items_in_subfolders AS SIGNED) + %i)
            WHERE id IN %li',
            $delta,
            array_map('intval', array_keys($ancestors))
        );
    }

    // Drop the per-user tree cache so the fresh counter is served on next load.
    // The client tree version is a content hash, so the browser localStorage
    // copy is refreshed automatically once the served tree changes.
    invalidateCacheForFolderUsers($folderId);
}

/**
 * Permits to calculate a %
 *
 * @param float $nombre
 * @param float $total
 * @param float $pourcentage
 * @return float
 */
function pourcentage(float $nombre, float $total, float $pourcentage): float
{ 
    $resultat = ($nombre/$total) * $pourcentage;
    return round($resultat);
}

/**
 * Load the folders list from the cache
 *
 * @param string $fieldName
 * @param string $sessionName
 * @param boolean $forceRefresh
 * @return array
 */
function loadFoldersListByCache(
    string $fieldName,
    string $sessionName,
    bool $forceRefresh = false
): array
{
    // Case when refresh is EXPECTED / MANDATORY
    if ($forceRefresh === true) {
        return [
            'state' => false,
            'data' => [],
        ];
    }
    
    $session = SessionManager::getSession();

    // Get last folder update
    $lastFolderChange = DB::queryFirstRow(
        'SELECT valeur FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s',
        'timestamp',
        'last_folder_change'
    );
    if (DB::count() === 0) {
        $lastFolderChange['valeur'] = 0;
    }

    // Case when an update in the tree has been done
    // Refresh is then mandatory
    if ((int) $lastFolderChange['valeur'] > (int) (null !== $session->get('user-tree_last_refresh_timestamp') ? $session->get('user-tree_last_refresh_timestamp') : 0)) {
        return [
            'state' => false,
            'data' => [],
        ];
    }
    
    // Does this user has a tree cache
    $userCacheTree = DB::queryFirstRow(
        'SELECT '.$fieldName.', timestamp, IFNULL(invalidated_at, 0) as invalidated_at
        FROM ' . prefixTable('cache_tree') . '
        WHERE user_id = %i ORDER BY increment_id LIMIT 1',
        $session->get('user-id')
    );
    if (empty($userCacheTree[$fieldName]) === false && $userCacheTree[$fieldName] !== '[]') {
        // Check per-user invalidation
        if ((int) $userCacheTree['invalidated_at'] > (int) $userCacheTree['timestamp']) {
            return [
                'state' => false,
                'data' => [],
            ];
        }
        return [
            'state' => true,
            'data' => $userCacheTree[$fieldName],
            'extra' => '',
        ];
    }

    return [
        'state' => false,
        'data' => [],
    ];
}


/**
 * Permits to refresh the categories of folders
 *
 * @param array $folderIds
 * @return void
 */
function handleFoldersCategories(array $folderIds): void
{
    if ($folderIds === []) {
        $folderIds = DB::queryFirstColumn(
            'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE personal_folder = 0'
        );
    }

    // Bound the size of result sets and CASE updates even during a full rebuild.
    if (!defined('TP_PW_COMPLEXITY')) {
        defineComplexity();
    }
    foreach (array_chunk(array_unique($folderIds), 100) as $batch) {
        $fields = $complexity = $roles = [];
        $rows = DB::query(
            'SELECT f.id_folder, c.id, c.title, c.level, c.type, c.masked, c.order, c.encrypted_data,
                    c.role_visibility, c.is_mandatory, f.id_category AS category_id
             FROM ' . prefixTable('categories_folders') . ' f
             INNER JOIN ' . prefixTable('categories') . ' c ON f.id_category = c.parent_id
             WHERE f.id_folder IN %li',
            $batch
        );
        foreach ($rows as $field) {
            $folder = $field['id_folder'];
            unset($field['id_folder']);
            $fields[$folder][$field['id']] = $field;
        }

        $rows = DB::query(
            'SELECT intitule, valeur FROM ' . prefixTable('misc') . '
             WHERE type = %s AND intitule IN %ls',
            'complex',
            $batch
        );
        foreach ($rows as $row) {
            if (!empty($row['valeur'])) {
                $complexity[$row['intitule']] = [
                    'value' => $row['valeur'],
                    'text' => TP_PW_COMPLEXITY[$row['valeur']][1] ?? '',
                ];
            }
        }

        $rows = DB::query(
            'SELECT DISTINCT v.folder_id, t.title
             FROM ' . prefixTable('roles_values') . ' v
             INNER JOIN ' . prefixTable('roles_title') . ' t ON v.role_id = t.id
             WHERE v.folder_id IN %li ORDER BY v.folder_id, t.title',
            $batch
        );
        foreach ($rows as $row) {
            $roles[$row['folder_id']][] = $row['title'];
        }

        $values = [];
        foreach ($batch as $folder) {
            $values[] = $folder;
            $values[] = json_encode([
                'categories' => $fields[$folder] ?? [],
                'complexity' => $complexity[$folder] ?? '',
                'visibilityRoles' => implode(' - ', $roles[$folder] ?? []),
            ], JSON_THROW_ON_ERROR);
        }
        $values[] = $batch;
        DB::query(
            'UPDATE ' . prefixTable('nested_tree') . ' SET categories = CASE id'
                . str_repeat(' WHEN %i THEN %s', count($batch)) . ' END WHERE id IN %li',
            ...$values
        );
    }
}

/**
 * List all users that have specific roles
 *
 * @param array $roles
 * @return array
 */
function getUsersWithRoles(
    array $roles
): array
{
    $session = SessionManager::getSession();
    $arrUsers = array();

    foreach ($roles as $role) {
        // loop on users and check if user has this role
        $rows = DB::query(
            'SELECT u.id,
            GROUP_CONCAT(DISTINCT ur.role_id ORDER BY ur.role_id SEPARATOR ";") AS fonction_id
            FROM ' . prefixTable('users') . ' AS u
            INNER JOIN ' . prefixTable('users_roles') . ' AS ur 
                ON ur.user_id = u.id
            WHERE u.id != %i AND u.admin = 0
            GROUP BY u.id',
            $session->get('user-id')
        );
        foreach ($rows as $user) {
            $userRoles = empty($user['fonction_id']) ? [] : array_map('intval', explode(';', (string) $user['fonction_id']));
            if (in_array((int) $role, $userRoles, true) === true) {
                array_push($arrUsers, $user['id']);
            }
        }
    }
    
    return $arrUsers;
}


/**
 * Get all users informations
 *
 * @param integer $userId
 * @return array
 */
function getFullUserInfos(
    int $userId
): array
{
    if (empty($userId) === true) {
        return array();
    }

    $val = DB::queryFirstRow(
        'SELECT *
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $userId
    );

    return $val;
}

/**
 * Is required an upgrade
 *
 * Reads the database, never the cached settings, so a stale cache cannot keep users out once the
 * upgrade is done. See tpSchemaUpgradeRequired() for the rule.
 *
 * @return boolean
 */
function upgradeRequired(): bool
{
    // Get settings.php
    include_once TEAMPASS_APP. '/config/settings.php';

    if (defined('UPGRADE_MIN_DATE') === false) {
        return true;
    }

    $rows = DB::query(
        'SELECT intitule, valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule IN %ls',
        'admin',
        ['upgrade_timestamp', 'teampass_schema_level']
    );
    $values = [];
    foreach ($rows as $row) {
        $values[(string) $row['intitule']] = (string) $row['valeur'];
    }

    // A missing timestamp reads 0: the upgrade is required, as before.
    return tpSchemaUpgradeRequired(
        (int) ($values['upgrade_timestamp'] ?? 0),
        $values['teampass_schema_level'] ?? '',
        (int) UPGRADE_MIN_DATE
    );
}

/**
 * Drop the passwordless copies of a user's private key held by their sign-in passkeys.
 *
 * Called whenever the key pair is regenerated: a copy then holds an obsolete key, and a
 * passwordless sign-in would open a session that decrypts nothing. The passkeys themselves stay,
 * as second factors; the user enables passwordless sign-in again from their profile.
 *
 * @param int $userId User whose key pair changed
 *
 * @return int Number of passkeys that lost their copy
 */
function invalidateUserPasskeyWraps(int $userId): int
{
    DB::update(
        prefixTable('user_webauthn_credentials'),
        ['key_wrap_mode' => 0, 'wrapped_private_key' => null, 'wrap_salt' => null],
        'user_id = %i AND key_wrap_mode != %i',
        $userId,
        0
    );

    return DB::affectedRows();
}

/**
 * Permits to change the user keys on his demand
 *
 * @param integer $userId
 * @param string $passwordClear
 * @param integer $nbItemsToTreat
 * @param string $encryptionKey
 * @param boolean $deleteExistingKeys
 * @param boolean $sendEmailToUser
 * @param boolean $encryptWithUserPassword
 * @param boolean $generate_user_new_password
 * @param string $emailBody
 * @param boolean $user_self_change
 * @param string $recovery_public_key
 * @param string $recovery_private_key
 * @param bool $userHasToEncryptPersonalItemsAfter
 * @param string $finalSpecialAfterGeneration
 * @return string
 */
function handleUserKeys(
    int $userId,
    string $passwordClear,
    int $nbItemsToTreat,
    string $encryptionKey = '',
    bool $deleteExistingKeys = false,
    bool $sendEmailToUser = true,
    bool $encryptWithUserPassword = false,
    bool $generate_user_new_password = false,
    string $emailBody = '',
    bool $user_self_change = false,
    string $recovery_public_key = '',
    string $recovery_private_key = '',
    bool $userHasToEncryptPersonalItemsAfter = false,
    string $finalSpecialAfterGeneration = ''
): string
{
    $session = SessionManager::getSession();
    $lang = new Language($session->get('user-language') ?? 'english');

    // prepapre background tasks for item keys generation        
    $userTP = DB::queryFirstRow(
        'SELECT u.pw, u.public_key, pk.private_key
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
        WHERE u.id = %i',
        TP_USER_ID
    );
    if (DB::count() === 0) {
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => 'User not exists',
            ),
            'encode'
        );
    }

    // Every object the user can read is re-keyed through the TP account: without its key the user
    // would trade a key pair that opens everything for one that opens nothing.
    $tpKeyStatus = tpUserKeyDiagnosis((new ConfigManager())->getAllSettings())['status'];
    if (userKeysGenerationBlockedByTpKey(
        $tpKeyStatus,
        $user_self_change === true && empty($recovery_public_key) === false && empty($recovery_private_key) === false,
        DB::queryFirstField(
            'SELECT 1 FROM ' . prefixTable('sharekeys_items') . ' WHERE user_id = %i AND share_key != "" LIMIT 1',
            $userId
        ) !== null
    ) === true) {
        error_log('TEAMPASS - Keys of user ' . $userId . ' not generated: the internal TP account key cannot be opened (' . $tpKeyStatus . ')');
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('user_keys_tp_key_unusable') . ' ' . $lang->get(tpUserKeyStatusMessageKey($tpKeyStatus)),
            ),
            'encode'
        );
    }

    // Do we need to generate new user password
    if ($generate_user_new_password === true) {
        // Generate a new password
        $passwordClear = GenerateCryptKey(20, false, true, true, false, true);
    }

    // Create password hash
    $passwordManager = new PasswordManager();
    $hashedPassword = $passwordManager->hashPassword($passwordClear);
    if ($passwordManager->verifyPassword($hashedPassword, $passwordClear) === false) {
        return prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('pw_hash_not_correct'),
            ),
            'encode'
        );
    }

    /*
    // Those 2 variables are always empty
    // Check if valid public/private keys
    if ($recovery_public_key !== '' && $recovery_private_key !== '') {
        try {
            // Generate random string
            $random_str = generateQuickPassword(12, false);
            // Encrypt random string with user publick key
            $encrypted = encryptUserObjectKey($random_str, $recovery_public_key);
            // Decrypt $encrypted with private key
            $decrypted = decryptUserObjectKey($encrypted, $recovery_private_key);
            // Check if decryptUserObjectKey returns our random string
            if ($decrypted !== $random_str) {
                throw new Exception('Public/Private keypair invalid.');
            }
        } catch (Exception $e) {
            // Show error message to user and log event
            if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                error_log('ERROR: User '.$userId.' - '.$e->getMessage());
            }
            return prepareExchangedData([
                    'error' => true,
                    'message' => $lang->get('pw_encryption_error'),
                ],
                'encode'
            );
        }
    }
    */

    // Generate new keys
    if ($user_self_change === true && empty($recovery_public_key) === false && empty($recovery_private_key) === false){
        $userKeys = [
            'public_key' => $recovery_public_key,
            'private_key_clear' => $recovery_private_key,
            'private_key' => encryptPrivateKey($passwordClear, $recovery_private_key),
        ];
    } else {
        $userKeys = generateUserKeys($passwordClear, null);
    }

    $extensionTokensRevoked = false;
    DB::startTransaction();
    try {
        // Captured before the update: extension tokens are tied to the key pair they were issued with
        $previousPublicKey = (string) DB::queryFirstField(
            'SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE',
            $userId
        );

        // Save in DB (must happen BEFORE insertPrivateKeyWithCurrentFlag to avoid desync)
        $updateData = array(
            'pw' => $hashedPassword,
            'public_key' => $userKeys['public_key'],
            'private_key' => $userKeys['private_key'],
            'keys_recovery_time' => NULL,
        );

        // Include transparent recovery data if available
        if (isset($userKeys['user_seed'])) {
            $updateData['user_derivation_seed'] = $userKeys['user_seed'];
            $updateData['private_key_backup'] = $userKeys['private_key_backup'];
            $updateData['key_integrity_hash'] = $userKeys['key_integrity_hash'];
            $updateData['last_pw_change'] = time();
        }

        DB::update(
            prefixTable('users'),
            $updateData,
            'id=%i',
            $userId
        );

        // Store private key in dedicated table (after users table update to prevent desync)
        insertPrivateKeyWithCurrentFlag(
            $userId,
            $userKeys['private_key'],
        );

        // A Personal Access Token wraps the private key it was issued with. Once the key pair
        // changes it can only unwrap an obsolete key, so the extension would sign in and then
        // decrypt nothing: remove those tokens instead of leaving them to fail silently.
        if ($previousPublicKey !== (string) $userKeys['public_key']) {
            invalidateUserPasskeyWraps($userId);
            DB::delete(prefixTable('api_tokens'), 'user_id = %i', $userId);
            $extensionTokensRevoked = DB::affectedRows() > 0;
        }

        // Regenerate API key with new public key
        $newApiKey = encryptUserObjectKey(base64_encode(base64_encode(uniqidReal(39))), $userKeys['public_key']);
        $existingApiKey = DB::queryFirstRow(
            'SELECT increment_id FROM ' . prefixTable('api') . ' WHERE user_id = %i',
            $userId
        );
        if ($existingApiKey) {
            DB::update(
                prefixTable('api'),
                array(
                    'value' => $newApiKey,
                    'timestamp' => time(),
                ),
                'user_id = %i',
                $userId
            );
        } else {
            DB::insert(
                prefixTable('api'),
                array(
                    'type' => 'user',
                    'user_id' => $userId,
                    'value' => $newApiKey,
                    'timestamp' => time(),
                    // API access is never granted implicitly: an administrator enables it per user
                    'enabled' => 0,
                )
            );
        }

        // Manage empty encryption key
        // Let's take the user's password if asked and if no encryption key provided
        $encryptionKey = $encryptWithUserPassword === true && empty($encryptionKey) === true ? $passwordClear : $encryptionKey;

        // Create process
        DB::insert(
            prefixTable('background_tasks'),
            array(
                'created_at' => time(),
                'process_type' => 'create_user_keys',
                'arguments' => json_encode([
                    'new_user_id' => (int) $userId,
                    'target_public_key_hash' => hash('sha256', $userKeys['public_key']),
                    'new_user_pwd' => cryption($passwordClear, '','encrypt')['string'],
                    'new_user_code' => cryption(empty($encryptionKey) === true ? uniqidReal(20) : $encryptionKey, '','encrypt')['string'],
                    'owner_id' => (int) TP_USER_ID,
                    'creator_pwd' => $userTP['pw'],
                    'send_email' => $sendEmailToUser === true ? 1 : 0,
                    'otp_provided_new_value' => 1,
                    'email_body' => $emailBody,
                    'user_self_change' => $user_self_change === true ? 1 : 0,
                    'userHasToEncryptPersonalItemsAfter' => $userHasToEncryptPersonalItemsAfter === true ? 1 : 0,
                    'final_special_after_generation' => $finalSpecialAfterGeneration,
                ]),
            )
        );
        $processId = DB::insertId();

        // Delete existing keys
        if ($deleteExistingKeys === true) {
            deleteUserObjetsKeys(
                (int) $userId,
            );
        }

        // Create tasks
        createUserTasks($processId, $nbItemsToTreat);

        // update user's new status
        DB::update(
            prefixTable('users'),
            [
                'is_ready_for_usage' => 0,
                'otp_provided' => 1,
                'ongoing_process_id' => $processId,
                'special' => 'generate-keys',
            ],
            'id=%i',
            $userId
        );
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }

    if ($extensionTokensRevoked) {
        logEvents(
            (new ConfigManager())->getAllSettings(),
            'user_mngt',
            'at_extension_token_revoked',
            (string) $session->get('user-id'),
            (string) $session->get('user-login'),
            // User management rows name their target user by id
            (string) $userId
        );
    }

    // update session too
    if ($userId === $session->get('user-id')) {
        $session->set('user-private_key', $userKeys['private_key_clear']);
        $session->set('user-public_key', $userKeys['public_key']);
        // Notify user that he must re download his keys:
        $session->set('user-keys_recovery_time', NULL);
    }

    // Trigger background handler
    triggerBackgroundHandler();

    return prepareExchangedData(
        array(
            'error' => false,
            'message' => '',
            'user_password' => $generate_user_new_password === true ? $passwordClear : '',
        ),
        'encode'
    );
}

/**
 * Permits to generate a new password for a user
 *
 * @param integer $processId
 * @param integer $nbItemsToTreat
 * @return void
 
 */
function createUserTasks($processId, $nbItemsToTreat): void
{
    // Create subtask for step 0
    DB::insert(
        prefixTable('background_subtasks'),
        array(
            'task_id' => $processId,
            'created_at' => time(),
            'task' => json_encode([
                'step' => 'step0',
                'index' => 0,
                'nb' => $nbItemsToTreat,
            ]),
        )
    );

    // Prepare the subtask queries
    $queries = [
        'step20' => 'SELECT * FROM ' . prefixTable('items'),

        'step30' => 'SELECT * FROM ' . prefixTable('log_items') . 
                    ' WHERE raison LIKE "at_pw :%" AND encryption_type = "teampass_aes"',

        'step40' => 'SELECT * FROM ' . prefixTable('categories_items') . 
                    ' WHERE encryption_type = "teampass_aes"',

        'step50' => 'SELECT * FROM ' . prefixTable('suggestion'),

        'step60' => 'SELECT * FROM ' . prefixTable('files') . ' AS f
                        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = f.id_item
                        WHERE f.status = "' . TP_ENCRYPTION_NAME . '"',

        'step70' => 'SELECT w.id FROM ' . prefixTable('webauthn_credentials') . ' AS w
                        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = w.item_id',
    ];

    // Perform loop on $queries to create sub-tasks
    foreach ($queries as $step => $query) {
        DB::query($query);
        createAllSubTasks($step, DB::count(), $nbItemsToTreat, $processId);
    }

    // Create subtask for step 99
    DB::insert(
        prefixTable('background_subtasks'),
        array(
            'task_id' => $processId,
            'created_at' => time(),
            'task' => json_encode([
                'step' => 'step99',
            ]),
        )
    );
}

/**
 * Insert an OAuth2 key distribution and its batches inside the caller's transaction.
 *
 * @param array<string, mixed> $arguments Worker arguments with encrypted credentials
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @return int The task ID to record on the account before committing
 */
function enqueueOauth2KeyDistribution(array $arguments, array $SETTINGS): int
{
    $publicKey = (string) DB::queryFirstField(
        'SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i',
        (int) $arguments['new_user_id']
    );
    if ($publicKey === '') {
        throw new RuntimeException('The OAuth2 account has no public key for distribution.');
    }
    $arguments['target_public_key_hash'] ??= hash('sha256', $publicKey);
    DB::insert(prefixTable('background_tasks'), [
        'created_at' => time(),
        'process_type' => 'create_user_keys',
        'arguments' => json_encode($arguments, JSON_THROW_ON_ERROR),
    ]);
    $taskId = (int) DB::insertId();
    createUserTasks($taskId, max(1, (int) ($SETTINGS['maximum_number_of_items_to_treat'] ?? NUMBER_ITEMS_IN_BATCH)));

    return $taskId;
}

/**
 * Queue distribution for a newly imported OAuth2 account or an interrupted legacy import.
 *
 * @param int $userId Target account
 * @param string $keyPassword Protection currently used by the target private key
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param bool $keySetupComplete Whether the provider session already protected the key
 * @return int The task ID to record on the account before committing
 */
function queueImportedOauth2KeyDistribution(int $userId, string $keyPassword, array $SETTINGS, bool $keySetupComplete = false): int
{
    $tpPassword = DB::queryFirstField('SELECT pw FROM ' . prefixTable('users') . ' WHERE id = %i', TP_USER_ID);
    $protectedPassword = cryption($keyPassword, '', 'encrypt', $SETTINGS);
    if (empty($tpPassword) || $protectedPassword['string'] === '') {
        throw new RuntimeException('Could not protect the credentials for OAuth2 key distribution.');
    }

    return enqueueOauth2KeyDistribution([
        'new_user_id' => $userId,
        'new_user_pwd' => $protectedPassword['string'],
        'owner_id' => (int) TP_USER_ID,
        'creator_pwd' => $tpPassword,
        'email_body' => 'email_body_user_config_2',
        'send_email' => 1,
        'otp_provided_new_value' => 1,
        // Imports and their recoveries use the same pair, so keep any keys already distributed.
        'user_self_change' => 1,
        'final_special_after_generation' => $keySetupComplete ? 'none' : 'oauth2-key-setup',
    ], $SETTINGS);
}

/**
 * Log an exception from directory key setup without its stack trace or query arguments.
 *
 * @param string $operation A fixed diagnostic identifying the operation
 * @param Throwable $error The exception reported by that operation
 */
function logDirectoryKeySetupException(string $operation, Throwable $error): void
{
    error_log('TEAMPASS - ' . $operation . ' (' . get_class($error) . '): '
        . json_encode($error->getMessage(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
}

/**
 * Create all subtasks for a given action
 * @param string $action The action to be performed
 * @param int $totalElements Total number of elements to process
 * @param int $elementsPerIteration Number of elements per iteration
 * @param int $taskId The ID of the task
 */
function createAllSubTasks($action, $totalElements, $elementsPerIteration, $taskId) {
    // Calculate the number of iterations
    $iterations = ceil($totalElements / $elementsPerIteration);

    // Create the subtasks
    for ($i = 0; $i < $iterations; $i++) {
        DB::insert(prefixTable('background_subtasks'), [
            'task_id' => $taskId,
            'created_at' => time(),
            'task' => json_encode([
                "step" => $action,
                "index" => $i * $elementsPerIteration,
                "nb" => $elementsPerIteration,
            ]),
        ]);
    }
}

/**
 * Put a failed user key generation back in the queue, keeping every batch it completed.
 *
 * The account keeps its key pair: the batches already done stay valid and only the failed
 * or interrupted ones run again, with a fresh replay budget since this is an explicit retry.
 *
 * @param int $taskId ID of the "create_user_keys" task
 * @return void
 */
function requeueUserKeysTask(int $taskId): void
{
    DB::update(
        prefixTable('background_subtasks'),
        [
            'is_in_progress' => 0,
            'finished_at' => null,
            'status' => 'queued',
            'retry_count' => 0,
            'updated_at' => time(),
        ],
        'task_id = %i AND (status = %s OR is_in_progress = 1)',
        $taskId,
        'failed'
    );

    DB::update(
        prefixTable('background_tasks'),
        [
            'is_in_progress' => 0,
            'status' => 'queued',
            'finished_at' => null,
            'error_message' => null,
            'updated_at' => time(),
        ],
        'increment_id = %i',
        $taskId
    );
}

/**
 * Permeits to check the consistency of date versus columns definition
 *
 * @param string $table
 * @param array $dataFields
 * @return array
 */
function validateDataFields(
    string $table,
    array $dataFields
): array
{
    // Get table structure
    $result = DB::query(
        "SELECT `COLUMN_NAME`, `CHARACTER_MAXIMUM_LENGTH` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '%l' AND TABLE_NAME = '%l';",
        DB_NAME,
        $table
    );

    foreach ($result as $row) {
        $field = $row['COLUMN_NAME'];
        $maxLength = is_null($row['CHARACTER_MAXIMUM_LENGTH']) === false ? (int) $row['CHARACTER_MAXIMUM_LENGTH'] : '';

        if (isset($dataFields[$field]) === true && is_array($dataFields[$field]) === false && empty($maxLength) === false) {
            if (strlen((string) $dataFields[$field]) > $maxLength) {
                return [
                    'state' => false,
                    'field' => $field,
                    'maxLength' => $maxLength,
                    'currentLength' => strlen((string) $dataFields[$field]),
                ];
            }
        }
    }
    
    return [
        'state' => true,
        'message' => '',
    ];
}

/**
 * Adapt special characters sanitized during filter_var with option FILTER_SANITIZE_SPECIAL_CHARS operation
 *
 * @param string $string
 * @return string
 */
function filterVarBack(string $string): string
{
    $arr = [
        '&#060;' => '<',
        '&#062;' => '>',
        '&#034;' => '"',
        '&#039;' => "'",
        '&#038;' => '&',
    ];

    foreach ($arr as $key => $value) {
        $string = str_replace($key, $value, $string);
    }

    return $string;
}

/**
 * 
 */
function storeTask(
    string $taskName,
    int $user_id,
    int $is_personal_folder,
    int $folder_destination_id,
    int $item_id,
    string $object_keys,
    array $fields_keys = [],
    array $files_keys = []
)
{
    if (in_array($taskName, ['item_copy', 'new_item', 'update_item'])) {
        // Create process
        DB::insert(
            prefixTable('background_tasks'),
            array(
                'created_at' => time(),
                'process_type' => $taskName,
                'arguments' => json_encode([
                    'item_id' => $item_id,
                    'object_key' => $object_keys,
                    'author' => $user_id,
                ]),
                'item_id' => $item_id,
            )
        );
        $processId = DB::insertId();

        // Create tasks
        // 1- Create password sharekeys for users of this new ITEM
        DB::insert(
            prefixTable('background_subtasks'),
            array(
                'task_id' => $processId,
                'created_at' => time(),
                'task' => json_encode([
                    'step' => 'create_users_pwd_key',
                    'index' => 0,
                ]),
            )
        );

        // 2- Create fields sharekeys for users of this new ITEM
        DB::insert(
            prefixTable('background_subtasks'),
            array(
                'task_id' => $processId,
                'created_at' => time(),
                'task' => json_encode([
                    'step' => 'create_users_fields_key',
                    'index' => 0,
                    'fields_keys' => $fields_keys,
                ]),
            )
        );

        // 3- Create files sharekeys for users of this new ITEM
        DB::insert(
            prefixTable('background_subtasks'),
            array(
                'task_id' => $processId,
                'created_at' => time(),
                'task' => json_encode([
                    'step' => 'create_users_files_key',
                    'index' => 0,
                    'files_keys' => $files_keys,
                ]),
            )
        );
    }

    // Trigger immediate execution of the background handler
    triggerBackgroundHandler();
}

/**
 *
 */
function createTaskForItem(
    string $processType,
    string|array $taskName,
    int $itemId,
    int $userId,
    string $objectKey,
    int $parentId = -1,
    array $fields_keys = [],
    array $files_keys = []
)
{
    // 1- Create main process
    // ---
    
    // Create process
    DB::insert(
        prefixTable('background_tasks'),
        array(
            'created_at' => time(),
            'process_type' => $processType,
            'arguments' => json_encode([
                // FUNC-1 — the background fan-out distributes to ALL eligible users
                // (caller included) and now owns the deleteAll cleanup. The caller must
                // stay in the recipient set, otherwise deleteAll=true would wipe the
                // sharekey the synchronous caller-only pass just created. So we no longer
                // exclude the editor here (-1 = nobody excluded).
                'all_users_except_id' => -1,
                'item_id' => (int) $itemId,
                'object_key' => $objectKey,
                'author' => (int) $userId,
            ]),
            'item_id' => (int) $parentId !== -1 ?  $parentId : null,
        )
    );
    $processId = DB::insertId();

    // 2- Create expected tasks
    // ---
    if (is_array($taskName) === false) {
        $taskName = [$taskName];
    }
    foreach($taskName as $task) {
        if (WIP === true) error_log('createTaskForItem - task: '.$task);
        switch ($task) {
            case 'item_password':
                
                DB::insert(
                    prefixTable('background_subtasks'),
                    array(
                        'task_id' => $processId,
                        'created_at' => time(),
                        'task' => json_encode([
                            'step' => 'create_users_pwd_key',
                            'index' => 0,
                        ]),
                    )
                );

                break;
            case 'item_field':
                
                DB::insert(
                    prefixTable('background_subtasks'),
                    array(
                        'task_id' => $processId,
                        'created_at' => time(),
                        'task' => json_encode([
                            'step' => 'create_users_fields_key',
                            'index' => 0,
                            'fields_keys' => $fields_keys,
                        ]),
                    )
                );

                break;
            case 'item_file':

                DB::insert(
                    prefixTable('background_subtasks'),
                    array(
                        'task_id' => $processId,
                        'created_at' => time(),
                        'task' => json_encode([
                            'step' => 'create_users_files_key',
                            'index' => 0,
                            'files_keys' => $files_keys,
                        ]),
                    )
                );
                break;
            default:
                # code...
                break;
        }
    }

    // Trigger immediate execution of the background handler
    triggerBackgroundHandler();
}


function deleteProcessAndRelatedTasks(int $processId)
{
    // Delete process
    DB::delete(
        prefixTable('background_tasks'),
        'id=%i',
        $processId
    );

    // Delete tasks
    DB::delete(
        prefixTable('background_subtasks'),
        'task_id=%i',
        $processId
    );

}

/**
 * Return PHP binary path
 *
 * @return string
 */
function getPHPBinary(): string
{
    // 1. Admin override (highest priority).
    //    Useful under PHP-FPM where auto-detection may resolve to the php-fpm
    //    binary (non-interactive) instead of a usable CLI binary.
    if (class_exists('TeampassClasses\ConfigManager\ConfigManager') === true) {
        $configManager = new ConfigManager();
        $override = (string) ($configManager->getSetting('cli_php_binary_path') ?? '');
        // Checked here too: the value may have been stored before it was checked when saved
        if ($override !== '' && phpBinaryIsAcceptable($override, phpBinaryFoldersKeptOut($configManager->getAllSettings(), TEAMPASS_ROOT)) === true) {
            return $override;
        }
    }

    // 2. Symfony auto-detection (path only, no arguments).
    $phpBinaryFinder = new PhpExecutableFinder();
    $found = $phpBinaryFinder->find(false);

    // 3. If running under PHP-FPM, if nothing was found, or if the detected
    //    binary is a php-fpm binary, derive a CLI binary candidate list.
    $foundIsFpm = is_string($found) === true && stripos($found, 'fpm') !== false;
    if ($found === false || $foundIsFpm === true || PHP_SAPI === 'fpm-fcgi') {
        $candidates = [];
        if (is_string($found) === true && $found !== '') {
            // /usr/sbin/php-fpm8.2 -> /usr/sbin/php8.2 ; /usr/bin/php8.2-fpm -> /usr/bin/php8.2
            $derived = preg_replace('/php-?fpm/i', 'php', $found);
            if (is_string($derived) === true) {
                $candidates[] = $derived;
            }
        }
        $version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $candidates[] = PHP_BINDIR . '/php';
        $candidates[] = PHP_BINDIR . '/php' . $version;
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/bin/php' . $version;
        $candidates[] = '/usr/local/bin/php';
        $candidates[] = '/usr/local/bin/php' . $version;

        foreach ($candidates as $candidate) {
            if (stripos($candidate, 'fpm') === false
                && is_executable($candidate) === true
            ) {
                return $candidate;
            }
        }
    }

    // 4. Final fallback: the detected CLI binary if usable, otherwise 'php' from PATH.
    //    Never return the literal string 'false'.
    if (is_string($found) === true && $found !== '' && $foundIsFpm === false) {
        return $found;
    }
    return 'php';
}



/**
 * Delete unnecessary keys for personal items
 *
 * @param boolean $allUsers
 * @param integer $user_id
 * @return void
 */
function purgeUnnecessaryKeys(bool $allUsers = true, int $user_id=0)
{
    if ($allUsers === true) {
        // Load class DB
        if (class_exists('DB') === false) {
            loadClasses('DB');
        }

        $users = DB::query(
            'SELECT id
            FROM ' . prefixTable('users') . '
            WHERE id NOT IN ('.OTV_USER_ID.', '.TP_USER_ID.', '.SSH_USER_ID.', '.API_USER_ID.')
            ORDER BY login ASC'
        );
        foreach ($users as $user) {
            purgeUnnecessaryKeysForUser((int) $user['id']);
        }
    } else {
        purgeUnnecessaryKeysForUser((int) $user_id);
    }
}

/**
 * Delete unnecessary keys for personal items
 *
 * @param integer $user_id
 * @return void
 */
function purgeUnnecessaryKeysForUser(int $user_id=0)
{
    if ($user_id === 0) {
        return;
    }

    // Load class DB
    loadClasses('DB');

    // The owner of a personal item is the owner of the personal tree holding it, never its creator:
    // an item moved into a personal folder keeps the at_creation entry of whoever created it, and
    // narrowing by creator deleted the owner's own sharekey (#5493). Nothing is removed from an
    // item on which the owner holds no key, as another holder may be the last way to recover it.
    $personalItems = DB::queryFirstColumn(
        'SELECT i.id
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON n.id = i.id_tree
        INNER JOIN ' . prefixTable('nested_tree') . ' AS r ON n.nleft BETWEEN r.nleft AND r.nright
        INNER JOIN ' . prefixTable('sharekeys_items') . ' AS sk ON sk.object_id = i.id AND sk.user_id = %i AND sk.share_key != ""
        WHERE i.perso = 1 AND r.parent_id = 0 AND r.personal_folder = 1 AND r.title = %s',
        $user_id,
        (string) $user_id
    );
    if (count($personalItems) > 0) {
        $keep = [$user_id, TP_USER_ID, API_USER_ID, OTV_USER_ID, SSH_USER_ID];
        // Item keys
        DB::delete(
            prefixTable('sharekeys_items'),
            'object_id IN %li AND user_id NOT IN %ls',
            $personalItems,
            $keep
        );
        // Keys of the attached objects. Each table is keyed by its own object id, never the item id.
        // A foreign key is removed only from an object on which the owner holds a key too: holding
        // the item key does not prove the owner can read every field, file or passkey of it.
        $attachedObjects = [
            'sharekeys_files' => 'SELECT id FROM ' . prefixTable('files') . ' WHERE id_item IN %li',
            'sharekeys_fields' => 'SELECT id FROM ' . prefixTable('categories_items') . ' WHERE item_id IN %li',
            'sharekeys_logs' => 'SELECT increment_id FROM ' . prefixTable('log_items') . ' WHERE id_item IN %li',
            'sharekeys_webauthn' => 'SELECT id FROM ' . prefixTable('webauthn_credentials') . ' WHERE item_id IN %li',
        ];
        foreach ($attachedObjects as $sharekeysTable => $objectsQuery) {
            $ownerObjects = DB::queryFirstColumn(
                'SELECT object_id FROM ' . prefixTable($sharekeysTable) . '
                WHERE user_id = %i AND share_key != "" AND object_id IN (' . $objectsQuery . ')',
                $user_id,
                $personalItems
            );
            if (count($ownerObjects) > 0) {
                DB::delete(
                    prefixTable($sharekeysTable),
                    'object_id IN %li AND user_id NOT IN %ls',
                    $ownerObjects,
                    $keep
                );
            }
        }
    }
}

/**
 * Permits to load expected classes
 *
 * @param string $className
 * @return void
 */
function loadClasses(string $className = ''): void
{
    require_once __DIR__. '/../config/include.php';
    require_once __DIR__. '/../config/settings.php';
    require_once __DIR__.'/../vendor/autoload.php';

    // Load phpseclib v1 autoloader for backward compatibility
    // This allows CryptoManager to fall back to v1 API for decrypting old data
    require_once __DIR__ . '/../includes/libraries/phpseclibV1_autoload.php';

    if (defined('DB_PASSWD_CLEAR') === false) {
        define('DB_PASSWD_CLEAR', defuseReturnDecrypted(DB_PASSWD));
    }

    if (empty($className) === false) {
        // Load class DB
        if ((string) $className === 'DB') {
            //Connect to DB
            DB::$host = DB_HOST;
            DB::$user = DB_USER;
            DB::$password = DB_PASSWD_CLEAR;
            DB::$dbName = DB_NAME;
            DB::$port = DB_PORT;
            DB::$encoding = DB_ENCODING;
            DB::$ssl = DB_SSL;
            DB::$connect_options = DB_CONNECT_OPTIONS;
        }
    }
}

/**
 * Returns the page the user is visiting.
 *
 * @return string The page name
 */
function getCurrectPage($SETTINGS)
{
    
    $request = SymfonyRequest::createFromGlobals();

    // Parse the url
    parse_str(
        substr(
            (string) $request->getRequestUri(),
            strpos((string) $request->getRequestUri(), '?') + 1
        ),
        $result
    );

    return $result['page'];
}

/**
 * Permits to return value if set
 *
 * @param string|int $value
 * @param string|int|null $retFalse
 * @param string|int $retTrue
 * @return mixed
 */
function returnIfSet($value, $retFalse = '', $retTrue = null): mixed
{
    if (!empty($value)) {
        return is_null($retTrue) ? $value : $retTrue;
    }
    return $retFalse;
}


/**
 * Loads the emails templates catalog.
 *
 * Read once per request: the file is a plain array literal and is also needed
 * by Language, which keeps its own copy of the keys only.
 *
 * @return array<string, array<string, mixed>>
 */
function emailTemplatesCatalog(): array
{
    static $catalog = null;

    if ($catalog === null) {
        $file = TEAMPASS_APP . '/config/emails_templates.php';
        $catalog = file_exists($file) === true ? (array) require $file : [];
    }

    return $catalog;
}

/**
 * Resolves the subject line of an email template.
 *
 * Some emails historically prepend a literal prefix to the translated subject
 * (`TEAMPASS - `, `[Teampass] `). That prefix is part of the shipped default
 * only: as soon as an administrator customizes the subject they own the whole
 * line, prefix included, and nothing is added to what they typed.
 *
 * @param string $templateId Identifier from app/config/emails_templates.php.
 * @param object $lang       Language instance of the RECIPIENT.
 * @return string The subject to send, empty when the template has no subject.
 */
function getEmailTemplateSubject(string $templateId, $lang): string
{
    $catalog = emailTemplatesCatalog();
    if (isset($catalog[$templateId]) === false
        || empty($catalog[$templateId]['subject_key']) === true
    ) {
        return '';
    }

    $subjectKey = (string) $catalog[$templateId]['subject_key'];

    // Customized: sent as typed, no prefix.
    if ($lang->isCustomized($subjectKey) === true) {
        return (string) $lang->get($subjectKey);
    }

    return (string) ($catalog[$templateId]['subject_prefix'] ?? '')
        . (string) $lang->getShipped($subjectKey);
}

/**
 * SEnd email to user
 *
 * @param string $post_receipt
 * @param string $post_body
 * @param string $post_subject
 * @param array $post_replace
 * @param boolean $immediate_email
 * @param string $encryptedUserPassword
 * @param string $receiverName
 * @return string|null Encoded immediate result or enqueue error; null after a successful enqueue.
 */
function sendMailToUser(
    string $post_receipt,
    string $post_body,
    string $post_subject,
    array $post_replace,
    bool $immediate_email = false,
    $encryptedUserPassword = '',
    string $receiverName = ''
): ?string {
    global $SETTINGS;
    $emailSettings = new EmailSettings($SETTINGS);
    $emailService = new EmailService();
    $antiXss = new AntiXSS();

    // Sanitize inputs
    $post_receipt = filter_var($post_receipt, FILTER_SANITIZE_EMAIL);
    $post_subject = $antiXss->xss_clean($post_subject);
    $post_body = $antiXss->xss_clean($post_body);

    if (count($post_replace) > 0) {
        $post_body = str_replace(
            array_keys($post_replace),
            array_values($post_replace),
            $post_body
        );
    }

    // Remove newlines to prevent header injection
    $post_body = str_replace(array("\r", "\n"), '', $post_body);    

    if ($immediate_email === true) {
        // Send email
        $ret = $emailService->sendMail(
            $post_subject,
            $post_body,
            $post_receipt,
            $emailSettings,
            '',
            false
        );
    
        $ret = json_decode($ret, true);
    
        return prepareExchangedData(
            array(
                'error' => empty($ret['error']) === true ? false : true,
                'message' => $ret['message'],
            ),
            'encode'
        );
    } else {
        // Send through task handler
        $queued = prepareSendingEmail(
            $post_subject,
            $post_body,
            $post_receipt,
            $receiverName,
            $encryptedUserPassword,
        );
        if ($queued === false) {
            $language = new Language(SessionManager::getSession()->get('user-language') ?? ($SETTINGS['default_language'] ?? 'english'));
            return prepareExchangedData([
                'error' => true,
                'message' => $language->get('email_queue_failed'),
            ], 'encode');
        }
    }

    return null;
}

/**
 * Converts a password strengh value to zxcvbn level
 * 
 * @param integer $passwordStrength
 * 
 * @return integer
 */
function convertPasswordStrength($passwordStrength): int
{
    if ($passwordStrength === 0) {
        return TP_PW_STRENGTH_1;
    } else if ($passwordStrength === 1) {
        return TP_PW_STRENGTH_2;
    } else if ($passwordStrength === 2) {
        return TP_PW_STRENGTH_3;
    } else if ($passwordStrength === 3) {
        return TP_PW_STRENGTH_4;
    } else {
        return TP_PW_STRENGTH_5;
    }
}

/**
 * Check that a password is strong. The password needs to have at least :
 *   - length >= 8.
 *   - Uppercase and lowercase chars.
 *   - Number or special char.
 *   - Not contain username, name or mail part (of three characters or more).
 *   - Different from previous password.
 * 
 * @param string $password - Password to ckeck.
 * @return bool - true if the password is strong, false otherwise.
 */
function isPasswordStrong($password) {
    $session = SessionManager::getSession();

    // Password can't contain login, name or lastname
    $forbiddenWords = [
        $session->get('user-login'),
        $session->get('user-name'),
        $session->get('user-lastname'),
    ];

    // Cut out the email
    if ($email = $session->get('user-email')) {
        $emailParts = explode('@', $email);

        if (count($emailParts) === 2) {
            // Mail username (removed @domain.tld)
            $forbiddenWords[] = $emailParts[0];

            // Organisation name (removed username@ and .tld)
            $domain = explode('.', $emailParts[1]);
            if (count($domain) > 1)
                $forbiddenWords[] = $domain[0];
        }
    }

    // Search forbidden words in password
    if (passwordHoldsForbiddenWord((string) $password, $forbiddenWords) === true) {
        return false;
    }

    // Get password complexity
    $length = strlen($password);
    $hasUppercase = preg_match('/[A-Z]/', $password);
    $hasLowercase = preg_match('/[a-z]/', $password);
    $hasNumber = preg_match('/[0-9]/', $password);
    $hasSpecialChar = preg_match('/[\W_]/', $password);

    // Get current user hash
    $userHash = DB::queryFirstRow(
        "SELECT pw FROM " . prefixtable('users') . " WHERE id = %d;",
        $session->get('user-id')
    )['pw'];

    $passwordManager = new PasswordManager();
    
    return $length >= 8
           && $hasUppercase
           && $hasLowercase
           && ($hasNumber || $hasSpecialChar)
           && !$passwordManager->verifyPassword($userHash, $password);
}


/**
 * Converts a value to a string, handling various types and cases.
 *
 * @param mixed $value La valeur à convertir
 * @param string $default Valeur par défaut si la conversion n'est pas possible
 * @return string
 */
function safeString($value, string $default = ''): string
{
    // Simple cases
    if (is_string($value)) {
        return $value;
    }
    
    if (is_scalar($value)) {
        return (string) $value;
    }
    
    // Special cases
    if (is_null($value)) {
        return $default;
    }
    
    if (is_array($value)) {
        return empty($value) ? $default : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    
    if (is_object($value)) {
        // Vérifie si l'objet implémente __toString()
        if (method_exists($value, '__toString')) {
            return (string) $value;
        }
        
        // Alternative: serialize ou json selon le contexte
        return get_class($value) . (method_exists($value, 'getId') ? '#' . $value->getId() : '');
    }
    
    if (is_resource($value)) {
        return 'Resource#' . get_resource_id($value) . ' of type ' . get_resource_type($value);
    }
    
    // Cas par défaut
    return $default;
}

/**
 * Check if a user has access to a file
 *
 * @param integer $userId
 * @param integer $fileId
 * @return boolean
 */
function userHasAccessToFile(int $userId, int $fileId): bool
{
    // Check if user is admin
    // Refuse access if user does not exist and/or is admin
    $user = DB::queryFirstRow(
        'SELECT admin
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $userId
    );
    if (DB::count() === 0 || (int) $user['admin'] === 1) {
        return false;
    }

    // Get file info
    $file = DB::queryFirstRow(
        'SELECT f.id_item, i.id_tree
        FROM ' . prefixTable('files') . ' as f
        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = f.id_item
        WHERE f.id = %i AND f.confirmed = 1',
        $fileId
    );
    if (DB::count() === 0) {
        return false;
    }

    // Check if user has access to the item
    include_once __DIR__. '/items.queries.php';
    $itemAccess = getCurrentAccessRights(
        (int) filter_var($userId, FILTER_SANITIZE_NUMBER_INT),
        (int) filter_var($file['id_item'], FILTER_SANITIZE_NUMBER_INT),
        (int) filter_var($file['id_tree'], FILTER_SANITIZE_NUMBER_INT),
        (string) filter_var('show', FILTER_SANITIZE_SPECIAL_CHARS),
    );

    return $itemAccess['access'] === true;
}

/**
 * Check if a user has edit permission on a given item.
 *
 * @param integer $userId
 * @param integer $itemId
 * @param string $action 'edit' takes or refreshes the edition lock, as opening the
 *                       edit form does; '' only checks the rights
 * @return boolean
 */
function userCanEditItem(int $userId, int $itemId, string $action = 'edit'): bool
{
    $item = DB::queryFirstRow(
        'SELECT id_tree FROM ' . prefixTable('items') . ' WHERE id = %i',
        $itemId
    );
    if (DB::count() === 0) {
        return false;
    }

    // items.queries.php has top-level init code (echo, switch) for its own entry-point context.
    // Buffer its output to avoid corrupting the upload response.
    ob_start();
    include_once __DIR__ . '/items.queries.php';
    ob_end_clean();
    $access = getCurrentAccessRights(
        $userId,
        $itemId,
        (int) $item['id_tree'],
        $action
    );
    return $access['edit'] === true;
}

/**
 * Check if a user has access to a backup file
 *
 * @param integer $userId
 * @param string $file
 * @param string $key
 * @param string $keyTmp
 * @return boolean
 */
function userHasAccessToBackupFile(int $userId, string $file, string $key, string $keyTmp): bool
{
    $session = SessionManager::getSession();

    // Ensure session keys are ok
    if ($session->get('key') !== $key || $session->get('user-key_tmp') !== $keyTmp) {
        return false;
    }
    
    // Check if user is admin
    // Refuse access if user does not exist and/or is not admin
    $user = DB::queryFirstRow(
        'SELECT admin
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $userId
    );
    if (DB::count() === 0 || (int) $user['admin'] === 0) {
        return false;
    }
    
    // Ensure that user has performed the backup
    DB::queryFirstRow(
        'SELECT f.id
        FROM ' . prefixTable('log_system') . ' as f
        WHERE f.type = %s AND f.label = %s AND f.qui = %s AND f.field_1 = %s',
        'admin_action',
        'dataBase backup',
        (string) $userId,
        $file
    );
    if (DB::count() === 0) {
        return false;
    }

    return true;
}

/**
 * Ensure that personal items have only keys for their owner
 *
 * The owner is the user whose personal tree holds the item, not its creator: a shared item
 * moved into a personal folder keeps the at_creation entry of whoever created it, and
 * narrowing its keys to that creator deletes the owner's own key. Same owner rule as
 * restrictItemSharekeysToOwnerIfPersonal().
 *
 * @param integer $userId Owner of the personal tree holding the item
 * @param integer $itemId
 * @return boolean
 */
function EnsurePersonalItemHasOnlyKeysForOwner(int $userId, int $itemId): bool
{
    // Single query: verify user is not admin, item is personal, and userId owns the
    // personal tree the item sits in
    $check = DB::queryFirstRow(
        'SELECT 1
        FROM ' . prefixTable('users') . ' AS u
        JOIN ' . prefixTable('items') . ' AS i ON i.id = %i AND i.perso = 1
        JOIN ' . prefixTable('nested_tree') . ' AS folder ON folder.id = i.id_tree
        JOIN ' . prefixTable('nested_tree') . ' AS root
            ON root.personal_folder = 1 AND root.parent_id = 0
            AND folder.nleft >= root.nleft AND folder.nright <= root.nright
            AND root.title = %s
        WHERE u.id = %i AND u.admin = 0',
        $itemId,
        (string) $userId,
        $userId
    );
    if ($check === null) {
        return false;
    }

    // Never narrow the keys to an owner who lacks one of them: the object would be left
    // with the TP_USER recovery key alone and become unreadable to its owner.
    if (userHoldsEveryItemSharekey($itemId, $userId) === false) {
        return false;
    }

    try {
        DB::startTransaction();
        deleteForeignItemSharekeys($itemId, $userId);
        DB::commit();
    } catch (Exception $e) {
        DB::rollback();
        return false;
    }

    return true;
}

/**
 * Narrow an item to its new owner's keys while holding the same item lock as an attachment upload.
 *
 * The ordinary Web authorization checks must have run before calling this function.
 */
function moveSharedItemToPersonalFolderWithAttachmentLock(
    int $itemId,
    int $sourceFolderId,
    int $targetFolderId,
    int $ownerId
): void {
    DB::startTransaction();
    try {
        $folderId = DB::queryFirstField(
            'SELECT id_tree FROM ' . prefixTable('items') . '
            WHERE id = %i AND inactif = 0 AND (deleted_at IS NULL OR deleted_at = 0) FOR UPDATE',
            $itemId
        );
        if ($folderId === null || (int) $folderId !== $sourceFolderId) {
            throw new RuntimeException('The source item changed while preparing the move.');
        }

        // Single and bulk moves keep the same keys on every family: the owner's and those of
        // the system accounts. TP_USER_ID's is the recovery key of a personal object, without
        // which a key generation leaves the object on the previous key pair.
        deleteForeignItemSharekeys($itemId, $ownerId);
        DB::update(prefixTable('items'), [
            'id_tree' => $targetFolderId,
            'perso' => 1,
            'updated_at' => time(),
        ], 'id = %i', $itemId);
        DB::commit();
    } catch (Throwable $exception) {
        DB::rollback();
        throw $exception;
    }
}

/**
 * Delete every sharekey of an item and of its objects that does not belong to its owner.
 *
 * The keys of the TeamPass system accounts are kept, TP_USER_ID's above all: it is the
 * server-side recovery key every personal object must keep (SEC-8). Runs no transaction of its
 * own, so a caller can make it atomic with the change that makes the item personal.
 *
 * @param int $itemId  Item that is, or is becoming, personal
 * @param int $ownerId Owner of the personal folder holding the item
 *
 * @return void
 */
function deleteForeignItemSharekeys(int $itemId, int $ownerId): void
{
    $excludedUsers = [$ownerId, TP_USER_ID, API_USER_ID, OTV_USER_ID, SSH_USER_ID];

    DB::delete(
        prefixTable('sharekeys_items'),
        'object_id = %i AND user_id NOT IN %ls',
        $itemId,
        $excludedUsers
    );
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_files') . '
        WHERE object_id IN (SELECT id FROM ' . prefixTable('files') . ' WHERE id_item = %i) AND user_id NOT IN %ls',
        $itemId,
        $excludedUsers
    );
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_fields') . '
        WHERE object_id IN (SELECT id FROM ' . prefixTable('categories_items') . ' WHERE item_id = %i) AND user_id NOT IN %ls',
        $itemId,
        $excludedUsers
    );
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_logs') . '
        WHERE object_id IN (SELECT increment_id FROM ' . prefixTable('log_items') . ' WHERE id_item = %i) AND user_id NOT IN %ls',
        $itemId,
        $excludedUsers
    );
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_webauthn') . '
        WHERE object_id IN (SELECT id FROM ' . prefixTable('webauthn_credentials') . ' WHERE item_id = %i) AND user_id NOT IN %ls',
        $itemId,
        $excludedUsers
    );
}

/**
 * Narrow an item's keys to its owner when the item now sits in a personal folder.
 *
 * The background fan-out of a new or updated shared item distributes keys to every user. When
 * the item is moved into a personal folder before that task runs, the fan-out lands after the
 * move's own purge and hands the keys back to everyone. The fan-out calls this once it has
 * written, so whichever of the two finishes last, the item ends up with its owner's keys only.
 *
 * The owner is the personal root the folder sits in (its title is the owner id). An item flagged
 * personal outside any personal tree is left alone: an owner that cannot be resolved is never
 * guessed, the same rule as the repair tool.
 *
 * @param int $itemId Item whose keys were just distributed
 *
 * @return bool True when the item is personal and its foreign keys were removed
 */
function restrictItemSharekeysToOwnerIfPersonal(int $itemId): bool
{
    if ($itemId <= 0) {
        return false;
    }

    $personalRoot = DB::queryFirstRow(
        'SELECT root.title AS owner_id
        FROM ' . prefixTable('items') . ' AS item
        INNER JOIN ' . prefixTable('nested_tree') . ' AS folder ON (folder.id = item.id_tree)
        INNER JOIN ' . prefixTable('nested_tree') . ' AS root
            ON root.personal_folder = 1 AND root.parent_id = 0
            AND folder.nleft >= root.nleft AND folder.nright <= root.nright
        WHERE item.id = %i
        LIMIT 1',
        $itemId
    );
    if ($personalRoot === null || ctype_digit((string) $personalRoot['owner_id']) === false) {
        return false;
    }

    deleteForeignItemSharekeys($itemId, (int) $personalRoot['owner_id']);

    return true;
}

/**
 * Tell whether a user holds a sharekey on an item and on each of its encrypted objects.
 *
 * Checked before narrowing an item's keys to one user: if that user lacked one of them, the
 * object would be left with the TP_USER recovery key alone and become unreadable to its owner.
 * A missing key is usually transient — the background task has not distributed it yet.
 *
 * An item without a password needs no item key: clearing the password deletes every item
 * sharekey, and requiring one would block the narrowing of such an item forever.
 *
 * @param int $itemId Item
 * @param int $userId User who is to keep the keys
 *
 * @return bool
 */
function userHoldsEveryItemSharekey(int $itemId, int $userId): bool
{
    $missingItemKey = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('items') . ' AS item
        LEFT JOIN ' . prefixTable('sharekeys_items') . ' AS sharekey
            ON sharekey.object_id = item.id AND sharekey.user_id = %i AND sharekey.share_key != ""
        WHERE item.id = %i AND item.pw != "" AND sharekey.increment_id IS NULL',
        $userId,
        $itemId
    );
    if ((int) $missingItemKey > 0) {
        return false;
    }

    $missingFieldKeys = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('categories_items') . ' AS field
        LEFT JOIN ' . prefixTable('sharekeys_fields') . ' AS sharekey
            ON sharekey.object_id = field.id AND sharekey.user_id = %i AND sharekey.share_key != ""
        WHERE field.item_id = %i AND field.encryption_type != "not_set" AND sharekey.increment_id IS NULL',
        $userId,
        $itemId
    );
    if ((int) $missingFieldKeys > 0) {
        return false;
    }

    $missingFileKeys = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('files') . ' AS attachment
        LEFT JOIN ' . prefixTable('sharekeys_files') . ' AS sharekey
            ON sharekey.object_id = attachment.id AND sharekey.user_id = %i AND sharekey.share_key != ""
        WHERE attachment.id_item = %i AND attachment.status = %s AND sharekey.increment_id IS NULL',
        $userId,
        $itemId,
        TP_ENCRYPTION_NAME
    );
    if ((int) $missingFileKeys > 0) {
        return false;
    }

    $missingPasskeyKeys = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('webauthn_credentials') . ' AS credential
        LEFT JOIN ' . prefixTable('sharekeys_webauthn') . ' AS sharekey
            ON sharekey.object_id = credential.id AND sharekey.user_id = %i AND sharekey.share_key != ""
        WHERE credential.item_id = %i AND sharekey.increment_id IS NULL',
        $userId,
        $itemId
    );

    return (int) $missingPasskeyKeys === 0;
}

/**
 * Insert a new record in a table with an "is_current" flag.
 * This function ensures that only one record per user has the "is_current" flag set to true.
 * 
 * @param int $userId The ID of the user.
 * @param string $privateKey The private key to be inserted.
 * @return void
 */
function insertPrivateKeyWithCurrentFlag(int $userId, string $privateKey) {    
    $ownsTransaction = DB::transactionDepth() === 0;
    try {
        if ($ownsTransaction === true) {
            DB::startTransaction();
        }
        
        // Disable is_current for existing records of the user
        DB::update(
            prefixTable('user_private_keys'),
            array('is_current' => false),
            "user_id = %i AND is_current = %i",
            $userId,
            true
        );
        
        // Insert the new record
        DB::insert(
            prefixTable('user_private_keys'),
            array(
                'user_id' => $userId,
                'private_key' => $privateKey,
                'is_current' => true,
            )
        );
        
        if ($ownsTransaction === true) {
            DB::commit();
        }
        
    } catch (Exception $e) {
        if ($ownsTransaction === true) {
            DB::rollback();
        }
        throw $e;
    }
}

/**
 * Make users.private_key the current key of every account for which user_private_keys holds another one.
 *
 * Keys are read from user_private_keys since 3.1.6.4. Until then only users.private_key was read, and
 * several writers (password change, transparent recovery, new key pair) left the other table behind. An
 * account upgraded from there signed in with an older key, which did not open with its password (#5494).
 *
 * users.private_key is the reference: it is always written with users.public_key, which the sharekeys are
 * encrypted for. The key it replaces stays in the history (is_current = 0). The internal TP account is
 * checked with its own password instead, because migrate_tp_user_to_v3.php only updates user_private_keys.
 *
 * Replayable: an account already in order is not touched.
 *
 * @param array $SETTINGS Teampass settings
 *
 * @return int Number of accounts whose current key was replaced
 */
function restoreCurrentPrivateKeys(array $SETTINGS): int
{
    // A key saved from an empty one by 3.1.5 is a few bytes long: what user_private_keys holds is better.
    // CAST: the two tables do not always share their collation, and base64 is case-sensitive.
    $userIds = DB::queryFirstColumn(
        'SELECT DISTINCT u.id
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
        WHERE LENGTH(u.private_key) > 1000
        AND (pk.id IS NULL OR CAST(pk.private_key AS BINARY) <> CAST(u.private_key AS BINARY))
        ORDER BY u.id'
    );

    $restored = 0;
    foreach ($userIds as $userId) {
        $account = DB::queryFirstRow(
            'SELECT pw, public_key, private_key FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
        if ((int) $userId === (int) TP_USER_ID && tpPrivateKeyMustBeRestored($account, $SETTINGS) === false) {
            continue;
        }
        insertPrivateKeyWithCurrentFlag((int) $userId, (string) $account['private_key']);
        ++$restored;
    }

    return $restored;
}

/**
 * Is users.private_key the right key of the internal TP account, when its current one is not?
 *
 * @param array $account  pw, public_key and private_key columns of the account
 * @param array $SETTINGS Teampass settings
 *
 * @return bool
 */
function tpPrivateKeyMustBeRestored(array $account, array $SETTINGS): bool
{
    $publicKey = (string) $account['public_key'];

    try {
        if (privateKeyMatchesPublicKey(tpUserKeyDiagnosis($SETTINGS)['private_key'], $publicKey) === true) {
            return false;
        }
        $password = cryption((string) $account['pw'], '', 'decrypt', $SETTINGS);

        return $password['error'] === false && privateKeyMatchesPublicKey(
            (string) decryptPrivateKey((string) $password['string'], (string) $account['private_key']),
            $publicKey
        );
    } catch (Throwable $e) {
        // Unreadable instance key: the Tools page reports it and can rebuild the account's keys
        return false;
    }
}

/**
 * Does a private key open what is encrypted for a public key?
 *
 * One RSA round trip on a random probe.
 *
 * @param string $privateKey Private key in clear, as base64 encoded PEM
 * @param string $publicKey  Public key, as base64 encoded PEM
 *
 * @return bool False as well when one of them is empty or unreadable
 */
function privateKeyMatchesPublicKey(string $privateKey, string $publicKey): bool
{
    if ($privateKey === '' || $publicKey === '') {
        return false;
    }
    $probe = base64_encode(random_bytes(32));

    try {
        return hash_equals($probe, decryptUserObjectKey(encryptUserObjectKey($probe, $publicKey), $privateKey));
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Get the current (active) private key for a user from the user_private_keys table.
 *
 * @param int $userId The ID of the user.
 * @return string|null The encrypted private key, or null if not found.
 */
function getCurrentPrivateKey(int $userId): ?string {
    $row = DB::queryFirstRow(
        'SELECT private_key FROM ' . prefixTable('user_private_keys') . '
         WHERE user_id = %i AND is_current = %i',
        $userId,
        true
    );
    return $row ? $row['private_key'] : null;
}

/**
 * Check and migrate personal items at user login
 * After successful authentication and private key decryption
 *
 * @param int $userId User ID
 * @param string $privateKeyDecrypted Decrypted private key from login
 * @param string $passwordClear Clear user password
 * @return void
 */
function checkAndMigratePersonalItems($userId, $privateKeyDecrypted, $passwordClear) {
    $session = SessionManager::getSession();
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

    // 1. Check migration flag in users table
    $user = DB::queryFirstRow(
        "SELECT personal_items_migrated, login 
         FROM ".prefixTable('users')." 
         WHERE id = %i",
        $userId
    );
    
    if ((int) $user['personal_items_migrated'] === 1) {
        return; // Already migrated, nothing to do
    }
    
    // 2. Check if user actually has personal items to migrate
    $personalFolderId = personalRootFolderId((int) $userId);
    
    if ($personalFolderId === 0) {
        // User has no personal folder, mark as migrated
        DB::update(prefixTable('users'), [
            'personal_items_migrated' => 1
        ], ['id' => $userId]);
        return;
    }
    
    // 3. Count items to migrate
    // Get list of all personal subfolders
    $personalFoldersIds = $tree->getDescendants($personalFolderId, true, false, true);
    $itemsToMigrate = DB::query(
        "SELECT i.id
         FROM ".prefixTable('items')." i
         WHERE i.perso = 1 
         AND i.id_tree IN %li",
        $personalFoldersIds
    );
    
    $totalItems = count($itemsToMigrate);
    
    if ($totalItems == 0) {
        // No items to migrate, mark user as migrated
        DB::update(prefixTable('users'), [
            'personal_items_migrated' => 1
        ], ['id' => $userId]);
        return;
    }
    
    // A sign-in can go through without the private key (re-encryption dialog pending, keys being
    // generated...). Nothing can be migrated then: wait for a sign-in that holds the key (#5493).
    if (empty($privateKeyDecrypted) === true) {
        return;
    }

    // 4. Check if migration task already exists and is pending
    $existingTask = DB::queryFirstRow(
        "SELECT increment_id, status FROM ".prefixTable('background_tasks')."
         WHERE process_type = 'migrate_user_personal_items'
         AND item_id = %i
         AND status IN ('pending', 'in_progress')
         ORDER BY created_at DESC LIMIT 1",
        $userId
    );
    
    if ($existingTask) {
        // Migration already in progress
        $session->set('migration_personal_items_in_progress', true);
        return;
    }
    
    // 5. Create migration task
    createUserMigrationTask($userId, $privateKeyDecrypted, $passwordClear, json_encode($personalFoldersIds));
    
    // 6. Notify user
    $session->set('migration_personal_items_started', true);
    $session->set('migration_total_items', $totalItems);
}

/**
 * Check and trigger forced phpseclib v3 migration on user login
 *
 * This function triggers a complete migration of all user's sharekeys from
 * phpseclib v1 (SHA-1) to v3 (SHA-256) when FORCE_PHPSECLIBV3_MIGRATION is enabled.
 *
 * Unlike the progressive migration (which migrates on-access), this forces
 * migration of ALL sharekeys owned by the user at login time.
 *
 * @param int $userId User ID
 * @param string $privateKeyDecrypted Decrypted private key (base64)
 * @param string $passwordClear Clear user password
 * @return void
 */
function triggerPhpseclibV3MigrationOnLogin(int $userId, string $privateKeyDecrypted, string $passwordClear): void
{
    $session = SessionManager::getSession();

    // Check if user already completed forced migration
    $user = DB::queryFirstRow(
        "SELECT phpseclibv3_migration_completed, phpseclibv3_migration_task_id, encryption_version, login
         FROM " . prefixTable('users') . "
         WHERE id = %i",
        $userId
    );

    if ($user === null ||(int) $user['phpseclibv3_migration_completed'] === 1) {
        return; // Already migrated, nothing to do
    }

    // Check if user has other background tasks in progress or pending
    // We exclude 'user_build_cache_tree' and 'send_email' as they don't conflict
    // We search in the JSON arguments column for "user_id":$userId
    $existingTasks = DB::query(
        "SELECT increment_id, process_type, arguments FROM " . prefixTable('background_tasks') . "
         WHERE is_in_progress != -1
         AND process_type NOT IN ('user_build_cache_tree', 'send_email')"
    );

    foreach ($existingTasks as $task) {
        $arguments = json_decode($task['arguments'], true);
        if (isset($arguments['user_id']) && (int) $arguments['user_id'] === $userId) {
            // User has another task in progress, skip migration for now
            if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
                error_log('TEAMPASS phpseclibv3_migration - User ' . $userId . ' has other task (' . $task['process_type'] . ') in progress, skipping migration');
            }
            return;
        }
    }

    // Check if user's private key is already in v3
    // If encryption_version = 3, user keys are v3, only sharekeys need migration
    $userKeysV3 = ((int) $user['encryption_version'] === 3);

    // Count sharekeys to migrate (encryption_version = 1) for this user
    $sharekeys_tables = [
        'sharekeys_items',
        'sharekeys_logs',
        'sharekeys_fields',
        'sharekeys_files',
        'sharekeys_suggestions'
    ];

    $totalSharekeysToMigrate = 0;
    $sharekeysPerTable = [];

    foreach ($sharekeys_tables as $table) {
        $count = DB::queryFirstField(
            "SELECT COUNT(*) FROM " . prefixTable($table) . "
             WHERE user_id = %i AND encryption_version = 1",
            $userId
        );
        $sharekeysPerTable[$table] = (int) $count;
        $totalSharekeysToMigrate += (int) $count;
    }

    // If no sharekeys to migrate, mark as completed
    if ($totalSharekeysToMigrate === 0 && $userKeysV3) {
        DB::update(
            prefixTable('users'),
            ['phpseclibv3_migration_completed' => 1],
            'id = %i',
            $userId
        );
        return;
    }

    // Check if migration task already exists and is in progress
    $existingTask = DB::queryFirstRow(
        "SELECT increment_id, status FROM " . prefixTable('background_tasks') . "
         WHERE process_type = 'phpseclibv3_migration'
         AND item_id = %i
         AND status IN ('pending', 'in_progress')
         ORDER BY created_at DESC LIMIT 1",
        $userId
    );

    if ($existingTask) {
        // Migration already in progress
        $session->set('phpseclibv3_migration_in_progress', true);
        $session->set('phpseclibv3_migration_task_id', $existingTask['increment_id']);
        $session->set('phpseclibv3_migration_total', $totalSharekeysToMigrate);
        return;
    }

    // Create migration background task
    $taskId = createPhpseclibV3MigrationTask(
        $userId,
        $privateKeyDecrypted,
        $passwordClear,
        $sharekeysPerTable
    );

    // Set session variables for UI modal
    $session->set('phpseclibv3_migration_started', true);
    $session->set('phpseclibv3_migration_task_id', $taskId);
    $session->set('phpseclibv3_migration_total', $totalSharekeysToMigrate);

    // Log migration start
    if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
        error_log('TEAMPASS phpseclibv3_migration - User ' . $userId . ' (' . $user['login'] . ') - Starting forced migration for ' . $totalSharekeysToMigrate . ' sharekeys');
    }
}

/**
 * Create phpseclib v3 migration background task
 *
 * @param int $userId User ID
 * @param string $privateKeyDecrypted Decrypted private key (base64)
 * @param string $passwordClear Clear user password
 * @param array $sharekeysPerTable Array of sharekeys count per table
 * @return int Task ID
 */
function createPhpseclibV3MigrationTask(
    int $userId,
    string $privateKeyDecrypted,
    string $passwordClear,
    array $sharekeysPerTable
): int {
    // Create main background task
    DB::insert(
        prefixTable('background_tasks'),
        [
            'created_at' => time(),
            'process_type' => 'phpseclibv3_migration',
            'arguments' => json_encode([
                'user_id' => $userId,
                'user_pwd' => cryption($passwordClear, '', 'encrypt')['string'],
                'user_private_key' => cryption($privateKeyDecrypted, '', 'encrypt')['string'],
                'sharekeys_per_table' => $sharekeysPerTable,
            ]),
            'is_in_progress' => 0,
            'status' => 'pending',
            'item_id' => $userId // Use item_id to store user_id for filtering
        ]
    );

    $taskId = DB::insertId();

    // Create subtasks for each sharekeys table
    createPhpseclibV3MigrationSubTasks($taskId, $sharekeysPerTable, NUMBER_ITEMS_IN_BATCH);

    // Update user's migration status
    DB::update(
        prefixTable('users'),
        [
            'phpseclibv3_migration_task_id' => $taskId,
        ],
        'id = %i',
        $userId
    );

    return $taskId;
}

/**
 * Create subtasks for phpseclib v3 migration
 *
 * @param int $taskId Main task ID
 * @param array $sharekeysPerTable Sharekeys count per table
 * @param int $batchSize Number of sharekeys per subtask
 * @return void
 */
function createPhpseclibV3MigrationSubTasks(int $taskId, array $sharekeysPerTable, int $batchSize): void
{
    $subtaskOrder = 1;

    foreach ($sharekeysPerTable as $table => $count) {
        if ($count === 0) {
            continue; // Skip tables with no sharekeys to migrate
        }

        // Calculate number of batches needed
        $numBatches = (int) ceil($count / $batchSize);

        // Create subtasks for each batch
        // IMPORTANT: We don't use OFFSET anymore (always 0) because as sharekeys
        // are migrated, they disappear from WHERE encryption_version = 1
        for ($batch = 0; $batch < $numBatches; $batch++) {
            DB::insert(
                prefixTable('background_subtasks'),
                [
                    'task_id' => $taskId,
                    'task' => json_encode([
                        'step' => 'migrate_sharekeys_table',
                        'table' => $table,
                        'limit' => $batchSize,
                        'batch' => $batch + 1,
                        'total_batches' => $numBatches,
                    ]),
                    'is_in_progress' => 0,
                    'status' => 'pending',
                    'finished_at' => null,
                    'created_at' => time(),
                    'updated_at' => time(),
                ]
            );
            $subtaskOrder++;
        }
    }

    // Add final subtask to mark migration as completed
    DB::insert(
        prefixTable('background_subtasks'),
        [
            'task_id' => $taskId,
            'task' => json_encode([
                'step' => 'finalize_phpseclibv3_migration',
            ]),
            'is_in_progress' => 0,
            'status' => 'pending',
            'finished_at' => null,
            'updated_at' => time(),
            'created_at' => time(),
        ]
    );
}

/**
 * Create migration task for a specific user
 * 
 * @param int $userId User ID
 * @param string $privateKeyDecrypted Decrypted private key
 * @param string $passwordClear Clear user password
 * @param string $personalFolderIds
 * @return void
 */
function createUserMigrationTask($userId, $privateKeyDecrypted, $passwordClear, $personalFolderIds): void
{
    // Decrypt all personal items with this key
    // Launch the re-encryption process for personal items
    // Create process
    DB::insert(
        prefixTable('background_tasks'),
        array(
            'created_at' => time(),
            'process_type' => 'migrate_user_personal_items',
            'arguments' => json_encode([
                'user_id' => (int) $userId,
                'user_pwd' => cryption($passwordClear, '','encrypt')['string'],
                'user_private_key' => cryption($privateKeyDecrypted, '','encrypt')['string'],
                'personal_folders_ids' => $personalFolderIds,
            ]),
            'is_in_progress' => 0,
            'status' => 'pending',
            'item_id' => $userId // Use item_id to store user_id for easy filtering
        )
    );
    $processId = DB::insertId();

    // Create tasks
    createUserMigrationSubTasks($processId, NUMBER_ITEMS_IN_BATCH);

    // update user's new status
    DB::update(
        prefixTable('users'),
        [
            'is_ready_for_usage' => 0,
            'ongoing_process_id' => $processId,
        ],
        'id=%i',
        $userId
    );
}

function createUserMigrationSubTasks($processId, $nbItemsToTreat): void
{
    // Prepare the subtask queries
    $queries = [
        'user-personal-items-migration-step10' => 'SELECT * FROM ' . prefixTable('items'),

        'user-personal-items-migration-step20' => 'SELECT * FROM ' . prefixTable('log_items') . 
                    ' WHERE raison LIKE "at_pw :%" AND encryption_type = "teampass_aes"',

        'user-personal-items-migration-step30' => 'SELECT * FROM ' . prefixTable('categories_items') . 
                    ' WHERE encryption_type = "teampass_aes"',

        'user-personal-items-migration-step40' => 'SELECT * FROM ' . prefixTable('suggestion'),

        'user-personal-items-migration-step50' => 'SELECT * FROM ' . prefixTable('files') . ' AS f
                        INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = f.id_item
                        WHERE f.status = "' . TP_ENCRYPTION_NAME . '"'
    ];

    // Perform loop on $queries to create sub-tasks
    foreach ($queries as $step => $query) {
        DB::query($query);
        createAllSubTasks($step, DB::count(), $nbItemsToTreat, $processId);
    }

    // Create subtask for step final
    DB::insert(
        prefixTable('background_subtasks'),
        array(
            'task_id' => $processId,
            'created_at' => time(),
            'task' => json_encode([
                'step' => 'user-personal-items-migration-step-final',
            ]),
        )
    );
}

/**
 * Add or update an item in user's latest items list (FIFO on recency).
 *
 * Feeds both Quick access tabs: `accessed_at` orders "Recent", `access_count`
 * orders "Most used". The count is maintained here rather than aggregated from
 * `log_items` because that table's index leads with `id_item`, so a per-user
 * GROUP BY would degrade into a full scan of the largest table of the schema.
 *
 * @param int $userId User ID
 * @param int $itemId Item ID to add
 * @return void
 */
function updateUserLatestItems(int $userId, int $itemId): void
{
    // 1. Insert or update the item with current timestamp, and count the access
    DB::query(
        'INSERT INTO ' . prefixTable('users_latest_items') . ' (user_id, item_id, accessed_at, access_count)
        VALUES (%i, %i, NOW(), 1)
        ON DUPLICATE KEY UPDATE accessed_at = NOW(), access_count = access_count + 1',
        $userId,
        $itemId
    );

    // 2. Keep only the most recent items (delete older ones). The window is larger
    // than what the panel displays so "Most used" ranks over a meaningful history
    // instead of over the handful of items just opened.
    DB::query(
        'DELETE FROM ' . prefixTable('users_latest_items') . '
        WHERE user_id = %i
        AND increment_id NOT IN (
            SELECT increment_id FROM (
                SELECT increment_id
                FROM ' . prefixTable('users_latest_items') . '
                WHERE user_id = %i
                ORDER BY accessed_at DESC
                LIMIT ' . QUICK_ACCESS_HISTORY_SIZE . '
            ) AS keep_items
        )',
        $userId,
        $userId
    );
}

/**
 * Get complete user data with all relational tables
 * 
 * @param string $login User login
 * @param int|null $userId User ID (alternative to login)
 * @return array|null User data or null if not found
 */
function getUserCompleteData($login = null, $userId = null)
{
    if (empty($login) && empty($userId)) {
        return null;
    }
    
    // Build WHERE clause
    if (!empty($login)) {
        $whereClause = 'u.login = %s AND u.deleted_at IS NULL';
        $whereParam = $login;
    } else {
        $whereClause = 'u.id = %i AND u.deleted_at IS NULL';
        $whereParam = $userId;
    }
    
    // Get user with all related data
    // Note: pk.private_key overrides u.private_key (from users table) to read from user_private_keys
    // Use subqueries for aggregations to avoid GROUP BY on the main query
    // This ensures compatibility with MySQL ONLY_FULL_GROUP_BY mode
    $data = DB::queryFirstRow(
        'SELECT u.*,
         pk.private_key AS private_key,
         a.value AS api_key, a.enabled AS api_enabled, a.allowed_folders as api_allowed_folders, a.allowed_to_create as api_allowed_to_create, a.allowed_to_read as api_allowed_to_read, a.allowed_to_update as api_allowed_to_update , a.allowed_to_delete as api_allowed_to_delete,
         agg_groups.groupes_visibles,
         agg_gforbid.groupes_interdits,
         agg_roles.fonction_id,
         agg_roles.roles_from_ad_groups,
         agg_latest.latest_items
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
        LEFT JOIN ' . prefixTable('api') . ' AS a ON (u.id = a.user_id)
        LEFT JOIN (
            SELECT user_id, GROUP_CONCAT(group_id ORDER BY group_id SEPARATOR ";") AS groupes_visibles
            FROM ' . prefixTable('users_groups') . '
            GROUP BY user_id
        ) agg_groups ON agg_groups.user_id = u.id
        LEFT JOIN (
            SELECT user_id, GROUP_CONCAT(group_id ORDER BY group_id SEPARATOR ";") AS groupes_interdits
            FROM ' . prefixTable('users_groups_forbidden') . '
            GROUP BY user_id
        ) agg_gforbid ON agg_gforbid.user_id = u.id
        LEFT JOIN (
            SELECT user_id,
                GROUP_CONCAT(DISTINCT CASE WHEN source = "manual" THEN role_id END ORDER BY role_id SEPARATOR ";") AS fonction_id,
                GROUP_CONCAT(DISTINCT CASE WHEN source IN ("ad", "oauth2") THEN role_id END ORDER BY role_id SEPARATOR ";") AS roles_from_ad_groups
            FROM ' . prefixTable('users_roles') . '
            GROUP BY user_id
        ) agg_roles ON agg_roles.user_id = u.id
        LEFT JOIN (
            SELECT user_id, GROUP_CONCAT(item_id ORDER BY accessed_at DESC SEPARATOR ";") AS latest_items
            FROM ' . prefixTable('users_latest_items') . '
            GROUP BY user_id
        ) agg_latest ON agg_latest.user_id = u.id
        WHERE ' . $whereClause,
        $whereParam
    );
    
    // Ensure empty strings instead of NULL for concatenated fields
    if ($data) {
        $data['groupes_visibles'] = $data['groupes_visibles'] ?? '';
        $data['groupes_interdits'] = $data['groupes_interdits'] ?? '';
        $data['fonction_id'] = $data['fonction_id'] ?? '';
        $data['roles_from_ad_groups'] = $data['roles_from_ad_groups'] ?? '';
        $data['latest_items'] = $data['latest_items'] ?? '';
    }
    
    return $data;
}




// ----------------------
// Users Groups
// ----------------------
/**
 * Add a group to user's accessible groups
 */
function addUserGroup(int $userId, int $groupId): void
{
    DB::query(
        'INSERT IGNORE INTO ' . prefixTable('users_groups') . ' (user_id, group_id)
        VALUES (%i, %i)',
        $userId,
        $groupId
    );
}

/**
 * Remove a group from user's accessible groups
 */
function removeUserGroup(int $userId, int $groupId): void
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_groups') . '
        WHERE user_id = %i AND group_id = %i',
        $userId,
        $groupId
    );
}

/**
 * Replace all user's groups with a new list
 * 
 * @param int $userId User ID
 * @param array $groupIds Array of group IDs
 */
function setUserGroups(int $userId, array $groupIds): void
{
    // Delete all existing groups
    DB::query(
        'DELETE FROM ' . prefixTable('users_groups') . ' WHERE user_id = %i',
        $userId
    );
    
    // Insert new groups
    foreach ($groupIds as $groupId) {
        if (!empty($groupId) && is_numeric($groupId)) {
            addUserGroup($userId, (int) $groupId);
        }
    }
}

/**
 * Get all user's accessible groups
 * 
 * @return array Array of group IDs
 */
function getUserGroups(int $userId): array
{
    $result = DB::query(
        'SELECT group_id FROM ' . prefixTable('users_groups') . ' 
        WHERE user_id = %i ORDER BY group_id',
        $userId
    );
    return array_column($result, 'group_id');
}
// --<

// ----------------------
// Users Groups Forbidden
// ----------------------
/**
 * Add a forbidden group to user
 */
function addUserForbiddenGroup(int $userId, int $groupId): void
{
    DB::query(
        'INSERT IGNORE INTO ' . prefixTable('users_groups_forbidden') . ' (user_id, group_id)
        VALUES (%i, %i)',
        $userId,
        $groupId
    );
}

/**
 * Remove a forbidden group from user
 */
function removeUserForbiddenGroup(int $userId, int $groupId): void
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_groups_forbidden') . '
        WHERE user_id = %i AND group_id = %i',
        $userId,
        $groupId
    );
}

/**
 * Replace all user's forbidden groups
 */
function setUserForbiddenGroups(int $userId, array $groupIds): void
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_groups_forbidden') . ' WHERE user_id = %i',
        $userId
    );
    
    foreach ($groupIds as $groupId) {
        if (!empty($groupId) && is_numeric($groupId)) {
            addUserForbiddenGroup($userId, (int) $groupId);
        }
    }
}

/**
 * Get all user's forbidden groups
 */
function getUserForbiddenGroups(int $userId): array
{
    $result = DB::query(
        'SELECT group_id FROM ' . prefixTable('users_groups_forbidden') . ' 
        WHERE user_id = %i ORDER BY group_id',
        $userId
    );
    return array_column($result, 'group_id');
}
// ---<

// ----------------------
// Users Roles
// ----------------------
/**
 * Add a role to user
 * 
 * @param string $source 'manual', 'ad', 'ldap', 'oauth2'
 */
function addUserRole(int $userId, int $roleId, string $source = 'manual'): void
{
    DB::query(
        'INSERT IGNORE INTO ' . prefixTable('users_roles') . ' (user_id, role_id, source)
        VALUES (%i, %i, %s)',
        $userId,
        $roleId,
        $source
    );
}

/**
 * Remove a role from user
 */
function removeUserRole(int $userId, int $roleId, string $source = 'manual'): void
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_roles') . '
        WHERE user_id = %i AND role_id = %i AND source = %s',
        $userId,
        $roleId,
        $source
    );
}

/**
 * Remove all roles of a specific source
 */
function removeUserRolesBySource(int $userId, string $source): void
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_roles') . '
        WHERE user_id = %i AND source = %s',
        $userId,
        $source
    );
}

/**
 * Replace all user's roles for a specific source
 * 
 * @param string $source 'manual', 'ad', 'ldap', 'oauth2'
 */
function setUserRoles(int $userId, array $roleIds, string $source = 'manual'): void
{
    // Delete existing roles for this source
    removeUserRolesBySource($userId, $source);
    
    // Insert new roles
    foreach ($roleIds as $roleId) {
        if (!empty($roleId) && is_numeric($roleId)) {
            addUserRole($userId, (int) $roleId, $source);
        }
    }
}

/**
 * List the custom fields with their visibility for a user holding the given roles.
 *
 * @param string $userRoles Role ids separated by ';'
 *
 * @return array<int, array{id: int, title: string, visible: bool}>
 */
function customFieldsWithVisibility(string $userRoles): array
{
    return array_map(
        static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'visible' => customFieldIsVisibleToRoles((string) $row['role_visibility'], $userRoles),
        ],
        DB::query('SELECT id, title, role_visibility FROM ' . prefixTable('categories') . ' WHERE parent_id != %i', 0)
    );
}

/**
 * List the ids of the custom fields visible to a user holding the given roles.
 *
 * @param string $userRoles Role ids separated by ';'
 *
 * @return int[]
 */
function customFieldsVisibleIds(string $userRoles): array
{
    return array_column(
        array_filter(
            customFieldsWithVisibility($userRoles),
            static fn (array $field): bool => $field['visible'] === true
        ),
        'id'
    );
}

/**
 * Get all user's roles by source
 * 
 * @param string|null $source Filter by source, null = all sources
 */
function getUserRoles(int $userId, ?string $source = null): array
{
    if ($source !== null) {
        $result = DB::query(
            'SELECT role_id FROM ' . prefixTable('users_roles') . ' 
            WHERE user_id = %i AND source = %s ORDER BY role_id',
            $userId,
            $source
        );
    } else {
        $result = DB::query(
            'SELECT role_id FROM ' . prefixTable('users_roles') . ' 
            WHERE user_id = %i ORDER BY role_id',
            $userId
        );
    }
    return array_column($result, 'role_id');
}
// ---<

// ----------------------
// Users Favorites
// ----------------------
/**
 * Tell whether a user may bookmark an item.
 *
 * Same predicate as the Favourites list and the Quick access "starred" tab:
 * active item, readable folder, per-item user and role restrictions.
 *
 * @param int $userId User adding the bookmark.
 * @param int $itemId Item to bookmark.
 *
 * @return bool True when the item may be bookmarked.
 */
function favouriteItemIsReadable(int $userId, int $itemId): bool
{
    if ($userId <= 0 || $itemId <= 0) {
        return false;
    }

    return DB::queryFirstField(
        'SELECT i.id FROM ' . prefixTable('items') . ' AS i
        WHERE i.id = %i AND i.inactif = %i AND i.deleted_at IS NULL
            AND ' . securityPostureItemAccessSql($userId, 'i'),
        $itemId,
        0
    ) !== null;
}

/**
 * Serialize all bookmark mutations for an account, including bulk cleanup.
 * The callback checks current permissions after any lock wait, before writing.
 *
 * @param callable():?bool $operation Return null on denial, true on a change.
 */
function mutateUserFavorites(int $userId, callable $operation): ?bool
{
    DB::startTransaction();
    try {
        $account = DB::queryFirstField(
            'SELECT id FROM ' . prefixTable('users') . ' WHERE id = %i AND disabled = 0 AND deleted_at IS NULL AND admin = 0 FOR UPDATE',
            $userId
        );
        $changed = $account === null ? null : $operation();
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }

    if ($changed === true) {
        // The preference is committed. A disconnected daemon must never turn success into failure.
        try {
            emitWebSocketEvent('user_favorites_changed', 'user', $userId, []);
        } catch (Throwable $e) {
            error_log('Favorite notification failed (' . get_class($e) . ')');
        }
    }
    return $changed;
}

/** Apply an explicit preference from either web surface. Stale bookmarks are removable. */
function changeWebFavorite(int $userId, int $itemId, bool $add): ?bool
{
    return mutateUserFavorites($userId, static function () use ($userId, $itemId, $add): ?bool {
        if ($itemId <= 0 || ($add && !favouriteItemIsReadable($userId, $itemId))) {
            return null;
        }
        return $add ? addUserFavorite($userId, $itemId) : removeUserFavorite($userId, $itemId);
    });
}

/** Remove only unavailable rows identified under the same lock as single-item writes. */
function cleanUnavailableFavorites(int $userId): ?bool
{
    return mutateUserFavorites($userId, static function () use ($userId): bool {
        $ids = DB::queryFirstColumn(
            'SELECT f.increment_id FROM ' . prefixTable('users_favorites') . ' AS f
             LEFT JOIN ' . prefixTable('items') . ' AS i ON i.id = f.item_id
                 AND i.inactif = 0 AND i.deleted_at IS NULL AND ' . securityPostureItemAccessSql($userId, 'i') . '
             WHERE f.user_id = %i AND i.id IS NULL',
            $userId
        );
        if ($ids === []) {
            return false;
        }
        DB::query('DELETE FROM %b WHERE user_id = %i AND increment_id IN %li',
            prefixTable('users_favorites'), $userId, array_map('intval', $ids));
        return DB::affectedRows() > 0;
    });
}

/** Insert once, preserving the original time on retries. */
function addUserFavorite(int $userId, int $itemId): bool
{
    DB::query(
        'INSERT IGNORE INTO ' . prefixTable('users_favorites') . ' (user_id, item_id)
        VALUES (%i, %i)',
        $userId,
        $itemId
    );
    if (DB::affectedRows() === 1) {
        return true;
    }
    if (!isUserFavorite($userId, $itemId)) {
        throw new RuntimeException('Unable to store favorite.');
    }
    return false;
}

/** Remove only this user's bookmark, reporting whether it existed. */
function removeUserFavorite(int $userId, int $itemId): bool
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_favorites') . '
        WHERE user_id = %i AND item_id = %i',
        $userId,
        $itemId
    );
    return DB::affectedRows() > 0;
}

/**
 * Toggle favorite (add if not exists, remove if exists)
 */
function toggleUserFavorite(int $userId, int $itemId): bool
{
    $exists = DB::queryFirstRow(
        'SELECT increment_id FROM ' . prefixTable('users_favorites') . '
        WHERE user_id = %i AND item_id = %i',
        $userId,
        $itemId
    );
    
    if ($exists) {
        removeUserFavorite($userId, $itemId);
        return false; // Removed
    } else {
        addUserFavorite($userId, $itemId);
        return true; // Added
    }
}

/**
 * Replace all user's favorites
 */
function setUserFavorites(int $userId, array $itemIds): void
{
    DB::query(
        'DELETE FROM ' . prefixTable('users_favorites') . ' WHERE user_id = %i',
        $userId
    );
    
    foreach ($itemIds as $itemId) {
        if (!empty($itemId) && is_numeric($itemId)) {
            addUserFavorite($userId, (int) $itemId);
        }
    }
}

/**
 * Get all user's favorites
 */
function getUserFavorites(int $userId): array
{
    $result = DB::query(
        'SELECT item_id FROM ' . prefixTable('users_favorites') . ' 
        WHERE user_id = %i ORDER BY created_at DESC',
        $userId
    );
    return array_column($result, 'item_id');
}

/** One indexed lookup for a page of already authorized items, regardless of the client. */
function userFavoriteLookup(int $userId, array $itemIds): array
{
    if ($itemIds === []) {
        return [];
    }
    return array_fill_keys(DB::queryFirstColumn(
        'SELECT item_id FROM %b WHERE user_id = %i AND item_id IN %li',
        prefixTable('users_favorites'), $userId, $itemIds
    ), true);
}

/** Reconcile web views without reading item details or exposing unavailable bookmark IDs. */
function webFavoriteSnapshot(int $userId): array
{
    $rows = DB::query(
        'SELECT i.id FROM ' . prefixTable('users_favorites') . ' f
        LEFT JOIN ' . prefixTable('items') . ' i ON i.id = f.item_id AND i.inactif = 0 AND i.deleted_at IS NULL
            AND ' . securityPostureItemAccessSql($userId, 'i') . '
        WHERE f.user_id = %i ORDER BY f.created_at DESC, f.increment_id DESC',
        $userId
    );
    return ['ids' => array_values(array_map('intval', array_filter(array_column($rows, 'id')))), 'total' => count($rows)];
}

/**
 * Check if item is in user's favorites
 */
function isUserFavorite(int $userId, int $itemId): bool
{
    $result = DB::queryFirstRow(
        'SELECT increment_id FROM ' . prefixTable('users_favorites') . '
        WHERE user_id = %i AND item_id = %i',
        $userId,
        $itemId
    );
    return !empty($result);
}
// ---<

/**
 * Sanitizes specific fields from a data array using a mapping of fields and filters.
 *
 * @param array $rawData The source array containing raw input data.
 * @param array $inputsDefinition Associative array mapping field names to their filters (e.g., ['login' => 'trim|escape']).
 * @return array The original array merged with the sanitized values.
 */
function sanitizeData(array $rawData, array $inputsDefinition): array
{
    $fieldsToProcess = [];
    $filters = [];

    // Extract only the values we want to sanitize based on the definition
    foreach ($inputsDefinition as $field => $filter) {
        $fieldsToProcess[$field] = isset($rawData[$field]) ? $rawData[$field] : '';
        $filters[$field] = $filter;
    }

    // Perform sanitization and merge back into the original data set
    // This ensures non-sanitized fields remain untouched
    return array_merge(
        $rawData,
        dataSanitizer($fieldsToProcess, $filters)
    );
}


// <--
/**
 * Get or regenerate temporary key based on lifetime
 * Creates a new key if current one is older than lifetime, otherwise returns existing key
 * 
 * @param int $userId User ID
 * @param int $lifetimeSeconds Key lifetime in seconds (default: 3600 = 1 hour)
 * 
 * @return string Valid temporary key (existing or newly generated)
 */
function getOrRotateKeyTempo(int $userId, int $lifetimeSeconds = 3600): string
{
    $userData = DB::queryFirstRow(
        'SELECT key_tempo, key_tempo_created_at FROM %l WHERE id=%i',
        prefixTable('users'),
        $userId
    );
    
    // No key exists or no timestamp - generate new one
    if (!$userData || empty($userData['key_tempo']) || $userData['key_tempo_created_at'] === null) {
        return generateNewKeyTempo($userId);
    }
    
    // Check if key is expired
    $age = time() - (int)$userData['key_tempo_created_at'];
    
    if ($age > $lifetimeSeconds) {
        // Key expired - generate new one
        return generateNewKeyTempo($userId);
    }
    
    // Key still valid - return existing
    return $userData['key_tempo'];
}

/**
 * Generate a new temporary key with timestamp
 * 
 * @param int $userId User ID
 * 
 * @return string Generated key
 */
function generateNewKeyTempo(int $userId): string
{
    $keyTempo = bin2hex(random_bytes(16));
    $createdAt = time();
    
    DB::update(
        prefixTable('users'),
        [
            'key_tempo' => $keyTempo,
            'key_tempo_created_at' => $createdAt
        ],
        'id=%i',
        $userId
    );
    
    return $keyTempo;
}
// -->

/**
 * Trigger the background tasks handler manually.
 *
 * This function creates a trigger file to notify a running handler that new
 * urgent tasks have been added. The running handler will detect this file
 * and extend its drain time to process the new tasks immediately.
 *
 * If no handler is currently running, a new one will be spawned.
 *
 * @return void
 */
function triggerBackgroundHandler(): void
{
    tpWriteBackgroundTasksTrigger();

    // Launch the handler as a fully detached background process.
    // If the launch primitive is disabled (disable_functions, e.g. Docker), the
    // trigger file is already written above and a cron job running
    // background_tasks___handler.php will pick it up.
    tpSpawnDetachedPhpScript(__DIR__ . '/../scripts/background_tasks___handler.php');
}

/**
 * Tell a running background tasks handler that new work is queued, without
 * spawning any process.
 *
 * The handler polls this file while it drains its pool and, once the file is
 * consumed, keeps launching tasks even past its drain window. A worker uses it
 * alone: the handler that launched it still holds the process lock.
 *
 * @return bool False when the trigger file could not be written
 */
function tpWriteBackgroundTasksTrigger(): bool
{
    // Determine trigger file path
    $triggerFile = defined('TASKS_TRIGGER_FILE') && TASKS_TRIGGER_FILE !== ''
        ? TASKS_TRIGGER_FILE
        : (defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/logs/teampass_background_tasks.trigger' : __DIR__ . '/../../storage/logs/teampass_background_tasks.trigger');

    // Create/touch the trigger file to notify running handler
    // The file content includes timestamp for debugging purposes.
    // A failure here usually means the web server user cannot write to
    // storage/logs, which also prevents the handler from acquiring its lock
    // file (background tasks then never run). Surface it via error_log() so the
    // misconfiguration is not silently ignored.
    // A competing producer is already signalling work; do not report contention
    // as a directory-permission error or wait for it in the web request.
    $triggerWouldBlock = false;
    if (tpWriteRuntimeFile($triggerFile, (string) time(), $triggerWouldBlock) === false) {
        if ($triggerWouldBlock === false) {
            error_log(
                'Teampass: cannot write background tasks trigger file "' . $triggerFile
                . '" - check that the web server user can write to this directory.'
            );
            return false;
        }
    }

    return true;
}

/**
 * Start a PHP CLI script as a fire-and-forget background process.
 *
 * Linux/macOS: exec() with output sent to /dev/null and a trailing "&". Symfony
 * Process is not used because Process::start() creates pipes for stdout/stderr:
 * when the parent request ends and the pipes are closed, the child receives
 * SIGPIPE and dies silently on the first write (log, error, etc.).
 *
 * Windows: the Unix redirection and "&" mean nothing to cmd.exe, and every
 * console program started from a process without a console opens a visible
 * window. proc_open() with an argument array bypasses cmd.exe, and
 * create_no_window gives the child a hidden console that the processes it
 * starts in turn (the handler's workers) inherit, so nothing flashes on screen.
 * The process resource is deliberately not closed: proc_close() would wait for
 * the child, while the resource destructor does not.
 *
 * @param string $script Absolute path of the PHP script to run.
 * @return bool True when the process was started, false when the launch
 *              primitive is disabled or failed.
 */
function tpSpawnDetachedPhpScript(string $script): bool
{
    if (PHP_OS_FAMILY === 'Windows') {
        if (function_exists('proc_open') === false) {
            return false;
        }
        $process = @proc_open(
            [getPHPBinary(), $script],
            [
                0 => ['file', 'NUL', 'r'],
                1 => ['file', 'NUL', 'w'],
                2 => ['file', 'NUL', 'w'],
            ],
            $pipes,
            null,
            null,
            ['bypass_shell' => true, 'create_no_window' => true]
        );
        return is_resource($process);
    }

    if (function_exists('exec') === false) {
        return false;
    }
    exec(
        escapeshellarg(getPHPBinary()) . ' ' . escapeshellarg($script) . ' > /dev/null 2>&1 &',
        $output,
        $returnCode
    );
    return $returnCode === 0;
}

/**
 * Invalidate all API session material for a user.
 *
 * Revokes every live per-token session in teampass_api_sessions (revoked_at) so
 * the matching JWTs are rejected on every API endpoint, and clears the legacy
 * single-row teampass_api session fields used by tokens issued before the
 * per-token table existed. The permanent API configuration (permissions and API
 * key) is left untouched.
 *
 * @param integer $userId User identifier whose API sessions must be revoked.
 * @return void
 */
function tpInvalidateUserApiSession(int $userId): void
{
    if ($userId <= 0) {
        return;
    }

    // Revoke every live per-token session (current model used by JWT validation)
    DB::update(
        prefixTable('api_sessions'),
        ['revoked_at' => time()],
        'user_id = %i AND revoked_at IS NULL',
        $userId
    );

    releaseApiSessionLeases($userId);

    // Clear the legacy single-row session (tokens issued before api_sessions existed)
    DB::update(
        prefixTable('api'),
        array(
            'encrypted_private_key' => null,
            'session_key_salt' => null,
            'session_key' => null,
            'session_aes_key' => null,
            'timestamp' => '',
        ),
        'user_id = %i',
        $userId
    );
}

/**
 * End every web and API session of a user whose password was replaced by someone else.
 *
 * Same effect as an administrator disconnect: clearing key_tempo makes PerformChecks reject
 * every open web session of the account, whatever its session id. Used after a password
 * recovery and after a key generation for another account (GHSA-p84q-3h9h-qvh6).
 *
 * @param integer $userId User whose sessions must end.
 * @return void
 */
function tpRevokeUserSessions(int $userId): void
{
    if ($userId <= 0) {
        return;
    }

    DB::update(
        prefixTable('users'),
        [
            'key_tempo' => '',
            'timestamp' => '',
            'session_end' => '',
        ],
        'id = %i',
        $userId
    );

    tpInvalidateUserApiSession($userId);
}

/**
 * Keep the current web session after its user changed their own password, and end the others.
 *
 * TeamPass allows one web session per account, so the only other holder of a live session is
 * whoever shares this one's id (a stolen cookie). Regenerating the id and destroying the old
 * one evicts them while the user keeps working: the session data, its key included, moves to
 * the new id. API sessions are revoked (GHSA-p84q-3h9h-qvh6).
 *
 * @param integer $userId User who changed their password.
 * @return void
 */
function tpRenewSessionAfterPasswordChange(int $userId): void
{
    SessionManager::getSession()->migrate(true);

    tpInvalidateUserApiSession($userId);
}

/**
 * Flush the HTTP response to the client and free the PHP-FPM worker early.
 *
 * Under PHP-FPM, fastcgi_finish_request() sends the buffered response to the
 * client and ends the request, while the script keeps running for any trailing
 * work (PHP shutdown, session write, cleanup). The worker is returned to the
 * pool sooner, lowering perceived latency on hot paths.
 *
 * It is a no-op under Apache mod_php (the function does not exist) and when the
 * 'enable_fastcgi_finish_request' admin setting is disabled.
 *
 * IMPORTANT: call this only AFTER the full response has been echoed — any output
 * produced after the call is not delivered to the client.
 *
 * @return bool True if the response was flushed, false otherwise.
 */
function tpFinishRequestEarly(): bool
{
    if (function_exists('fastcgi_finish_request') === false) {
        return false;
    }

    // Honor the admin toggle (enabled by default when the setting is absent).
    if (class_exists('TeampassClasses\ConfigManager\ConfigManager') === true) {
        $configManager = new ConfigManager();
        $enabled = $configManager->getSetting('enable_fastcgi_finish_request');
        if ($enabled !== null && (int) $enabled !== 1) {
            return false;
        }
    }

    fastcgi_finish_request();
    return true;
}

/**
 * Queue a real-time event without performing durable notification delivery.
 *
 * Internal low-level channel helper. Business notification producers should
 * call tpNotifyUser() so persistence, idempotency, and future channel choices
 * remain centralized.
 */
function tpQueueWebSocketEvent(
    string $eventType,
    string $targetType,
    ?int $targetId,
    array $payload,
    ?int $excludeUserId = null
): bool {
    // Validate target type
    if (!in_array($targetType, ['user', 'folder', 'kb', 'broadcast'], true)) {
        error_log("tpQueueWebSocketEvent: Invalid target type '{$targetType}'");
        return false;
    }

    // Cache the setting for the lifetime of this request. Publication fan-out
    // can target many users and must not issue one misc lookup per recipient.
    static $wsEnabled = null;
    if ($wsEnabled === null) {
        try {
            $wsEnabled = DB::queryFirstField(
                'SELECT valeur FROM %l WHERE intitule = %s',
                prefixTable('misc'),
                'websocket_enabled'
            ) === '1';
        } catch (Exception $e) {
            $wsEnabled = false;
        }
    }
    if ($wsEnabled !== true) {
        return false;
    }

    // Add exclude_user_id to payload if specified
    if ($excludeUserId !== null) {
        $payload['exclude_user_id'] = $excludeUserId;
    }

    // Add timestamp to payload
    $payload['server_timestamp'] = time();

    try {
        DB::insert(
            prefixTable('websocket_events'),
            [
                'event_type' => $eventType,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]
        );

        return true;

    } catch (Exception $e) {
        error_log("tpQueueWebSocketEvent: Failed to insert event - " . $e->getMessage());
        return false;
    }
}

/**
 * Emit a WebSocket event and persist it when it is a whitelisted user event.
 *
 * Kept as the compatibility entry point for existing emitters. New durable
 * business notifications should use tpNotifyUser().
 */
function emitWebSocketEvent(
    string $eventType,
    string $targetType,
    ?int $targetId,
    array $payload,
    ?int $excludeUserId = null
): bool {
    // D2 — Notification centre: persist whitelisted user-target events in the
    // user's inbox. Runs before the WebSocket gate on purpose: the inbox works
    // even when the WebSocket daemon is disabled.
    require_once __DIR__ . '/notifications.functions.php';
    if (notificationShouldPersist($eventType, $targetType, $targetId) === true) {
        tpPersistUserNotification($eventType, (int) $targetId, $payload);
    }

    return tpQueueWebSocketEvent($eventType, $targetType, $targetId, $payload, $excludeUserId);
}

/**
 * Check whether the persistent in-app channel is enabled for this request.
 */
function tpNotificationCenterIsEnabled(): bool
{
    static $enabled = null;
    if ($enabled !== null) {
        return $enabled;
    }

    try {
        $enabled = DB::queryFirstField(
            'SELECT valeur FROM %l WHERE intitule = %s',
            prefixTable('misc'),
            'notification_center_enabled'
        ) === '1';
    } catch (Throwable $e) {
        $enabled = false;
    }

    return $enabled;
}

/**
 * Persist a user notification in the notification-centre inbox (D2).
 *
 * No-op when the feature is disabled or the table does not exist yet
 * (pre-upgrade). Keeps only the latest 50 notifications per user.
 *
 * @param string $eventType Whitelisted event type (see notificationPersistableEvents())
 * @param int    $userId    Target user id
 * @param array  $payload   Raw event payload (sanitized before storage)
 * @param string|null $dedupeKey Optional stable idempotency key (max 120 chars)
 * @return bool True when a new row was stored, false when disabled or duplicate
 */
function tpPersistUserNotification(
    string $eventType,
    int $userId,
    array $payload,
    ?string $dedupeKey = null
): bool
{
    if ($userId <= 0) {
        return false;
    }

    require_once __DIR__ . '/notifications.functions.php';

    try {
        if (tpNotificationCenterIsEnabled() !== true) {
            return false;
        }

        $row = [
            'user_id' => $userId,
            'created_at' => time(),
            'event_type' => $eventType,
            'payload' => json_encode(
                notificationSanitizePayload($eventType, $payload),
                JSON_UNESCAPED_UNICODE
            ),
            'is_read' => 0,
        ];

        $dedupeKey = $dedupeKey !== null ? substr(trim($dedupeKey), 0, 120) : null;
        if ($dedupeKey !== null && $dedupeKey !== '') {
            $row['dedupe_key'] = $dedupeKey;
            DB::insertIgnore(prefixTable('user_notifications'), $row);
            if (DB::affectedRows() === 0) {
                return false;
            }
        } else {
            DB::insert(prefixTable('user_notifications'), $row);
        }

        // Prune: keep the latest 50 rows for this user.
        $pruneBelow = DB::queryFirstField(
            'SELECT increment_id FROM ' . prefixTable('user_notifications') . '
            WHERE user_id = %i ORDER BY increment_id DESC LIMIT 1 OFFSET 49',
            $userId
        );
        if ($pruneBelow !== null) {
            DB::query(
                'DELETE FROM ' . prefixTable('user_notifications') . '
                WHERE user_id = %i AND increment_id < %i',
                $userId,
                (int) $pruneBelow
            );
        }

        return true;
    } catch (Exception $e) {
        // Table might not exist yet (before migration) — never break the caller.
        return false;
    }
}

/**
 * Dispatch a durable user notification through the currently supported
 * channels. The business event has a channel-neutral entry point so future
 * per-user preferences can decide whether in-app, email, or both are used.
 *
 * For now, the persistent in-app channel is authoritative and WebSocket is a
 * best-effort live refresh. Duplicate events are neither stored nor broadcast.
 *
 * @param string $eventType Persistable event type
 * @param int $userId Target user id
 * @param array $payload Raw payload, sanitized before storage
 * @param string $dedupeKey Stable idempotency key
 * @return bool True when a new notification was stored
 */
function tpNotifyUser(string $eventType, int $userId, array $payload, string $dedupeKey): bool
{
    require_once __DIR__ . '/notifications.functions.php';
    if (notificationShouldPersist($eventType, 'user', $userId) !== true) {
        return false;
    }

    // Sanitize once here so both channels carry exactly the same whitelisted
    // payload: the live WebSocket copy must never expose more than what is
    // stored. tpPersistUserNotification() sanitizes again, which is idempotent.
    $payload = notificationSanitizePayload($eventType, $payload);

    if (tpPersistUserNotification($eventType, $userId, $payload, $dedupeKey) !== true) {
        return false;
    }

    tpQueueWebSocketEvent($eventType, 'user', $userId, $payload);

    return true;
}

/**
 * Remove password-expiry notifications from earlier password-policy cycles.
 *
 * @param int      $userId          Target local user
 * @param int|null $currentExpiresAt Current cycle expiry, or null to clear all
 */
function tpClearObsoleteLocalPasswordExpiryNotifications(int $userId, ?int $currentExpiresAt): void
{
    if ($userId <= 0 || tpNotificationCenterIsEnabled() !== true) {
        return;
    }

    try {
        if ($currentExpiresAt === null || $currentExpiresAt <= 0) {
            DB::delete(
                prefixTable('user_notifications'),
                'user_id = %i AND event_type = %s',
                $userId,
                'local_password_expiring'
            );
            return;
        }

        // The prefix contains `_`, a LIKE wildcard: escape it (and `%`) so the
        // pattern only ever matches the current cycle's own keys.
        $dedupePrefix = str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\%', '\_'],
            'local_password_expiry:' . $currentExpiresAt . ':'
        );
        DB::query(
            'DELETE FROM ' . prefixTable('user_notifications') . '
            WHERE user_id = %i
            AND event_type = %s
            AND (dedupe_key IS NULL OR dedupe_key NOT LIKE %s)',
            $userId,
            'local_password_expiring',
            $dedupePrefix . '%'
        );
    } catch (Exception $e) {
        // Pre-upgrade schemas do not have dedupe_key yet. Never break login.
    }
}

/**
 * Notify one local user when their TeamPass password reaches a warning
 * milestone. Administrators are intentionally included; directory and OAuth
 * accounts are explicitly excluded by auth_type.
 */
function tpNotifyLocalPasswordExpiry(
    int $userId,
    string $authType,
    int $lastPasswordChange,
    int $passwordLifetimeDays,
    int $daysRemaining
): bool {
    if ($userId <= 0 || tpNotificationCenterIsEnabled() !== true) {
        return false;
    }

    static $systemAccountIds = null;
    if ($systemAccountIds === null) {
        $systemAccountIds = teampassGetSystemAccountIds();
    }
    if (in_array($userId, $systemAccountIds, true)) {
        return false;
    }

    if ($authType !== 'local' || $passwordLifetimeDays <= 0 || $lastPasswordChange <= 0) {
        tpClearObsoleteLocalPasswordExpiryNotifications($userId, null);
        return false;
    }

    require_once __DIR__ . '/notifications.functions.php';

    $expiresAt = $lastPasswordChange + ($passwordLifetimeDays * TP_ONE_DAY_SECONDS);
    tpClearObsoleteLocalPasswordExpiryNotifications($userId, $expiresAt);

    $threshold = notificationPasswordExpiryThreshold($daysRemaining);
    if ($threshold === null) {
        return false;
    }

    return tpNotifyUser(
        'local_password_expiring',
        $userId,
        [
            'days_remaining' => max(0, $daysRemaining),
            'threshold' => $threshold,
            'expires_at' => $expiresAt,
        ],
        notificationPasswordExpiryDedupeKey($expiresAt, $threshold)
    );
}

/**
 * Emit a WebSocket event for item operations
 *
 * Convenience wrapper for item-related events.
 *
 * @param string $action Action performed: 'created', 'updated', 'deleted', 'copied'
 * @param int $itemId The item ID
 * @param int $folderId The folder ID containing the item
 * @param string $label The item label
 * @param string $userLogin The user who performed the action
 * @param int|null $excludeUserId User to exclude from notification
 * @param bool $invalidateFolderOnly Send a folder refresh without item metadata
 * @return bool True if event was queued
 */
function emitItemEvent(
    string $action,
    int $itemId,
    int $folderId,
    string $label,
    string $userLogin,
    ?int $excludeUserId = null,
    bool $invalidateFolderOnly = false
): bool {
    if ($invalidateFolderOnly) {
        return emitWebSocketEvent('folder_items_changed', 'folder', $folderId, ['folder_id' => $folderId], $excludeUserId);
    }

    $eventType = 'item_' . $action;

    $payload = [
        'item_id' => $itemId,
        'folder_id' => $folderId,
        'label' => $label,
        $action . '_by' => $userLogin,
    ];

    return emitWebSocketEvent($eventType, 'folder', $folderId, $payload, $excludeUserId);
}

/**
 * Build a friendly user display name, falling back to the TeamPass login.
 */
function teampassBuildUserDisplayName(string $name, string $lastname, string $fallbackLogin): string
{
    $displayName = trim(trim($name) . ' ' . trim($lastname));
    $displayName = preg_replace('/\s+/', ' ', $displayName) ?? '';

    return $displayName !== '' ? $displayName : $fallbackLogin;
}

/**
 * Resolve a user's display name from the users table for WebSocket payloads.
 */
function teampassGetUserDisplayNameForPayload(int $userId, string $fallbackLogin): string
{
    if ($userId <= 0) {
        return $fallbackLogin;
    }

    try {
        $user = DB::queryFirstRow(
            'SELECT login, name, lastname FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
    } catch (Exception $e) {
        return $fallbackLogin;
    }

    if (is_array($user) === false) {
        return $fallbackLogin;
    }

    return teampassBuildUserDisplayName(
        (string) ($user['name'] ?? ''),
        (string) ($user['lastname'] ?? ''),
        (string) ($user['login'] ?? $fallbackLogin)
    );
}

/**
 * Emit a WebSocket event for item edition lock changes
 *
 * Notifies folder subscribers when an item is being edited or released.
 *
 * @param string $action 'started' or 'stopped'
 * @param int $itemId The item ID
 * @param int $folderId The folder ID containing the item
 * @param string $userLogin The user who locked/unlocked
 * @param int $userId The user ID who locked/unlocked
 * @return bool True if event was queued
 */
function emitEditionLockEvent(
    string $action,
    int $itemId,
    int $folderId,
    string $userLogin,
    int $userId
): bool {
    $eventType = 'item_edition_' . $action;
    $userDisplayName = teampassGetUserDisplayNameForPayload($userId, $userLogin);

    $payload = [
        'item_id' => $itemId,
        'folder_id' => $folderId,
        'user_login' => $userLogin,
        'user_display_name' => $userDisplayName,
        'user_id' => $userId,
    ];

    // For 'started', exclude the user who locked (they know they're editing)
    $excludeUserId = ($action === 'started') ? $userId : null;

    return emitWebSocketEvent($eventType, 'folder', $folderId, $payload, $excludeUserId);
}

/**
 * Emit a WebSocket event for knowledge base operations.
 *
 * @param string $action Action performed: 'created', 'updated', or 'deleted'
 * @param int $kbId Knowledge base article ID
 * @param string $label Article label
 * @param string $userLogin User who performed the action
 * @param int|null $excludeUserId User to exclude from notification
 * @return bool True if event was queued
 */
function emitKbEvent(
    string $action,
    int $kbId,
    string $label,
    string $userLogin,
    ?int $excludeUserId = null
): bool {
    $eventType = 'kb_' . $action;

    $payload = [
        'kb_id' => $kbId,
        'label' => $label,
        $action . '_by' => $userLogin,
    ];

    return emitWebSocketEvent($eventType, 'kb', null, $payload, $excludeUserId);
}

/**
 * Queue the knowledge-base publication fan-out as a background task.
 *
 * The recipient list is the whole non-administrator user base, so the fan-out
 * must not run in the HTTP thread: a large installation would issue thousands
 * of statements inside the article save and risk the FPM request timeout.
 * Delivery stays idempotent (dedupe key), so a re-run stores nothing twice.
 *
 * @param int    $kbId     Newly created article id
 * @param string $label    Public article label
 * @param int    $authorId Author, excluded from the fan-out
 *
 * @return bool True when the task was queued
 */
function tpQueueKnowledgeBasePublicationNotification(int $kbId, string $label, int $authorId): bool
{
    if ($kbId <= 0 || tpNotificationCenterIsEnabled() !== true) {
        return false;
    }

    $arguments = json_encode(
        [
            'kb_id' => $kbId,
            'label' => mb_substr($label, 0, 200),
            'author_id' => $authorId,
        ],
        JSON_UNESCAPED_SLASHES
    );
    if (is_string($arguments) === false) {
        error_log('tpQueueKnowledgeBasePublicationNotification: unable to encode arguments for article ' . $kbId);
        return false;
    }

    try {
        DB::insert(
            prefixTable('background_tasks'),
            [
                'created_at' => (string) time(),
                'process_type' => 'kb_publication_notifications',
                'arguments' => $arguments,
                'is_in_progress' => 0,
                'status' => 'new',
            ]
        );
    } catch (Throwable $e) {
        error_log('tpQueueKnowledgeBasePublicationNotification: unable to queue - ' . $e->getMessage());
        return false;
    }

    triggerBackgroundHandler();

    return true;
}

/**
 * Fan out a newly published knowledge-base article to active non-admin users.
 *
 * Runs in the background worker (queued by
 * tpQueueKnowledgeBasePublicationNotification()), never in a request thread.
 * The author is excluded because the publication is their own action. System,
 * disabled, not yet provisioned, and deleted accounts never receive
 * user-facing notifications.
 *
 * @return int Number of newly persisted user notifications
 */
function tpNotifyKnowledgeBasePublication(int $kbId, string $label, int $authorId): int
{
    if ($kbId <= 0 || tpNotificationCenterIsEnabled() !== true) {
        return 0;
    }

    $excludedIds = array_values(array_unique(array_merge(
        teampassGetSystemAccountIds(),
        $authorId > 0 ? [$authorId] : []
    )));

    try {
        $sql = 'SELECT id
            FROM ' . prefixTable('users') . '
            WHERE admin = 0
            AND disabled = 0
            AND is_ready_for_usage = 1
            AND (deleted_at IS NULL OR deleted_at = "" OR deleted_at = 0)';
        if (count($excludedIds) > 0) {
            $sql .= ' AND id NOT IN %li';
            $users = DB::query($sql, $excludedIds);
        } else {
            $users = DB::query($sql);
        }
    } catch (Exception $e) {
        error_log('tpNotifyKnowledgeBasePublication: recipient lookup failed - ' . $e->getMessage());
        return 0;
    }

    require_once __DIR__ . '/notifications.functions.php';
    $stored = 0;
    $dedupeKey = notificationKbPublicationDedupeKey($kbId);
    foreach ($users as $user) {
        $recipientId = (int) ($user['id'] ?? 0);
        if (tpNotifyUser(
            'kb_article_created',
            $recipientId,
            ['kb_id' => $kbId, 'label' => $label],
            $dedupeKey
        ) === true) {
            $stored++;
        }
    }

    return $stored;
}

/**
 * Notify every active administrator that a scheduled or externalized backup
 * failed. Internal service accounts are excluded and each failure/type pair
 * is persisted at most once, even if a task or scheduler preflight is retried.
 *
 * @return int Number of newly persisted administrator notifications
 */
function tpNotifyBackupFailure(int|string $failureId, string $backupType, string $message): int
{
    if (trim((string) $failureId) === '' || tpNotificationCenterIsEnabled() !== true) {
        return 0;
    }

    try {
        $backupType = $backupType === 'externalized' ? 'externalized' : 'scheduled';
        $excludedIds = teampassGetSystemAccountIds();
        $sql = 'SELECT id
            FROM ' . prefixTable('users') . '
            WHERE admin = %i
            AND disabled = %i
            AND (deleted_at IS NULL OR deleted_at = "" OR deleted_at = 0)';
        if (count($excludedIds) > 0) {
            $sql .= ' AND id NOT IN %li';
            $admins = DB::query($sql, 1, 0, $excludedIds);
        } else {
            $admins = DB::query($sql, 1, 0);
        }
    } catch (Throwable $e) {
        error_log('tpNotifyBackupFailure: administrator lookup failed - ' . $e->getMessage());
        return 0;
    }

    require_once __DIR__ . '/notifications.functions.php';
    $payload = ['backup_type' => $backupType, 'message' => $message];
    $stored = 0;
    $dedupeKey = notificationBackupFailureDedupeKey($failureId, $backupType);
    foreach ($admins as $admin) {
        $recipientId = (int) ($admin['id'] ?? 0);
        try {
            if (tpNotifyUser('backup_failed', $recipientId, $payload, $dedupeKey) === true) {
                $stored++;
            }
        } catch (Throwable $e) {
            // A notification must never interfere with backup failure handling.
            error_log('tpNotifyBackupFailure: delivery failed - ' . $e->getMessage());
        }
    }

    return $stored;
}

/**
 * Emit a WebSocket event for knowledge base edition lock changes.
 *
 * @param string $action 'started' or 'stopped'
 * @param int $kbId Knowledge base article ID
 * @param string $userLogin The user who locked/unlocked
 * @param int $userId The user ID who locked/unlocked
 * @return bool True if event was queued
 */
function emitKbEditionLockEvent(
    string $action,
    int $kbId,
    string $userLogin,
    int $userId
): bool {
    $eventType = 'kb_edition_' . $action;
    $userDisplayName = teampassGetUserDisplayNameForPayload($userId, $userLogin);

    $payload = [
        'kb_id' => $kbId,
        'user_login' => $userLogin,
        'user_display_name' => $userDisplayName,
        'user_id' => $userId,
    ];

    $excludeUserId = ($action === 'started') ? $userId : null;

    return emitWebSocketEvent($eventType, 'kb', null, $payload, $excludeUserId);
}

/**
 * Get the folder ID (id_tree) of an item
 *
 * @param int $itemId The item ID
 * @return int|null The folder ID or null if not found
 */
function getItemFolderIdFromDb(int $itemId): ?int
{
    $item = DB::queryFirstRow(
        'SELECT id_tree FROM %l WHERE id = %i',
        prefixTable('items'),
        $itemId
    );
    return $item ? (int) $item['id_tree'] : null;
}

/**
 * Emit a WebSocket event for folder operations
 *
 * Convenience wrapper for folder-related events.
 *
 * @param string $action Action performed: 'created', 'updated', 'deleted'
 * @param int $folderId The folder ID
 * @param string $title The folder title
 * @param string $userLogin The user who performed the action
 * @param int|null $parentId Parent folder ID (for created events)
 * @param int|null $excludeUserId User to exclude from notification
 * @return bool True if event was queued
 */
function emitFolderEvent(
    string $action,
    int $folderId,
    string $title,
    string $userLogin,
    ?int $parentId = null,
    ?int $excludeUserId = null
): bool {
    $eventType = 'folder_' . $action;

    $payload = [
        'folder_id' => $folderId,
        'title' => $title,
        $action . '_by' => $userLogin,
    ];

    if ($parentId !== null) {
        $payload['parent_id'] = $parentId;
    }

    // For folder events, broadcast to parent folder subscribers
    $targetFolderId = $parentId ?? $folderId;

    return emitWebSocketEvent($eventType, 'folder', $targetFolderId, $payload, $excludeUserId);
}

/**
 * Emit a WebSocket event for task progress
 *
 * Used to notify users about long-running background tasks.
 *
 * @param int $userId Target user ID
 * @param string $taskId Unique task identifier
 * @param string $taskType Type of task (encryption, import, export, ldap_sync, etc.)
 * @param int $progress Current progress count
 * @param int $total Total items to process
 * @param string $status Status: 'in_progress', 'completed', 'failed'
 * @param string|null $message Optional status message
 * @return bool True if event was queued
 */
function emitTaskProgress(
    int $userId,
    string $taskId,
    string $taskType,
    int $progress,
    int $total,
    string $status = 'in_progress',
    ?string $message = null
): bool {
    $eventType = $status === 'in_progress' ? 'task_progress' : 'task_completed';

    $payload = [
        'task_id' => $taskId,
        'task_type' => $taskType,
        'progress' => $progress,
        'total' => $total,
        'status' => $status,
        'percent' => $total > 0 ? round(($progress / $total) * 100, 1) : 0,
    ];

    if ($message !== null) {
        $payload['message'] = $message;
    }

    return emitWebSocketEvent($eventType, 'user', $userId, $payload);
}

/** Generate a WebSocket bootstrap credential for the current authenticated HTTP login. */
function generateWebSocketToken(int $userId, int $validitySeconds = 60): ?string
{
    try {
        $session = SessionManager::getSession();
        $key = $session->get('key');
        if ((int) $session->get('user-id') !== $userId || !is_string($key) || $key === '') {
            return null;
        }
        $user = webSocketActiveHttpUser($userId);
        if ($user === null || !hash_equals((string) $user['key_tempo'], $key)) {
            return null;
        }
        if ((int) DB::queryFirstField('SELECT valeur FROM %l WHERE intitule = %s', prefixTable('misc'), 'websocket_enabled') !== 1) {
            return null;
        }

        DB::query(
            'DELETE FROM %l WHERE user_id = %i AND (used = 1 OR expires_at < NOW())',
            prefixTable('websocket_tokens'),
            $userId
        );
        return issueWebSocketSessionToken($user, $validitySeconds);
    } catch (Exception $exception) {
        error_log('TeamPass could not issue a WebSocket bootstrap credential.');
        return null;
    }
}

/**
 * Load the DataTables translation catalog shipped for a TeamPass language.
 *
 * Most pages hand DataTables a `language: { url: ... }` and let the browser
 * fetch the catalog. That form cannot override a single message, so pages that
 * need their own "empty table" text read the catalog server-side instead and
 * inline it. This helper is that read, in one place.
 *
 * The language name is reduced with basename() and framed by a fixed directory
 * and extension, so a tampered session value can only ever miss and fall back
 * to English.
 *
 * @param string      $language           TeamPass language name (e.g. 'french')
 * @param string|null $emptyTableMessage  Replaces sEmptyTable when provided
 *
 * @return array<string, mixed> Catalog ready to be passed to DataTables
 */
function teampassDataTablesLanguage(string $language, ?string $emptyTableMessage = null): array
{
    $directory = TEAMPASS_PUBLIC . '/includes/language/';
    $file = $directory . 'datatables.' . basename(strtolower($language)) . '.txt';
    if (is_file($file) === false) {
        $file = $directory . 'datatables.english.txt';
    }

    $catalog = is_file($file) === true
        ? json_decode((string) file_get_contents($file), true)
        : null;
    if (is_array($catalog) === false) {
        $catalog = [];
    }
    if ($emptyTableMessage !== null) {
        $catalog['sEmptyTable'] = $emptyTableMessage;
    }

    return $catalog;
}

/**
 * Checks whether a table exists in the current TeamPass database.
 *
 * @param string $tableName Fully prefixed table name
 *
 * @return bool
 */
function teampassTableExists(string $tableName): bool
{
    static $cache = [];

    if (array_key_exists($tableName, $cache) === true) {
        return $cache[$tableName];
    }

    $exists = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = %s AND table_name = %s',
        DB_NAME,
        $tableName
    ) > 0;

    $cache[$tableName] = $exists;

    return $exists;
}

/**
 * Checks whether a table column exists.
 *
 * @param string $tableName  Table name
 * @param string $columnName Column name
 *
 * @return bool
 */
function teampassTableColumnExists(string $tableName, string $columnName): bool
{
    static $cache = [];

    $cacheKey = $tableName . '::' . $columnName;
    if (isset($cache[$cacheKey]) === true) {
        return $cache[$cacheKey];
    }

    $exists = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = %s AND table_name = %s AND column_name = %s',
        DB_NAME,
        $tableName,
        $columnName
    ) > 0;

    $cache[$cacheKey] = $exists;

    return $exists;
}

/**
 * Checks whether the corrupted items persistence table exists.
 *
 * @return bool
 */
function teampassCorruptedItemsTableExists(): bool
{
    return teampassTableExists(prefixTable('items_corruption'));
}

/**
 * Checks whether the is_personal scope column exists in the items_corruption table.
 *
 * @return bool
 */
function teampassCorruptedItemsScopeColumnExists(): bool
{
    return teampassCorruptedItemsTableExists() === true
        && teampassTableColumnExists(prefixTable('items_corruption'), 'is_personal') === true;
}

/**
 * Default summary payload for corrupted items scan.
 *
 * @return array<string, mixed>
 */
function teampassCorruptedItemsSummaryDefault(): array
{
    return [
        'has_result' => false,
        'count' => 0,
        'last_scan_at' => 0,
        'last_scan_at_human' => '',
        'truncated' => false,
        'limit' => 0,
        'by_reason' => [
            'empty_key' => 0,
            'decrypt_failed' => 0,
            'binary_bytes' => 0,
            'len_mismatch' => 0,
            'exception' => 0,
        ],
        'by_scope' => [
            'shared' => 0,
            'personal' => 0,
        ],
        'by_reason_scope' => [
            'empty_key' => ['shared' => 0, 'personal' => 0],
            'decrypt_failed' => ['shared' => 0, 'personal' => 0],
            'binary_bytes' => ['shared' => 0, 'personal' => 0],
            'len_mismatch' => ['shared' => 0, 'personal' => 0],
            'exception' => ['shared' => 0, 'personal' => 0],
        ],
    ];
}

/**
 * Returns metadata attached to a corrupted item reason.
 *
 * @param string $reason Reason code
 *
 * @return array<string, string>
 */
function teampassCorruptedItemsGetReasonMetadata(string $reason): array
{
    $map = [
        'empty_key' => [
            'severity' => 'warning',
            'status' => 'suspected',
            'action' => 'safe_repair_candidate',
            'notice_mode' => 'subtle',
        ],
        'len_mismatch' => [
            'severity' => 'warning',
            'status' => 'manual_update_required',
            'action' => 'manual_update',
            'notice_mode' => 'subtle',
        ],
        'decrypt_failed' => [
            'severity' => 'danger',
            'status' => 'restore_required',
            'action' => 'restore_or_reentry',
            'notice_mode' => 'subtle',
        ],
        'binary_bytes' => [
            'severity' => 'danger',
            'status' => 'restore_required',
            'action' => 'restore_or_reentry',
            'notice_mode' => 'subtle',
        ],
        'exception' => [
            'severity' => 'danger',
            'status' => 'admin_review_required',
            'action' => 'admin_review',
            'notice_mode' => 'none',
        ],
    ];

    return $map[$reason] ?? [
        'severity' => 'warning',
        'status' => 'suspected',
        'action' => 'admin_review',
        'notice_mode' => 'none',
    ];
}

/**
 * Translates a corrupted item reason into a human label.
 *
 * @param \TeampassClasses\Language\Language $lang             Language instance
 * @param string                               $reason           Reason code
 * @param string                               $exceptionMessage Optional exception message
 *
 * @return string
 */
function teampassCorruptedItemsReasonToLabel(
    \TeampassClasses\Language\Language $lang,
    string $reason,
    string $exceptionMessage = ''
): string {
    if ($reason === 'empty_key') {
        return $lang->get('health_corrupted_reason_empty_key');
    }
    if ($reason === 'decrypt_failed') {
        return $lang->get('health_corrupted_reason_decrypt_failed');
    }
    if ($reason === 'binary_bytes') {
        return $lang->get('health_corrupted_reason_binary_bytes');
    }
    if ($reason === 'len_mismatch') {
        return $lang->get('health_corrupted_reason_len_mismatch');
    }
    if ($reason === 'exception') {
        return sprintf(
            $lang->get('health_corrupted_reason_exception_fmt'),
            $exceptionMessage
        );
    }

    return $reason;
}

/**
 * Persists the corrupted items summary in misc table.
 *
 * @param array<string, mixed> $summary Summary payload
 *
 * @return void
 */
function teampassCorruptedItemsPersistSummary(array $summary): void
{
    $existing = DB::queryFirstRow(
        'SELECT increment_id
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s',
        'health_corrupted_items',
        'scan_summary'
    );

    $payload = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($existing !== null && DB::count() > 0) {
        DB::update(
            prefixTable('misc'),
            [
                'valeur' => $payload,
                'updated_at' => time(),
            ],
            'type = %s AND intitule = %s',
            'health_corrupted_items',
            'scan_summary'
        );
    } else {
        DB::insert(
            prefixTable('misc'),
            [
                'type' => 'health_corrupted_items',
                'intitule' => 'scan_summary',
                'valeur' => $payload,
                'created_at' => time(),
                'updated_at' => time(),
            ]
        );
    }
}

/**
 * Builds live active metrics for corrupted items.
 *
 * @return array<string, mixed>
 */
function teampassCorruptedItemsBuildActiveMetrics(): array
{
    $metrics = teampassCorruptedItemsSummaryDefault();
    $metrics['has_result'] = true;

    if (teampassCorruptedItemsTableExists() === false) {
        return $metrics;
    }

    // %l is MeekroDB's literal placeholder — safe for hardcoded column expressions
    $scopeField = teampassCorruptedItemsScopeColumnExists() === true
        ? 'c.is_personal'
        : 'i.perso';

    $rows = DB::query(
        'SELECT c.reason_code, %l AS is_personal
        FROM ' . prefixTable('items_corruption') . ' AS c
        LEFT JOIN ' . prefixTable('items') . ' AS i ON (i.id = c.item_id)
        WHERE c.is_active = %i',
        $scopeField,
        1
    );

    foreach ($rows as $row) {
        $reason = (string) ($row['reason_code'] ?? '');
        $isPersonal = (int) ($row['is_personal'] ?? 0) === 1;
        $scope = $isPersonal === true ? 'personal' : 'shared';

        if (isset($metrics['by_reason'][$reason]) === false) {
            $metrics['by_reason'][$reason] = 0;
        }
        if (isset($metrics['by_reason_scope'][$reason]) === false) {
            $metrics['by_reason_scope'][$reason] = ['shared' => 0, 'personal' => 0];
        }

        $metrics['count']++;
        $metrics['by_reason'][$reason]++;
        $metrics['by_scope'][$scope]++;
        $metrics['by_reason_scope'][$reason][$scope]++;
    }

    return $metrics;
}

/**
 * Returns the last corrupted items summary.
 *
 * @return array<string, mixed>
 */
function teampassCorruptedItemsGetSummary(): array
{
    $summary = teampassCorruptedItemsSummaryDefault();

    $row = DB::queryFirstRow(
        'SELECT valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s',
        'health_corrupted_items',
        'scan_summary'
    );

    if ($row !== null && DB::count() > 0 && is_string($row['valeur']) === true && $row['valeur'] !== '') {
        $decoded = json_decode($row['valeur'], true);
        if (is_array($decoded) === true) {
            $summary = array_replace_recursive($summary, $decoded);
            $summary['has_result'] = true;
        }
    }

    if (teampassCorruptedItemsTableExists() === true) {
        $liveMetrics = teampassCorruptedItemsBuildActiveMetrics();
        $summary['count'] = (int) ($liveMetrics['count'] ?? 0);
        $summary['by_reason'] = array_replace(
            $summary['by_reason'],
            is_array($liveMetrics['by_reason'] ?? null) === true ? $liveMetrics['by_reason'] : []
        );
        $summary['by_scope'] = array_replace(
            $summary['by_scope'],
            is_array($liveMetrics['by_scope'] ?? null) === true ? $liveMetrics['by_scope'] : []
        );
        $summary['by_reason_scope'] = array_replace_recursive(
            $summary['by_reason_scope'],
            is_array($liveMetrics['by_reason_scope'] ?? null) === true ? $liveMetrics['by_reason_scope'] : []
        );
        if ((bool) ($summary['has_result'] ?? false) !== true && (int) $summary['count'] > 0) {
            $summary['has_result'] = true;
        }
    }

    return $summary;
}

/**
 * Persists one corrupted items scan result.
 *
 * @param array<string, mixed> $scanResult Raw scan result
 * @param int                  $scanAt     Scan timestamp
 *
 * @return array<string, mixed> Persisted summary
 */
function teampassCorruptedItemsPersistScan(array $scanResult, int $scanAt): array
{
    $summary = teampassCorruptedItemsSummaryDefault();
    $summary['has_result'] = true;
    $summary['count'] = (int) ($scanResult['count'] ?? 0);
    $summary['last_scan_at'] = $scanAt;
    $summary['last_scan_at_human'] = date('Y-m-d H:i:s', $scanAt);
    $scanSummary = is_array($scanResult['summary'] ?? null) === true ? $scanResult['summary'] : [];
    $summary['truncated'] = (bool) ($scanSummary['truncated'] ?? false);
    $summary['limit'] = (int) ($scanSummary['limit'] ?? 0);
    $summary['by_reason'] = array_replace(
        $summary['by_reason'],
        is_array($scanSummary['by_reason'] ?? null) === true ? $scanSummary['by_reason'] : []
    );

    $items = is_array($scanResult['items'] ?? null) === true ? $scanResult['items'] : [];
    foreach ($items as $item) {
        $reason = (string) ($item['reason'] ?? '');
        $scope = (int) ($item['is_personal'] ?? 0) === 1 ? 'personal' : 'shared';
        if (isset($summary['by_reason_scope'][$reason]) === false) {
            $summary['by_reason_scope'][$reason] = ['shared' => 0, 'personal' => 0];
        }
        $summary['by_scope'][$scope]++;
        $summary['by_reason_scope'][$reason][$scope]++;
    }

    teampassCorruptedItemsPersistSummary($summary);

    if (teampassCorruptedItemsTableExists() === false) {
        return $summary;
    }

    $activeIds = [];
    $hasScopeColumn = teampassCorruptedItemsScopeColumnExists();

    foreach ($items as $item) {
        $itemId = (int) ($item['id'] ?? 0);
        if ($itemId <= 0) {
            continue;
        }

        $reason = (string) ($item['reason'] ?? '');
        $metadata = teampassCorruptedItemsGetReasonMetadata($reason);
        $activeIds[] = $itemId;
        $isPersonal = (int) ($item['is_personal'] ?? 0) === 1 ? 1 : 0;

        $existing = DB::queryFirstRow(
            'SELECT increment_id
            FROM ' . prefixTable('items_corruption') . '
            WHERE item_id = %i',
            $itemId
        );

        $data = [
            'item_id' => $itemId,
            'reason_code' => $reason,
            'severity' => $metadata['severity'],
            'status' => $metadata['status'],
            'action_recommendation' => $metadata['action'],
            'user_notice_mode' => $metadata['notice_mode'],
            'len_stored' => (int) ($item['len_stored'] ?? 0),
            'len_actual' => (int) ($item['len_actual'] ?? 0),
            'exception_message' => (string) ($item['exception_message'] ?? ''),
            'last_detected_at' => $scanAt,
            'last_scan_at' => $scanAt,
            'is_active' => 1,
            'updated_at' => $scanAt,
        ];
        if ($hasScopeColumn === true) {
            $data['is_personal'] = $isPersonal;
        }

        if ($existing !== null && DB::count() > 0) {
            DB::update(
                prefixTable('items_corruption'),
                $data,
                'item_id = %i',
                $itemId
            );
        } else {
            $data['first_detected_at'] = $scanAt;
            DB::insert(prefixTable('items_corruption'), $data);
        }
    }

    if (empty($activeIds) === true) {
        DB::update(
            prefixTable('items_corruption'),
            [
                'is_active' => 0,
                'status' => 'cleared',
                'resolved_at' => $scanAt,
                'updated_at' => $scanAt,
            ],
            'is_active = %i',
            1
        );
    } else {
        DB::update(
            prefixTable('items_corruption'),
            [
                'is_active' => 0,
                'status' => 'cleared',
                'resolved_at' => $scanAt,
                'updated_at' => $scanAt,
            ],
            'is_active = %i AND item_id NOT IN %ls',
            1,
            $activeIds
        );
    }

    return teampassCorruptedItemsGetSummary();
}

/**
 * Executes the corrupted items scan and persists its result.
 *
 * @param int $limit Maximum number of corrupted items to keep in result list
 *
 * @return array<string, mixed>
 *
 * @throws \RuntimeException If the scan script is missing or invalid
 */
function teampassCorruptedItemsRunScan(int $limit = 2000): array
{
    $scriptPath = __DIR__ . '/../scripts/scan_corrupted_items.php';
    if (file_exists($scriptPath) === false) {
        throw new RuntimeException('Corrupted items scan script is missing.');
    }

    require_once $scriptPath;

    if (function_exists('tpScanCorruptedItemsViaTpUser') === false) {
        throw new RuntimeException('Corrupted items scan script is invalid.');
    }

    /** @var array<string, mixed> $scanResult */
    $scanResult = tpScanCorruptedItemsViaTpUser($limit);
    $summary = teampassCorruptedItemsPersistScan($scanResult, time());

    return [
        'scan_result' => $scanResult,
        'summary' => $summary,
    ];
}

/**
 * Returns corrupted items list from persistence table.
 *
 * @param bool $onlyActive Restrict to active rows
 * @param int  $limit      Limit number of rows (0 = no limit)
 *
 * @return array<int, array<string, mixed>>
 */
function teampassCorruptedItemsGetItems(bool $onlyActive = true, int $limit = 0): array
{
    if (teampassCorruptedItemsTableExists() === false) {
        return [];
    }

    // %l is MeekroDB's literal placeholder — safe for hardcoded column expressions.
    // $limit is typed int (strict_types) so the cast concatenation is safe.
    $scopeField = teampassCorruptedItemsScopeColumnExists() === true
        ? 'c.is_personal'
        : 'i.perso';
    $limitSql = $limit > 0 ? ' LIMIT ' . $limit : '';

    if ($onlyActive === true) {
        $rows = DB::query(
            'SELECT c.*, i.label, i.updated_at AS item_updated_at, %l AS scope_is_personal
            FROM ' . prefixTable('items_corruption') . ' AS c
            LEFT JOIN ' . prefixTable('items') . ' AS i ON (i.id = c.item_id)
            WHERE c.is_active = %i
            ORDER BY i.label ASC' . $limitSql,
            $scopeField,
            1
        );
    } else {
        $rows = DB::query(
            'SELECT c.*, i.label, i.updated_at AS item_updated_at, %l AS scope_is_personal
            FROM ' . prefixTable('items_corruption') . ' AS c
            LEFT JOIN ' . prefixTable('items') . ' AS i ON (i.id = c.item_id)
            ORDER BY i.label ASC' . $limitSql,
            $scopeField
        );
    }

    $items = [];
    foreach ($rows as $row) {
        $updatedAt = (int) ($row['item_updated_at'] ?? 0);
        $isPersonal = (int) ($row['scope_is_personal'] ?? 0) === 1 ? 1 : 0;
        $items[] = [
            'id' => (int) ($row['item_id'] ?? 0),
            'label' => (string) ($row['label'] ?? ''),
            'reason' => (string) ($row['reason_code'] ?? ''),
            'severity' => (string) ($row['severity'] ?? 'warning'),
            'status' => (string) ($row['status'] ?? 'suspected'),
            'action_recommendation' => (string) ($row['action_recommendation'] ?? ''),
            'exception_message' => (string) ($row['exception_message'] ?? ''),
            'len_stored' => (int) ($row['len_stored'] ?? 0),
            'len_actual' => (int) ($row['len_actual'] ?? 0),
            'is_personal' => $isPersonal,
            'scope' => $isPersonal === 1 ? 'personal' : 'shared',
            'updated_at' => $updatedAt,
            'updated_at_human' => $updatedAt > 0 ? date('Y-m-d H:i:s', $updatedAt) : '',
        ];
    }

    return $items;
}

/**
 * Returns the active corruption state of one item.
 *
 * @param int $itemId Item identifier
 *
 * @return array<string, mixed>|null
 */
function teampassCorruptedItemsGetItemState(int $itemId): ?array
{
    if ($itemId <= 0 || teampassCorruptedItemsTableExists() === false) {
        return null;
    }

    $row = DB::queryFirstRow(
        'SELECT *
        FROM ' . prefixTable('items_corruption') . '
        WHERE item_id = %i AND is_active = %i',
        $itemId,
        1
    );

    if ($row === null || DB::count() === 0) {
        return null;
    }

    return $row;
}

/**
 * Clears the active corruption state of one item.
 *
 * @param int    $itemId Item identifier
 * @param string $status Resolution status
 *
 * @return void
 */
function teampassCorruptedItemsClearItemState(int $itemId, string $status = 'cleared_after_update'): void
{
    if ($itemId <= 0 || teampassCorruptedItemsTableExists() === false) {
        return;
    }

    DB::update(
        prefixTable('items_corruption'),
        [
            'is_active' => 0,
            'status' => $status,
            'resolved_at' => time(),
            'updated_at' => time(),
        ],
        'item_id = %i AND is_active = %i',
        $itemId,
        1
    );
}

/**
 * Builds a discreet user notice for a corrupted item.
 *
 * @param \TeampassClasses\Language\Language $lang      Language instance
 * @param array<string, mixed>|null            $state     Persisted item state
 * @param bool                                 $canModify Whether current user can update the item
 * @param bool                                 $isAdmin   Whether current user is admin
 *
 * @return array<string, mixed>
 */
function teampassCorruptedItemsBuildNotice(
    \TeampassClasses\Language\Language $lang,
    ?array $state,
    bool $canModify,
    bool $isAdmin
): array {
    if ($state === null || $canModify === false || $isAdmin === true) {
        return [
            'display' => false,
            'severity' => 'warning',
            'message' => '',
        ];
    }

    $reason = (string) ($state['reason_code'] ?? '');

    // warning-severity: password may be outdated or length mismatch — user should update it
    if (in_array($reason, ['empty_key', 'len_mismatch'], true) === true) {
        return [
            'display' => true,
            'severity' => 'warning',
            'message' => $lang->get('items_corrupted_notice_update'),
        ];
    }

    // danger-severity: password could not be decrypted — immediate re-entry required
    if (in_array($reason, ['decrypt_failed', 'binary_bytes', 'exception'], true) === true) {
        return [
            'display' => true,
            'severity' => 'danger',
            'message' => $lang->get('items_corrupted_notice_unreadable'),
        ];
    }

    return [
        'display' => false,
        'severity' => 'warning',
        'message' => '',
    ];
}

/**
 * Check if a password appears in known data breaches via HIBP Pwned Passwords API.
 * Uses k-anonymity: only the first 5 chars of the SHA-1 hash are sent to HIBP.
 *
 * @param string $password Plaintext password to check
 * @return array{pwned: bool, count: int}|array{error: true}
 */
function checkPasswordWithHIBP(string $password): array
{
    if ($password === '') {
        return ['error' => true];
    }

    $sha1   = strtoupper(sha1($password));
    $prefix = substr($sha1, 0, 5);
    $suffix = substr($sha1, 5);

    $ch = curl_init('https://api.pwnedpasswords.com/range/' . $prefix);
    if ($ch === false) {
        return ['error' => true];
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_USERAGENT      => 'TeamPass-HIBP/1.0',
        CURLOPT_HTTPHEADER     => ['Add-Padding: true'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        return ['error' => true];
    }

    foreach (explode("\n", (string) $response) as $line) {
        $parts = explode(':', trim($line));
        if (count($parts) === 2 && strtoupper($parts[0]) === $suffix) {
            return ['pwned' => true, 'count' => (int) $parts[1]];
        }
    }

    return ['pwned' => false, 'count' => 0];
}

/**
 * Tells whether the caller is entitled to administrate a given user account.
 *
 * Same rule as the target-scope guard applied to the typed actions of users.queries.php:
 * an administrator may act on anyone, a manager only on a non-privileged target, and a plain
 * manager only within the users administrated by one of their own roles. Use it in any action
 * whose target is not carried by 'user_id', since the guard keys on that field and cannot
 * cover them.
 *
 * @param int $targetUserId Id of the account the caller wants to modify.
 *
 * @return bool True when the caller may modify this account, false otherwise.
 */
function callerMayManageUser(int $targetUserId): bool
{
    $session = SessionManager::getSession();

    if ((int) $session->get('user-admin') === 1) {
        return true;
    }

    // Standard users may never administrate a user record.
    if ((int) $session->get('user-manager') !== 1
        && (int) $session->get('user-can_manage_all_users') !== 1) {
        return false;
    }

    $target = DB::queryFirstRow(
        'SELECT admin, gestionnaire, can_manage_all_users, isAdministratedByRole
        FROM ' . prefixTable('users') . '
        WHERE id = %i',
        $targetUserId
    );

    // Unknown target, or a manager attempting to act on an administrator or another manager,
    // is always refused.
    if (DB::count() === 0
        || (int) $target['admin'] === 1
        || (int) $target['can_manage_all_users'] === 1
        || (int) $target['gestionnaire'] === 1) {
        return false;
    }

    // A plain manager is limited to users administrated by one of their own roles.
    if ((int) $session->get('user-manager') === 1
        && in_array($target['isAdministratedByRole'], $session->get('user-roles_array')) === false) {
        return false;
    }

    return true;
}

/**
 * Returns the ids of the roles the caller is entitled to grant or revoke.
 *
 * An administrator may act on every role. Anyone else is limited to the roles they hold
 * and to the roles they created, which is the scope already enforced on the
 * 'add_one_role_to_user' action and offered by the new user form. This function is the
 * single definition of that scope: the role dropdowns and the write paths must both derive
 * from it, otherwise a list narrower than the write guard silently drops roles on save.
 *
 * @return array<int> Role ids the caller may grant, empty when none.
 */
function callerGrantableRoleIds(): array
{
    $session = SessionManager::getSession();

    if ((int) $session->get('user-admin') === 1) {
        return array_map(
            'intval',
            array_column(DB::query('SELECT id FROM ' . prefixTable('roles_title')), 'id')
        );
    }

    // user-roles_array may hold empty strings, and %li renders an empty array as "()",
    // which is a SQL syntax error. Fall back to the created roles only in that case.
    $callerRoles = array_filter((array) $session->get('user-roles_array'));
    $rows = count($callerRoles) === 0
        ? DB::query(
            'SELECT id FROM ' . prefixTable('roles_title') . '
            WHERE creator_id = %i',
            (int) $session->get('user-id')
        )
        : DB::query(
            'SELECT id FROM ' . prefixTable('roles_title') . '
            WHERE id IN %li OR creator_id = %i',
            $callerRoles,
            (int) $session->get('user-id')
        );

    return array_map('intval', array_column($rows, 'id'));
}

/**
 * Returns the ids of the roles the caller may assign to a user.
 *
 * Same scope as callerGrantableRoleIds(), except that a non-administrator cannot assign a
 * role granting root-level folder creation: like the per-user flag, only an administrator
 * may hand out that right (#5513). Such a role already held by a user is preserved.
 *
 * @return array<int> Role ids the caller may assign, empty when none.
 */
function callerAssignableRoleIds(): array
{
    $session = SessionManager::getSession();
    $grantableRoleIds = callerGrantableRoleIds();
    if ((int) $session->get('user-admin') === 1 || $grantableRoleIds === []) {
        return $grantableRoleIds;
    }

    $rootFolderRoleIds = array_map('intval', DB::queryFirstColumn(
        'SELECT id FROM ' . prefixTable('roles_title') . ' WHERE id IN %li AND can_create_root_folder = 1',
        $grantableRoleIds
    ));

    return array_values(array_diff($grantableRoleIds, $rootFolderRoleIds));
}

/**
 * Merges a submitted role set with the roles the caller is not entitled to touch.
 *
 * The user edit form replaces the whole manual role set while a manager only ever sees a
 * subset of it, so the submission alone cannot be taken as the final state: applying it
 * as-is would silently revoke every role outside the caller's scope. Roles within that
 * scope are taken from the submission, all the others are preserved exactly as stored.
 * Roles coming from AD are not concerned, they live under another source.
 *
 * @param int   $targetUserId     Id of the user whose roles are being saved.
 * @param array $submittedRoleIds Role ids coming from the form.
 *
 * @return array<int> Role ids to persist as manual roles.
 */
function reconcileManualUserRoles(int $targetUserId, array $submittedRoleIds): array
{
    return mergeGrantableRoleSets(
        getUserRoles($targetUserId, 'manual'),
        $submittedRoleIds,
        callerAssignableRoleIds()
    );
}

/**
 * Returns the ids of the folders a non-administrator may grant or deny to another user.
 *
 * Same scope as the role matrix and as the folder lists of the user form ('get_user_info'):
 * the caller's accessible folders, minus personal folders and the folders denied to the
 * caller. Administrators are not limited by it, see reconcileUserFolderSet().
 *
 * @return array<int> Folder ids the caller may grant or deny, empty when none.
 */
function callerGrantableFolderIds(): array
{
    $session = SessionManager::getSession();

    return grantableFolderIds(
        (array) $session->get('user-accessible_folders'),
        array_merge(
            getPersonalFolderIdsWithDescendants(),
            (array) $session->get('user-no_access_folders')
        )
    );
}

/**
 * Returns the folders the caller can open, but on which an access type gives more than they have.
 *
 * Nobody but an administrator gives more than their own right on a folder: through one of their
 * roles, or an account they manage, they would give it to themselves.
 *
 * @param string $access Access type about to be given: W, ND, NE, NDNE, R, or '' for none
 *
 * @return array<int> Folder ids, always empty for an administrator.
 */
function callerFolderIdsBelowRight(string $access): array
{
    $session = SessionManager::getSession();
    if ((int) $session->get('user-admin') === 1) {
        return [];
    }

    $folderIds = rolesScopeNormalizeIds((array) $session->get('user-accessible_folders'));
    $own = resolveFolderAccessTypesByFolder(
        $folderIds,
        (array) $session->get('user-roles_array'),
        (array) $session->get('user-allowed_folders_by_definition')
    );

    return array_values(array_filter(
        $folderIds,
        static fn (int $id): bool => roleAccessIsWithin($access, $own[$id] ?? '') === false
    ));
}

/**
 * Reconciles a submitted allowed or forbidden folder list with the caller's scope.
 *
 * A direct folder grant (users_groups) gives full write access to the folder, whatever the
 * roles of the user. A manager could therefore grant, through an account they create or
 * manage, a folder they cannot open themselves (GHSA-vrhq-38vx-9vjp). For a non-administrator,
 * submitted folders outside their scope are dropped, and stored folders outside it are kept,
 * since the form never shows them: saving it must not revoke them. Administrators keep the
 * submitted list as-is.
 *
 * For the same reason, a folder the caller cannot fully write in is not granted to an account
 * that does not have it yet. One already granted can be kept or withdrawn.
 *
 * @param array $currentFolderIds   Folder ids currently stored for the user, empty for a new account.
 * @param array $submittedFolderIds Folder ids coming from the request.
 * @param bool  $forbidden          Whether the list denies the folders instead of granting them.
 *
 * @return array<int> Folder ids to persist.
 */
function reconcileUserFolderSet(array $currentFolderIds, array $submittedFolderIds, bool $forbidden = false): array
{
    $session = SessionManager::getSession();
    if ((int) $session->get('user-admin') === 1) {
        return rolesScopeNormalizeIds($submittedFolderIds);
    }

    // Same set logic as the roles: honour the submission inside the scope only.
    $folderIds = callerGrantableFolderIds();
    if ($forbidden === false) {
        $folderIds = array_diff($folderIds, array_diff(
            callerFolderIdsBelowRight('W'),
            rolesScopeNormalizeIds($currentFolderIds)
        ));
    }

    return mergeGrantableRoleSets($currentFolderIds, $submittedFolderIds, $folderIds);
}

/**
 * Build the `intitule` value binding a temporary uploaded file to its uploader.
 *
 * The upload timestamp stays first so the cleanup background task can still read
 * it, the uploader id follows so consumers can enforce ownership, and a random
 * suffix guarantees uniqueness against the UNIQUE(type, intitule) key of the misc
 * table when several uploads happen within the same second.
 *
 * @param int $userId Id of the uploading user.
 *
 * @return string Value to store in misc.intitule.
 */
function tempFileBuildOwnerTag(int $userId): string
{
    return time() . '_' . $userId . '_' . bin2hex(random_bytes(4));
}

/**
 * Extract the uploader id encoded in a temporary file `intitule` value.
 *
 * @param string $intitule Raw value read from misc.intitule.
 *
 * @return int Uploader id, or 0 when the record carries none (row created before
 *             the ownership binding existed).
 */
function tempFileOwnerId(string $intitule): int
{
    $parts = explode('_', $intitule);

    return isset($parts[1]) === true && ctype_digit($parts[1]) === true ? (int) $parts[1] : 0;
}

/**
 * Extract the upload timestamp encoded in a temporary file `intitule` value.
 * Also handles legacy records holding the bare timestamp.
 *
 * @param string $intitule Raw value read from misc.intitule.
 *
 * @return int Upload timestamp, or 0 when it cannot be read.
 */
function tempFileUploadTimestamp(string $intitule): int
{
    $parts = explode('_', $intitule);

    return ctype_digit($parts[0]) === true ? (int) $parts[0] : 0;
}

/**
 * Claim a temporary uploaded file: return its stored file name and consume the
 * record, but only when that record belongs to the requesting user.
 *
 * The operation id handed to the client is a global auto-increment value another
 * user can guess, so it is an identifier and never a capability: ownership must
 * be established before the file is read or deleted (GHSA-cgcj-f9rx-c8r4).
 *
 * @param int $operationId Operation id returned by the upload handler.
 * @param int $userId      Id of the user requesting the file.
 *
 * @return string|null Stored file name, or null when unknown or not owned.
 */
function tempFileClaimForUser(int $operationId, int $userId): ?string
{
    if ($operationId <= 0 || $userId <= 0) {
        return null;
    }

    $record = DB::queryFirstRow(
        'SELECT intitule, valeur
        FROM ' . prefixTable('misc') . '
        WHERE increment_id = %i AND type = %s',
        $operationId,
        'temp_file'
    );

    if (empty($record) === true
        || tempFileOwnerId((string) $record['intitule']) !== $userId
    ) {
        return null;
    }

    // Ownership is established: the record is single-use, consume it now.
    DB::delete(
        prefixTable('misc'),
        'increment_id = %i AND type = %s',
        $operationId,
        'temp_file'
    );

    return (string) $record['valeur'];
}

/**
 * Record the browser of a successful sign-in and alert the account owner when it is a new one.
 *
 * The browser is recognised by the cookie NEW_DEVICE_COOKIE (new_device_logic.php), renewed here.
 * The alert is an email, a notification and a line in the connection log. The caller must not let
 * an exception of this function stop the sign-in.
 *
 * @param int      $userId   Account that has just signed in
 * @param string   $login    Its login, for the log
 * @param string   $email    Its email address, may be empty
 * @param bool     $isSecure The request came over HTTPS
 * @param array    $SETTINGS Teampass settings
 * @param Language $lang     Language of the account
 *
 * @return string 'off', 'known', 'first' or 'new'
 */
function registerSignInDevice(int $userId, string $login, string $email, bool $isSecure, array $SETTINGS, Language $lang): string
{
    if ($userId <= 0 || (int) ($SETTINGS['new_device_login_alert'] ?? 0) !== 1) {
        return 'off';
    }

    require_once __DIR__ . '/new_device_logic.php';

    $now = time();
    $token = $_COOKIE[NEW_DEVICE_COOKIE] ?? null;
    if (newDeviceTokenIsValid($token) === false) {
        $token = bin2hex(random_bytes(32));
    }
    $hash = newDeviceHash((string) $token);
    $ip = mb_substr(getClientIpServer(), 0, 45);
    $userAgent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    $knownCount = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('users_known_devices') . ' WHERE user_id = %i',
        $userId
    );
    $knownId = (int) DB::queryFirstField(
        'SELECT increment_id FROM ' . prefixTable('users_known_devices') . ' WHERE user_id = %i AND device_hash = %s',
        $userId,
        $hash
    );
    $decision = newDeviceDecision($knownId > 0, $knownCount);

    if ($decision === 'known') {
        DB::update(
            prefixTable('users_known_devices'),
            ['last_seen_at' => $now, 'last_ip' => $ip, 'user_agent' => $userAgent],
            'increment_id = %i',
            $knownId
        );
    } else {
        DB::insertIgnore(prefixTable('users_known_devices'), [
            'user_id' => $userId,
            'device_hash' => $hash,
            'created_at' => $now,
            'last_seen_at' => $now,
            'last_ip' => $ip,
            'user_agent' => $userAgent,
        ]);
        $forget = newDeviceIdsToForget(
            DB::query(
                'SELECT increment_id, last_seen_at FROM ' . prefixTable('users_known_devices') . ' WHERE user_id = %i',
                $userId
            ),
            $now
        );
        if (count($forget) > 0) {
            DB::delete(prefixTable('users_known_devices'), 'increment_id IN %li', $forget);
        }
    }

    // Without the cookie the next sign-in from this browser alerts again: better than no alert.
    if (headers_sent() === false) {
        setcookie(NEW_DEVICE_COOKIE, (string) $token, newDeviceCookieOptions($now, $isSecure));
    }

    if ($decision !== 'new') {
        return $decision;
    }

    $device = newDeviceDescribeUserAgent($userAgent);
    $browser = implode(', ', array_filter([$device['browser'], $device['system']]));

    logEvents($SETTINGS, 'user_connection', 'new_device_login', (string) $userId, stripslashes($login), $browser);

    if ($email !== '') {
        prepareSendingEmail(
            $lang->get('email_subject_new_device_login'),
            str_replace(
                ['#tp_date#', '#tp_time#', '#tp_ip#', '#tp_browser#'],
                [
                    date($SETTINGS['date_format'], $now),
                    date($SETTINGS['time_format'], $now),
                    htmlspecialchars($ip, ENT_QUOTES, 'UTF-8'),
                    $browser !== '' ? $browser : $lang->get('new_device_unknown_browser'),
                ],
                $lang->get('email_body_new_device_login')
            ),
            $email
        );
    }

    tpPersistUserNotification('new_device_login', $userId, ['browser' => $browser, 'ip' => $ip]);

    return $decision;
}
