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
 * @file      lapr.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use Symfony\Component\HttpFoundation\Session\SessionInterface;
use TeampassClasses\Language\Language;

// Defaults used when a managed account has no policy (decision D3 — Option B)
if (defined('LAPR_DEFAULT_PASSWORD_LENGTH') === false) {
    define('LAPR_DEFAULT_PASSWORD_LENGTH', 24);
}
if (defined('LAPR_DEFAULT_FREQUENCY_DAYS') === false) {
    define('LAPR_DEFAULT_FREQUENCY_DAYS', 30);
}
// Time to accept the new key of a server once a check has shown it
if (defined('LAPR_HOSTKEY_ACCEPT_SECONDS') === false) {
    define('LAPR_HOSTKEY_ACCEPT_SECONDS', 1800);
}
// POSIX/useradd username rule (risk R1 — mandatory server-side validation)
if (defined('LAPR_USERNAME_REGEX') === false) {
    define('LAPR_USERNAME_REGEX', '/^[a-z_][a-z0-9_-]{0,31}\$?$/');
}

/**
 * Whether the current user may use the LAPR module.
 *
 * Central permission gate for item-dependent LAPR operations: the module must
 * be enabled globally AND the user must be a non-admin holding the per-user
 * flag. TeamPass administrators configure LAPR through admin_lapr but cannot
 * access items, endpoints, managed accounts, or rotation policies.
 *
 * @param SessionInterface $session  Current session
 * @param array            $SETTINGS TeamPass settings
 *
 * @return bool
 */
function laprCheckPermission(SessionInterface $session, array $SETTINGS): bool
{
    if ((int) ($SETTINGS['lapr_enabled'] ?? 0) !== 1) {
        return false;
    }

    return (int) $session->get('user-admin') !== 1
        && (int) $session->get('user-can_manage_lapr') === 1;
}

/**
 * Write an entry into the LAPR audit log. Secrets must NEVER be passed in
 * $details or $errorMessage (guard-rail G9) — callers are responsible for
 * whitelisting the fields they log.
 *
 * @param string      $actionType   Event type (endpoint_add|endpoint_test|rotation|...)
 * @param int|null    $endpointId   Related endpoint id
 * @param int         $userId       Acting user id (TP_USER_ID for the scheduler)
 * @param array       $details      Whitelisted context, stored as JSON
 * @param string      $result       'success' | 'failure' | 'warning'
 * @param int|null    $accountId    Related managed account id
 * @param string|null $errorMessage Error code / short message (no secrets)
 * @param string|null $ip           Client IP; resolved automatically when null
 *
 * @return void
 */
function laprAuditLog(
    string $actionType,
    ?int $endpointId,
    int $userId,
    array $details,
    string $result,
    ?int $accountId = null,
    ?string $errorMessage = null,
    ?string $ip = null
): void {
    if ($ip === null) {
        $ip = PHP_SAPI === 'cli' ? 'system' : getClientIpServer();
    }

    DB::insert(
        prefixTable('lapr_audit_log'),
        [
            'action_type' => $actionType,
            'endpoint_id' => $endpointId,
            'account_id' => $accountId,
            'user_id' => $userId,
            'ip_address' => substr($ip, 0, 45),
            'action_details' => json_encode($details, JSON_UNESCAPED_SLASHES),
            'result' => in_array($result, ['success', 'failure', 'warning'], true) ? $result : 'warning',
            'error_message' => $errorMessage,
            'created_at' => date('Y-m-d H:i:s'),
        ]
    );
}

/**
 * Sliding-window rate limit on SSH tests / endpoint adds, keyed by client IP
 * and by target hostname (both must pass). Uses settings
 * lapr_rate_limit_max_attempts / _window_seconds / _block_seconds.
 *
 * @param string $ip       Client IP (from getClientIpServer(), correction C14)
 * @param string $hostname Target hostname
 * @param array  $SETTINGS TeamPass settings
 *
 * @return array{allowed: bool, retry_after: int}
 */
function laprCheckRateLimit(string $ip, string $hostname, array $SETTINGS): array
{
    $maxAttempts = max(1, (int) ($SETTINGS['lapr_rate_limit_max_attempts'] ?? 5));
    $windowSeconds = max(1, (int) ($SETTINGS['lapr_rate_limit_window_seconds'] ?? 60));
    $blockSeconds = max(1, (int) ($SETTINGS['lapr_rate_limit_block_seconds'] ?? 300));
    $now = time();

    $scopes = [
        ['scope' => 'ip', 'value' => substr($ip, 0, 255)],
        ['scope' => 'hostname', 'value' => substr(strtolower($hostname), 0, 255)],
    ];

    foreach ($scopes as $entry) {
        $row = DB::queryFirstRow(
            'SELECT id, attempts, window_start, blocked_until FROM ' . prefixTable('lapr_rate_limit') . '
             WHERE scope = %s AND scope_value = %s',
            $entry['scope'],
            $entry['value']
        );

        if ($row === null) {
            DB::insert(
                prefixTable('lapr_rate_limit'),
                [
                    'scope' => $entry['scope'],
                    'scope_value' => $entry['value'],
                    'attempts' => 1,
                    'window_start' => $now,
                ]
            );
            continue;
        }

        // Currently blocked?
        if ($row['blocked_until'] !== null && (int) $row['blocked_until'] > $now) {
            return ['allowed' => false, 'retry_after' => (int) $row['blocked_until'] - $now];
        }

        if ($now - (int) $row['window_start'] > $windowSeconds) {
            // Window expired: reset
            DB::update(
                prefixTable('lapr_rate_limit'),
                ['attempts' => 1, 'window_start' => $now, 'blocked_until' => null],
                'id = %i',
                $row['id']
            );
            continue;
        }

        $attempts = (int) $row['attempts'] + 1;
        if ($attempts > $maxAttempts) {
            DB::update(
                prefixTable('lapr_rate_limit'),
                ['attempts' => $attempts, 'blocked_until' => $now + $blockSeconds],
                'id = %i',
                $row['id']
            );
            return ['allowed' => false, 'retry_after' => $blockSeconds];
        }

        DB::update(
            prefixTable('lapr_rate_limit'),
            ['attempts' => $attempts],
            'id = %i',
            $row['id']
        );
    }

    return ['allowed' => true, 'retry_after' => 0];
}

/**
 * Whether a hostname is allowed by the admin allowlist (risk R3 — primary
 * SSRF control). When the allowlist is disabled, everything is allowed.
 *
 * Allowlist format (setting lapr_allowlist): comma- or newline-separated
 * entries; an entry is an exact hostname/IP, or a domain suffix written as
 * '*.example.com'.
 *
 * @param string $hostname Target hostname
 * @param array  $SETTINGS TeamPass settings
 *
 * @return bool
 */
