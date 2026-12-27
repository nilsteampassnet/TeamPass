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
 * Pages of the control centre that hold the doors of TeamPass: the directories, the sign-in, the addresses, the
 * life of a password, the API. Every change goes to the journal of the settings.
 *
 * @file      pilot_doors.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use GuzzleHttp\Exception\ConnectException;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;
use TeampassClasses\LdapExtra\LdapExtra;
use TeampassClasses\OAuth2Controller\OAuth2Controller;

require_once __DIR__ . '/pilot_pages_logic.php';
require_once __DIR__ . '/secret_settings_logic.php';
require_once __DIR__ . '/setting_value_logic.php';
require_once __DIR__ . '/webauthn_login_logic.php';

/** A directory is asked again after this time, in seconds: sooner when its page is opened. */
const PILOT_DIRECTORY_FRESH = 3600;
const PILOT_DIRECTORY_FRESH_PAGE = 300;
/** Time a directory is given to answer, in seconds. */
const PILOT_DIRECTORY_WAIT = 8;

/**
 * Directories turned on, with a mark that changes with their settings: what was found with others is forgotten.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, string> 'ldap', 'oauth' => mark
 */
function pilotDirectoriesOn(array $SETTINGS): array
{
    $on = [];
    foreach (['ldap' => ['ldap_mode', 'ldap_'], 'oauth' => ['oauth2_enabled', 'oauth2_']] as $kind => [$switch, $prefix]) {
        if ((int) ($SETTINGS[$switch] ?? 0) === 1) {
            $held = array_filter($SETTINGS, static fn (string|int $name): bool => str_starts_with((string) $name, $prefix), ARRAY_FILTER_USE_KEY);
            ksort($held);
            $on[$kind] = hash('sha256', (string) json_encode($held));
        }
    }

    return $on;
}

/**
 * How each directory turned on was when it was last asked. Nothing is asked here.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array<string, array{state: string, why: string, detail: string, at: int}> A directory not asked yet is missing
 */
function pilotDirectoryStates(array $SETTINGS): array
{
    $kept = pilotRemembered(0, 'directories');
    $states = [];
    foreach (pilotDirectoriesOn($SETTINGS) as $kind => $mark) {
        if (($kept[$kind]['mark'] ?? '') === $mark) {
            $state = $kept[$kind];
            $states[$kind] = ['state' => (string) $state['state'], 'why' => (string) $state['why'], 'detail' => (string) $state['detail'], 'at' => (int) $state['at']];
        }
    }

    return $states;
}

/**
 * Asks the directories whose last answer is too old, and keeps what they say.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param int                  $fresh    Age in seconds an answer may have
 *
 * @return bool One of them was asked
 */
function pilotAskDirectories(array $SETTINGS, int $fresh): bool
{
    $marks = pilotDirectoriesOn($SETTINGS);
    $states = pilotDirectoryStates($SETTINGS);
    $asked = array_filter(array_keys($marks), static fn (string $kind): bool => ($states[$kind]['at'] ?? 0) <= time() - $fresh);
    foreach ($asked as $kind) {
        $states[$kind] = pilotAskDirectory($kind, $SETTINGS) + ['at' => time()];
    }
    if ($asked !== []) {
        $kept = [];
        foreach ($states as $kind => $state) {
            $kept[$kind] = $state + ['mark' => $marks[$kind]];
        }
        pilotRemember(0, 'directories', $kept);
    }

    return $asked !== [];
}

/**
 * Asks a directory whether it still accepts TeamPass, without any person signing in.
 *
 * @param string               $kind     'ldap' or 'oauth'
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{state: string, why: string, detail: string}
 */
function pilotAskDirectory(string $kind, array $SETTINGS): array
{
    $isEntra = $kind === 'oauth' && OAuth2Controller::isEntraEndpoint((string) ($SETTINGS['oauth2_client_endpoint'] ?? ''));
    try {
        if ($kind === 'ldap') {
            (new LdapExtra($SETTINGS))->establishLdapConnection();
        } else {
            (new OAuth2Controller($SETTINGS))->checkApplication(PILOT_DIRECTORY_WAIT);
        }
    } catch (Throwable $error) {
        return pilotDirectoryTrouble(
            $kind === 'ldap' ? 'ldap' : ($isEntra ? 'entra' : 'generic'),
            $error->getMessage(),
            $error instanceof ConnectException === false
        );
    }

    return ['state' => 'ok', 'why' => '', 'detail' => ''];
}

