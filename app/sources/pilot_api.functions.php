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
 * Page of the control centre about the other ways in: the API, the browser extension and the phones. Every change
 * goes to the journal of the settings, except the key of the server, which is never written there.
 *
 * @file      pilot_api.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/pilot_pages_logic.php';
require_once __DIR__ . '/licence.functions.php';
require_once __DIR__ . '/extension_deployment_logic.php';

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
    $say = pilotSay($lang);
    $people = array_filter(pilotAccounts($SETTINGS), static fn (array $person): bool => $person['state'] === 'open' && $person['admin'] === false);
    $accesses = pilotApiAccesses(array_column($people, 'id'));
    $name = licenceTrialNormalizeFqdn((string) ($SETTINGS['browser_extension_fqdn'] ?? ''));
    $key = (string) ($SETTINGS['browser_extension_key'] ?? '');
    $address = extensionDeploymentUrl((string) ($SETTINGS['cpassman_url'] ?? ''));
    $language = extensionDeploymentLanguage((string) ($SETTINGS['default_language'] ?? 'english'));

    return [
        'rules' => pilotRules('api', $SETTINGS + ['@pairing' => (int) pilotCanPair($SETTINGS)], $say),
        'fields' => ['access' => pilotFields('api', 'access', $SETTINGS, $say), 'extension' => pilotFields('api', 'extension', $SETTINGS, $say)],
        'on' => (int) ($SETTINGS['api'] ?? 0) === 1,
        'roles' => array_map(static fn (array $role): array => ['id' => $role['id'], 'name' => $role['name']], pilotRoleSheets()),
        'people' => array_values(array_map(static fn (array $person): array => [
            'id' => $person['id'], 'name' => $person['name'], 'login' => $person['login'], 'roles' => $person['roles'],
            'open' => $person['apiAllowed'], 'used' => $person['api'],
            // Null when no key can be made for this account yet
            'rights' => isset($accesses[$person['id']]) ? substr($accesses[$person['id']], 1) : null,
        ], $people)),
        'server' => [
            'name' => $name,
            'proposed' => pilotServerNameOf((string) ($SETTINGS['cpassman_url'] ?? '')),
            'good' => licenceTrialIsValidFqdn($name),
            'fixed' => pilotServerNameIsFixed($SETTINGS),
            // The whole key is only given when it is asked for
            'key' => substr($key, 0, 6),
        ],
        'deploy' => [
            'https' => str_starts_with($address, 'https://'),
            'language' => $language[1] ?? '',
            'asks' => extensionDeploymentFiles($address, false, $language[0] ?? ''),
            'silent' => extensionDeploymentFiles($address, true, $language[0] ?? ''),
        ],
        'devices' => pilotCanPair($SETTINGS) ? (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('api_tokens') . ' AS t INNER JOIN ' . prefixTable('users') . ' AS u ON u.id = t.user_id
            WHERE t.purpose = %s AND t.pairing_id IS NULL AND t.revoked_at IS NULL',
            'external_device'
        ) : null,
    ];
}

/**
 * Tell whether the database can hold the devices paired.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return bool
 */
function pilotCanPair(array $SETTINGS): bool
{
    return (int) ($SETTINGS['device_pairing_schema'] ?? 0) >= 3;
}

/**
 * Accesses of some accounts to the API. An administrator never has one.
 *
 * @param array<int, int|string> $ids Accounts
 *
 * @return array<int, string> Account => 1 when it is open, then a figure for each of PILOT_API_RIGHTS. An account
 *         without a key has what it would start with; one no key can be made for is left out
 */
function pilotApiAccesses(array $ids): array
{
    $accesses = [];
    foreach (DB::query(
        'SELECT u.id, MAX(CASE WHEN u.public_key IS NULL OR u.public_key = %s THEN 0 ELSE 1 END) AS ready, COUNT(a.increment_id) AS held,
            MAX(a.enabled) AS enabled, MAX(a.allowed_to_read) AS allowed_to_read, MAX(a.allowed_to_create) AS allowed_to_create,
            MAX(a.allowed_to_update) AS allowed_to_update, MAX(a.allowed_to_delete) AS allowed_to_delete,
            MAX(a.extension_pin_required) AS extension_pin_required
        FROM ' . prefixTable('users') . ' AS u
        LEFT JOIN ' . prefixTable('api') . ' AS a ON a.user_id = u.id AND a.type = %s
        WHERE u.id IN %li AND u.admin = 0 AND u.deleted_at IS NULL
        GROUP BY u.id',
        '',
        'user',
        array_map('intval', $ids) ?: [0]
    ) as $row) {
        if ((int) $row['held'] === 0 && (int) $row['ready'] === 0) {
            continue;
        }
        $accesses[(int) $row['id']] = (int) $row['held'] === 0
            ? '010000'
            : implode('', array_map(static fn (string $column): string => (string) (int) ((int) $row[$column] === 1), array_merge(['enabled'], array_values(PILOT_API_RIGHTS))));
    }

    return $accesses;
}

