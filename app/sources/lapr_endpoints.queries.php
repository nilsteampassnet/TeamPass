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
 * @file      lapr_endpoints.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

// Load functions
require_once 'main.functions.php';
require_once 'lapr.functions.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
// Handle the case
echo $checkUserAccess->caseHandler();
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('lapr_endpoints') === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// LAPR operational gate (enabled + delegated non-admin permission)
if (laprCheckPermission($session, $SETTINGS) === false) {
    echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_not_allowed')], 'encode');
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// --------------------------------- //

$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$post_key = filter_input(INPUT_POST, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
// Read raw, like an encrypted payload: each field is sanitized after decoding.
// FILTER_SANITIZE_FULL_SPECIAL_CHARS acts as htmlentities() and stored "é" as "&eacute;".
$post_data = filter_input(INPUT_POST, 'data', FILTER_UNSAFE_RAW);

if ($post_key !== $session->get('key')) {
    echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
    exit;
}

$dataReceived = empty($post_data) === false ? prepareExchangedData($post_data, 'decode') : [];
$userId = (int) $session->get('user-id');

switch ($post_type) {
    case 'list_endpoints':
        laprListEndpoints($session, $lang, $SETTINGS);
        break;
    case 'search_credential_items':
        laprSearchCredentialItems($dataReceived, $session, $lang);
        break;
    case 'start_test':
        laprStartTest($dataReceived, $session, $SETTINGS, $userId, $lang);
        break;
    case 'test_status':
        laprTestStatus($dataReceived, $userId, $lang);
        break;
    case 'start_check':
        laprStartEndpointCheck($dataReceived, $session, $SETTINGS, $userId, $lang);
        break;
    case 'resume_endpoint':
        laprStartEndpointCheck($dataReceived, $session, $SETTINGS, $userId, $lang, true);
        break;
    case 'check_status':
        laprEndpointCheckStatus($dataReceived, $session, $userId, $lang);
        break;
    case 'add_endpoint':
        laprAddEndpoint($dataReceived, $session, $userId, $SETTINGS, $lang);
        break;
    case 'delete_endpoint':
        laprDeleteEndpoint($dataReceived, $session, $userId, $lang);
        break;
    case 'pause_endpoint':
        laprPauseEndpoint($dataReceived, $session, $userId, $lang);
        break;
    case 'restore_endpoint':
        laprRestoreEndpoint($dataReceived, $session, $userId, $lang);
        break;
    case 'trust_hostkey':
        laprTrustHostkey($dataReceived, $session, $userId, $lang);
        break;
    default:
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_unknown_action')], 'encode');
}

/**
 * List all non-deleted endpoints for the DataTable.
 *
 * @param SessionInterface     $session  Current session
 * @param Language             $lang     Language helper
 * @param array<string, mixed> $settings TeamPass regional settings
 * @return void
 */
function laprListEndpoints(SessionInterface $session, Language $lang, array $settings): void
{
    // The hostname and SSH username of an endpoint are infrastructure details:
    // only disclose them to operators who can read its SSH credential. An
    // endpoint whose credential became unusable stays listed for them, flagged,
    // so that they can delete it.
    $unusableCredentialIds = laprGetUserEndpointIdsWithUnusableCredential($session);
    $endpointIds = array_values(array_unique(array_merge(
        laprGetUserAccessibleEndpointIds($session),
        $unusableCredentialIds
    )));
    if ($endpointIds === []) {
        echo prepareExchangedData(['error' => false, 'data' => []], 'encode');
        return;
    }

    $rows = DB::query(
        'SELECT id, label, hostname, port, ssh_username, ssh_auth_method, status,
                ssh_hostkey_verified, last_check_at, last_error, capabilities, os_info
         FROM ' . prefixTable('lapr_endpoints') . '
         WHERE status != %s AND id IN %li
         ORDER BY label ASC',
        'deleted',
        $endpointIds
    );

    $data = [];
    foreach ($rows as $r) {
        $caps = json_decode((string) ($r['capabilities'] ?? '{}'), true) ?: [];
        $os = json_decode((string) ($r['os_info'] ?? '{}'), true) ?: [];
        $lastCheckAt = laprFormatDateTimeForDisplay(
            $r['last_check_at'] === null ? null : (string) $r['last_check_at'],
            $settings
        );
        $data[] = [
            'id' => (int) $r['id'],
            'label' => $r['label'],
            'hostname' => $r['hostname'],
            'port' => (int) $r['port'],
            'ssh_username' => $r['ssh_username'],
            'ssh_auth_method' => $r['ssh_auth_method'],
            'status' => $r['status'],
            'hostkey_verified' => (int) $r['ssh_hostkey_verified'],
            'last_check_at' => $lastCheckAt['display'],
            'last_check_at_ts' => $lastCheckAt['timestamp'],
            'os_name' => $os['os_name'] ?? '',
            'has_sudo' => (bool) ($caps['has_sudo'] ?? false),
            'is_root' => (bool) ($os['is_root'] ?? false),
            'last_error' => (string) ($r['last_error'] ?? ''),
            'credential_missing' => in_array((int) $r['id'], $unusableCredentialIds, true),
        ];
    }

    echo prepareExchangedData(['error' => false, 'data' => $data], 'encode');
}

/**
 * Search candidate SSH credential items: accessible, non-personal, active items.
 * TP_USER must hold a sharekey, which is guaranteed for non-personal items only.
 *
 * Feeds the select2 picker of the enroll modal: the search runs server-side and
 * returns a bounded page of results, so the vault size does not matter. Matching
 * covers label and login, since an SSH credential is often identified by its
 * account name (root, ansible, deploy) rather than by its label.
 *
 * @param array    $data    Decoded client payload ('term')
 * @param \Symfony\Component\HttpFoundation\Session\SessionInterface $session
 * @param Language $lang    Language helper
 * @return void
 */
function laprSearchCredentialItems(array $data, $session, Language $lang): void
{
    // Escape the LIKE wildcards so a '%' typed by the user stays a literal.
    $term = trim((string) ($data['term'] ?? ''));
    $likeTerm = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';

    $accessible = array_map('intval', (array) ($session->get('user-accessible_folders') ?? []));
    $isAdmin = (int) $session->get('user-admin') === 1;

    if ($isAdmin === false && count($accessible) === 0) {
        echo prepareExchangedData(['error' => false, 'results' => []], 'encode');
        return;
    }

    // Admins see every non-personal item, others only the ones they can read.
    $scopeClause = $isAdmin === true ? '' : ' AND i.id_tree IN %li AND ' . laprItemRestrictionSql($session) . ' ';
    $sql = 'SELECT i.id, i.label, i.login, i.id_tree
            FROM ' . prefixTable('items') . ' AS i
            WHERE i.perso = 0 AND i.inactif = 0 AND i.deleted_at IS NULL
            AND (i.label LIKE %s OR i.login LIKE %s)'
        . $scopeClause .
           'ORDER BY i.label ASC LIMIT 20';

    $rows = $isAdmin === true
        ? DB::query($sql, $likeTerm, $likeTerm)
        : DB::query($sql, $likeTerm, $likeTerm, $accessible);

    // Same label can exist in several folders: show the path to disambiguate.
    $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
    $pathCache = [];

    $results = [];
    foreach ($rows as $r) {
        $folderId = (int) $r['id_tree'];
        if (isset($pathCache[$folderId]) === false) {
            $segments = [];
            foreach ($tree->getPath($folderId, true) as $node) {
                $segments[] = (string) $node->title;
            }
            $pathCache[$folderId] = implode(' / ', $segments);
        }

        $results[] = [
            'id' => (int) $r['id'],
            // Raw values: the client escapes them at render time.
            'text' => (string) $r['label'],
            'login' => (string) $r['login'],
            'path' => $pathCache[$folderId],
        ];
    }

    echo prepareExchangedData(['error' => false, 'results' => $results], 'encode');
}

/**
 * Start a background SSH test. Applies rate limiting (IP + hostname) and the
 * optional allowlist, then enqueues a 'lapr_ssh_test' task the modal polls.
 *
 * @param array    $data     Decoded client payload
 * @param \Symfony\Component\HttpFoundation\Session\SessionInterface $session
 * @param array    $SETTINGS TeamPass settings
 * @param int      $userId   Acting user id
 * @param Language $lang     Language helper
 * @return void
 */
function laprStartTest(array $data, $session, array $SETTINGS, int $userId, Language $lang): void
{
    $hostname = trim((string) ($data['hostname'] ?? ''));
    $port = (int) ($data['port'] ?? 22);
    $sshUsername = trim((string) ($data['ssh_username'] ?? ''));
    $authMethod = ((string) ($data['ssh_auth_method'] ?? 'password')) === 'key' ? 'key' : 'password';
    $credentialItemId = (int) ($data['credential_item_id'] ?? 0);

    if ($hostname === '' || $sshUsername === '' || $credentialItemId <= 0 || $port <= 0 || $port > 65535) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_empty_data')], 'encode');
        return;
    }

    // Allowlist (SSRF primary control, R3)
    if (laprIsHostnameAllowed($hostname, $SETTINGS) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_hostname_not_allowed')], 'encode');
        return;
    }

    // An endpoint whose SSH credential is gone does not block the test: saving
    // the endpoint replaces it.
    $targets = laprFindEndpointTargets($hostname, $port, $session);
    $targetConflict = laprEndpointTargetConflictMessage($targets);
    if ($targetConflict !== '') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get($targetConflict)], 'encode');
        return;
    }

    $selfTarget = laprClassifySelfTarget($hostname, $SETTINGS);
    if ($selfTarget['is_self'] === true && (int) ($SETTINGS['lapr_allow_self_management'] ?? 0) !== 1) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_self_management_blocked')], 'encode');
        return;
    }

    // Rate limiting (IP + hostname)
    $ip = getClientIpServer();
    $rl = laprCheckRateLimit($ip, $hostname, $SETTINGS);
    if ($rl['allowed'] === false) {
        echo prepareExchangedData([
            'error' => true,
            'message' => $lang->get('lapr_rate_limited'),
            'retry_after' => $rl['retry_after'],
        ], 'encode');
        return;
    }

    // The credential item must be readable by the user (folder and item restrictions)
    // and non-personal: the test sends its password to the submitted host.
    $item = DB::queryFirstRow(
        'SELECT id, id_tree, perso FROM ' . prefixTable('items') . '
         WHERE id = %i AND inactif = 0 AND deleted_at IS NULL',
        $credentialItemId
    );
    if ($item === null || (int) $item['perso'] === 1
        || laprUserCanReadItem((int) $item['id'], (int) $item['id_tree'], $session) === false
    ) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }

    $credentialConflict = laprEndpointCredentialConflict(
        $credentialItemId,
        $authMethod,
        laprReplaceableEndpointIds($targets)
    );
    if ($credentialConflict === 'managed_item') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_managed_item_cannot_be_credential')], 'encode');
        return;
    }
    if ($credentialConflict === 'shared_password') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_password_credential_already_used')], 'encode');
        return;
    }
    if ($credentialConflict === 'mixed_auth') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_credential_auth_method_conflict')], 'encode');
        return;
    }

    $arguments = [
        'endpoint' => [
            'hostname' => $hostname,
            'port' => $port,
            'ssh_username' => $sshUsername,
            'ssh_auth_method' => $authMethod,
        ],
        'credential_item_id' => $credentialItemId,
        'self_target' => $selfTarget,
        'author' => $userId,
    ];

    DB::insert(prefixTable('background_tasks'), [
        'created_at' => (string) time(),
        'process_type' => 'lapr_ssh_test',
        'arguments' => json_encode($arguments, JSON_UNESCAPED_SLASHES),
        'is_in_progress' => 0,
        'status' => 'new',
    ]);
    $taskId = (int) DB::insertId();

    triggerBackgroundHandler();

    echo prepareExchangedData(['error' => false, 'task_id' => $taskId], 'encode');
}