function laprIsHostnameAllowed(string $hostname, array $SETTINGS): bool
{
    if ((int) ($SETTINGS['lapr_allowlist_enabled'] ?? 0) !== 1) {
        return true;
    }

    $hostname = strtolower(trim($hostname));
    $raw = (string) ($SETTINGS['lapr_allowlist'] ?? '');
    $entries = preg_split('/[\s,]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY);
    if ($entries === false || count($entries) === 0) {
        // Allowlist enabled but empty: deny everything (fail closed)
        return false;
    }

    foreach ($entries as $entry) {
        if (strpos($entry, '*.') === 0) {
            $suffix = substr($entry, 1); // '.example.com'
            if (strlen($hostname) > strlen($suffix)
                && substr($hostname, -strlen($suffix)) === $suffix
            ) {
                return true;
            }
        } elseif ($entry === $hostname) {
            return true;
        }
    }

    return false;
}

/**
 * Normalize a hostname or IP address before LAPR compares endpoint targets.
 *
 * @param string $hostname Hostname or IP address
 *
 * @return string
 */
function laprNormalizeHostname(string $hostname): string
{
    $normalized = strtolower(trim($hostname));
    if (strlen($normalized) > 1 && $normalized[0] === '[' && substr($normalized, -1) === ']') {
        $normalized = substr($normalized, 1, -1);
    }

    return rtrim($normalized, '.');
}

/**
 * Identify targets that are certainly or probably the TeamPass host itself.
 *
 * This deliberately relies on local/configured identifiers instead of DNS:
 * DNS can be slow, mutable, and ambiguous behind proxies or containers.
 * Strong local identifiers are classified as confirmed; the public TeamPass
 * URL and the current HTTP host are classified as suspected because a reverse
 * proxy may terminate them on another machine.
 *
 * @param string                   $hostname Target hostname or IP
 * @param array<string,mixed>      $settings TeamPass settings
 * @param array<string,mixed>|null $server   HTTP server variables (injectable for tests)
 *
 * @return array{is_self: bool, confidence: string, reason: string}
 */
function laprClassifySelfTarget(string $hostname, array $settings, ?array $server = null): array
{
    $target = laprNormalizeHostname($hostname);
    if ($target === '') {
        return ['is_self' => false, 'confidence' => 'none', 'reason' => ''];
    }

    if ($target === 'localhost' || $target === '::1'
        || (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && strpos($target, '127.') === 0)
    ) {
        return ['is_self' => true, 'confidence' => 'confirmed', 'reason' => 'loopback'];
    }

    $server = $server ?? $_SERVER;
    $confirmed = [];
    foreach ([gethostname(), php_uname('n'), $server['SERVER_ADDR'] ?? ''] as $candidate) {
        $candidate = laprNormalizeHostname((string) $candidate);
        if ($candidate !== '') {
            $confirmed[$candidate] = true;
        }
    }
    if (isset($confirmed[$target]) === true) {
        return ['is_self' => true, 'confidence' => 'confirmed', 'reason' => 'local_host'];
    }

    $suspected = [];
    $configuredUrl = trim((string) ($settings['cpassman_url'] ?? ''));
    if ($configuredUrl !== '') {
        if (strpos($configuredUrl, '://') === false) {
            $configuredUrl = 'https://' . ltrim($configuredUrl, '/');
        }
        $configuredHost = parse_url($configuredUrl, PHP_URL_HOST);
        if (is_string($configuredHost) === true && $configuredHost !== '') {
            $suspected[laprNormalizeHostname($configuredHost)] = 'configured_url';
        }
    }
    foreach (['HTTP_HOST', 'SERVER_NAME'] as $serverKey) {
        $candidate = trim((string) ($server[$serverKey] ?? ''));
        if ($candidate === '') {
            continue;
        }
        $parsedHost = parse_url('http://' . $candidate, PHP_URL_HOST);
        if (is_string($parsedHost) === true && $parsedHost !== '') {
            $suspected[laprNormalizeHostname($parsedHost)] = 'request_host';
        }
    }
    if (isset($suspected[$target]) === true) {
        return ['is_self' => true, 'confidence' => 'suspected', 'reason' => $suspected[$target]];
    }

    return ['is_self' => false, 'confidence' => 'none', 'reason' => ''];
}

/**
 * Read the LAPR master switch directly from the database.
 *
 * Background workers use this instead of their cached settings immediately
 * before an SSH mutation, so disabling LAPR is authoritative without waiting
 * for the ConfigManager cache to expire.
 *
 * Marked impure on purpose: the value is mutable administrator state, so two
 * calls in the same request may legitimately disagree. Without this, static
 * analysis memoizes the first result and reports the deliberate re-check
 * performed just before a remote password change as dead code.
 *
 * @phpstan-impure
 *
 * @return bool
 */
function laprIsModuleEnabledFresh(): bool
{
    return (int) DB::queryFirstField(
        'SELECT valeur FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
        'admin',
        'lapr_enabled'
    ) === 1;
}

/**
 * Whether another non-deleted endpoint targets the same normalized host and port.
 *
 * The comparison is done in PHP with laprNormalizeHostname() rather than in SQL:
 * an equivalent SQL expression cannot strip the IPv6 brackets, so '[2001:db8::1]'
 * and '2001:db8::1' would be seen as two different targets here while the Health
 * monitor - which normalizes in PHP - reports them as a duplicate. Endpoints are
 * counted in tens, and the port filter keeps the scanned set small.
 *
 * @param string $hostname          Hostname or IP to look for
 * @param int    $port              SSH port
 * @param int    $excludeEndpointId Endpoint to ignore (its own row on an update)
 *
 * @return bool
 */
function laprEndpointTargetExists(string $hostname, int $port, int $excludeEndpointId = 0): bool
{
    $target = laprNormalizeHostname($hostname);
    if ($target === '') {
        return false;
    }

    $rows = DB::query(
        'SELECT id, hostname FROM ' . prefixTable('lapr_endpoints') . '
         WHERE port = %i AND status != %s',
        $port,
        'deleted'
    );
    foreach ($rows as $row) {
        if ($excludeEndpointId > 0 && (int) $row['id'] === $excludeEndpointId) {
            continue;
        }
        if (laprNormalizeHostname((string) $row['hostname']) === $target) {
            return true;
        }
    }

    return false;
}

/**
 * Non-deleted endpoints enrolled on a host:port, with the state of their SSH
 * credential item.
 *
 * A credential is usable while its item exists, is active, not deleted and not
 * personal: only then can TP_USER read it to authenticate. "Readable" adds the
 * caller's read access to the credential item, the same scope that decides
 * whether the caller sees the endpoint at all.
 *
 * @param string                $hostname Hostname or IP to look for
 * @param int                   $port     SSH port
 * @param SessionInterface|null $session  Caller, or null when readability is irrelevant
 *
 * @return array<int, array{id: int, credential_usable: bool, credential_readable: bool}>
 */
function laprFindEndpointTargets(string $hostname, int $port, ?SessionInterface $session = null): array
{
    $target = laprNormalizeHostname($hostname);
    if ($target === '') {
        return [];
    }

    $rows = DB::query(
        'SELECT e.id, e.hostname, i.id AS credential_item_id, i.id_tree,
                (i.id IS NOT NULL AND i.perso = 0 AND i.inactif = 0 AND i.deleted_at IS NULL) AS credential_usable
         FROM ' . prefixTable('lapr_endpoints') . ' AS e
         LEFT JOIN ' . prefixTable('items') . ' AS i ON i.id = e.ssh_credential_source
         WHERE e.port = %i AND e.status != %s',
        $port,
        'deleted'
    );

    $targets = [];
    foreach ($rows as $row) {
        if (laprNormalizeHostname((string) $row['hostname']) !== $target) {
            continue;
        }
        $usable = (int) $row['credential_usable'] === 1;
        $targets[] = [
            'id' => (int) $row['id'],
            'credential_usable' => $usable,
            'credential_readable' => $usable === true
                && $session !== null
                && laprUserCanReadItem((int) $row['credential_item_id'], (int) $row['id_tree'], $session),
        ];
    }

    return $targets;
}

/**
 * Decide how a new enrollment relates to the endpoints already holding its
 * host:port.
 *
 * An endpoint whose SSH credential is no longer usable can never authenticate
 * again, and the endpoint list hides it. Left in place it held its target for
 * ever, so the host could not be enrolled again ("already enrolled") while no
 * operator could see or delete the blocking endpoint. Such endpoints are
 * replaceable. An endpoint with a usable credential keeps its target, and the
 * caller learns whether it can see that endpoint or must ask someone who can.
 *
 * @param array<int, array{credential_usable: bool, credential_readable: bool}> $targets
 *        Result of laprFindEndpointTargets()
 *
 * @return string 'free' | 'replaceable' | 'enrolled' | 'enrolled_inaccessible'
 */
function laprResolveEndpointTargetState(array $targets): string
{
    $state = 'free';
    foreach ($targets as $target) {
        if ($target['credential_usable'] === false) {
            if ($state === 'free') {
                $state = 'replaceable';
            }
            continue;
        }
        if ($target['credential_readable'] === true) {
            return 'enrolled';
        }
        $state = 'enrolled_inaccessible';
    }

    return $state;
}

/**
 * Ids of the endpoints an enrollment would replace: those whose SSH
 * credential is no longer usable.
 *
 * @param array<int, array{id: int, credential_usable: bool}> $targets Result of laprFindEndpointTargets()
 *
 * @return array<int, int>
 */
function laprReplaceableEndpointIds(array $targets): array
{
    $ids = [];
    foreach ($targets as $target) {
        if ($target['credential_usable'] === false) {
            $ids[] = $target['id'];
        }
    }

    return $ids;
}

/**
 * Soft-delete the endpoints holding a host:port whose SSH credential is no
 * longer usable, so the host can be enrolled again.
 *
 * Runs inside the enrollment transaction. The UPDATE re-checks the credential
 * at write time: an endpoint whose credential came back in the meantime is
 * left alone, and the caller's duplicate check then refuses the enrollment.
 * The caller closes the relationships of every endpoint returned.
 *
 * @param string $hostname Hostname or IP being enrolled
 * @param int    $port     SSH port
 * @param int    $userId   Acting user id
 *
 * @return array<int, int> Ids of the endpoints soft-deleted
 */
function laprRetireUnusableEndpointTargets(string $hostname, int $port, int $userId): array
{
    $retired = [];
    foreach (laprFindEndpointTargets($hostname, $port) as $target) {
        if ($target['credential_usable'] === false
            && laprRetireEndpointWithUnusableCredential($target['id'], $userId) === true
        ) {
            $retired[] = $target['id'];
        }
    }

    return $retired;
}

/**
 * Soft-delete one endpoint, provided its SSH credential is still unusable when
 * the row is written.
 *
 * @param int $endpointId Endpoint id
 * @param int $userId     Acting user id
 *
 * @return bool Whether the endpoint was soft-deleted
 */
function laprRetireEndpointWithUnusableCredential(int $endpointId, int $userId): bool
{
    DB::query(
        'UPDATE ' . prefixTable('lapr_endpoints') . ' AS e
         LEFT JOIN ' . prefixTable('items') . ' AS i ON i.id = e.ssh_credential_source
         SET e.status = %s, e.updated_by = %i
         WHERE e.id = %i AND e.status != %s
           AND (i.id IS NULL OR i.perso != 0 OR i.inactif != 0 OR i.deleted_at IS NOT NULL)',
        'deleted',
        $userId,
        $endpointId,
        'deleted'
    );

    return (int) DB::affectedRows() > 0;
}

/**
 * Remove from LAPR the managed accounts of an endpoint that is being deleted.
 *
 * Endpoint deletion used to pause them instead. A paused account on a deleted
 * endpoint is hidden from the Accounts page and refused by every account
 * handler, yet it still counts as a managed relationship: its item stayed
 * locked (login/password read-only, deletion refused) and could not be managed
 * again once the host was re-enrolled. The soft deletion keeps the rows and
 * their audit history; adding the item again reactivates its row.
 *
 * Cancel the endpoint's pending rotations first: that lookup only sees
 * accounts that are not deleted yet.
 *
 * @param int    $endpointId Deleted endpoint id
 * @param int    $userId     Acting user id (TP_USER_ID for maintenance)
 * @param string $reason     Secret-free audit reason
 *
 * @return int Number of accounts released
 */
function laprReleaseEndpointAccounts(int $endpointId, int $userId, string $reason): int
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

    DB::update(prefixTable('lapr_accounts'), [
        'status' => 'deleted',
        'updated_by' => $userId,
    ], 'id IN %li AND status != %s', $accountIds, 'deleted');

    foreach ($accountIds as $accountId) {
        laprAuditLog('account_add', $endpointId, $userId, [
            'deleted' => true,
            'reason' => $reason,
        ], 'success', $accountId);
    }

    return count($accountIds);
}

