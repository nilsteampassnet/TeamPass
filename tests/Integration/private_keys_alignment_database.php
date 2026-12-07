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
 * It is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR
 * PURPOSE. See <https://www.gnu.org/licenses/>.
 *
 * @file      private_keys_alignment_database.php
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 */

/**
 * The upgrade gives each account the private key TeamPass 3.1.5 was using (#5494), and the previous-password
 * dialog finds it in the history when 3.1.5 replaced it with an empty one. Keys are encrypted with the bundled phpseclib 1.x, as that release did. Run only against a
 * database named teampass_test_* (see quality.yml).
 */

use phpseclib3\Crypt\RSA;
use TeampassClasses\SessionManager\SessionManager;

$root = dirname(__DIR__, 2);
$database = (string) getenv('TEAMPASS_TEST_DB');
if (!preg_match('/^teampass_test_[a-z0-9_]+$/', $database)) {
    fwrite(STDERR, "Set TEAMPASS_TEST_DB to a disposable teampass_test_* database.\n");
    exit(1);
}
$secrets = sys_get_temp_dir() . '/tp-private-keys-' . bin2hex(random_bytes(6));
mkdir($secrets, 0700);
define('TEAMPASS_FUNCTIONS_ONLY', true);
define('TEAMPASS_SECRETS', $secrets);
define('SECUREFILE', 'fixture.key');
define('DB_HOST', ''); // no settings to read: encryption uses the defaults
define('DB_PREFIX', 'private_keys_' . bin2hex(random_bytes(4)) . '_');
require $root . '/app/vendor/autoload.php';
require $root . '/app/config/include.php';
require $root . '/app/sources/main.functions.php';
require $root . '/app/includes/libraries/phpseclibV1_autoload.php';
file_put_contents($secrets . '/' . SECUREFILE, Defuse\Crypto\Key::createNewRandomKey()->saveToAsciiSafeString());

DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
DB::$dbName = $database;
DB::$encoding = 'utf8mb4';

/** Fail explicitly even when PHP's assertions are disabled. */
function keysExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{private: string, public: string} Key pair, as base64 encoded PEM */
function keysPair(): array
{
    $key = RSA::createKey(2048);

    return ['private' => base64_encode($key->toString('PKCS1')), 'public' => base64_encode($key->getPublicKey()->toString('PKCS8'))];
}

/** encryptPrivateKey() of 3.1.5 */
function keysEncrypt315(string $password, string $privateKey): string
{
    $cipher = new Crypt_AES();
    $cipher->setPassword($password);

    return base64_encode($cipher->encrypt(base64_decode($privateKey)));
}

/**
 * @param list<array{string, int}> $history Keys of user_private_keys with their is_current flag, oldest first
 */
function keysAccount(int $id, string $privateKey, array $history, string $publicKey = 'public', string $pw = ''): void
{
    DB::insert(prefixTable('users'), ['id' => $id, 'pw' => $pw, 'public_key' => $publicKey, 'private_key' => $privateKey]);
    foreach ($history as [$key, $current]) {
        DB::insert(prefixTable('user_private_keys'), ['user_id' => $id, 'private_key' => $key, 'is_current' => $current]);
    }
}

/** @return list<string> Current keys of an account */
function keysCurrent(int $id): array
{
    return DB::queryFirstColumn(
        'SELECT private_key FROM ' . prefixTable('user_private_keys') . ' WHERE user_id = %i AND is_current = 1 ORDER BY id',
        $id
    );
}

/** Load functions of the handler without its access checks and dispatch. */
function keysLoadHandler(string $file, string ...$functions): void
{
    $source = (string) file_get_contents($file);
    $code = 'use TeampassClasses\\Language\\Language; use TeampassClasses\\PasswordManager\\PasswordManager;'
        . ' use TeampassClasses\\SessionManager\\SessionManager;';
    foreach ($functions as $function) {
        keysExpect(preg_match('/^function ' . $function . '\(.*?^}$/ms', $source, $match) === 1, 'Missing ' . $function . '()');
        $code .= "\n" . $match[0];
    }
    eval($code);
}

/** @return array{error: bool, message: string} Answer of the previous-password dialog */
function keysDialog(int $id, string $previousPassword, string $currentPassword): array
{
    DB::update(prefixTable('users'), ['special' => 'recrypt-private-key'], 'id = %i', $id);
    SessionManager::getSession()->remove('user-private_key');

    return json_decode(changeUserLDAPAuthenticationPassword($id, $previousPassword, $currentPassword, []), true);
}