/**
 * Poll a running SSH test task. On success, returns an HMAC-signed snapshot the
 * client sends back at save time (test→save integrity).
 *
 * @param array    $data   Decoded client payload
 * @param int      $userId Acting user id
 * @param Language $lang   Language helper
 * @return void
 */
function laprTestStatus(array $data, int $userId, Language $lang): void
{
    $taskId = (int) ($data['task_id'] ?? 0);
    if ($taskId <= 0) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_invalid_task')], 'encode');
        return;
    }

    $task = DB::queryFirstRow(
        'SELECT increment_id, process_type, status, output, arguments, is_in_progress
         FROM ' . prefixTable('background_tasks') . '
         WHERE increment_id = %i AND process_type = %s',
        $taskId,
        'lapr_ssh_test'
    );
    // Task ids are sequential: bind the result to the operator who started the
    // test, or polling by id would disclose another operator's enrollment data.
    if ($task === null || laprTaskBelongsToUser($task['arguments'] ?? null, $userId) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_task_not_found')], 'encode');
        return;
    }

    $output = json_decode((string) ($task['output'] ?? '{}'), true) ?: [];
    // The connection parameters that were actually tested (and allowlist-checked in
    // start_test) live in the server-stored task arguments — NOT in any client field.
    // Binding them into the signed snapshot is what prevents an allowlist bypass at
    // save time (a valid snapshot from an allowed host cannot be replayed to store a
    // different, non-allowlisted hostname).
    $taskArgs = json_decode((string) ($task['arguments'] ?? '{}'), true) ?: [];
    if ((int) ($taskArgs['endpoint_id'] ?? 0) > 0) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_task_not_found')], 'encode');
        return;
    }
    $testedEndpoint = is_array($taskArgs['endpoint'] ?? null) ? $taskArgs['endpoint'] : [];
    $selfTarget = is_array($taskArgs['self_target'] ?? null)
        ? $taskArgs['self_target']
        : ['is_self' => false, 'confidence' => 'none', 'reason' => ''];
    $finished = (int) $task['is_in_progress'] === -1
        || in_array((string) $task['status'], ['completed', 'failed', 'cancelled'], true);

    if ($finished === false) {
        echo prepareExchangedData([
            'error' => false,
            'finished' => false,
            'step' => $output['step'] ?? 'connecting',
        ], 'encode');
        return;
    }

    if (($output['success'] ?? false) !== true) {
        echo prepareExchangedData([
            'error' => false,
            'finished' => true,
            'success' => false,
            'error_code' => $output['error_code'] ?? 'ERR_UNKNOWN',
        ], 'encode');
        return;
    }

    // Sign a snapshot of the tested connection so the save step cannot be tampered.
    // The connection parameters are the authoritative, allowlist-checked values from
    // the task arguments; laprAddEndpoint derives the stored endpoint from these.
    $snapshot = [
        'task_id' => $taskId,
        'hostname' => (string) ($testedEndpoint['hostname'] ?? ''),
        'port' => (int) ($testedEndpoint['port'] ?? 22),
        'ssh_username' => (string) ($testedEndpoint['ssh_username'] ?? ''),
        'ssh_auth_method' => (string) ($testedEndpoint['ssh_auth_method'] ?? 'password'),
        'credential_item_id' => (int) ($taskArgs['credential_item_id'] ?? 0),
        'self_target' => $selfTarget,
        'fingerprint' => (string) ($output['fingerprint'] ?? ''),
        'os_info' => $output['os_info'] ?? [],
        'capabilities' => $output['capabilities'] ?? [],
        'can_rotate' => (bool) ($output['can_rotate'] ?? false),
    ];
    $signed = laprSignSnapshot($snapshot);

    echo prepareExchangedData([
        'error' => false,
        'finished' => true,
        'success' => true,
        'can_rotate' => (bool) ($output['can_rotate'] ?? false),
        'fingerprint' => (string) ($output['fingerprint'] ?? ''),
        'os_info' => $output['os_info'] ?? [],
        'capabilities' => $output['capabilities'] ?? [],
        'self_target' => $selfTarget,
        'snapshot' => $signed['payload'],
        'snapshot_sig' => $signed['sig'],
    ], 'encode');
}