/**
 * Release the managed accounts left behind by endpoints deleted before
 * endpoint deletion released them (see laprReleaseEndpointAccounts()).
 * Idempotent: a no-op once every deleted endpoint is clean.
 *
 * @param int $userId Acting user id (TP_USER_ID from the background handler)
 *
 * @return int Number of accounts released
 */
function laprReleaseAccountsOfDeletedEndpoints(int $userId): int
{
    $endpointIds = array_map('intval', (array) DB::queryFirstColumn(
        'SELECT DISTINCT a.endpoint_id
         FROM ' . prefixTable('lapr_accounts') . ' AS a
         INNER JOIN ' . prefixTable('lapr_endpoints') . ' AS e ON e.id = a.endpoint_id
         WHERE e.status = %s AND a.status != %s',
        'deleted',
        'deleted'
    ));

    $released = 0;
    foreach ($endpointIds as $endpointId) {
        $released += laprReleaseEndpointAccounts($endpointId, $userId, 'endpoint_deleted');
    }

    return $released;
}

/**
 * Return the unsafe relationship preventing an item from becoming a new
 * endpoint credential, or an empty string when the relationship is safe.
 *
 * Private keys may intentionally be shared by a fleet. Password credentials
 * may not: synchronizing one rotated SSH password would invalidate access to
 * every other endpoint still holding the old password.
 *
 * Endpoints the enrollment replaces (laprRetireUnusableEndpointTargets()) are
 * ignored, together with their managed accounts: saving releases them. This
 * lets the item of the managed SSH login, which holds its current password,
 * become the credential of the endpoint that replaces a dead one.
 *
 * @param int             $itemId              Candidate credential item id
 * @param string          $authMethod          'password' | 'key'
 * @param array<int, int> $replacedEndpointIds Endpoints the enrollment replaces
 *
 * @return string
 */