/**
 * What the page of the directories shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotDirectoriesPage(array $SETTINGS, Language $lang): array
{
    require_once __DIR__ . '/ldap_config_logic.php';
    $groups = [];
    foreach (DB::query('SELECT ldap_group_id, ldap_group_label, role_id FROM ' . prefixTable('ldap_groups_roles') . ' ORDER BY ldap_group_label') as $row) {
        $groups[] = ['id' => (string) $row['ldap_group_id'], 'name' => html_entity_decode((string) $row['ldap_group_label'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'role' => (int) $row['role_id']];
    }
    $findings = [];
    foreach ((int) ($SETTINGS['ldap_mode'] ?? 0) === 1 ? ldapConfigAudit($SETTINGS) : [] as $finding) {
        if ($finding['severity'] !== LDAP_CHECK_INFO) {
            $findings[] = ['serious' => $finding['severity'] === LDAP_CHECK_ERROR, 'text' => trim(strip_tags((string) $lang->get($finding['code']))), 'advice' => $finding['suggestion']];
        }
    }
    $say = pilotSay($lang);
    $listed = pilotWithLists('directories', $SETTINGS);

    return [
        'rules' => pilotRules('directories', $SETTINGS, $say),
        'fields' => ['ldap' => pilotFields('directories', 'ldap', $listed, $say), 'oauth' => pilotFields('directories', 'oauth', $listed, $say)],
        'groups' => $groups,
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name']], pilotRoleSheets()),
        'findings' => $findings,
        'callback' => rtrim((string) ($SETTINGS['cpassman_url'] ?? ''), '/') . '/' . OAUTH2_REDIRECTURI,
    ];
}

/**
 * What the page of the sign-in shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotSigninPage(array $SETTINGS, Language $lang): array
{
    $people = array_filter(pilotAccounts($SETTINGS), static fn (array $person): bool => $person['state'] === 'open');

    $say = pilotSay($lang);

    return [
        'rules' => pilotRules('signin', $SETTINGS, $say),
        'fields' => pilotFields('signin', 'door', $SETTINGS, $say),
        'sure' => pilotPasskeysSure($SETTINGS, $say),
        'notes' => pilotPasskeyNotes($SETTINGS, $lang),
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name'], 'people' => $role['people']], pilotRoleSheets()),
        'people' => array_values(array_map(
            static fn (array $person): array => array_intersect_key($person, array_flip(['id', 'name', 'login', 'roles', 'admin', 'mfa', 'factor', 'auth', 'locked'])),
            $people
        )),
        // Who can sign in from where is decided on the page of the addresses
        'lists' => ['black' => (int) ($SETTINGS['network_blacklist_enabled'] ?? 0) === 1, 'white' => (int) ($SETTINGS['network_whitelist_enabled'] ?? 0) === 1],
    ];
}

/**
 * What is said before a setting puts passkeys out of use.
 *
 * @param array<string, mixed>                                 $SETTINGS TeamPass settings
 * @param callable(string, array<string, string|int>=): string $say      Text of a language key
 *
 * @return array<string, array{text: string, only: string|null, except: array<int, string>}> Setting => question, asked for
 *         the value `only` when there is one, and never for the values `except`
 */
function pilotPasskeysSure(array $SETTINGS, callable $say): array
{
    $host = webauthnLoginHostOf((string) ($SETTINGS['cpassman_url'] ?? ''));
    $domain = webauthnLoginRpId($SETTINGS);
    $keys = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('user_webauthn_credentials') . ' WHERE rp_id IS NULL OR rp_id = %s', $domain);
    $copies = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('user_webauthn_credentials') . ' WHERE key_wrap_mode = %i', TP_WEBAUTHN_LOGIN_WRAP_SERVER);

    return ($keys === 0 ? [] : ['webauthn_rp_id' => [
        'text' => $say('webauthn_rp_id_change_confirm', ['count' => $keys, 'rp_id' => $domain]), 'only' => null, 'except' => $domain === $host ? [$domain, ''] : [$domain],
    ]]) + ($copies === 0 ? [] : ['webauthn_login_require_prf' => [
        'text' => $say('webauthn_login_require_prf_confirm', ['count' => $copies]), 'only' => '1', 'except' => [],
    ]]);
}

