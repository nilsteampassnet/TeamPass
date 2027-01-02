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
 * DB-free security logic shared by the installer steps.
 *
 * It is required by both:
 *   - public/install/install-steps/install.functions.php  (the HTTP/DB entrypoints)
 *   - tests/Unit/InstallSecurityLogicTest.php              (unit tests)
 *
 * Everything here is pure: no DB, no session, no filesystem, no superglobals. The session and
 * header glue (installStartSession / installAssertStepAuthorized) lives in install.functions.php.
 *
 * Context: GHSA-8xp7-fh3p-5pcr — the installer wrote app/config/settings.php by raw
 * concatenation of attacker-controlled POST input, turning a value such as
 * tablePrefix=pwn_${...} into PHP code executed the next time settings.php is included.
 *
 * @file      install_security_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Escape a value so it can be embedded inside a double-quoted PHP string literal written to
 * settings.php without changing the code that is generated.
 *
 * The installer sanitizer is HTML/JS-oriented and lets '$', '{' and '}' through, so a value
 * reaching the define() block unescaped could re-open the string ('"'), extend an escape
 * sequence ('\') or — the actual RCE — introduce variable interpolation ('${...}', '{${...}}').
 * Escaping the backslash first, then the double quote, then the dollar sign neutralises all
 * three: in a double-quoted literal "\$" is a literal dollar, so no "${...}" / "{${...}}" can
 * form, and '{' / '}' without a preceding '$' are inert.
 *
 * @param string $value Raw value to embed.
 *
 * @return string Value safe to concatenate inside a double-quoted PHP string literal.
 */
function installSanitizeSettingsValue(string $value): string
{
    // Order matters: backslash must be doubled before the other escapes are introduced,
    // otherwise the backslash they add would itself be doubled.
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace('"', '\\"', $value);
    $value = str_replace('$', '\\$', $value);

    return $value;
}

/**
 * Tell whether a database table prefix is acceptable.
 *
 * The prefix is both written into settings.php and used to build table identifiers
 * (prefix.'users', prefix.'misc', ...). Restricting it to word characters keeps it out of the
 * code-injection sink and out of SQL identifiers. An empty prefix is allowed (TeamPass supports
 * an empty DB_PREFIX); the upper bound mirrors the settings.php column width.
 *
 * @param string $prefix Candidate table prefix.
 *
 * @return bool True when the prefix is safe to use.
 */
function installIsValidTablePrefix(string $prefix): bool
{
    return preg_match('/^[A-Za-z0-9_]{0,64}\z/', $prefix) === 1;
}

/**
 * Actions the dynamic dispatcher of a given installer step is allowed to invoke.
 *
 * Replaces the previous "any method_exists() method" dispatch, which let an attacker pick
 * settingsFile (the RCE sink) directly. Unknown steps return an empty list, so nothing runs.
 *
 * @param string $step Step identifier, e.g. 'step5' or 'step6'.
 *
 * @return string[] The allow-listed action names for that step.
 */
function installAllowedActions(string $step): array
{
    $map = [
        // Database schema creation (run.step5.php).
        'step5' => [
            'utf8',
            'migrateToUtf8mb4',
            'checkAndSetInnoDBEngine',
            'api',
            'automatic_del',
            'cache',
            'cache_tree',
            'categories',
            'categories_folders',
            'categories_items',
            'defuse_passwords',
            'emails',
            'export',
            'files',
            'items',
            'items_change',
            'items_edition',
            'items_otp',
            'kb',
            'kb_categories',
            'kb_items',
            'kb_comments',
            'kb_edition',
            'ldap_groups_roles',
            'languages',
            'log_items',
            'log_system',
            'misc',
            'nested_tree',
            'notification',
            'otv',
            'background_tasks',
            'background_subtasks',
            'background_tasks_logs',
            'restriction_to_roles',
            'rights',
            'roles_title',
            'roles_values',
            'sharekeys_fields',
            'sharekeys_files',
            'sharekeys_items',
            'sharekeys_logs',
            'sharekeys_suggestions',
            'suggestion',
            'tags',
            'templates',
            'tokens',
            'users',
            'auth_failures',
            'items_importations',
            'user_private_keys',
            'users_groups',
            'users_groups_forbidden',
            'users_roles',
            'users_favorites',
            'users_latest_items',
            'users_options_favorites',
            'encryption_migration_stats',
            'websocket_events',
            'websocket_connections',
            'websocket_tokens',
            'network_acl',
            'items_corruption',
            'api_tokens',
            'api_sessions',
            'device_pairings',
            'payment_cards',
            'api_rate_limit',
            'import_tracking',
            'item_health',
            'user_nudges',
            'rotation_flags',
            'access_reviews',
            'access_review_items',
            'data_classification',
            'user_notifications',
            'emails_templates',
            'lapr_endpoints',
            'lapr_accounts',
            'lapr_policies',
            'lapr_audit_log',
            'lapr_rate_limit',
            'items_revisions',
            'api_idempotency',
            'api_catalogues',
            'settings_journal',
            'pilot_state',
            'users_known_devices',
            'web_sessions',
            'log_items_web_sessions',
            'webauthn_credentials',
            'sharekeys_webauthn',
            'user_webauthn_credentials',
            'secure_send_audit',
            'secure_send_email',
            'secure_send_attachments',
        ],
        // Finalisation: settings file, chmod, csrf, cron, cleanup (run.step6.php).
        'step6' => [
            'secureFile',
            'chmod',
            'settingsFile',
            'csrf',
            'cronJob',
            'cleanInstall',
        ],
    ];

    return $map[$step] ?? [];
}

/** Hold a shared setup lock for a write step so disaster recovery cannot run concurrently. */
function installAcquireWriteLock(): bool
{
    static $handle = null;
    if (is_resource($handle)) {
        return true;
    }
    $storage = TEAMPASS_ROOT . '/storage';
    $directory = $storage . '/recovery';
    if (is_link($storage) || is_link($directory)
        || (!is_dir($directory) && !@mkdir($directory, 0700))) {
        return false;
    }
    $path = $directory . '/operation.lock';
    if (is_link($path)) {
        return false;
    }
    $candidate = @fopen($path, 'c+b');
    if (!is_resource($candidate) || !@chmod($path, 0600) || !flock($candidate, LOCK_SH | LOCK_NB)) {
        if (is_resource($candidate)) {
            fclose($candidate);
        }
        return false;
    }
    if (is_file($directory . '/pending.json')) {
        flock($candidate, LOCK_UN);
        fclose($candidate);
        return false;
    }
    $handle = $candidate;
    return true;
}

/**
 * Tell whether an action is allow-listed for a given installer step.
 *
 * @param string $step   Step identifier.
 * @param string $action Action requested by the client.
 *
 * @return bool True when the action may be dispatched.
 */
function installIsActionAllowed(string $step, string $action): bool
{
    return in_array($action, installAllowedActions($step), true);
}

/**
 * Constant-time comparison of the install CSRF token.
 *
 * Both sides must be non-empty strings; a missing session token or a missing client token is
 * never a match. Prevents an unauthenticated request (which carries neither) from being treated
 * as a legitimate installer step.
 *
 * @param string|null $expected Token held in the install session.
 * @param string|null $provided Token sent by the client (X-CSRF-Token header).
 *
 * @return bool True when both are present and equal.
 */
function installCsrfTokenMatches(?string $expected, ?string $provided): bool
{
    if (!is_string($expected) || $expected === '' || !is_string($provided) || $provided === '') {
        return false;
    }

    return hash_equals($expected, $provided);
}

/**
 * Tell whether the settings.php on disk is the one this installer session wrote.
 *
 * @param string|null $writtenHash SHA-256 recorded in the session when settingsFile() wrote the file.
 * @param string|null $currentHash SHA-256 of the settings.php currently on disk (null when unreadable).
 *
 * @return bool True when both are known and equal.
 */
function installSessionWroteSettings(?string $writtenHash, ?string $currentHash): bool
{
    if ($writtenHash === null || $writtenHash === '' || $currentHash === null || $currentHash === '') {
        return false;
    }

    return hash_equals($writtenHash, $currentHash);
}

/**
 * Tell whether an installer step endpoint may run in the current installation state.
 *
 * GHSA-6x8j-28p6-mmfm (follow-up of GHSA-8xp7-fh3p-5pcr): install.php stops minting the install
 * grant once settings.php exists, but a grant minted before that point used to stay valid for
 * every step afterwards, so a session opened before the setup could still rewrite settings.php of
 * the live instance.
 * Once installed, only step 6 may still run — csrf, cronJob and cleanInstall come after
 * settingsFile — and only for the session that wrote the settings.php now on disk.
 *
 * @param string      $configState teampassConfigState(): 'installed', 'not_installed' or 'unreadable'.
 * @param string      $script      Basename of the step endpoint (run.stepN.php).
 * @param string|null $writtenHash SHA-256 recorded in the session by settingsFile().
 * @param string|null $currentHash SHA-256 of the settings.php currently on disk.
 *
 * @return bool True when the step may run.
 */
function installStepAllowedInConfigState(string $configState, string $script, ?string $writtenHash, ?string $currentHash): bool
{
    if ($configState === 'not_installed') {
        return true;
    }

    return $configState === 'installed'
        && $script === 'run.step6.php'
        && installSessionWroteSettings($writtenHash, $currentHash);
}

/**
 * Validate the name of the encryption key file written into settings.php (SECUREFILE).
 *
 * The name is read from the _install table and appended to TEAMPASS_SECRETS: it must be a plain
 * file name, never a path that leaves the secrets directory. secureFile() generates 40
 * alphanumeric characters.
 *
 * @param string $name Candidate file name.
 *
 * @return bool True when the name is a plain file name.
 */
function installIsValidSecureFileName(string $name): bool
{
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/', $name) === 1;
}

/**
 * Says why PHP cannot write in (or read) a path: missing, or owned by another account.
 *
 * Only answers for the paths of TeamPass: the installation page is open to anyone until the end.
 *
 * @param string $path Path that was checked
 * @param string $root Folder of TeamPass
 * @return string Sentence in English, empty when nothing can be said
 */
function setupAccessReason(string $path, string $root): string
{
    $path = rtrim($path, '/');
    if (str_starts_with($path, rtrim($root, '/') . '/') === false || str_contains($path, '..') === true) {
        return '';
    }
    clearstatcache(true, $path);
    if (file_exists($path) === false) {
        return 'It does not exist, or PHP cannot enter the folder that holds it.';
    }
    $owner = @fileowner($path);
    $group = @filegroup($path);
    $mode = @fileperms($path);
    if ($owner === false || $group === false || $mode === false) {
        return '';
    }
    $hasPosix = function_exists('posix_getpwuid') && function_exists('posix_getgrgid') && function_exists('posix_geteuid');
    $user = static fn (int $id): string => (string) (($hasPosix ? posix_getpwuid($id) : false)['name'] ?? $id);
    $groupName = (string) (($hasPosix ? posix_getgrgid($group) : false)['name'] ?? $group);

    return sprintf('It belongs to %s:%s with the permissions %04o', $user($owner), $groupName, $mode & 07777)
        . ($hasPosix ? ', and PHP runs as ' . $user(posix_geteuid()) : '') . '.';
}

/**
 * Compares the version of the database server with the oldest one that TeamPass supports.
 *
 * @param string $serverVersion Answer of SELECT VERSION(), such as "8.0.36" or "10.11.6-MariaDB-log"
 * @param string $minMysql      Oldest MySQL version
 * @param string $minMariadb    Oldest MariaDB version
 * @return array{ok: bool, found: string} What was found, with what is required when it is too old
 */
function setupDatabaseVersion(string $serverVersion, string $minMysql, string $minMariadb): array
{
    $isMariadb = stripos($serverVersion, 'mariadb') !== false;
    $number = preg_match('/^\d+(?:\.\d+)*/', $serverVersion, $matches) === 1 ? $matches[0] : '0';
    $minimum = $isMariadb ? $minMariadb : $minMysql;
    $name = $isMariadb ? 'MariaDB' : 'MySQL';
    $ok = version_compare($number, $minimum, '>=');

    return [
        'ok' => $ok,
        'found' => $name . ' ' . ($number === '0' ? 'of an unknown version' : $number) . ($ok ? '' : ', ' . $minimum . ' or later is required'),
    ];
}
