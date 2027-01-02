<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2027 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use Defuse\Crypto\Key;

$database = (string) getenv('TEAMPASS_TEST_DB');
if (preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database) !== 1) {
    throw new RuntimeException('A disposable teampass_test_* database is required.');
}

define('TEAMPASS_FUNCTIONS_ONLY', true);
define('TEAMPASS_RECOVERY_MIGRATION', true);
define('DB_PREFIX', 'mfa_' . bin2hex(random_bytes(5)) . '_');

/** Fail without printing any stored or submitted credentials. */
function adminMfaExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$keyFile = tempnam(sys_get_temp_dir(), 'teampass-mfa-');
if ($keyFile === false) {
    throw new RuntimeException('Could not create a temporary key file.');
}
try {
    define('TEAMPASS_SECRETS', dirname($keyFile));
    define('SECUREFILE', basename($keyFile));
    require __DIR__ . '/../../app/vendor/autoload.php';
    require __DIR__ . '/../../app/sources/main.functions.php';
    require __DIR__ . '/../../app/sources/pilot.functions.php';

    DB::$host = getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1';
    DB::$user = getenv('TEAMPASS_TEST_USER') ?: 'root';
    DB::$password = (string) getenv('TEAMPASS_TEST_PASSWORD');
    DB::$dbName = $database;
    DB::$port = (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306);
    DB::$encoding = 'utf8mb4';
    file_put_contents($keyFile, Key::createNewRandomKey()->saveToAsciiSafeString());

    DB::query('CREATE TEMPORARY TABLE %b (
        increment_id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(30), intitule VARCHAR(100),
        valeur TEXT, is_encrypted TINYINT DEFAULT 0, created_at INT, updated_at INT,
        UNIQUE (type, intitule)
    ) ENGINE=InnoDB', prefixTable('misc'));
    DB::query('CREATE TEMPORARY TABLE %b (
        id INT PRIMARY KEY, admin TINYINT, disabled TINYINT, deleted_at INT,
        email VARCHAR(255), ga TEXT, ga_temporary_code TEXT
    ) ENGINE=InnoDB', prefixTable('users'));
    DB::query('CREATE TEMPORARY TABLE %b (
        id INT AUTO_INCREMENT PRIMARY KEY, batch CHAR(32), created_at INT, user_id INT,
        source VARCHAR(30), subject VARCHAR(60), field VARCHAR(100), old_value TEXT, new_value TEXT,
        undone_at INT, undone_by INT
    ) ENGINE=InnoDB', prefixTable('settings_journal'));
    DB::insert(prefixTable('users'), ['id' => 1, 'admin' => 1, 'disabled' => 0]);
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'admin_2fa_required', 'valeur' => '1']);
    $initial = ['duo_host' => 'duo.example.test', 'duo_ikey' => bin2hex(random_bytes(10)), 'duo_skey' => bin2hex(random_bytes(20))];
    $result = pilotWriteFields('signin', $initial, 1, []);
    adminMfaExpect($result['refusal'] === '', 'Duo must be configurable before it is enabled.');
    DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'duo', 'valeur' => '1']);

    $settings = static fn (): array => DB::query('SELECT * FROM %b ORDER BY increment_id', prefixTable('misc'));
    $journal = static fn (): array => DB::query('SELECT * FROM %b ORDER BY id', prefixTable('settings_journal'));
    $before = $settings();
    $entries = $journal();
    $result = pilotWriteFields('signin', ['duo_ikey' => '', 'duo_skey' => ''], 1, []);
    adminMfaExpect($result === ['refusal' => '', 'batch' => null] && $settings() === $before && $journal() === $entries,
        'Leaving secret inputs blank must not replace the keys.');

    foreach ([
        ['duo_ikey' => bin2hex(random_bytes(10))],
        ['duo_skey' => bin2hex(random_bytes(20))],
        ['duo_host' => 'new.example.test', 'duo_ikey' => bin2hex(random_bytes(10)), 'duo_skey' => bin2hex(random_bytes(20))],
    ] as $changes) {
        $before = $settings();
        $entries = $journal();
        $result = pilotWriteFields('signin', $changes, 1, []);
        adminMfaExpect($result === ['refusal' => 'mfa_admin_confirm_duo', 'batch' => null],
            'Changing either key must require confirmation when relying on Duo.');
        adminMfaExpect($settings() === $before && $journal() === $entries, 'A refused save must write nothing.');

        $result = pilotWriteFields('signin', $changes, 1, [], true);
        adminMfaExpect($result['refusal'] === '' && ($result['batch'] !== null) === isset($changes['duo_host']),
            'Only regular fields may produce an undo batch.');
        $saved = array_column($settings(), null, 'intitule');
        $events = array_slice($journal(), count($entries));
        adminMfaExpect(count($events) === count($changes), 'Each change must have one journal entry.');
        foreach ($changes as $field => $value) {
            if ($field === 'duo_host') {
                adminMfaExpect($saved[$field]['valeur'] === $value, 'The host must be saved with the keys.');
                continue;
            }
            $stored = $saved[$field]['valeur'];
            adminMfaExpect((int) $saved[$field]['is_encrypted'] === 1 && $stored !== $value
                && tpGetSecretSetting([$field => $stored], $field) === $value, 'The key must be stored encrypted.');
            $event = array_column($events, null, 'new_value')[$field] ?? [];
            adminMfaExpect(($event['field'] ?? '') === '@secret' && $event['old_value'] === ''
                && $event['batch'] !== $result['batch'], 'Journal only the key name, outside the undo batch.');
        }
        if (isset($changes['duo_host'])) {
            adminMfaExpect(pilotUndo($result['batch'], 1, 'admin', []) === 'mfa_admin_confirm_duo',
                'Undoing the host change must also require confirmation.');
            adminMfaExpect(pilotUndo($result['batch'], 1, 'admin', [], true) === ''
                && pilotStoredSetting('duo_host') === $initial['duo_host']
                && pilotStoredSetting('duo_skey') === $saved['duo_skey']['valeur'],
                'Undo must revert the host without changing the new credentials.');
        }
    }

    $before = $settings();
    $entries = $journal();
    $result = pilotWriteFields('signin', ['duo_host' => '', 'duo_skey' => bin2hex(random_bytes(20))], 1, [], true);
    adminMfaExpect($result['refusal'] === 'mfa_admin_no_method' && $settings() === $before && $journal() === $entries,
        'Confirmation must not allow an incomplete Duo configuration.');

    // Fail on the second key after the host and first key have already been written.
    DB::update(prefixTable('misc'), ['updated_at' => null], 'intitule = %s', 'duo_skey');
    DB::query('ALTER TABLE %b ADD CONSTRAINT fail_rotation CHECK (intitule <> %s OR updated_at IS NULL)',
        prefixTable('misc'), 'duo_skey');
    $before = $settings();
    try {
        pilotWriteFields('signin', ['duo_host' => 'other.example.test'] + $initial, 1, [], true);
        throw new RuntimeException('The key write should have failed.');
    } catch (MeekroDBException $error) {
        adminMfaExpect(str_contains($error->getMessage(), 'fail_rotation'), 'Unexpected database error.');
    }
    adminMfaExpect($settings() === $before && $journal() === $entries, 'A failed rotation must roll back the whole save.');
    echo "Control centre Duo settings passed.\n";
} finally {
    unlink($keyFile);
}