/**
 * Queue a background availability, OS and rotation-capability check for an
 * already enrolled endpoint.
 *
 * @param array                  $data     Decoded client payload
 * @param SessionInterface       $session  Current session
 * @param array<string, mixed>   $SETTINGS TeamPass settings
 * @param int                    $userId   Acting user id
 * @param Language               $lang     Language helper
 * @param bool                   $resume   Reactivate the endpoint only after a successful check
 * @return void
 */
function laprStartEndpointCheck(
    array $data,
    SessionInterface $session,
    array $SETTINGS,
    int $userId,
    Language $lang,
    bool $resume = false
): void {
    $endpointId = (int) ($data['id'] ?? 0);
    if ($endpointId <= 0 || laprUserCanUseEndpoint($endpointId, $session) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }

    $endpoint = DB::queryFirstRow(
        'SELECT id, hostname, status FROM ' . prefixTable('lapr_endpoints') . '
         WHERE id = %i AND status != %s',
        $endpointId,
        'deleted'
    );
    if ($endpoint === null) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_not_found')], 'encode');
        return;
    }
    if ($resume === true && (string) $endpoint['status'] !== 'disabled') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_not_paused')], 'encode');
        return;
    }
    if (laprIsHostnameAllowed((string) $endpoint['hostname'], $SETTINGS) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_hostname_not_allowed')], 'encode');
        return;
    }

    $rateLimit = laprCheckRateLimit(getClientIpServer(), (string) $endpoint['hostname'], $SETTINGS);
    if ($rateLimit['allowed'] === false) {
        echo prepareExchangedData([
            'error' => true,
            'message' => $lang->get('lapr_rate_limited'),
            'retry_after' => $rateLimit['retry_after'],
        ], 'encode');
        return;
    }

    $pending = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . '
         WHERE process_type = %s AND item_id = %i AND is_in_progress IN (0,1)
         AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)',
        'lapr_ssh_test',
        $endpointId
    );
    if ($pending > 0) {
        echo prepareExchangedData([
            'error' => true,
            'message' => $lang->get('lapr_endpoint_check_already_running'),
        ], 'encode');
        return;
    }

    DB::insert(prefixTable('background_tasks'), [
        'created_at' => (string) time(),
        'process_type' => 'lapr_ssh_test',
        'arguments' => json_encode([
            'endpoint_id' => $endpointId,
            'trigger' => $resume ? 'resume' : 'manual',
            'author' => $userId,
            'resume_on_success' => $resume,
        ], JSON_UNESCAPED_SLASHES),
        'is_in_progress' => 0,
        'item_id' => $endpointId,
        'status' => 'new',
    ]);
    $taskId = (int) DB::insertId();
    triggerBackgroundHandler();

    echo prepareExchangedData(['error' => false, 'task_id' => $taskId], 'encode');
}