/**
 * What keeps passkeys from working, as said on the former page.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<int, array{serious: bool, text: string}>
 */
function pilotPasskeyNotes(array $SETTINGS, Language $lang): array
{
    $notes = [];
    $origin = webauthnLoginOriginOf((string) ($SETTINGS['cpassman_url'] ?? ''));
    if ($origin !== '' && webauthnLoginOriginIsSecure($origin) === false) {
        $notes[] = ['serious' => true, 'text' => sprintf((string) $lang->get('webauthn_login_https_required'), $origin)];
    }
    $lost = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('user_webauthn_credentials') . ' WHERE rp_id IS NOT NULL AND rp_id != %s', webauthnLoginRpId($SETTINGS));
    if ($lost > 0) {
        $notes[] = ['serious' => false, 'text' => sprintf((string) $lang->get('webauthn_login_orphaned_passkeys'), $lost)];
    }

    return $notes;
}

/**
 * What the page of the blocks shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotBlocksPage(array $SETTINGS, Language $lang): array
{
    $rules = teampassLoadNetworkAclRules(false);
    $mine = (string) (teampassGetClientIpForSecurity($SETTINGS)['detected_ip'] ?? '');
    $listed = static function (string $list, string $ip) use ($rules): bool {
        foreach ($rules[$list] as $rule) {
            if ((int) $rule['enabled'] === 1 && teampassIsValidIpv4($ip) && teampassIpv4MatchesRule($ip, (string) $rule['rule_definition'])) {
                return true;
            }
        }

        return false;
    };
    $tries = [];
    foreach (DB::query(
        'SELECT qui, COUNT(*) AS tries, COUNT(DISTINCT field_1) AS logins, MIN(field_1) AS login, MAX(CAST(date AS UNSIGNED)) AS last FROM ' . prefixTable('log_system') . '
        WHERE type = %s AND CAST(date AS UNSIGNED) >= %i
        GROUP BY qui ORDER BY tries DESC LIMIT 20',
        'failed_auth',
        time() - 86400
    ) as $row) {
        $ip = (string) $row['qui'];
        $tries[] = [
            'ip' => $ip,
            'tries' => (int) $row['tries'],
            'logins' => (int) $row['logins'],
            'login' => (string) $row['login'],
            'last' => (int) $row['last'],
            'blocked' => (int) ($SETTINGS['network_blacklist_enabled'] ?? 0) === 1 && $listed('blacklist', $ip),
            'allowed' => $listed('whitelist', $ip),
            // Somebody works from there: behind a proxy, everybody
            'known' => $ip === $mine || (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE user_ip = %s', $ip) > 0,
            'canBlock' => teampassIsValidIpv4($ip) && $ip !== $mine,
        ];
    }
    $locks = [];
    foreach (DB::query('SELECT source, value, MAX(unlock_at) AS until FROM ' . prefixTable('auth_failures') . ' WHERE unlock_at > NOW() GROUP BY source, value ORDER BY until DESC LIMIT 50') as $row) {
        $locks[] = ['source' => (string) $row['source'], 'value' => (string) $row['value'], 'until' => (int) strtotime((string) $row['until'])];
    }
    $say = pilotSay($lang);

    return [
        'rules' => pilotRules('blocks', $SETTINGS, $say),
        'fields' => pilotFields('blocks', 'proxy', $SETTINGS, $say),
        'tries' => $tries,
        'locks' => $locks,
        'addresses' => array_map(static fn (array $rule): array => [
            'list' => (string) $rule['type'], 'ip' => (string) $rule['rule_definition'], 'on' => (int) $rule['enabled'] === 1,
            'note' => html_entity_decode((string) $rule['comment'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ], array_merge($rules['blacklist'], $rules['whitelist'])),
        'mine' => $mine,
        'usesProxy' => ($SETTINGS['network_security_mode'] ?? 'direct') === 'reverse_proxy',
    ];
}

/**
 * What the page on the life of a password shows.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotSecretsPage(array $SETTINGS, Language $lang): array
{
    return ['rules' => pilotRules('secrets', $SETTINGS, pilotSay($lang))];
}

/**
 * What the page of the API shows. The administrators have no item, so no access.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array<string, mixed>
 */