/**
 * Writes the access of an account to the API, and makes its key when it has none.
 *
 * @param int                $id      Account
 * @param array<string, int> $columns Column of the api table => 0 or 1
 */
function pilotWriteApiAccess(int $id, array $columns): void
{
    if (DB::queryFirstField('SELECT increment_id FROM ' . prefixTable('api') . ' WHERE type = %s AND user_id = %i', 'user', $id) !== null) {
        DB::update(prefixTable('api'), $columns, 'type = %s AND user_id = %i', 'user', $id);

        return;
    }
    $publicKey = (string) DB::queryFirstField('SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i', $id);
    if ($publicKey !== '') {
        // Same key as admin_action_refresh-users-api (admin.queries.php)
        DB::insert(prefixTable('api'), [
            'type' => 'user', 'user_id' => $id, 'value' => encryptUserObjectKey(base64_encode(base64_encode(uniqidReal(39))), $publicKey), 'timestamp' => time(),
        ] + $columns);
    }
}

/**
 * Rights of an account on the API, in words.
 *
 * @param string                                               $rights A figure for each of PILOT_API_RIGHTS
 * @param callable(string, array<string, string|int>=): string $say    Text of a language key
 *
 * @return string
 */
function pilotReadableApiRights(string $rights, callable $say): string
{
    $words = [];
    foreach (array_keys(PILOT_API_RIGHTS) as $at => $right) {
        if (($rights[$at] ?? '0') === '1') {
            $words[] = $say('pilot_may_' . $right);
        }
    }

    return $words === [] ? $say('pilot_may_nothing') : implode(', ', $words);
}

/**
 * Tell whether the licence server knows this server by its name: the name can then no longer change. When it changed
 * since a trial was asked for, it can still be put right.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return bool
 */
function pilotServerNameIsFixed(array $SETTINGS): bool
{
    $name = licenceTrialNormalizeFqdn((string) ($SETTINGS['browser_extension_fqdn'] ?? ''));
    $licences = (array) (licenceReadJsonSetting($SETTINGS, 'extension_licence_cache')['info'] ?? []);
    $trials = licenceReadTrialState($SETTINGS);
    foreach (LICENCE_TRIAL_PRODUCTS as $product) {
        if ((string) ($licences[$product]['status'] ?? '') !== '' && (int) ($licences[$product]['max_users'] ?? 0) > 0) {
            return true;
        }
        $trial = licenceTrialExpirePending(licenceTrialStateForProduct($trials, $product), time());
        if (in_array($trial['state'], [LICENCE_TRIAL_STATE_PENDING, LICENCE_TRIAL_STATE_GRANTED], true) && $trial['fqdn'] === $name) {
            return true;
        }
    }

    return false;
}

/**
 * What the fields of this page need before they are written.
 *
 * @param array<string, string> $settings Setting => value typed
 * @param array<string, mixed>  $SETTINGS TeamPass settings
 *
 * @return array{refusal: string, settings: array<string, string>}
 */
function pilotApiFields(array $settings, array $SETTINGS): array
{
    $refuse = static fn (string $key): array => ['refusal' => $key, 'settings' => []];
    if (isset($settings['api_cors_origins'])) {
        $origins = pilotOrigins($settings['api_cors_origins']);
        if ($origins === null) {
            return $refuse('pilot_origins_refused');
        }
        $settings['api_cors_origins'] = $origins;
    }
    if (isset($settings['browser_extension_fqdn'])) {
        $name = pilotServerName($settings['browser_extension_fqdn']);
        if ($name === null || $name === '') {
            return $refuse('pilot_server_name_refused');
        }
        if (pilotServerNameIsFixed($SETTINGS)) {
            return $refuse('pilot_server_name_fixed');
        }
        $settings['browser_extension_fqdn'] = $name;
    }

    return ['refusal' => '', 'settings' => $settings];
}

/**
 * Key of the server, that each extension uses. It is made once: another one would put every extension out of use,
 * and the licence with them.
 *
 * @param bool                 $make     Make it when there is none
 * @param int                  $userId   Administrator
 * @param string               $login    Its login, for the log
 * @param array<string, mixed> $SETTINGS TeamPass settings
 *
 * @return string '' when there is none
 */
function pilotServerKey(bool $make, int $userId, string $login, array $SETTINGS): string
{
    $key = (string) pilotStoredSetting('browser_extension_key');
    if ($key !== '' || $make === false) {
        return $key;
    }
    $key = GenerateCryptKey(64, false, true, true, false, true);
    teampassSaveAdminSetting('browser_extension_key', $key);
    ConfigManager::invalidateCache();
    // Only that it was made is told
    pilotJournal(bin2hex(random_bytes(16)), $userId, 'pilot', 'api', '@secret', '', 'browser_extension_key');
    logEvents($SETTINGS, 'admin_action', 'pilot_applied', (string) $userId, $login, 'browser_extension_key');

    return $key;
}