function laprEndpointCredentialConflict(int $itemId, string $authMethod, array $replacedEndpointIds = []): string
{
    // MeekroDB rejects an empty %li list; endpoint ids start at 1.
    $ignoredEndpointIds = $replacedEndpointIds === [] ? [0] : array_map('intval', $replacedEndpointIds);

    $managed = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . '
         WHERE item_id = %i AND status != %s AND endpoint_id NOT IN %li',
        $itemId,
        'deleted',
        $ignoredEndpointIds
    );
    if ($managed > 0) {
        return 'managed_item';
    }

    $credentialEndpoints = DB::query(
        'SELECT ssh_auth_method FROM ' . prefixTable('lapr_endpoints') . '
         WHERE ssh_credential_source = %i AND status != %s AND id NOT IN %li',
        $itemId,
        'deleted',
        $ignoredEndpointIds
    );
    if ($authMethod === 'password' && count($credentialEndpoints) > 0) {
        return 'shared_password';
    }
    if ($authMethod === 'key') {
        foreach ($credentialEndpoints as $endpoint) {
            if ((string) $endpoint['ssh_auth_method'] !== 'key') {
                return 'mixed_auth';
            }
        }
    }

    return '';
}

/**
 * Return the unsafe credential role preventing an item from being managed as
 * a Linux password. The only safe overlap is the password credential of this
 * same endpoint for this same SSH login.
 */
function laprManagedItemCredentialConflict(int $itemId, int $endpointId, string $username): string
{
    $credentialEndpoints = DB::query(
        'SELECT id, ssh_username, ssh_auth_method
         FROM ' . prefixTable('lapr_endpoints') . '
         WHERE ssh_credential_source = %i AND status != %s',
        $itemId,
        'deleted'
    );
    foreach ($credentialEndpoints as $endpoint) {
        if ((string) $endpoint['ssh_auth_method'] === 'key') {
            return 'key_credential';
        }
        if ((int) $endpoint['id'] !== $endpointId
            || trim((string) $endpoint['ssh_username']) !== trim($username)
        ) {
            return 'password_credential';
        }
    }

    return '';
}

/**
 * A physical Linux login may only have one active LAPR managed-account row on
 * an endpoint, even when several TeamPass items happen to use that login.
 */
function laprRemoteAccountAlreadyManaged(int $endpointId, string $username, int $excludeAccountId = 0): bool
{
    $sql = 'SELECT COUNT(*) FROM ' . prefixTable('lapr_accounts') . '
            WHERE endpoint_id = %i AND username_cache = %s AND status != %s';
    if ($excludeAccountId > 0) {
        $sql .= ' AND id != %i';
        return (int) DB::queryFirstField($sql, $endpointId, $username, 'deleted', $excludeAccountId) > 0;
    }

    return (int) DB::queryFirstField($sql, $endpointId, $username, 'deleted') > 0;
}

/**
 * Server-side validation of a managed account username (risk R1 — mandatory
 * before every rotation and at account add; item.login is free text).
 *
 * @param string $username Candidate Linux account name
 *
 * @return bool
 */
function laprValidateUsername(string $username): bool
{
    return preg_match(LAPR_USERNAME_REGEX, $username) === 1;
}

/**
 * Whether a passwd entry is a candidate for LAPR account discovery.
 *
 * Only the real root account and regular users (UID >= 1000) are eligible.
 * This keeps reserved system accounts such as Debian/Ubuntu's `sync` (UID 4,
 * shell /bin/sync) out of the managed-account picker.
 *
 * @param array{username?: mixed, uid?: mixed, shell?: mixed} $account Passwd entry
 *
 * @return bool
 */
function laprIsDiscoverableAccount(array $account): bool
{
    if (
        isset($account['username'], $account['uid'], $account['shell']) === false
        || is_numeric($account['uid']) === false
    ) {
        return false;
    }

    $username = (string) $account['username'];
    $uid = (int) $account['uid'];
    $shell = trim((string) $account['shell']);
    $isEligibleUid = ($username === 'root' && $uid === 0) || $uid >= 1000;
    $isLoginShell = $shell !== ''
        && strpos($shell, 'nologin') === false
        && strpos($shell, '/false') === false;

    return $isEligibleUid === true
        && $isLoginShell === true
        && laprValidateUsername($username) === true;
}

/**
 * Return the localized display name of a built-in policy preset.
 *
 * Preset labels are stable English identifiers stored in the database by the
 * installer. Custom policy labels and unknown future presets are returned
 * verbatim because they are user/application data, not language keys.
 *
 * @param string   $storedLabel Label stored in lapr_policies
 * @param bool     $isPreset    Whether the row is a built-in preset
 * @param Language $lang        Language helper
 *
 * @return string
 */
function laprPolicyDisplayName(string $storedLabel, bool $isPreset, Language $lang): string
{
    if ($isPreset === false) {
        return $storedLabel;
    }

    $presetKeys = [
        'Standard (30 days)' => 'lapr_preset_standard',
        'High Security (7 days)' => 'lapr_preset_high_security',
        'Weekly + rotate on enroll' => 'lapr_preset_weekly_enroll',
    ];
    $key = $presetKeys[$storedLabel] ?? null;

    return $key === null ? $storedLabel : $lang->get($key);
}

/**
 * Add a localized rotation frequency to a policy name for select options.
 *
 * @param string   $displayName  Localized preset name or custom policy label
 * @param int      $frequencyDays Rotation frequency in days
 * @param Language $lang         Language helper
 *
 * @return string
 */
function laprPolicyOptionLabel(string $displayName, int $frequencyDays, Language $lang): string
{
    $key = $frequencyDays === 1
        ? 'lapr_policy_option_label_singular'
        : 'lapr_policy_option_label_plural';

    return sprintf($lang->get($key), $displayName, $frequencyDays);
}

/**
 * Whether a generated password is safe for the chpasswd pipeline (risk R9):
 * no ':' (chpasswd field separator), no whitespace/newline, no backslash,
 * no quotes, printable ASCII only.
 *
 * @param string $password Candidate password
 *
 * @return bool
 */
function laprIsPasswordSafeForLinux(string $password): bool
{
    if ($password === '') {
        return false;
    }

    return preg_match('/^[\x21-\x7E]+$/', $password) === 1
        && preg_match('/[:\\\\\'"]/', $password) !== 1;
}

/**
 * Whether adding a managed account must enqueue its first rotation.
 *
 * TeamPass self-targets are intentionally manual-only even when their policy
 * requests rotation on enrollment.
 *
 * @param bool $rotateOnEnroll Policy flag
 * @param bool $isSelfTarget   Whether the endpoint appears to host TeamPass
 *
 * @return bool
 */
function laprShouldQueueEnrollmentRotation(bool $rotateOnEnroll, bool $isSelfTarget): bool
{
    return $rotateOnEnroll === true && $isSelfTarget === false;
}

/**
 * Generate a rotation password per policy rules, filtered for Linux/chpasswd
 * safety (R9): regenerates until the candidate passes
 * laprIsPasswordSafeForLinux(). Bounded loop — the filter rejects only a
 * small fraction of candidates, so a cap of 50 tries is far beyond need.
 *
 * @param int  $length    Password length (8–128, defaults clamped)
 * @param bool $uppercase Include uppercase letters
 * @param bool $lowercase Include lowercase letters
 * @param bool $digits    Include digits
 * @param bool $symbols   Include symbols
 *
 * @return string
 * @throws Exception When no safe password could be generated
 */