function pilotApiPage(array $SETTINGS, Language $lang): array
{
    $phones = array_map('intval', DB::queryFirstColumn(
        'SELECT DISTINCT user_id FROM ' . prefixTable('api_tokens') . ' WHERE pairing_id IS NOT NULL AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > %i)',
        time()
    ));
    $people = array_filter(pilotAccounts($SETTINGS), static fn (array $person): bool => $person['state'] === 'open' && $person['admin'] === false);

    return [
        'rules' => pilotRules('api', $SETTINGS, pilotSay($lang)),
        'on' => (int) ($SETTINGS['api'] ?? 0) === 1,
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name']], pilotRoleSheets()),
        'people' => array_values(array_map(static fn (array $person): array => [
            'id' => $person['id'], 'name' => $person['name'], 'login' => $person['login'], 'roles' => $person['roles'],
            'open' => $person['apiAllowed'], 'used' => $person['api'], 'phone' => in_array($person['id'], $phones, true),
        ], $people)),
    ];
}

/**
 * Settings of the lists of addresses as they are stored, not as they are cached.
 *
 * @return array<string, string>
 */
function pilotNetworkSettings(): array
{
    $settings = [];
    foreach (['network_blacklist_enabled', 'network_whitelist_enabled', 'network_security_mode', 'network_security_header', 'network_trusted_proxies'] as $field) {
        $settings[$field] = (string) pilotStoredSetting($field);
    }

    return $settings;
}

/**
 * Tell whether the lists of addresses close TeamPass to the administrator who changes them.
 *
 * @return bool
 */
function pilotIsShutOut(): bool
{
    $settings = pilotNetworkSettings();

    return teampassEvaluateNetworkAclAccess($settings, teampassGetClientIpForSecurity($settings)['detected_ip'], teampassLoadNetworkAclRules(true))['allowed'] === false;
}

/**
 * Values of a list of addresses, groups or accesses as they are now.
 *
 * @param string             $field '@network', '@ldap_groups' or '@people_api'
 * @param array<int, string> $keys  `list:address`, groups or accounts
 *
 * @return array<string, mixed> null for an address or a group that is not there
 */
function pilotReadDoors(string $field, array $keys): array
{
    $values = [];
    if ($field === '@people_api') {
        foreach (DB::query('SELECT user_id, MAX(enabled) AS enabled FROM ' . prefixTable('api') . ' WHERE type = %s AND user_id IN %li GROUP BY user_id', 'user', array_map('intval', $keys) ?: [0]) as $row) {
            $values[(string) $row['user_id']] = (int) $row['enabled'];
        }

        return $values;
    }
    if ($field === '@people_lapr') {
        // An administrator settles this module, and never works with it
        foreach (DB::query('SELECT id, can_manage_lapr FROM ' . prefixTable('users') . ' WHERE admin = 0 AND deleted_at IS NULL AND id IN %li', array_map('intval', $keys) ?: [0]) as $row) {
            $values[(string) $row['id']] = (int) $row['can_manage_lapr'];
        }

        return $values;
    }
    foreach ($keys as $key) {
        if ($field === '@network') {
            $row = DB::queryFirstRow('SELECT comment, enabled FROM ' . prefixTable('network_acl') . ' WHERE type = %s AND rule_definition = %s', ...pilotNetworkKey($key));
            $values[$key] = $row === null ? null : ['note' => (string) $row['comment'], 'on' => (int) $row['enabled']];
        } else {
            $row = DB::queryFirstRow('SELECT ldap_group_label, role_id FROM ' . prefixTable('ldap_groups_roles') . ' WHERE ldap_group_id = %s', $key);
            $values[$key] = $row === null ? null : ['name' => (string) $row['ldap_group_label'], 'role' => (int) $row['role_id']];
        }
    }

    return $values;
}