try {
    // Two collations, as on an instance whose tables were not all converted
    DB::query('CREATE TABLE ' . prefixTable('users') . ' (
        id INT PRIMARY KEY, login VARCHAR(50) DEFAULT "jdoe", auth_type VARCHAR(50) DEFAULT "ldap", pw TEXT,
        public_key TEXT, private_key TEXT, special VARCHAR(50) DEFAULT "none", disabled INT DEFAULT 0, last_pw_change INT,
        user_derivation_seed VARCHAR(64), private_key_backup TEXT, key_integrity_hash VARCHAR(64)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    DB::query('CREATE TABLE ' . prefixTable('user_private_keys') . ' (
        id SERIAL PRIMARY KEY, user_id INT NOT NULL, private_key TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, is_current BOOLEAN DEFAULT FALSE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8');
    DB::query('CREATE TABLE ' . prefixTable('api') . ' (user_id INT, value TEXT)');

    $pair = keysPair();
    $other = keysPair();
    $now = keysEncrypt315('current password', $pair['private']);
    $before = keysEncrypt315('older password', $pair['private']);
    $older = keysEncrypt315('oldest password', $pair['private']);
    $foreign = keysEncrypt315('one-time code', $other['private']);

    keysAccount(1, $now, [[$older, 0], [$now, 1]]);                 // in order
    keysAccount(2, $now, [[$older, 0], [$before, 1]]);              // password changed on 3.1.5
    keysAccount(3, $now, [[$before, 0], [$foreign, 1]]);            // one-time code of 3.1.5: key pair never saved
    keysAccount(4, $now, []);                                       // account created by the sign-in of 3.1.5
    keysAccount(5, $now, [[$before, 1], [$now, 1]]);                // two current keys
    keysAccount(6, keysEncrypt315('current password', ''), [[$before, 1]]); // empty key saved by 3.1.5
    keysAccount(7, 'none', []);
    keysAccount(8, '', [[$before, 1]]);

    // The TP account, whose password is encrypted with the instance key
    $tpPassword = 'TP <account> password';
    $tpPw = cryption($tpPassword, '', 'encrypt')['string'];
    $tpKey = keysEncrypt315($tpPassword, $pair['private']);
    keysAccount((int) TP_USER_ID, $tpKey, [[$foreign, 1]], $pair['public'], $tpPw);
    keysExpect(tpUserKeyDiagnosis([])['status'] !== 'ok', 'The TP account fixture must not open');

    $changed = restoreCurrentPrivateKeys([]);
    keysExpect($changed === 5, 'Accounts 2, 3, 4, 5 and TP must be changed, got ' . $changed);
    foreach ([1, 2, 3, 4, 5] as $id) {
        keysExpect(keysCurrent($id) === [$now], 'Wrong current key for account ' . $id);
        keysExpect(decryptPrivateKey('current password', keysCurrent($id)[0]) === $pair['private'], 'Account ' . $id . ' does not open');
    }
    foreach ([6, 8] as $id) {
        keysExpect(keysCurrent($id) === [$before], 'An unusable key replaced the one of account ' . $id);
    }
    keysExpect(keysCurrent(7) === [], 'An account without a key received one');
    keysExpect(tpUserKeyDiagnosis([])['status'] === 'ok' && keysCurrent((int) TP_USER_ID) === [$tpKey], 'The TP account was not repaired');
    foreach ([2 => $before, 3 => $foreign] as $id => $replaced) {
        keysExpect((int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('user_private_keys') . ' WHERE user_id = %i AND is_current = 0 AND private_key = %s',
            $id,
            $replaced
        ) === 1, 'The replaced key left the history of account ' . $id);
    }
    echo "OK: each account gets the key used by 3.1.5, and keeps the one it replaces\n";

    $rows = (int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('user_private_keys'));
    keysExpect(restoreCurrentPrivateKeys([]) === 0, 'A replay must change nothing');
    keysExpect((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('user_private_keys')) === $rows, 'A replay added rows');
    echo "OK: replay\n";

    // TP cases where the current key must stay: encrypted again by migrate_tp_user_to_v3.php, which leaves
    // users.private_key alone, or nothing better available.
    $migrated = base64_encode(TeampassClasses\CryptoManager\CryptoManager::aesEncrypt(
        base64_decode($pair['private']),
        $tpPassword,
        'cbc',
        'sha256'
    ));
    $unreadable = keysEncrypt315('lost password', $pair['private']);
    $cases = [
        'migrated' => [$tpKey, $migrated, $tpPw, $pair['public'], false],
        'neither opens' => [$unreadable, $foreign, $tpPw, $pair['public'], false],
        'other instance key' => [$tpKey, $foreign, 'def50200', $pair['public'], false],
        'no public key' => [$tpKey, $foreign, $tpPw, '', false],
        // The current key opens, but with the pair 3.1.5 had replaced
        'previous pair' => [$tpKey, keysEncrypt315($tpPassword, $other['private']), $tpPw, $pair['public'], true],
    ];
    foreach ($cases as $name => [$accountKey, $currentKey, $pw, $publicKey, $restored]) {
        DB::delete(prefixTable('users'), 'id = %i', TP_USER_ID);
        DB::delete(prefixTable('user_private_keys'), 'user_id = %i', TP_USER_ID);
        keysAccount((int) TP_USER_ID, $accountKey, [[$currentKey, 1]], $publicKey, $pw);
        keysExpect(restoreCurrentPrivateKeys([]) === ($restored ? 1 : 0), 'Wrong decision for the TP account: ' . $name);
        keysExpect(keysCurrent((int) TP_USER_ID) === [$restored ? $accountKey : $currentKey], 'Wrong TP key: ' . $name);
    }
    echo "OK: TP account\n";

    // The accounts the alignment leaves alone. After a directory password change, 3.1.5 recovered them from an
    // empty backup: users.private_key is the ciphertext of nothing, and the key is only in the history, under
    // the password of that time. The dialog is their way back.
    keysLoadHandler(
        $root . '/app/sources/main.queries.php',
        'changeUserLDAPAuthenticationPassword',
        'openPrivateKeyWithPreviousPassword',
        'decryptPrivateKeyWithPreviousPassword'
    );
    $empty = keysEncrypt315('current password', '');
    $accounts = [
        20 => [$empty, [[$older, 0], [$before, 1]]],
        21 => ['', [[$before, 1]]],
        // The key is not always the current one, and a newer one of another pair may open with the same password
        22 => [$empty, [[$before, 0], [keysEncrypt315('older password', $other['private']), 1]]],
    ];
    foreach ($accounts as $id => [$accountKey, $history]) {
        keysAccount($id, $accountKey, $history, $pair['public']);
        keysExpect(restoreCurrentPrivateKeys([]) === 0, 'An unusable key was made the current one of account ' . $id);
        keysExpect(keysDialog($id, 'wrong password', 'current password')['error'] === true, 'A wrong password was accepted');
        keysExpect(keysDialog($id, 'older password', 'current password')['error'] === false, 'The dialog refused account ' . $id);

        $account = DB::queryFirstRow('SELECT * FROM ' . prefixTable('users') . ' WHERE id = %i', $id);
        keysExpect($account['special'] === 'none', 'The dialog stays open for account ' . $id);
        keysExpect(keysCurrent($id) === [$account['private_key']], 'The two copies differ for account ' . $id);
        keysExpect(decryptPrivateKey('current password', $account['private_key']) === $pair['private'], 'Wrong key for account ' . $id);
        keysExpect(SessionManager::getSession()->get('user-private_key') === $pair['private'], 'Wrong key in the session');
        keysExpect(
            verifyKeyIntegrity($account, getServerSecret())
            && base64_encode(decryptPrivateKeyBackup(
                $account['private_key_backup'],
                $account['user_derivation_seed'],
                $account['public_key'],
                []
            )) === $pair['private'],
            'The backup of account ' . $id . ' is still unusable'
        );
    }
    // Only a key of another pair opens: storing it would leave every item unreadable
    keysAccount(23, $empty, [[keysEncrypt315('older password', $other['private']), 1]], $pair['public']);
    keysExpect(keysDialog(23, 'older password', 'current password')['error'] === true, 'A key of another pair was accepted');
    echo "OK: previous-password dialog\n";
} finally {
    DB::query('DROP TABLE IF EXISTS ' . prefixTable('users') . ', ' . prefixTable('user_private_keys') . ', ' . prefixTable('api'));
    @unlink($secrets . '/' . SECUREFILE);
    @rmdir($secrets);
}