/**
 * Poll a manual enrolled-endpoint check. The task is bound to its author and
 * the endpoint ACL is re-evaluated on every poll.
 *
 * @param array            $data    Decoded client payload
 * @param SessionInterface $session Current session
 * @param int              $userId  Acting user id
 * @param Language         $lang    Language helper
 * @return void
 */
function laprEndpointCheckStatus(array $data, SessionInterface $session, int $userId, Language $lang): void
{
    $taskId = (int) ($data['task_id'] ?? 0);
    $task = $taskId > 0 ? DB::queryFirstRow(
        'SELECT increment_id, status, output, arguments, is_in_progress
         FROM ' . prefixTable('background_tasks') . '
         WHERE increment_id = %i AND process_type = %s',
        $taskId,
        'lapr_ssh_test'
    ) : null;
    $taskArgs = $task === null
        ? []
        : (json_decode((string) ($task['arguments'] ?? '{}'), true) ?: []);
    $endpointId = (int) ($taskArgs['endpoint_id'] ?? 0);

    if ($task === null
        || $endpointId <= 0
        || laprTaskBelongsToUser($task['arguments'] ?? null, $userId) === false
        || laprUserCanUseEndpoint($endpointId, $session) === false
    ) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_task_not_found')], 'encode');
        return;
    }

    $finished = (int) $task['is_in_progress'] === -1
        || in_array((string) $task['status'], ['completed', 'failed', 'cancelled'], true);
    $output = json_decode((string) ($task['output'] ?? '{}'), true) ?: [];
    if ($finished === false) {
        echo prepareExchangedData([
            'error' => false,
            'finished' => false,
            'step' => $output['step'] ?? 'connecting',
        ], 'encode');
        return;
    }

    echo prepareExchangedData([
        'error' => false,
        'finished' => true,
        'endpoint_id' => $endpointId,
        'success' => (bool) ($output['success'] ?? false),
        'reachable' => (bool) ($output['reachable'] ?? false),
        'error_code' => (string) ($output['error_code'] ?? ''),
        'os_info' => is_array($output['os_info'] ?? null) ? $output['os_info'] : [],
        'capabilities' => is_array($output['capabilities'] ?? null) ? $output['capabilities'] : [],
        'can_rotate' => (bool) ($output['can_rotate'] ?? false),
        'resumed' => (bool) ($output['resumed'] ?? false),
        'resume_requested' => (bool) ($taskArgs['resume_on_success'] ?? false),
        'due_accounts' => (bool) ($output['resumed'] ?? false) === true
            ? (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . '
                 WHERE endpoint_id = %i AND status = %s
                 AND next_rotation_at IS NOT NULL AND next_rotation_at <= %s',
                $endpointId,
                'active',
                date('Y-m-d H:i:s')
            )
            : 0,
        'hostkey' => laprPresentedHostkey($endpointId, $output),
    ], 'encode');
}

/**
 * Persist an endpoint after a verified SSH test (snapshot HMAC + save form).
 *
 * The connection parameters (hostname/port/user/auth/credential) are taken from
 * the HMAC-signed snapshot — the values that were actually tested AND
 * allowlist-checked in start_test — never from separate client fields. This is
 * what stops a valid snapshot from an allowed host being replayed to store a
 * different, non-allowlisted hostname (SSRF / allowlist bypass). Only the label
 * and the host-key-skip choice are honoured from the save form.
 *
 * @param array    $data     Decoded client payload
 * @param SessionInterface $session Current user session
 * @param int      $userId   Acting user id
 * @param array    $SETTINGS TeamPass settings (allowlist re-check)
 * @param Language $lang     Language helper
 * @return void
 */