function laprGeneratePassword(
    int $length = LAPR_DEFAULT_PASSWORD_LENGTH,
    bool $uppercase = true,
    bool $lowercase = true,
    bool $digits = true,
    bool $symbols = true
): string {
    $length = max(8, min(128, $length));
    if ($uppercase === false && $lowercase === false && $digits === false && $symbols === false) {
        $lowercase = true;
    }

    for ($attempt = 0; $attempt < 50; $attempt++) {
        $candidate = GenerateCryptKey($length, false, $digits, $uppercase, $symbols, $lowercase);
        if (laprIsPasswordSafeForLinux($candidate) === true) {
            return $candidate;
        }
    }

    throw new Exception('LAPR: unable to generate a Linux-safe password after 50 attempts');
}

/**
 * Validate rotation-policy parameters (Point 3 bounds — enforced on both
 * client and server). Length 8–128, frequency 1–3650 days, at least one
 * character set enabled.
 *
 * @param int  $frequencyDays  Rotation frequency in days
 * @param int  $passwordLength Password length
 * @param bool $uppercase      Uppercase enabled
 * @param bool $lowercase      Lowercase enabled
 * @param bool $digits         Digits enabled
 * @param bool $symbols        Symbols enabled
 *
 * @return bool
 */
function laprValidatePolicyParams(
    int $frequencyDays,
    int $passwordLength,
    bool $uppercase,
    bool $lowercase,
    bool $digits,
    bool $symbols
): bool {
    if ($frequencyDays < 1 || $frequencyDays > 3650) {
        return false;
    }
    if ($passwordLength < 8 || $passwordLength > 128) {
        return false;
    }
    if ($uppercase === false && $lowercase === false && $digits === false && $symbols === false) {
        return false;
    }

    return true;
}

/**
 * Compute the next rotation datetime from the last rotation and a policy
 * frequency. When the computed date is in the past (e.g. frequency was
 * shortened), it is clamped to now (spec Option A).
 *
 * @param string|null $lastRotationAt 'Y-m-d H:i:s' of the last rotation, or null (never rotated)
 * @param int         $frequencyDays  Policy frequency in days
 * @param int|null    $now            Unix timestamp reference (defaults to time())
 *
 * @return string 'Y-m-d H:i:s'
 */
function laprComputeNextRotation(?string $lastRotationAt, int $frequencyDays, ?int $now = null): string
{
    $now = $now ?? time();
    $frequencyDays = max(1, $frequencyDays);

    if ($lastRotationAt === null || $lastRotationAt === '') {
        $base = $now;
    } else {
        $ts = strtotime($lastRotationAt);
        $base = $ts === false ? $now : $ts;
    }

    $next = $base + $frequencyDays * 86400;
    if ($next < $now) {
        $next = $now;
    }

    return date('Y-m-d H:i:s', $next);
}

/**
 * Whether a LAPR failure is a transient network condition worth retrying.
 * Authentication, host-key, privilege and data-consistency failures require
 * an operator action and must not be retried automatically.
 *
 * @param string $errorCode LAPR error taxonomy code
 *
 * @return bool
 */
function laprIsTransientConnectionError(string $errorCode): bool
{
    return in_array($errorCode, [
        'ERR_TIMEOUT',
        'ERR_REFUSED',
        'ERR_HOST_UNREACHABLE',
        'ERR_NOT_CONNECTED',
    ], true);
}

/**
 * Translate an endpoint check failure into its persisted availability state.
 *
 * @param string $errorCode LAPR error taxonomy code
 *
 * @return string 'unreachable' for network outages, 'error' otherwise
 */
function laprEndpointStatusForCheckFailure(string $errorCode): string
{
    return laprIsTransientConnectionError($errorCode) ? 'unreachable' : 'error';
}

/**
 * Compute when an enrolled endpoint must next be checked. The five-minute
 * floor prevents a bad setting from creating a tight SSH retry loop.
 *
 * @param array<string, mixed> $settings TeamPass settings
 * @param int|null             $now      Unix timestamp reference
 * @param string|null          $errorCode Last check error, when any
 *
 * @return string 'Y-m-d H:i:s'
 */
function laprComputeNextEndpointCheck(array $settings, ?int $now = null, ?string $errorCode = null): string
{
    $now = $now ?? time();
    $intervalMinutes = laprIsTransientConnectionError((string) $errorCode)
        ? max(5, (int) ($settings['lapr_retry_delay_minutes'] ?? 60))
        : max(5, (int) ($settings['lapr_endpoint_check_interval_minutes'] ?? 1440));

    return date('Y-m-d H:i:s', $now + $intervalMinutes * 60);
}

/**
 * Compute the temporary lease written when an endpoint check is enqueued.
 *
 * The lease prevents a crashed worker from causing a new task on every handler
 * tick. It must never be longer than the administrator's normal check cadence,
 * even when the rotation retry delay is configured to a larger value.
 *
 * @param array<string, mixed> $settings TeamPass settings
 * @param int|null             $now      Unix timestamp reference
 *
 * @return string 'Y-m-d H:i:s'
 */
function laprComputeEndpointCheckLease(array $settings, ?int $now = null): string
{
    $now = $now ?? time();
    $normalMinutes = max(5, (int) ($settings['lapr_endpoint_check_interval_minutes'] ?? 1440));
    $retryMinutes = max(5, (int) ($settings['lapr_retry_delay_minutes'] ?? 60));

    return date('Y-m-d H:i:s', $now + min($normalMinutes, $retryMinutes) * 60);
}

/**
 * Prepare a stored LAPR datetime for regional display and chronological sort.
 *
 * LAPR stores SQL DATETIME values in the TeamPass-configured timezone. The
 * request handlers set that timezone before calling this helper, so parsing
 * and formatting remain consistent with the rest of the application.
 *
 * @param string|null         $value    Stored 'Y-m-d H:i:s' value
 * @param array<string, mixed> $settings TeamPass regional settings
 *
 * @return array{display: string, timestamp: int}
 */
function laprFormatDateTimeForDisplay(?string $value, array $settings): array
{
    if ($value === null || trim($value) === '') {
        return ['display' => '', 'timestamp' => 0];
    }

    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return ['display' => '', 'timestamp' => 0];
    }

    $dateFormat = trim((string) ($settings['date_format'] ?? ''));
    $timeFormat = trim((string) ($settings['time_format'] ?? ''));
    $dateFormat = $dateFormat === '' ? 'Y-m-d' : $dateFormat;
    $timeFormat = $timeFormat === '' ? 'H:i:s' : $timeFormat;

    return [
        'display' => date($dateFormat . ' ' . $timeFormat, $timestamp),
        'timestamp' => $timestamp,
    ];
}

/**
 * Load and decrypt the TP_USER (server) RSA key pair — the server-side
 * decryptable chain used by all LAPR background work (correction C3; same
 * pattern as SharekeysRepairTrait).
 *
 * @param array $settings TeamPass settings (needed by cryption())
 *
 * @return array{private_key: string, public_key: string}
 * @throws Exception When the TP_USER private key cannot be decrypted
 */