/**
 * Writes a list read by pilotReadDoors(). The caller holds the transaction.
 *
 * @param string               $field  '@network', '@ldap_groups' or '@people_api'
 * @param array<string, mixed> $values Value of each key, null to remove it
 * @param int                  $userId Administrator
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotWriteDoors(string $field, array $values, int $userId): string
{
    foreach ($values as $key => $value) {
        $key = (string) $key;
        if ($field === '@people_api') {
            DB::update(prefixTable('api'), ['enabled' => (int) $value], 'type = %s AND user_id = %i', 'user', (int) $key);
        } elseif ($field === '@people_lapr') {
            DB::update(prefixTable('users'), ['can_manage_lapr' => (int) $value], 'id = %i AND admin = 0', (int) $key);
        } elseif ($field === '@network') {
            [$list, $address] = pilotNetworkKey($key);
            DB::delete(prefixTable('network_acl'), 'type = %s AND rule_definition = %s', $list, $address);
            if ($value !== null) {
                DB::insert(prefixTable('network_acl'), [
                    'type' => $list, 'rule_definition' => $address, 'comment' => (string) $value['note'], 'enabled' => (int) $value['on'],
                    'created_at' => time(), 'updated_at' => time(), 'created_by' => $userId, 'updated_by' => $userId,
                ]);
            }
        } else {
            DB::delete(prefixTable('ldap_groups_roles'), 'ldap_group_id = %s', $key);
            // The role may have been deleted since
            if ($value !== null && DB::queryFirstField('SELECT id FROM ' . prefixTable('roles_title') . ' WHERE id = %i', (int) $value['role']) !== null) {
                DB::insert(prefixTable('ldap_groups_roles'), ['ldap_group_id' => $key, 'ldap_group_label' => (string) $value['name'], 'role_id' => (int) $value['role']]);
            } elseif ($value !== null) {
                return 'pilot_role_gone';
            }
        }
    }

    return $field === '@network' && pilotIsShutOut() ? 'pilot_shut_out' : '';
}

/**
 * A list of addresses, groups or accesses of the journal, in words.
 *
 * @param array<string, mixed>                                 $row   Line of the journal
 * @param array<int, string>                                   $roles Titles of the roles
 * @param callable(string, array<string, string|int>=): string $say   Text of a language key
 *
 * @return array{name: string, from: string, to: string}
 */
function pilotReadableDoors(array $row, array $roles, callable $say): array
{
    $before = (array) json_decode((string) $row['old_value'], true);
    $after = (array) json_decode((string) $row['new_value'], true);
    $key = (string) array_key_first($after);
    if ($row['field'] === '@network') {
        [$list, $address] = pilotNetworkKey($key);

        return ['name' => $say('pilot_change_in_' . $list, ['ip' => $address]), 'from' => '', 'to' => $say($after[$key] === null ? 'pilot_removed' : 'pilot_listed')];
    }
    $word = static fn (mixed $value): string => $value === null ? $say('pilot_no_role') : ($roles[(int) $value['role']] ?? '#' . $value['role']);

    return ['name' => $say('pilot_change_ldap_group', ['group' => html_entity_decode((string) ($after[$key]['name'] ?? $before[$key]['name'] ?? $key), ENT_QUOTES | ENT_HTML5, 'UTF-8')]), 'from' => $word($before[$key] ?? null), 'to' => $word($after[$key])];
}

/**
 * Changes one address or one group, with its line in the journal.
 *
 * @param string                $field    '@network' or '@ldap_groups'
 * @param string                $subject  Page it comes from
 * @param array<string, mixed>  $values   Value of each key, null to remove it
 * @param int                   $userId   Administrator
 * @param array<string, string> $settings Settings written with it
 *
 * @return array{refusal: string, batch: string|null}
 */