function laprAddEndpoint(array $data, SessionInterface $session, int $userId, array $SETTINGS, Language $lang): void
{
    $label = trim((string) ($data['label'] ?? ''));
    $skipHostkey = (int) ($data['skip_hostkey_verification'] ?? 0) === 1 ? 1 : 0;
    $selfManagementAcknowledged = (int) ($data['self_management_ack'] ?? 0) === 1;
    $snapshot = (array) ($data['snapshot'] ?? []);
    $snapshotSig = (string) ($data['snapshot_sig'] ?? '');

    // Verify the test snapshot (test→save integrity) BEFORE trusting any of its fields.
    if ($snapshotSig === '' || laprVerifySnapshot($snapshot, $snapshotSig) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_test_required_before_save')], 'encode');
        return;
    }

    // Connection params are authoritative from the signed snapshot, not the client form.
    $hostname = trim((string) ($snapshot['hostname'] ?? ''));
    $port = (int) ($snapshot['port'] ?? 22);
    $sshUsername = trim((string) ($snapshot['ssh_username'] ?? ''));
    $authMethod = ((string) ($snapshot['ssh_auth_method'] ?? 'password')) === 'key' ? 'key' : 'password';
    $credentialItemId = (int) ($snapshot['credential_item_id'] ?? 0);

    if ($label === '' || $hostname === '' || $sshUsername === '' || $credentialItemId <= 0) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_empty_data')], 'encode');
        return;
    }

    // Revalidate the credential item at the save boundary. Folder access or
    // item state may have changed since the asynchronous SSH test started.
    $credentialItem = DB::queryFirstRow(
        'SELECT id, id_tree, perso FROM ' . prefixTable('items') . '
         WHERE id = %i AND inactif = 0 AND deleted_at IS NULL',
        $credentialItemId
    );
    if ($credentialItem === null || (int) $credentialItem['perso'] === 1
        || laprUserCanReadItem((int) $credentialItem['id'], (int) $credentialItem['id_tree'], $session) === false
    ) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }

    // Defence in depth: re-check the allowlist against the (snapshot) hostname, in case
    // the allowlist changed between test and save, or the snapshot predates a tightening.
    if (laprIsHostnameAllowed($hostname, $SETTINGS) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_hostname_not_allowed')], 'encode');
        return;
    }

    $targets = laprFindEndpointTargets($hostname, $port, $session);
    $targetConflict = laprEndpointTargetConflictMessage($targets);
    if ($targetConflict !== '') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get($targetConflict)], 'encode');
        return;
    }

    $selfTarget = laprClassifySelfTarget($hostname, $SETTINGS);
    if ($selfTarget['is_self'] === true) {
        if ((int) ($SETTINGS['lapr_allow_self_management'] ?? 0) !== 1) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_self_management_blocked')], 'encode');
            return;
        }
        if ($selfManagementAcknowledged === false) {
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_self_management_ack_required')], 'encode');
            return;
        }
    }

    $credentialConflict = laprEndpointCredentialConflict(
        $credentialItemId,
        $authMethod,
        laprReplaceableEndpointIds($targets)
    );
    if ($credentialConflict === 'managed_item') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_managed_item_cannot_be_credential')], 'encode');
        return;
    }
    if ($credentialConflict === 'shared_password') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_password_credential_already_used')], 'encode');
        return;
    }
    if ($credentialConflict === 'mixed_auth') {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_credential_auth_method_conflict')], 'encode');
        return;
    }

    // D5: refuse enrollment when the endpoint cannot rotate, unless host-key
    // verification is deliberately skipped (lab escape hatch still requires rotate capability).
    if ((bool) ($snapshot['can_rotate'] ?? false) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_cannot_rotate')], 'encode');
        return;
    }

    $fingerprint = (string) ($snapshot['fingerprint'] ?? '');
    $osInfoPayload = is_array($snapshot['os_info'] ?? null) ? $snapshot['os_info'] : [];
    $osInfoPayload['lapr_self_target'] = $selfTarget;
    $osInfo = json_encode($osInfoPayload, JSON_UNESCAPED_SLASHES);
    $capabilities = json_encode($snapshot['capabilities'] ?? [], JSON_UNESCAPED_SLASHES);

    DB::startTransaction();
    try {
        // Serialize enrollment with folder/item deletion and revalidate the
        // credential at the final write boundary.
        $lockedCredential = DB::queryFirstRow(
            'SELECT id, id_tree, perso FROM ' . prefixTable('items') . '
             WHERE id = %i AND inactif = 0 AND deleted_at IS NULL
             FOR UPDATE',
            $credentialItemId
        );
        if ($lockedCredential === null
            || (int) $lockedCredential['perso'] === 1
            || (int) $lockedCredential['id_tree'] !== (int) $credentialItem['id_tree']
            || laprUserCanReadItem((int) $lockedCredential['id'], (int) $lockedCredential['id_tree'], $session) === false
        ) {
            DB::rollback();
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            return;
        }

        // Replace the endpoints of this host whose SSH credential is gone, then
        // make sure no usable one took the target meanwhile.
        $replacedEndpointIds = laprRetireUnusableEndpointTargets($hostname, $port, $userId);
        foreach ($replacedEndpointIds as $replacedEndpointId) {
            laprCancelPendingEndpointRotations($replacedEndpointId, 'ERR_ENDPOINT_DELETED', 'ENDPOINT_REMOVED');
            $releasedAccounts = laprReleaseEndpointAccounts($replacedEndpointId, $userId, 'endpoint_replaced');
            laprAuditLog('endpoint_delete', $replacedEndpointId, $userId, [
                'reason' => 'credential_unavailable',
                'released_accounts' => $releasedAccounts,
            ], 'success');
        }
        if (laprEndpointTargetExists($hostname, $port) === true) {
            DB::rollback();
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_already_enrolled')], 'encode');
            return;
        }

        DB::insert(prefixTable('lapr_endpoints'), [
            'label' => $label,
            'hostname' => $hostname,
            'port' => $port,
            'ssh_username' => $sshUsername,
            'ssh_auth_method' => $authMethod,
            'ssh_credential_source' => $credentialItemId,
            'os_info' => $osInfo,
            'capabilities' => $capabilities,
            'ssh_hostkey_fingerprint' => $fingerprint,
            'ssh_hostkey_verified' => $skipHostkey === 1 ? 0 : 1,
            'status' => 'active',
            'last_check_at' => date('Y-m-d H:i:s'),
            'last_error' => null,
            'next_check_at' => laprComputeNextEndpointCheck($SETTINGS),
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $endpointId = (int) DB::insertId();

        laprAuditLog('endpoint_add', $endpointId, $userId, [
            'label' => $label,
            'hostname' => $hostname,
            'port' => $port,
            'hostkey_verified' => $skipHostkey === 1 ? 0 : 1,
            'self_target' => $selfTarget['is_self'],
            'self_target_confidence' => $selfTarget['confidence'],
            'replaced_endpoints' => count($replacedEndpointIds),
        ], 'success', null);
        DB::commit();
    } catch (Throwable $exception) {
        DB::rollback();
        throw $exception;
    }

    echo prepareExchangedData([
        'error' => false,
        'message' => $lang->get($replacedEndpointIds === [] ? 'lapr_endpoint_saved' : 'lapr_endpoint_saved_replaced'),
        'id' => $endpointId,
    ], 'encode');
}

/**
 * Language key refusing an enrollment of a host:port already held by an
 * endpoint with a usable SSH credential, or '' when the enrollment may go on
 * (free target, or only endpoints whose credential is gone, which the save
 * replaces).
 *
 * @param array<int, array{id: int, credential_usable: bool, credential_readable: bool}> $targets
 *        Result of laprFindEndpointTargets() for the caller
 * @return string
 */
function laprEndpointTargetConflictMessage(array $targets): string
{
    $state = laprResolveEndpointTargetState($targets);
    if ($state === 'enrolled') {
        return 'lapr_endpoint_already_enrolled';
    }
    if ($state === 'enrolled_inaccessible') {
        return 'lapr_endpoint_already_enrolled_inaccessible';
    }

    return '';
}

/**
 * Soft-delete an endpoint and release its managed accounts.
 *
 * Also reachable for an endpoint whose SSH credential became unusable, from
 * the operators who can read the folder holding that credential.
 *
 * @param array            $data    Decoded client payload
 * @param SessionInterface $session Current session
 * @param int              $userId  Acting user id
 * @param Language         $lang    Language helper
 * @return void
 */
function laprDeleteEndpoint(array $data, SessionInterface $session, int $userId, Language $lang): void
{
    $endpointId = (int) ($data['id'] ?? 0);
    if ($endpointId <= 0) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_invalid_endpoint')], 'encode');
        return;
    }

    if (laprUserCanDeleteEndpoint($endpointId, $session) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }

    $exists = DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('lapr_endpoints') . ' WHERE id = %i AND status != %s',
        $endpointId,
        'deleted'
    );
    if ((int) $exists === 0) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_not_found')], 'encode');
        return;
    }

    DB::update(prefixTable('lapr_endpoints'), [
        'status' => 'deleted',
        'updated_by' => $userId,
    ], 'id = %i', $endpointId);

    laprCancelPendingEndpointRotations($endpointId, 'ERR_ENDPOINT_DELETED', 'ENDPOINT_REMOVED');

    // Release the managed accounts (soft deletion, no cascade — C6). Pausing
    // them left items locked by accounts nobody could see or remove.
    $releasedAccounts = laprReleaseEndpointAccounts($endpointId, $userId, 'endpoint_deleted');

    laprAuditLog('endpoint_delete', $endpointId, $userId, ['released_accounts' => $releasedAccounts], 'success');

    echo prepareExchangedData([
        'error' => false,
        'message' => $lang->get('lapr_endpoint_deleted_accounts_released'),
    ], 'encode');
}