function laprGetTpUserPrivateKey(array $settings): array
{
    $userTpInfo = DB::queryFirstRow(
        'SELECT u.pw, u.public_key, pk.private_key
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('user_private_keys') . ' AS pk ON (u.id = pk.user_id AND pk.is_current = 1)
        WHERE u.id = %i',
        TP_USER_ID
    );
    $decryptedData = cryption((string) ($userTpInfo['pw'] ?? ''), '', 'decrypt', $settings);
    $tpPrivateKey = decryptPrivateKey($decryptedData['string'] ?? '', (string) ($userTpInfo['private_key'] ?? ''));
    if (empty($tpPrivateKey) === true) {
        throw new Exception('LAPR: cannot decrypt TP_USER private key');
    }

    return [
        'private_key' => $tpPrivateKey,
        'public_key' => (string) ($userTpInfo['public_key'] ?? ''),
    ];
}

/**
 * Build an HMAC-signed snapshot of a successful SSH test so it cannot be
 * tampered with between the test and the endpoint save (spec §10). The HMAC
 * key is the server master secret (SECUREFILE).
 *
 * @param array $data Snapshot payload (tested connection params + fingerprint)
 *
 * @return array{payload: array, sig: string}
 */
function laprSignSnapshot(array $data): array
{
    ksort($data);
    $json = json_encode($data, JSON_UNESCAPED_SLASHES);
    $sig = hash_hmac('sha256', $json, getServerSecret());

    return ['payload' => $data, 'sig' => $sig];
}

/**
 * Verify an HMAC-signed test snapshot returned by the client at save time.
 *
 * @param array  $payload Snapshot payload
 * @param string $sig     HMAC signature produced by laprSignSnapshot()
 *
 * @return bool
 */
function laprVerifySnapshot(array $payload, string $sig): bool
{
    ksort($payload);
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $expected = hash_hmac('sha256', $json, getServerSecret());

    return hash_equals($expected, $sig);
}

/**
 * Read and decrypt the cleartext password of a TeamPass item using the TP_USER
 * key chain (server-side, no human password). Used to read the SSH credential
 * of an endpoint from a linked item. The item must be non-personal so TP_USER
 * holds a sharekey for it.
 *
 * @param int    $itemId        teampass_items.id holding the credential
 * @param string $tpPrivateKey  TP_USER decrypted private key (from laprGetTpUserPrivateKey)
 * @param string $tpPublicKey   TP_USER public key
 *
 * @return string Cleartext password ('' on any failure)
 */
function laprReadItemPasswordAsTpUser(int $itemId, string $tpPrivateKey, string $tpPublicKey): string
{
    $item = DB::queryFirstRow(
        'SELECT id, pw, pw_iv FROM ' . prefixTable('items') . ' WHERE id = %i',
        $itemId
    );
    if ($item === null || (string) $item['pw'] === '') {
        return '';
    }

    $userKey = DB::queryFirstRow(
        'SELECT share_key, increment_id FROM ' . prefixTable('sharekeys_items') . '
         WHERE user_id = %i AND object_id = %i',
        TP_USER_ID,
        $itemId
    );
    if ($userKey === null) {
        return '';
    }

    $objectKey = decryptUserObjectKeyWithMigration(
        (string) $userKey['share_key'],
        $tpPrivateKey,
        $tpPublicKey,
        (int) $userKey['increment_id'],
        'sharekeys_items'
    );
    if ($objectKey === '') {
        return '';
    }

    return base64_decode(doDataDecryption((string) $item['pw'], $objectKey, (string) ($item['pw_iv'] ?? '')));
}

/**
 * Whether the user can WRITE in a folder (Point 7 §4 / correction C9):
 * writable = user-accessible_folders minus user-read_only_folders.
 * Administrators are rejected because operational LAPR access requires items.
 *
 * @param int              $folderId Folder id (nested_tree)
 * @param SessionInterface $session  Current session
 *
 * @return bool
 */
function laprUserCanWriteFolder(int $folderId, SessionInterface $session): bool
{
    if ((int) $session->get('user-admin') === 1) {
        return false;
    }

    $accessible = $session->get('user-accessible_folders') ?? [];
    $readOnly = $session->get('user-read_only_folders') ?? [];

    return in_array($folderId, array_map('intval', (array) $accessible), true)
        && in_array($folderId, array_map('intval', (array) $readOnly), true) === false;
}

/**
 * Whether the user can READ a folder (Point 6 §6.2): read access uses
 * user-accessible_folders directly (reading a read-only folder is allowed).
 * Administrators are rejected because operational LAPR access requires items.
 *
 * @param int              $folderId Folder id (nested_tree)
 * @param SessionInterface $session  Current session
 *
 * @return bool
 */
function laprUserCanReadFolder(int $folderId, SessionInterface $session): bool
{
    if ((int) $session->get('user-admin') === 1) {
        return false;
    }

    $accessible = $session->get('user-accessible_folders') ?? [];

    return in_array($folderId, array_map('intval', (array) $accessible), true);
}

/**
 * SQL predicate for the items' own user and role restrictions.
 *
 * LAPR reads and writes items as TP_USER, which no restriction applies to: the
 * caller's restrictions must be checked before a task is queued. Folder access is
 * not enough, an item can be restricted to some of the folder's users or roles.
 *
 * @param SessionInterface $session Current session
 *
 * @return string Parenthesized predicate on the items alias "i"
 */
function laprItemRestrictionSql(SessionInterface $session): string
{
    $userId = (int) $session->get('user-id');

    return itemRestrictionSqlPredicate(
        $userId,
        $userId > 0 ? securityPostureUserRoleIds($userId) : [],
        'i',
        prefixTable('restriction_to_roles')
    );
}

/**
 * Whether the item's own restrictions let the user through. Says nothing about the
 * folder nor the item state, which every caller checks.
 *
 * @param int              $itemId  Item id
 * @param SessionInterface $session Current session
 *
 * @return bool
 */
function laprItemRestrictionAllows(int $itemId, SessionInterface $session): bool
{
    return DB::queryFirstField(
        'SELECT i.id FROM ' . prefixTable('items') . ' AS i
         WHERE i.id = %i AND ' . laprItemRestrictionSql($session),
        $itemId
    ) !== null;
}

/**
 * Whether the user can read an item: its folder and the item's own restrictions.
 *
 * @param int              $itemId   Item id
 * @param int              $folderId Folder holding the item
 * @param SessionInterface $session  Current session
 *
 * @return bool
 */
function laprUserCanReadItem(int $itemId, int $folderId, SessionInterface $session): bool
{
    return laprUserCanReadFolder($folderId, $session)
        && laprItemRestrictionAllows($itemId, $session);
}

/**
 * laprUserCanReadItem() for the rows of a list, without one query a row: the query of the list
 * already answered laprItemRestrictionSql().
 *
 * @param bool             $isAllowed Answer of laprItemRestrictionSql() for the item
 * @param int              $folderId  Folder holding the item
 * @param SessionInterface $session   Current session
 *
 * @return bool
 */
function laprListedItemIsReadable(bool $isAllowed, int $folderId, SessionInterface $session): bool
{
    return $isAllowed && laprUserCanReadFolder($folderId, $session);
}

/**
 * Whether the user can write an item: its folder and the item's own restrictions.
 *
 * @param int              $itemId   Item id
 * @param int              $folderId Folder holding the item
 * @param SessionInterface $session  Current session
 *
 * @return bool
 */