function pilotChangeDoors(string $field, string $subject, array $values, int $userId, array $settings = []): array
{
    $batch = bin2hex(random_bytes(16));
    DB::startTransaction();
    try {
        foreach ($settings as $setting => $value) {
            $old = pilotStoredSetting($setting);
            pilotStoreSetting($setting, $value);
            pilotJournal($batch, $userId, 'pilot', $subject, $setting, $old, $value);
        }
        $before = pilotReadDoors($field, array_map('strval', array_keys($values)));
        $refusal = pilotWriteDoors($field, $values, $userId);
        if ($refusal !== '') {
            DB::rollback();
            return ['refusal' => $refusal, 'batch' => null];
        }
        pilotJournal($batch, $userId, 'pilot', $subject, $field, (string) json_encode($before), (string) json_encode($values));
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }

    if ($settings !== []) {
        ConfigManager::invalidateCache();
    }

    return ['refusal' => '', 'batch' => $before == $values && $settings === [] ? null : $batch];
}

/**
 * Puts an address in a list, or takes it out.
 *
 * @param string $list   'blacklist' or 'whitelist'
 * @param string $ip     IPv4 address, or a range of them
 * @param string $note   Why
 * @param bool   $keep   false to take it out
 * @param int    $userId Administrator
 *
 * @return array{refusal: string, batch: string|null}
 */
function pilotChangeAddress(string $list, string $ip, string $note, bool $keep, int $userId): array
{
    $rule = teampassNormalizeIpv4Rule($ip);
    if ($rule === null || in_array($list, ['blacklist', 'whitelist'], true) === false || teampassNetworkAclTableExists() === false) {
        return ['refusal' => 'network_security_invalid_rule', 'batch' => null];
    }
    // An address blocked in a list turned off would still come in
    $settings = $keep && $list === 'blacklist' && (int) pilotStoredSetting('network_blacklist_enabled') !== 1 ? ['network_blacklist_enabled' => '1'] : [];

    return pilotChangeDoors('@network', 'blocks', [$list . ':' . $rule => $keep ? ['note' => mb_substr(trim($note), 0, 255), 'on' => 1] : null], $userId, $settings);
}

/**
 * Opens the door again to an account or an address closed after too many failed sign-ins.
 *
 * @param string               $source   'login' or 'remote_ip'
 * @param string               $value    Login or address
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string Language key of what prevents it, '' once done
 */
function pilotFree(string $source, string $value, int $userId, string $login, array $SETTINGS): string
{
    if (in_array($source, ['login', 'remote_ip'], true) === false) {
        return 'authentication_lockout_invalid_target';
    }
    DB::delete(prefixTable('auth_failures'), 'source = %s AND value = %s', $source, $value);
    $count = (int) DB::affectedRows();
    if ($count === 0) {
        return 'authentication_lockout_not_found';
    }
    // Same line as authentication_lockout_remove (admin.queries.php)
    logEvents($SETTINGS, 'admin_action', 'authentication_lockout_removed', (string) $userId, $login, 'source=' . $source . '; value=' . $value . '; deleted=' . $count);
    pilotJournal(bin2hex(random_bytes(16)), $userId, 'pilot', 'blocks', '@unlock', '', $value);

    return '';
}

/**
 * Writes the fields of a page. The secrets are encrypted, and stay out of the journal.
 *
 * @param string               $page     Key of PILOT_FIELDS
 * @param mixed                $asked    Setting => value, from the browser
 * @param int                  $userId   Administrator
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, batch: string|null}
 */