/**
 * Pause automatic rotations for one endpoint without altering account state,
 * retry counters, or due dates. Pending rotations are closed neutrally; a
 * running worker performs the same endpoint-state check before SSH mutation.
 *
 * @param array            $data    Decoded client payload
 * @param SessionInterface $session Current session
 * @param int              $userId  Acting user id
 * @param Language         $lang    Language helper
 * @return void
 */
function laprPauseEndpoint(array $data, SessionInterface $session, int $userId, Language $lang): void
{
    $endpointId = (int) ($data['id'] ?? 0);
    $reason = (string) ($data['reason'] ?? 'operator_request');
    $allowedReasons = ['maintenance', 'incident', 'access_change', 'operator_request'];
    if (in_array($reason, $allowedReasons, true) === false) {
        $reason = 'operator_request';
    }

    if ($endpointId <= 0 || laprUserCanUseEndpoint($endpointId, $session) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }

    $endpoint = DB::queryFirstRow(
        'SELECT id, status FROM ' . prefixTable('lapr_endpoints') . '
         WHERE id = %i AND status != %s',
        $endpointId,
        'deleted'
    );
    if ($endpoint === null) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_not_found')], 'encode');
        return;
    }
    if ((string) $endpoint['status'] === 'disabled') {
        echo prepareExchangedData(['error' => false, 'message' => $lang->get('lapr_endpoint_already_paused')], 'encode');
        return;
    }

    DB::startTransaction();
    try {
        DB::update(prefixTable('lapr_endpoints'), [
            'status' => 'disabled',
            'updated_by' => $userId,
        ], 'id = %i AND status NOT IN %ls', $endpointId, ['disabled', 'deleted']);
        if ((int) DB::affectedRows() === 0) {
            DB::rollback();
            echo prepareExchangedData([
                'error' => false,
                'message' => $lang->get('lapr_endpoint_already_paused'),
            ], 'encode');
            return;
        }

        $cancelledTasks = laprCancelPendingEndpointRotations(
            $endpointId,
            'ERR_ENDPOINT_PAUSED',
            'ENDPOINT_ROTATIONS_PAUSED'
        );
        laprAuditLog('endpoint_pause', $endpointId, $userId, [
            'reason' => $reason,
            'cancelled_tasks' => $cancelledTasks,
        ], 'success');
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
            error_log(
                'TEAMPASS Error - LAPR endpoint pause transaction failed for endpoint '
                . $endpointId . ': ' . $e->getMessage()
            );
        }
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error')], 'encode');
        return;
    }

    echo prepareExchangedData(['error' => false, 'message' => $lang->get('lapr_endpoint_paused')], 'encode');
}