function laprUserCanWriteItem(int $itemId, int $folderId, SessionInterface $session): bool
{
    return laprUserCanWriteFolder($folderId, $session)
        && laprItemRestrictionAllows($itemId, $session);
}

/**
 * Endpoint ids whose SSH credential item the user can read (folder and item restrictions).
 *
 * Endpoint enrollment requires read access to the credential item
 * (laprStartTest / laprAddEndpoint), but nothing re-established that link
 * afterwards: every operation driven by an endpoint reads its SSH credential
 * as TP_USER, which bypasses per-user ACLs by design. Scoping the
 * endpoint itself is what keeps that server-side key chain from becoming a
 * way to reach hosts the caller was never authorized to touch.
 *
 * Fails closed: an endpoint whose credential item is gone, personal or
 * inaccessible is not returned. Such an endpoint cannot rotate anyway.
 *
 * @param SessionInterface $session Current session
 *
 * @return array<int, int> Endpoint ids
 */
function laprGetUserAccessibleEndpointIds(SessionInterface $session): array
{
    if ((int) $session->get('user-admin') === 1) {
        return [];
    }

    $accessible = array_values(array_unique(array_map(
        'intval',
        (array) ($session->get('user-accessible_folders') ?? [])
    )));
    if ($accessible === []) {
        return [];
    }

    $rows = DB::query(
        'SELECT e.id
         FROM ' . prefixTable('lapr_endpoints') . ' AS e
         INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = e.ssh_credential_source
         WHERE e.status != %s
           AND i.perso = 0
           AND i.inactif = 0
           AND i.deleted_at IS NULL
           AND i.id_tree IN %li
           AND ' . laprItemRestrictionSql($session),
        'deleted',
        $accessible
    );

    return array_map(static fn (array $row): int => (int) $row['id'], $rows);
}

/**
 * Whether a LAPR background task was started by the given user.
 *
 * Task ids are a sequential AUTO_INCREMENT, so polling handlers must bind the
 * result to the operator who queued the task. Scheduler-driven rotations carry
 * TP_USER_ID as author and are never pollable by a human.
 *
 * @param mixed $arguments JSON arguments column of background_tasks
 * @param int   $userId    Acting user id
 *
 * @return bool
 */
function laprTaskBelongsToUser($arguments, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }

    $decoded = json_decode((string) ($arguments ?? ''), true);
    if (is_array($decoded) === false || isset($decoded['author']) === false) {
        return false;
    }

    return (int) $decoded['author'] === $userId;
}

/**
 * Whether the user may drive operations on an endpoint (rotate, discover,
 * attach an account, reset). Mirrors the read check applied to the credential
 * item at enrollment time.
 *
 * @param int              $endpointId Endpoint id
 * @param SessionInterface $session    Current session
 *
 * @return bool
 */
function laprUserCanUseEndpoint(int $endpointId, SessionInterface $session): bool
{
    if ($endpointId <= 0 || (int) $session->get('user-admin') === 1) {
        return false;
    }

    $credential = DB::queryFirstRow(
        'SELECT i.id, i.id_tree
         FROM ' . prefixTable('lapr_endpoints') . ' AS e
         INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = e.ssh_credential_source
         WHERE e.id = %i AND e.status != %s AND i.perso = 0
           AND i.inactif = 0 AND i.deleted_at IS NULL',
        $endpointId,
        'deleted'
    );
    if ($credential === null) {
        return false;
    }

    return laprUserCanReadItem((int) $credential['id'], (int) $credential['id_tree'], $session);
}

/**
 * Endpoint ids whose SSH credential item is no longer usable (deleted,
 * inactive, or moved into a personal folder) but still sits in a folder the
 * user can read, its own restrictions included.
 *
 * laprGetUserAccessibleEndpointIds() fails closed on such an endpoint, which
 * is right for every operation: it cannot authenticate any more. Hiding it
 * completely, though, left it enrolled with nobody able to remove it: its
 * managed items stayed locked and its host could not be enrolled again. The
 * operators who could read its credential keep it in view, flagged, and may
 * delete it - nothing else.
 *
 * @param SessionInterface $session Current session
 *
 * @return array<int, int> Endpoint ids
 */
function laprGetUserEndpointIdsWithUnusableCredential(SessionInterface $session): array
{
    if ((int) $session->get('user-admin') === 1) {
        return [];
    }

    $accessible = array_values(array_unique(array_map(
        'intval',
        (array) ($session->get('user-accessible_folders') ?? [])
    )));
    if ($accessible === []) {
        return [];
    }

    $rows = DB::query(
        'SELECT e.id
         FROM ' . prefixTable('lapr_endpoints') . ' AS e
         INNER JOIN ' . prefixTable('items') . ' AS i ON i.id = e.ssh_credential_source
         WHERE e.status != %s
           AND (i.perso != 0 OR i.inactif != 0 OR i.deleted_at IS NOT NULL)
           AND i.id_tree IN %li
           AND ' . laprItemRestrictionSql($session),
        'deleted',
        $accessible
    );

    return array_map(static fn (array $row): int => (int) $row['id'], $rows);
}

/**
 * Whether the user may delete an endpoint: any endpoint it may use, plus the
 * ones whose credential became unusable in a folder it can read.
 *
 * @param int              $endpointId Endpoint id
 * @param SessionInterface $session    Current session
 *
 * @return bool
 */
function laprUserCanDeleteEndpoint(int $endpointId, SessionInterface $session): bool
{
    if (laprUserCanUseEndpoint($endpointId, $session) === true) {
        return true;
    }

    return in_array($endpointId, laprGetUserEndpointIdsWithUnusableCredential($session), true);
}

/**
 * Load the active LAPR roles attached to a set of TeamPass items.
 *
 * A vault item can be the password target of one managed account, the SSH
 * credential of one or more endpoints, or both. Deleted LAPR relationships are
 * deliberately excluded so stale links never lock or label an item.
 *
 * The module switch is authoritative: when LAPR is disabled no relation is
 * reported, so items behave exactly like ordinary items (no badge, no locked
 * field, no blocked delete or move). This is what prevents a disabled module
 * from leaving items permanently frozen — the only way to remove a managed
 * account is through the LAPR pages, which are themselves gated on the switch.
 * It also keeps the two extra queries off every item list on installations
 * that do not use LAPR.
 *
 * @param array $itemIds  TeamPass item ids
 * @param array $SETTINGS TeamPass settings
 * @return array<int, array<string, mixed>> Relations indexed by item id
 */