function pilotWriteFields(string $page, mixed $asked, int $userId, array $SETTINGS): array
{
    $fields = pilotFieldsAsked($page, $asked, $page === 'directories' ? array_column(pilotRoleSheets(), 'id') : []);
    if ($fields === null) {
        return ['refusal' => 'pilot_field_refused', 'batch' => null];
    }
    // The claim and the domains depend on each other: they are checked as they will be together
    foreach (array_intersect(['oauth2_username_claim', 'oauth2_allowed_email_domains'], array_keys($fields['settings'])) as $field) {
        require_once __DIR__ . '/oauth2_username_claim_logic.php';
        try {
            $fields['settings'][$field] = tpOauth2UsernameSettingValue($field, $fields['settings'][$field], array_merge($SETTINGS, $fields['settings']));
        } catch (InvalidArgumentException $error) {
            return ['refusal' => $error->getMessage(), 'batch' => null];
        }
    }
    if (isset($fields['settings']['lapr_allowlist'])) {
        $fields['settings']['lapr_allowlist'] = implode(', ', preg_split('/[\s,;]+/', $fields['settings']['lapr_allowlist'], -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
    if (($fields['settings']['lapr_alert_email_recipient'] ?? '') !== '' && filter_var($fields['settings']['lapr_alert_email_recipient'], FILTER_VALIDATE_EMAIL) === false) {
        return ['refusal' => 'pilot_field_refused', 'batch' => null];
    }
    $shape = pilotShapeFields($fields['settings'], $SETTINGS);
    if ($shape['refusal'] !== '') {
        return ['refusal' => $shape['refusal'], 'batch' => null];
    }
    $fields['settings'] = $shape['settings'];
    // The scheduler reads this path as it is stored
    $paths = [];
    if (isset($fields['settings']['bck_scheduled_output_dir'])) {
        require_once __DIR__ . '/backup.functions.php';
        $folder = tpBackupResolveScheduledOutputDir($fields['settings']['bck_scheduled_output_dir'], $SETTINGS);
        if ($folder['success'] === false) {
            return ['refusal' => 'bck_scheduled_output_dir_invalid', 'batch' => null];
        }
        $paths['bck_scheduled_output_dir'] = $folder['path'];
    }
    $secrets = [];
    foreach ($fields['secrets'] as $field => $value) {
        $sealed = cryption($value, '', 'encrypt', $SETTINGS);
        if (in_array($field, tpSecretSettingNames(), true) === false || ($sealed['error'] ?? false) !== false || (string) ($sealed['string'] ?? '') === '') {
            return ['refusal' => 'error', 'batch' => null];
        }
        $secrets[$field] = (string) $sealed['string'];
    }
    $settings = array_filter(
        $paths + array_map(static fn (string $value): string => (string) tpEncodeSettingValue($value), $fields['settings']),
        static fn (string $value, string $field): bool => $value !== (string) pilotStoredSetting($field),
        ARRAY_FILTER_USE_BOTH
    );
    $batch = $settings === [] ? null : pilotApplySteps([$page => ['id' => $page, 'settings' => $settings]], [], $userId, $page);
    if ($batch === '') {
        return ['refusal' => 'pilot_shut_out', 'batch' => null];
    }
    foreach ($secrets as $field => $value) {
        DB::query(
            'SELECT increment_id FROM ' . prefixTable('misc') . ' WHERE type = %s AND intitule = %s',
            'admin',
            $field
        );
        if (DB::count() === 0) {
            DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => $field, 'valeur' => $value, 'is_encrypted' => 1, 'created_at' => time()]);
        } else {
            DB::update(prefixTable('misc'), ['valeur' => $value, 'is_encrypted' => 1, 'updated_at' => time()], 'type = %s AND intitule = %s', 'admin', $field);
        }
        // Only that it changed is told
        pilotJournal(bin2hex(random_bytes(16)), $userId, 'pilot', $page, '@secret', '', $field);
    }
    ConfigManager::invalidateCache();

    return ['refusal' => '', 'batch' => $batch];
}

/**
 * Walks the sign-in of somebody through the LDAP directory, for real.
 *
 * @param string               $login    Login
 * @param string               $password Password, not kept
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param Language             $lang     Language
 *
 * @return array{refused: bool, message: string, steps: array<int, array<string, string>>}
 */
function pilotTryLdap(string $login, string $password, array $SETTINGS, Language $lang): array
{
    require_once __DIR__ . '/ldap.functions.php';
    $plain = static fn (string $text): string => trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $result = ldapRunConfigurationTest($login, $password, $SETTINGS, $lang);

    return [
        'refused' => (bool) $result['error'],
        'message' => $plain((string) $result['message']),
        'steps' => array_map(static fn (array $step): array => [
            'at' => pilotTestStep($step['code']), 'name' => $plain((string) $lang->get($step['code'])), 'status' => $step['status'], 'detail' => $plain($step['detail']),
        ], $result['steps']),
    ];
}