/**
 * Cancel rotations that have not started for every managed account attached to
 * an endpoint. Administrative cancellation is deliberately not a worker error.
 *
 * @param int    $endpointId Endpoint id
 * @param string $errorCode  Secret-free cancellation code
 * @param string $message    Stable cancellation message
 * @return int Number of cancelled tasks
 */
function laprCancelPendingEndpointRotations(int $endpointId, string $errorCode, string $message): int
{
    $accountIds = array_map('intval', (array) DB::queryFirstColumn(
        'SELECT id FROM ' . prefixTable('lapr_accounts') . '
         WHERE endpoint_id = %i AND status != %s',
        $endpointId,
        'deleted'
    ));
    if ($accountIds === []) {
        return 0;
    }

    $timestamp = time();
    DB::update(prefixTable('background_tasks'), [
        'is_in_progress' => -1,
        'finished_at' => $timestamp,
        'updated_at' => $timestamp,
        'status' => 'cancelled',
        'output' => json_encode([
            'success' => false,
            'error_code' => $errorCode,
            'message' => $message,
        ], JSON_UNESCAPED_SLASHES),
    ], 'process_type = %s AND item_id IN %li AND is_in_progress = 0
        AND (finished_at IS NULL OR finished_at = %s OR finished_at = %s)',
        'lapr_rotation',
        $accountIds,
        '',
        '0'
    );

    return (int) DB::affectedRows();
}

/**
 * Restore a soft-deleted endpoint. Its managed accounts were released by the
 * deletion and must be added again.
 *
 * @param array            $data    Decoded client payload
 * @param SessionInterface $session Current session
 * @param int              $userId  Acting user id
 * @param Language         $lang    Language helper
 * @return void
 */
function laprRestoreEndpoint(array $data, SessionInterface $session, int $userId, Language $lang): void
{
    $endpointId = (int) ($data['id'] ?? 0);
    if ($endpointId <= 0) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_invalid_endpoint')], 'encode');
        return;
    }

    // The same host:port may have been enrolled again while this endpoint was
    // deleted. Restoring it would create the duplicate target that rotation now
    // refuses permanently (ERR_DUPLICATE_ENDPOINT_TARGET), leaving both accounts
    // in error with no way back through the interface.
    $deletedEndpoint = DB::queryFirstRow(
        'SELECT hostname, port, ssh_credential_source FROM ' . prefixTable('lapr_endpoints') . '
         WHERE id = %i AND status = %s',
        $endpointId,
        'deleted'
    );
    if ($deletedEndpoint === null) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_not_found')], 'encode');
        return;
    }
    // laprUserCanUseEndpoint() refuses a deleted endpoint: the right to read its credential is checked
    // here, before anything is told about the host, then again under the lock.
    $credentialFolder = DB::queryFirstField(
        'SELECT id_tree FROM ' . prefixTable('items') . ' WHERE id = %i AND perso = 0',
        (int) $deletedEndpoint['ssh_credential_source']
    );
    if ($credentialFolder === null) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_credential_unavailable')], 'encode');
        return;
    }
    $credentialId = (int) $deletedEndpoint['ssh_credential_source'];
    if (laprUserCanReadItem($credentialId, (int) $credentialFolder, $session) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }
    if (laprEndpointTargetExists(
        (string) $deletedEndpoint['hostname'],
        (int) $deletedEndpoint['port'],
        $endpointId
    ) === true) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_already_enrolled')], 'encode');
        return;
    }

    DB::startTransaction();
    try {
        // Lock the credential before the endpoint row, matching folder deletion's
        // item → relation lock order and avoiding a deadlock cycle.
        $lockedCredential = DB::queryFirstRow(
            'SELECT id, id_tree, perso FROM ' . prefixTable('items') . '
             WHERE id = %i AND inactif = 0 AND deleted_at IS NULL
             FOR UPDATE',
            (int) $deletedEndpoint['ssh_credential_source']
        );
        if ($lockedCredential === null
            || (int) $lockedCredential['perso'] === 1
        ) {
            DB::rollback();
            echo prepareExchangedData(
                ['error' => true, 'message' => $lang->get('lapr_endpoint_credential_unavailable')],
                'encode'
            );
            return;
        }
        if (laprUserCanReadItem((int) $lockedCredential['id'], (int) $lockedCredential['id_tree'], $session) === false) {
            DB::rollback();
            echo prepareExchangedData(
                ['error' => true, 'message' => $lang->get('error_not_allowed_to')],
                'encode'
            );
            return;
        }

        $lockedEndpoint = DB::queryFirstRow(
            'SELECT id FROM ' . prefixTable('lapr_endpoints') . '
             WHERE id = %i AND status = %s
             FOR UPDATE',
            $endpointId,
            'deleted'
        );
        if ($lockedEndpoint === null) {
            DB::rollback();
            echo prepareExchangedData(['error' => true, 'message' => $lang->get('lapr_endpoint_not_found')], 'encode');
            return;
        }

        DB::update(prefixTable('lapr_endpoints'), [
            'status' => 'active',
            'updated_by' => $userId,
        ], 'id = %i AND status = %s', $endpointId, 'deleted');

        laprAuditLog('endpoint_edit', $endpointId, $userId, ['restored' => true], 'success');
        DB::commit();
    } catch (Throwable $exception) {
        DB::rollback();
        throw $exception;
    }

    echo prepareExchangedData(['error' => false, 'message' => $lang->get('lapr_endpoint_restored')], 'encode');
}