function laprGetItemRelations(array $itemIds, array $SETTINGS): array
{
    if ((int) ($SETTINGS['lapr_enabled'] ?? 0) !== 1) {
        return [];
    }

    $normalizedIds = array_values(array_unique(array_filter(
        array_map('intval', $itemIds),
        static fn (int $itemId): bool => $itemId > 0
    )));
    if (count($normalizedIds) === 0) {
        return [];
    }

    $relations = [];
    foreach ($normalizedIds as $itemId) {
        $relations[$itemId] = [
            'is_managed' => false,
            'is_credential' => false,
            'managed_account' => null,
            'credential_endpoints' => [],
        ];
    }

    $managedRows = DB::query(
        'SELECT a.id, a.item_id, a.username_cache, a.status, a.next_rotation_at,
                a.last_rotation_status, e.id AS endpoint_id, e.label AS endpoint_label,
                e.hostname, e.os_info, e.status AS endpoint_status, p.label AS policy_label,
                p.frequency_days AS policy_frequency_days, p.is_preset AS policy_is_preset
         FROM ' . prefixTable('lapr_accounts') . ' AS a
         LEFT JOIN ' . prefixTable('lapr_endpoints') . ' AS e ON e.id = a.endpoint_id
         LEFT JOIN ' . prefixTable('lapr_policies') . ' AS p ON p.id = a.policy_id
         WHERE a.item_id IN %li AND a.status != %s',
        $normalizedIds,
        'deleted'
    );
    foreach ($managedRows as $row) {
        $itemId = (int) $row['item_id'];
        if (isset($relations[$itemId]) === false) {
            continue;
        }
        $osInfo = json_decode((string) ($row['os_info'] ?? ''), true) ?: [];
        $storedSelfTarget = (bool) ($osInfo['lapr_self_target']['is_self'] ?? false);
        $runtimeSelfTarget = laprClassifySelfTarget((string) ($row['hostname'] ?? ''), $SETTINGS);
        $relations[$itemId]['is_managed'] = true;
        $relations[$itemId]['managed_account'] = [
            'id' => (int) $row['id'],
            'username' => (string) $row['username_cache'],
            'status' => (string) $row['status'],
            'next_rotation_at' => $row['next_rotation_at'],
            'last_rotation_status' => (string) $row['last_rotation_status'],
            'endpoint_id' => (int) $row['endpoint_id'],
            'endpoint_label' => (string) $row['endpoint_label'],
            'hostname' => (string) $row['hostname'],
            'endpoint_status' => (string) $row['endpoint_status'],
            'is_self_target' => $storedSelfTarget || $runtimeSelfTarget['is_self'],
            'policy_label' => (string) ($row['policy_label'] ?? ''),
            'policy_frequency_days' => (int) ($row['policy_frequency_days'] ?? 0),
            'policy_is_preset' => (int) ($row['policy_is_preset'] ?? 0) === 1,
        ];
    }

    $credentialRows = DB::query(
        'SELECT id, label, hostname, ssh_username, ssh_credential_source, status
         FROM ' . prefixTable('lapr_endpoints') . '
         WHERE ssh_credential_source IN %li AND status != %s
         ORDER BY label ASC',
        $normalizedIds,
        'deleted'
    );
    foreach ($credentialRows as $row) {
        $itemId = (int) $row['ssh_credential_source'];
        if (isset($relations[$itemId]) === false) {
            continue;
        }
        $relations[$itemId]['is_credential'] = true;
        $relations[$itemId]['credential_endpoints'][] = [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'hostname' => (string) $row['hostname'],
            'ssh_username' => (string) $row['ssh_username'],
            'status' => (string) $row['status'],
        ];
    }

    return $relations;
}

/**
 * Language key blocking the deletion of at least one of the given items.
 *
 * Deleting an item still referenced by a managed account or an enrolled
 * endpoint would orphan the LAPR relationship (no FK exists) and break
 * rotation or endpoint authentication. Single and mass deletions share this
 * helper so both paths stay aligned.
 *
 * @param array $itemIds  TeamPass item ids
 * @param array $SETTINGS TeamPass settings
 * @return string Language key, or '' when the deletion is allowed
 */
function laprItemsDeletionBlocker(array $itemIds, array $SETTINGS): string
{
    foreach (laprGetItemRelations($itemIds, $SETTINGS) as $relation) {
        if ((bool) ($relation['is_managed'] ?? false) === true) {
            return 'lapr_item_managed_cannot_delete';
        }
        if ((bool) ($relation['is_credential'] ?? false) === true) {
            return 'lapr_item_credential_cannot_delete';
        }
    }

    return '';
}

/**
 * Count active LAPR relationships held by active items in the given folders.
 *
 * Callers must pass the complete folder scope (including descendants). The
 * module switch deliberately remains authoritative, like the item deletion
 * and personal-move guards: when LAPR is disabled, its relationships do not
 * block ordinary vault operations.
 *
 * @param array $folderIds Folder ids to inspect
 * @param array $SETTINGS  TeamPass settings
 * @return array{blocked: bool, linked_items: int, managed_items: int, credential_items: int}
 */
function laprGetFolderItemRelationCounts(array $folderIds, array $SETTINGS): array
{
    $emptyResult = [
        'blocked' => false,
        'linked_items' => 0,
        'managed_items' => 0,
        'credential_items' => 0,
    ];

    if ((int) ($SETTINGS['lapr_enabled'] ?? 0) !== 1) {
        return $emptyResult;
    }

    $normalizedIds = array_values(array_unique(array_filter(
        array_map('intval', $folderIds),
        static fn (int $folderId): bool => $folderId > 0
    )));
    if (count($normalizedIds) === 0) {
        return $emptyResult;
    }

    $managedItemIds = array_map('intval', DB::queryFirstColumn(
        'SELECT i.id
         FROM ' . prefixTable('items') . ' AS i
         INNER JOIN ' . prefixTable('lapr_accounts') . ' AS a ON a.item_id = i.id
         WHERE i.id_tree IN %li AND i.inactif = 0 AND i.deleted_at IS NULL
           AND a.status != %s
         FOR UPDATE',
        $normalizedIds,
        'deleted'
    ));
    $credentialItemIds = array_map('intval', DB::queryFirstColumn(
        'SELECT i.id
         FROM ' . prefixTable('items') . ' AS i
         INNER JOIN ' . prefixTable('lapr_endpoints') . ' AS e ON e.ssh_credential_source = i.id
         WHERE i.id_tree IN %li AND i.inactif = 0 AND i.deleted_at IS NULL
           AND e.status != %s
         FOR UPDATE',
        $normalizedIds,
        'deleted'
    ));
    $managedItemIds = array_values(array_unique($managedItemIds));
    $credentialItemIds = array_values(array_unique($credentialItemIds));
    $linkedItemIds = array_values(array_unique(array_merge($managedItemIds, $credentialItemIds)));

    return [
        'blocked' => count($linkedItemIds) > 0,
        'linked_items' => count($linkedItemIds),
        'managed_items' => count($managedItemIds),
        'credential_items' => count($credentialItemIds),
    ];
}

/**
 * Language key blocking a move of the given items into a personal folder.
 *
 * LAPR reads item passwords server-side through the TP_USER key chain
 * (`laprReadItemPasswordAsTpUser()`), which only covers non-personal items.
 * Moving a managed target or an SSH credential into a personal folder would
 * therefore silently break every subsequent rotation or connection.
 *
 * @param array $itemIds  TeamPass item ids
 * @param array $SETTINGS TeamPass settings
 * @return string Language key, or '' when the move is allowed
 */
function laprItemsPersonalMoveBlocker(array $itemIds, array $SETTINGS): string
{
    foreach (laprGetItemRelations($itemIds, $SETTINGS) as $relation) {
        if ((bool) ($relation['is_managed'] ?? false) === true
            || (bool) ($relation['is_credential'] ?? false) === true
        ) {
            return 'lapr_item_cannot_move_to_personal';
        }
    }

    return '';
}