/**
 * The key a server showed instead of the known one, with what laprTrustHostkey() needs to accept it.
 * The check stopped before the login: the SSH credential was not sent to that server.
 *
 * @param int                  $endpointId Endpoint id
 * @param array<string, mixed> $output     Result of the check
 *
 * @return array{known: string, presented: string, snapshot: array<string, mixed>, snapshot_sig: string}|null
 */
function laprPresentedHostkey(int $endpointId, array $output): ?array
{
    $presented = (string) ($output['presented_fingerprint'] ?? '');
    if ($presented === '') {
        return null;
    }
    $endpoint = DB::queryFirstRow(
        'SELECT hostname, port, ssh_username, ssh_credential_source, ssh_hostkey_fingerprint
         FROM ' . prefixTable('lapr_endpoints') . ' WHERE id = %i AND status != %s',
        $endpointId,
        'deleted'
    );
    if ($endpoint === null || (string) $endpoint['ssh_hostkey_fingerprint'] === $presented) {
        return null;
    }
    $signed = laprSignSnapshot([
        'purpose' => 'hostkey',
        'endpoint_id' => $endpointId,
        'hostname' => (string) $endpoint['hostname'],
        'port' => (int) $endpoint['port'],
        'ssh_username' => (string) $endpoint['ssh_username'],
        'credential_item_id' => (int) $endpoint['ssh_credential_source'],
        'known_fingerprint' => (string) $endpoint['ssh_hostkey_fingerprint'],
        'fingerprint' => $presented,
        'presented_at' => (int) ($output['presented_at'] ?? 0),
    ]);

    return [
        'known' => (string) $endpoint['ssh_hostkey_fingerprint'],
        'presented' => $presented,
        'snapshot' => $signed['payload'],
        'snapshot_sig' => $signed['sig'],
    ];
}

/**
 * Trust a new host key after a mismatch. Requires the snapshot signed by
 * laprPresentedHostkey(): it only serves for the key it replaces, during
 * LAPR_HOSTKEY_ACCEPT_SECONDS.
 *
 * @param array            $data    Decoded client payload
 * @param SessionInterface $session Current session
 * @param int              $userId  Acting user id
 * @param Language         $lang    Language helper
 * @return void
 */
function laprTrustHostkey(array $data, SessionInterface $session, int $userId, Language $lang): void
{
    $endpointId = (int) ($data['id'] ?? 0);
    $snapshot = (array) ($data['snapshot'] ?? []);
    $snapshotSig = (string) ($data['snapshot_sig'] ?? '');

    if ($endpointId <= 0 || $snapshotSig === '' || laprVerifySnapshot($snapshot, $snapshotSig) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('linux_key_stale')], 'encode');
        return;
    }

    // Accepting a new host key is a trust decision on the endpoint: restrict it
    // to operators who can read the SSH credential that will be sent to it.
    if (laprUserCanUseEndpoint($endpointId, $session) === false) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        return;
    }

    // Bind the verified snapshot to THIS endpoint: the check must have been
    // run against the same host/port/user/credential we are about to trust. This
    // stops a fingerprint obtained from a different (attacker-controlled) host being
    // trusted onto an existing endpoint. A snapshot of an enrollment, or one whose
    // known key was replaced since, is refused too.
    $endpoint = DB::queryFirstRow(
        'SELECT hostname, port, ssh_username, ssh_credential_source, ssh_hostkey_fingerprint
         FROM ' . prefixTable('lapr_endpoints') . ' WHERE id = %i AND status != %s',
        $endpointId,
        'deleted'
    );
    if ($endpoint === null
        || (string) $endpoint['hostname'] !== (string) ($snapshot['hostname'] ?? '')
        || (int) $endpoint['port'] !== (int) ($snapshot['port'] ?? 0)
        || (string) $endpoint['ssh_username'] !== (string) ($snapshot['ssh_username'] ?? '')
        || (int) $endpoint['ssh_credential_source'] !== (int) ($snapshot['credential_item_id'] ?? 0)
        || ($snapshot['purpose'] ?? '') !== 'hostkey'
        || (int) ($snapshot['endpoint_id'] ?? 0) !== $endpointId
        || (string) ($snapshot['fingerprint'] ?? '') === ''
        || (string) $endpoint['ssh_hostkey_fingerprint'] !== (string) ($snapshot['known_fingerprint'] ?? '')
        || (int) ($snapshot['presented_at'] ?? 0) < time() - LAPR_HOSTKEY_ACCEPT_SECONDS
    ) {
        echo prepareExchangedData(['error' => true, 'message' => $lang->get('linux_key_stale')], 'encode');
        return;
    }

    DB::update(prefixTable('lapr_endpoints'), [
        'ssh_hostkey_fingerprint' => (string) $snapshot['fingerprint'],
        'ssh_hostkey_verified' => 1,
        'last_error' => null,
        'updated_by' => $userId,
    ], 'id = %i', $endpointId);
    // A pause is only lifted by laprStartEndpointCheck(), which checks the server first
    DB::update(
        prefixTable('lapr_endpoints'),
        ['status' => 'active'],
        'id = %i AND status NOT IN %ls',
        $endpointId,
        ['disabled', 'deleted']
    );

    laprAuditLog('endpoint_edit', $endpointId, $userId, ['hostkey_trusted' => true], 'success');

    echo prepareExchangedData(['error' => false, 'message' => $lang->get('lapr_hostkey_updated')], 'encode');
}
