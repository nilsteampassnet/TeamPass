<?php

declare(strict_types=1);

/**
 * Integration coverage for item attachments through the production HTTP router.
 * This file is part of TeamPass, distributed under the GPL-3.0 license.
 */

use Defuse\Crypto\Key;
use Firebase\JWT\JWT;
use TeampassClasses\CryptoManager\CryptoManager;

$root = realpath(getenv('TEAMPASS_ATTACHMENT_TEST_ROOT') ?: dirname(__DIR__, 2));
$database = (string) getenv('TEAMPASS_TEST_DB');
$raceWorker = ($argv[1] ?? '') === 'race-worker';
if ($root === false || (!$raceWorker && is_file($root . '/app/config/settings.php'))
    || preg_match('/\Ateampass_test_[a-z0-9_]+\z/', $database) !== 1 || !extension_loaded('curl')) {
    throw new RuntimeException('Use cURL, a disposable source checkout, and a teampass_test_* database.');
}

require $root . '/app/vendor/autoload.php';
define('TEAMPASS_FUNCTIONS_ONLY', true);
require $root . '/app/config/include.php';
require $root . '/app/sources/main.functions.php';
require $root . '/app/api/inc/encryption_utils.php';

/** Fail even when PHP assertions are disabled. */
function attachmentCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if ($raceWorker) {
    loadClasses('DB');
    attachmentCheck(DB_NAME === $database && preg_match('/\Aattachment_[a-f0-9]{8}_\z/', DB_PREFIX) === 1,
        'The concurrency worker requires the disposable attachment fixture');
    [$mode, $itemId, $userId, $signal] = array_slice($argv, 2);
    $itemId = (int) $itemId;
    $userId = (int) $userId;
    $pauseQuery = match ($mode) {
        'list' => 'SELECT id, name, extension, size FROM ' . prefixTable('files'),
        'move' => 'SELECT credential.id, sharekey.share_key, sharekey.increment_id',
        'restore-upload', 'restore-delete', 'revoke-delete' => 'SELECT id, status, owner_token_hash',
        'private-move', 'private-bulk-move' => 'SELECT id_tree FROM ' . prefixTable('items'),
    };
    $paused = false;
    DB::addHook('pre_run', static function (array $statement) use ($pauseQuery, $signal, &$paused): void {
        if ($paused || !str_starts_with($statement['query'], $pauseQuery)) {
            return;
        }
        $paused = true;
        attachmentCheck(touch($signal . '.ready'), 'Cannot signal the concurrency test');
        $deadline = microtime(true) + 20;
        do {
            clearstatcache();
            if (is_file($signal . '.continue')) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Timed out waiting for the concurrent change');
    });

    if ($mode === 'list') {
        require $root . '/app/api/Model/ItemAttachmentModel.php';
        $settings = (new TeampassClasses\ConfigManager\ConfigManager())->getAllSettings();
        echo json_encode((new ItemAttachmentModel())->listForItem($itemId, $userId, $settings), JSON_THROW_ON_ERROR);
    } elseif (in_array($mode, ['private-move', 'private-bulk-move'], true)) {
        moveSharedItemToPersonalFolderWithAttachmentLock($itemId, 10, 21, $userId, $mode === 'private-bulk-move');
        echo '{"state":"moved"}';
    } elseif (in_array($mode, ['restore-upload', 'restore-delete', 'revoke-delete'], true)) {
        require $root . '/app/api/Model/ApiIdempotencyModel.php';
        require $root . '/app/api/Model/ItemAttachmentModel.php';
        $settings = (new TeampassClasses\ConfigManager\ConfigManager())->getAllSettings();
        $source = fopen('php://memory', 'w+b');
        $bytes = 'Synthetic file staged before a restore';
        fwrite($source, $bytes);
        rewind($source);
        try {
            $upload = ['stream' => $source, 'name' => 'before-restore.txt', 'length' => strlen($bytes)];
            $actor = ['id' => $userId, 'username' => 'attachment-test-' . $userId];
            $model = new ItemAttachmentModel();
            if ($mode === 'restore-upload') {
                $result = $model->upload($itemId, $upload, 'restore-race', $actor, $settings, 'initial');
            } else {
                $actor += DB::queryFirstRow('SELECT jti, key_tempo, expires_at AS exp FROM %b
                    WHERE user_id = %i AND revoked_at IS NULL ORDER BY id DESC LIMIT 1', prefixTable('api_sessions'), $userId);
                $actor['folders_from_cache'] = true;
                $fileId = (int) DB::queryFirstField('SELECT id FROM %b WHERE id_item = %i AND confirmed = 1 ORDER BY id',
                    prefixTable('files'), $itemId);
                $result = $model->deleteAttachment($itemId, $fileId, $mode, $actor, $settings, 'initial');
            }
            echo json_encode($result, JSON_THROW_ON_ERROR);
        } catch (ItemAttachmentApiRefusal $exception) {
            echo json_encode([
                'status' => $exception->getCode(),
                'generation' => $exception->recoveryGeneration,
            ], JSON_THROW_ON_ERROR);
        } finally {
            fclose($source);
        }
    } else {
        $session = DB::queryFirstRow(
            'SELECT encrypted_private_key, session_aes_key FROM %b WHERE user_id = %i ORDER BY id DESC LIMIT 1',
            prefixTable('api_sessions'), $userId
        );
        $privateKey = decrypt_with_session_key($session['encrypted_private_key'], base64_decode($session['session_aes_key'], true));
        attachmentCheck(is_string($privateKey), 'Missing fixture private key');
        try {
            $move = movePersonalItemToSharedFolderSynchronously($itemId, 10, $userId, $privateKey);
            echo json_encode(['state' => 'moved', 'files_count' => $move['files_count']], JSON_THROW_ON_ERROR);
        } catch (RuntimeException $exception) {
            echo json_encode(['state' => 'conflict', 'detail' => $exception->getMessage()], JSON_THROW_ON_ERROR);
        }
    }
    exit;
}

/** Pause a production operation at a DB query and commit a change on another connection. */
function attachmentRace(string $work, string $mode, int $itemId, int $userId, Closure $interleave): array
{
    $signal = $work . '/race-' . bin2hex(random_bytes(6));
    $worker = proc_open([PHP_BINARY, __FILE__, 'race-worker', $mode, (string) $itemId, (string) $userId, $signal], [
        0 => ['pipe', 'r'], 1 => ['file', $signal . '.out', 'w'], 2 => ['file', $signal . '.err', 'w'],
    ], $pipes, null, null, ['bypass_shell' => true]);
    attachmentCheck(is_resource($worker), 'Cannot launch race worker');
    fclose($pipes[0]);
    try {
        $deadline = microtime(true) + 10;
        do {
            clearstatcache();
            if (is_file($signal . '.ready')) {
                break;
            }
            usleep(10000);
        } while (proc_get_status($worker)['running'] && microtime(true) < $deadline);
        attachmentCheck(is_file($signal . '.ready'), 'Race worker did not reach the expected query: ' . file_get_contents($signal . '.err'));
        $interleave();
        attachmentCheck(touch($signal . '.continue'), 'Cannot resume race worker');
        $deadline = microtime(true) + 10;
        do {
            $status = proc_get_status($worker);
            if (!$status['running']) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        attachmentCheck(!$status['running'] && $status['exitcode'] === 0, 'Race worker failed: ' . file_get_contents($signal . '.err'));
        return json_decode((string) file_get_contents($signal . '.out'), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        if (proc_get_status($worker)['running']) {
            proc_terminate($worker, 9);
        }
        proc_close($worker);
    }
}

/** Start an independent production router on a transient loopback port. */
function attachmentServer(string $root, string $work, string $postLimit = '2M', string $fileLimit = '1200K'): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    attachmentCheck(is_resource($socket), 'Cannot allocate a loopback port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $errors = $work . '/server-' . bin2hex(random_bytes(6)) . '.log';
    $environment = getenv();
    unset($environment['PHP_CLI_SERVER_WORKERS'], $environment['TEAMPASS_DEBUG']);
    // Fixture settings are updated directly in the database, outside the server's APCu cache.
    $process = proc_open([
        PHP_BINARY, '-d', 'upload_max_filesize=' . $fileLimit, '-d', 'post_max_size=' . $postLimit,
        '-d', 'display_errors=0', '-d', 'apc.enabled=0', '-S', $address, '-t', 'public',
    ], [0 => ['pipe', 'r'], 1 => ['file', $errors, 'a'], 2 => ['file', $errors, 'a']],
        $pipes, $root, $environment, ['bypass_shell' => true]);
    attachmentCheck(is_resource($process), 'Cannot launch the isolated API HTTP server');
    fclose($pipes[0]);
    for ($retry = 0; $retry < 100; ++$retry) {
        $probe = @stream_socket_client('tcp://' . $address, $code, $error, 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            return [['process' => $process, 'errors' => $errors], 'http://' . $address];
        }
        usleep(20000);
    }
    proc_terminate($process, 9);
    proc_close($process);
    throw new RuntimeException('The isolated API HTTP server did not start');
}

/** Build a request that can also participate in a concurrent test. */
function attachmentRequest(string $base, string $method, string $target, ?string $jwt = null, ?string $key = null, mixed $parts = null,
    ?string $generation = null, ?string $lease = null): CurlHandle
{
    $headers = ['Expect:'];
    if ($lease !== null) {
        $headers[] = 'X-TeamPass-Item-Lease: ' . $lease;
    }
    if ($jwt !== null) {
        $headers[] = 'Authorization: Bearer ' . $jwt;
    }
    if ($key !== null) {
        $headers[] = 'Idempotency-Key: ' . $key;
    }
    if ($generation !== null) {
        $headers[] = 'X-TeamPass-Recovery-Generation: ' . $generation;
    }
    if (is_array($parts) && isset($parts['path'])) {
        $headers[] = 'Content-Type: application/octet-stream';
        if (isset($parts['name'])) {
            $headers[] = 'X-Attachment-Name: ' . rawurlencode($parts['name']);
        }
        $parts = file_get_contents($parts['path']);
    } elseif (is_array($parts) && isset($parts['content_type'])) {
        $headers[] = 'Content-Type: ' . $parts['content_type'];
        $parts = $parts['body'];
    }
    $handle = curl_init($base . $target);
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADER => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    ]);
    if ($parts !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $parts);
    }
    return $handle;
}

/** Return the status, response body and headers without including tokens in failures. */
function attachmentResult(CurlHandle $handle, string|false $raw): array
{
    attachmentCheck(is_string($raw), 'HTTP request failed: ' . curl_error($handle));
    $offset = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), substr($raw, $offset), substr($raw, 0, $offset)];
}

/** Run one request and check its status. */
function attachmentExpect(int $expected, CurlHandle $handle, string $context): array
{
    $result = attachmentResult($handle, curl_exec($handle));
    attachmentCheck($result[0] === $expected, $context . ' returned HTTP ' . $result[0] . ' instead of ' . $expected);
    return $result;
}

/** Minimal InnoDB fixture schema for the production API and its side effects. */
function attachmentTables(): array
{
    return [
        'misc' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(32), intitule VARCHAR(128), valeur TEXT,
            created_at INT, updated_at INT, UNIQUE KEY (type, intitule)',
        'users' => 'id INT PRIMARY KEY, login VARCHAR(100), pw VARCHAR(255), auth_type VARCHAR(16) DEFAULT "local",
            admin INT DEFAULT 0, disabled INT DEFAULT 0, gestionnaire INT DEFAULT 0,
            deleted_at INT NULL, personal_folder INT DEFAULT 1, read_only INT DEFAULT 0, public_key TEXT,
            last_connexion INT DEFAULT 0, inactivity_warned_at INT NULL, key_tempo VARCHAR(64), key_tempo_created_at INT,
            email VARCHAR(100) DEFAULT "", can_create_root_folder INT DEFAULT 0, can_manage_all_users INT DEFAULT 0',
        'user_private_keys' => 'user_id INT, is_current INT, private_key TEXT',
        'users_favorites' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, item_id INT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY (user_id, item_id)',
        'users_latest_items' => 'user_id INT, item_id INT, accessed_at INT',
        'auth_failures' => 'source VARCHAR(32), value VARCHAR(100), unlock_at DATETIME, unlock_code VARCHAR(50),
            date TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
        'log_system' => 'type VARCHAR(64), date VARCHAR(32), label VARCHAR(100), qui VARCHAR(32), field_1 TEXT',
        'api_tokens' => 'id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, expires_at INT NULL, last_used_at INT,
            token_hash CHAR(64) UNIQUE, wrapped_private_key TEXT, salt CHAR(32)',
        'api' => 'user_id INT PRIMARY KEY, enabled INT DEFAULT 1, allowed_to_create INT DEFAULT 1,
            value TEXT, allowed_folders TEXT, encrypted_private_key TEXT, session_key_salt CHAR(32),
            session_key VARCHAR(64), session_aes_key TEXT, timestamp VARCHAR(50),
            allowed_to_read INT DEFAULT 1, allowed_to_update INT DEFAULT 1, allowed_to_delete INT DEFAULT 0',
        'api_rate_limit' => 'scope_key VARCHAR(64), window_start INT, hits INT, PRIMARY KEY (scope_key, window_start)',
        'api_sessions' => 'id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, jti VARCHAR(32), revoked_at INT NULL,
            created_at INT, user_agent VARCHAR(255), last_used_at INT, expires_at INT, key_tempo VARCHAR(64),
            session_aes_key TEXT, encrypted_private_key TEXT',
        'cache_tree' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, data TEXT, visible_folders TEXT,
            folders TEXT, timestamp INT, invalidated_at INT',
        'nested_tree' => 'id INT PRIMARY KEY, parent_id INT, title VARCHAR(100), nleft INT, nright INT, nlevel INT DEFAULT 1,
            renewal_period INT, personal_folder INT DEFAULT 0, deletion_protected INT DEFAULT 0,
            bloquer_creation INT DEFAULT 0, bloquer_modification INT DEFAULT 0, fa_icon TEXT, fa_icon_selected TEXT, color VARCHAR(20) NOT NULL DEFAULT \'\', categories TEXT,
            nb_items_in_folder INT DEFAULT 0, nb_subfolders INT DEFAULT 0, nb_items_in_subfolders INT DEFAULT 0',
        'categories' => 'id INT PRIMARY KEY, parent_id INT, title TEXT, level INT, type TEXT, masked INT, `order` INT,
            encrypted_data INT, role_visibility TEXT, is_mandatory INT',
        'categories_folders' => 'id_category INT, id_folder INT, inherit_subfolders TINYINT(1) NOT NULL DEFAULT 0',
        'users_roles' => 'user_id INT, role_id INT, source VARCHAR(8) DEFAULT "manual"',
        'users_groups' => 'user_id INT, group_id INT',
        'users_groups_forbidden' => 'user_id INT, group_id INT',
        'roles_title' => 'id INT PRIMARY KEY, title VARCHAR(50) DEFAULT "", can_create_root_folder INT DEFAULT 0',
        'roles_values' => 'role_id INT, folder_id INT, type VARCHAR(4)',
        'restriction_to_roles' => 'item_id INT, role_id INT',
        'items' => 'id INT PRIMARY KEY, id_tree INT, label VARCHAR(100), perso INT DEFAULT 0, restricted_to VARCHAR(255) DEFAULT "",
            inactif INT DEFAULT 0, deleted_at INT NULL, revision INT DEFAULT 0, revision_changed_at INT DEFAULT 0, updated_at INT, pw TEXT,
            pw_iv TEXT, description TEXT, url TEXT, login TEXT, email TEXT, viewed_no INT DEFAULT 0, fa_icon TEXT, favicon_url TEXT,
            anyone_can_modify INT DEFAULT 0, renewal_period INT DEFAULT 0, created_at INT',
        'items_otp' => 'item_id INT PRIMARY KEY, secret TEXT, algorithm VARCHAR(12), digits INT, period INT,
            enabled INT NOT NULL DEFAULT 0',
        'tags' => 'item_id INT, tag VARCHAR(100)',
        'cache' => 'id INT PRIMARY KEY, label TEXT, description TEXT, tags TEXT, url TEXT, id_tree INT, perso INT,
            restricted_to TEXT, login TEXT, folder TEXT, author INT, renewal_period INT, timestamp INT',
        'files' => 'id INT AUTO_INCREMENT PRIMARY KEY, id_item INT, name TEXT, size INT, extension VARCHAR(10), type VARCHAR(255),
            file VARCHAR(50), status VARCHAR(50), confirmed INT, KEY (id_item, confirmed)',
        'sharekeys_files' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, object_id INT, user_id INT, share_key TEXT,
            encryption_version INT DEFAULT 3, UNIQUE KEY (object_id, user_id)',
        'sharekeys_items' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, object_id INT, user_id INT, share_key TEXT,
            encryption_version INT DEFAULT 3, UNIQUE KEY (object_id, user_id)',
        'categories_items' => 'id INT PRIMARY KEY, item_id INT, encryption_type VARCHAR(32)',
        'sharekeys_fields' => 'increment_id INT PRIMARY KEY, object_id INT, user_id INT, share_key TEXT',
        'sharekeys_logs' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, object_id INT, user_id INT, share_key TEXT',
        'webauthn_credentials' => 'id INT PRIMARY KEY, item_id INT, rp_id VARCHAR(255)',
        'sharekeys_webauthn' => 'increment_id INT PRIMARY KEY, object_id INT, user_id INT, share_key TEXT',
        'items_edition' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, item_id INT, timestamp INT, user_id INT,
            api_session_id INT NULL, api_token_hash CHAR(64) NULL',
        'background_tasks' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, item_id INT, finished_at VARCHAR(30),
            is_in_progress INT DEFAULT 0, process_type VARCHAR(100), arguments TEXT, created_at VARCHAR(50), updated_at VARCHAR(50), output TEXT',
        'log_items' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, id_item INT, id_user INT, date INT, action VARCHAR(32),
            raison TEXT, old_value TEXT, encryption_type VARCHAR(32)',
        'items_revisions' => 'revision INT AUTO_INCREMENT PRIMARY KEY, item_id INT, folder_id INT, previous_folder_id INT,
            action VARCHAR(32), changed_by INT, changed_at INT',
        'websocket_events' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, event_type VARCHAR(32), target_type VARCHAR(16),
            target_id INT, payload TEXT',
        'api_idempotency' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT, operation VARCHAR(50), key_hash CHAR(64),
            request_fingerprint CHAR(64), status VARCHAR(16), owner_token_hash CHAR(64), resource_id INT NULL, http_status INT NULL,
            response_body TEXT NULL, created_at INT, updated_at INT, locked_until INT, expires_at INT,
            UNIQUE KEY (user_id, operation, key_hash)',
    ];
}

/**
 * Share one RSA key pair across all login methods for a fixture account.
 *
 * @param int $id Fixture user ID
 * @return array{privatekey:string,publickey:string}
 */
function attachmentKeyPair(int $id): array
{
    static $pairs = [];
    return $pairs[$id] ??= CryptoManager::generateRSAKeyPair(1024);
}

/** Seed a real RSA-backed API session and sign a synthetic bearer token. */
function attachmentToken(int $id, string $signingKey, string $folders): string
{
    $pair = attachmentKeyPair($id);
    $jti = bin2hex(random_bytes(16));
    $keyTempo = bin2hex(random_bytes(16));
    $sessionKey = random_bytes(32);
    DB::update(prefixTable('users'), ['public_key' => $pair['publickey']], 'id = %i', $id);
    DB::insert(prefixTable('api_sessions'), [
        'user_id' => $id, 'jti' => $jti, 'expires_at' => time() + 1800, 'last_used_at' => time(),
        'key_tempo' => $keyTempo, 'session_aes_key' => base64_encode($sessionKey),
        'encrypted_private_key' => encrypt_with_session_key($pair['privatekey'], $sessionKey),
    ]);
    return JWT::encode([
        'id' => $id, 'username' => 'attachment-test-' . $id, 'jti' => $jti, 'key_tempo' => $keyTempo,
        'exp' => time() + 1800, 'aud' => 'teampass-api', 'folders_list' => $folders,
    ], $signingKey, 'HS256');
}

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tp-attachments-http-' . bin2hex(random_bytes(8));
$uploadDir = $work . '/upload';
attachmentCheck(mkdir($uploadDir, 0700, true), 'Cannot create private fixture storage');
$createdSecretsDir = !is_dir(TEAMPASS_SECRETS);
if ($createdSecretsDir) {
    attachmentCheck(mkdir(TEAMPASS_SECRETS, 0700), 'Cannot create synthetic secret directory');
}
$configFile = $root . '/app/config/settings.php';
$secretName = 'attachment-test-' . bin2hex(random_bytes(8)) . '.key';
$secretFile = TEAMPASS_SECRETS . '/' . $secretName;
$servers = [];
$tables = [];
$configWritten = false;
try {
    attachmentCheck(file_put_contents($secretFile, Key::createNewRandomKey()->saveToAsciiSafeString()) !== false, 'Cannot write fixture key');
    $config = [
        'DB_HOST' => getenv('TEAMPASS_TEST_HOST') ?: '127.0.0.1',
        'DB_PORT' => (int) (getenv('TEAMPASS_TEST_PORT') ?: 3306),
        'DB_USER' => getenv('TEAMPASS_TEST_USER') ?: 'root',
        'DB_PASSWD' => (string) getenv('TEAMPASS_TEST_PASSWORD'),
        'DB_NAME' => $database, 'DB_PREFIX' => 'attachment_' . bin2hex(random_bytes(4)) . '_',
        'DB_ENCODING' => 'utf8mb4', 'DB_SSL' => false, 'DB_CONNECT_OPTIONS' => [],
        'SECUREFILE' => $secretName,
    ];
    $configHandle = fopen($configFile, 'xb');
    attachmentCheck(is_resource($configHandle), 'Cannot create disposable fixture configuration');
    $configWritten = true;
    $php = '<?php' . PHP_EOL . 'foreach (' . var_export($config, true) . ' as $name => $value) define($name, $value);';
    attachmentCheck(fwrite($configHandle, $php) === strlen($php), 'Cannot write fixture configuration');
    fclose($configHandle);
    loadClasses('DB');
    foreach (attachmentTables() as $name => $columns) {
        DB::query('CREATE TABLE %b (' . $columns . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', prefixTable($name));
        $tables[] = $name;
    }

    require_once $root . '/app/sources/item_summary_sync_schema.php';
    foreach (itemSummarySyncSchema(DB_PREFIX) as $index => $sql) {
        DB::query($sql);
        $tables[] = ['api_catalogues', 'api_catalogue_items'][$index];
    }
    // Replaying the migration must preserve state. Purging the account must remove both levels.
    DB::insert(prefixTable('users'), ['id' => 999, 'login' => 'catalogue-fixture']);
    DB::insert(prefixTable('api_catalogues'), [
        'user_id' => 999, 'generation' => '', 'touched_at' => time(), 'next_hash' => str_repeat('a', 64),
        'position_json' => '{}', 'pending_json' => '{}',
    ]);
    DB::insert(prefixTable('api_catalogue_items'), [
        'catalogue_id' => DB::insertId(), 'item_id' => 1, 'fingerprint' => str_repeat('b', 64),
    ]);
    foreach (itemSummarySyncSchema(DB_PREFIX) as $sql) {
        DB::query($sql);
    }
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('api_catalogue_items')) === 1,
        'Migration lost catalogue membership');
    DB::delete(prefixTable('users'), 'id = 999');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('api_catalogue_items')) === 0,
        'Account purge left catalogue membership behind');

    $signingKey = bin2hex(random_bytes(32));
    foreach ([
        'api' => '1', 'api_jwt_secret' => $signingKey, 'enable_pf_feature' => '1', 'upload_maxfilesize' => '1mb',
        'webauthn_provider_enabled' => '1', 'upload_docext' => 'txt', 'path_to_upload_folder' => $uploadDir, 'websocket_enabled' => '1',
    ] as $setting => $value) {
        DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => $setting, 'valeur' => $value]);
    }
    foreach ([[41, 0, 0], [42, 0, 0], [43, 0, 0], [44, 1, 0], [45, 0, 1], [(int) TP_USER_ID, 0, 0]] as [$id, $admin, $readOnly]) {
        DB::insert(prefixTable('users'), ['id' => $id, 'login' => 'attachment-test-' . $id, 'admin' => $admin, 'read_only' => $readOnly]);
        if ($id !== (int) TP_USER_ID) {
            DB::insert(prefixTable('api'), ['user_id' => $id]);
        }
    }
    DB::update(prefixTable('users'), ['public_key' => CryptoManager::generateRSAKeyPair(1024)['publickey']], 'id = %i', TP_USER_ID);
    foreach ([[10, 0, 'shared', 1, 2, 0], [20, 0, '41', 3, 6, 1], [21, 20, 'child', 4, 5, 0], [30, 0, '45', 7, 8, 1]] as $folder) {
        DB::insert(prefixTable('nested_tree'), array_combine(['id', 'parent_id', 'title', 'nleft', 'nright', 'personal_folder'], $folder));
    }
    foreach ([[41, 1, 'manual'], [42, 2, 'ad'], [43, 3, 'manual'], [44, 1, 'manual'], [45, 1, 'manual']] as $role) {
        DB::insert(prefixTable('users_roles'), array_combine(['user_id', 'role_id', 'source'], $role));
    }
    foreach ([[1, 'W'], [2, 'NE'], [3, 'R']] as [$role, $type]) {
        DB::insert(prefixTable('roles_title'), ['id' => $role]);
        DB::insert(prefixTable('roles_values'), ['role_id' => $role, 'folder_id' => 10, 'type' => $type]);
    }
    foreach ([[101, 10, ''], [102, 10, '41'], [103, 21, ''], [104, 10, ''], [105, 10, ''],
        [106, 10, ''], [107, 30, ''], [109, 21, ''], [110, 10, ''], [111, 10, ''],
        [112, 10, ''], [113, 10, ''], [114, 10, '']] as [$id, $folder, $restricted]) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => $folder, 'label' => 'Synthetic item ' . $id, 'restricted_to' => $restricted]);
    }
    DB::insert(prefixTable('restriction_to_roles'), ['item_id' => 102, 'role_id' => 2]);
    $writer = attachmentToken(41, $signingKey, '10,20,21');
    // Current tokens leave the router to populate folders from cache_tree.
    $reader = attachmentToken(42, $signingKey, '');
    $other = attachmentToken(43, $signingKey, '10');
    $administrator = attachmentToken(44, $signingKey, '10');
    $readOnly = attachmentToken(45, $signingKey, '10,30');

    [$servers[], $base] = attachmentServer($root, $work);
    require_once __DIR__ . '/api_password_auth_http.php';
    checkPasswordAuth($base);
    require_once __DIR__ . '/api_capabilities_http.php';
    checkApiCapabilities($base, $signingKey, $writer, $administrator, $readOnly);
    require_once __DIR__ . '/api_writable_folders_http.php';
    checkWritableFolders($base, $writer, $readOnly);

    // Share the disposable vault, RSA sessions and real HTTP router with item reads.
    require_once __DIR__ . '/api_item_reads_http.php';
    checkItemReads($base, $reader, $writer, $readOnly, $administrator, $servers[0]['errors']);

    [$servers[], $secondBase] = attachmentServer($root, $work, '1200K', '2M');
    require_once __DIR__ . '/api_item_summary_sync_http.php';
    checkItemSummarySync($base, $secondBase, $reader, $writer, $administrator, $readOnly, $signingKey);
    require_once __DIR__ . '/api_user_favorites_http.php';
    checkUserFavorites($base, $secondBase, $reader, $writer, $administrator, $readOnly, $signingKey);
    require_once __DIR__ . '/api_access_scope_http.php';
    checkAccessScopeState($base, $reader, $writer, $administrator, $readOnly, $signingKey, $servers[0]['errors']);
    checkScopeCatalogue($base, $secondBase, $reader, $writer, $signingKey);
    $route = '/api/index.php/v1/item/attachments?id=';
    $download = '/api/index.php/v1/item/attachment?id=';
    require_once $root . '/app/sources/api_device_credentials.php';
    require_once __DIR__ . '/api_deleted_item_otp_http.php';
    checkDeletedItemOtp($base, $signingKey);
    require_once __DIR__ . '/api_extension_tokens_http.php';
    checkExtensionTokens($base, $secondBase, $signingKey, $route . '101', $other);
    require_once __DIR__ . '/api_root_folder_right_http.php';
    checkRootFolderRight($base, $signingKey);
    require_once __DIR__ . '/api_folder_deletion_http.php';
    checkFolderDeletion($base, $signingKey);
    $source = $work . '/source';
    $name = "R&D - O'Brien - résumé ℿ &eacute;.txt";
    $bytes = "Synthetic attachment\0\xFF\n" . random_bytes(262145);
    file_put_contents($source, $bytes);
    $file = ['path' => $source, 'name' => $name];
    $oversize = $work . '/oversize';
    $empty = $work . '/empty';
    file_put_contents($oversize, str_repeat('x', 1048577));
    touch($empty);

    attachmentExpect(401, attachmentRequest($base, 'GET', $route . '101'), 'Anonymous list');
    attachmentExpect(401, attachmentRequest($base, 'GET', $route . '101', 'invalid'), 'Invalid JWT');
    [, $list] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '101', $writer), 'Empty list');
    attachmentCheck($list === '[]', 'Empty item must return an empty array');
    [, , $allow] = attachmentExpect(405, attachmentRequest($base, 'DELETE', $route . '101', $writer), 'Unsupported method');
    attachmentCheck(str_contains(strtolower($allow), 'allow: get, post'), 'Method response is missing Allow');
    attachmentExpect(400, attachmentRequest($base, 'POST', $route . '101', $writer, null, $file), 'Missing idempotency key');
    attachmentExpect(400, attachmentRequest($base, 'POST', $route . '101', $writer, 'bad key', $file), 'Invalid idempotency key');
    attachmentExpect(400, attachmentRequest($base, 'GET', $route . '0', $writer), 'Invalid item identifier');
    attachmentExpect(415, attachmentRequest($base, 'POST', $route . '101', $writer, 'media', 'file=invalid'), 'Wrong media type');
    attachmentExpect(400, attachmentRequest($base, 'POST', $route . '101', $writer, 'name', ['path' => $source]), 'Missing name header');
    attachmentExpect(422, attachmentRequest($base, 'POST', $route . '101', $writer, 'name',
        ['path' => $source, 'name' => 'folder/test.txt']), 'Name with a path component');
    attachmentExpect(415, attachmentRequest($base, 'POST', $route . '101', $writer, 'extension',
        ['path' => $source, 'name' => 'synthetic.bin']), 'Forbidden extension');
    $multipart = "--fixture\r\nContent-Disposition: form-data; name=\"file\"; filename=\"one.txt\"\r\n\r\nfirst\r\n"
        . "--fixture\r\nContent-Disposition: form-data; name=\"file\"; filename=\"two.txt\"\r\n\r\nsecond\r\n--fixture--\r\n";
    attachmentExpect(415, attachmentRequest($base, 'POST', $route . '101', $writer, 'multi',
        ['content_type' => 'multipart/form-data; boundary=fixture', 'body' => $multipart]), 'Duplicate multipart file names');
    attachmentExpect(422, attachmentRequest($base, 'POST', $route . '101', $writer, 'empty',
        ['path' => $empty, 'name' => 'empty.txt']), 'Zero-byte upload');
    $large = ['path' => $oversize, 'name' => 'large.txt'];
    attachmentExpect(413, attachmentRequest($base, 'POST', $route . '101', $writer, 'large', $large), 'TeamPass upload limit');
    file_put_contents($oversize, str_repeat('x', 1300 * 1024));
    attachmentExpect(413, attachmentRequest($base, 'POST', $route . '101', $writer, 'large', $large), 'PHP file limit');
    attachmentExpect(413, attachmentRequest($secondBase, 'POST', $route . '101', $writer, 'large', $large), 'PHP body limit');
    attachmentExpect(403, attachmentRequest($base, 'POST', $route . '101', $reader, 'reader', $file), 'No-edit role');
    attachmentExpect(403, attachmentRequest($base, 'POST', $route . '101', $readOnly, 'readonly', $file), 'Read-only account');
    attachmentExpect(403, attachmentRequest($base, 'GET', $route . '101', $administrator), 'Administrator without item access');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('files')) === 0, 'Refusals created an attachment');

    [, $created, $headers] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file), 'Upload');
    $body = json_decode($created, true, 512, JSON_THROW_ON_ERROR);
    $fileId = (int) $body['id'];
    $storedName = DB::queryFirstField('SELECT name FROM %b WHERE id = %i', prefixTable('files'), $fileId);
    attachmentCheck($storedName === 'b64-utf8_' . base64_encode($name), 'REST and Web must use the same filename format');
    $target = $download . '101&file_id=' . $fileId;
    attachmentCheck(stripos($headers, 'Location: ' . $target) !== false, 'Created response points to the wrong resource');
    [, $list] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '101', $reader), 'List with read-only role');
    attachmentCheck(json_decode($list, true) === [['id' => $fileId, 'name' => $name, 'size' => strlen($bytes)]], 'Listed metadata is incorrect');
    [, $received, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $target, $reader), 'Read by another authorized user');
    attachmentCheck(hash('sha256', $bytes) === hash('sha256', $received), 'Downloaded SHA-256 differs from the original');
    attachmentCheck(stripos($headers, 'Content-Length: ' . strlen($bytes)) !== false
        && stripos($headers, 'Content-Type: application/octet-stream') !== false
        && stripos($headers, "filename*=utf-8''") !== false && stripos($headers, 'Cache-Control: no-store') !== false, 'Binary headers are incorrect');
    $stored = DB::queryFirstField('SELECT file FROM %b WHERE id = %i', prefixTable('files'), $fileId);
    $storedPath = $uploadDir . '/' . TP_FILE_PREFIX . base64_decode($stored, true);
    attachmentCheck(is_file($storedPath) && file_get_contents($storedPath) !== $bytes, 'Attachment was not written as ciphertext');
    attachmentExpect(404, attachmentRequest($base, 'GET', $download . '104&file_id=' . $fileId, $writer), 'Wrong parent');
    DB::update(prefixTable('files'), ['confirmed' => 0], 'id = %i', $fileId);
    attachmentExpect(404, attachmentRequest($base, 'GET', $target, $reader), 'Unconfirmed file');
    DB::update(prefixTable('files'), ['confirmed' => 1], 'id = %i', $fileId);
    DB::update(prefixTable('api'), ['allowed_to_read' => 0], 'user_id = %i', 42);
    attachmentExpect(403, attachmentRequest($base, 'GET', $target, $reader), 'API permission revoked with the same JWT');
    DB::update(prefixTable('api'), ['allowed_to_read' => 1], 'user_id = %i', 42);
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 42, 'group_id' => 10]);
    attachmentExpect(404, attachmentRequest($base, 'GET', $target, $reader), 'Explicit folder denial while sharekey exists');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = %i', 42);
    $readerKey = DB::queryFirstField('SELECT share_key FROM %b WHERE object_id = %i AND user_id = %i',
        prefixTable('sharekeys_files'), $fileId, 42);
    DB::update(prefixTable('sharekeys_files'), ['share_key' => ''], 'object_id = %i AND user_id = %i', $fileId, 42);
    attachmentExpect(403, attachmentRequest($base, 'GET', $target, $reader), 'Authorized account missing an attachment key');
    DB::update(prefixTable('sharekeys_files'), ['share_key' => $readerKey], 'object_id = %i AND user_id = %i', $fileId, 42);

    $reauthorized = attachmentToken(41, $signingKey, '10,20,21');
    [, $replayed, $replayHeaders] = attachmentExpect(201, attachmentRequest($secondBase, 'POST', $route . '101', $reauthorized, 'round-trip', $file), 'Lost response replay');
    attachmentCheck($created === $replayed && stripos($replayHeaders, 'Idempotency-Replayed: true') !== false, 'Replay returned a different result');
    DB::update(prefixTable('misc'), ['valeur' => '0.1mb'], 'type = %s AND intitule = %s', 'admin', 'upload_maxfilesize');
    [, $replayedWithNewLimit] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file),
        'Completed replay after size policy tightened');
    attachmentCheck($created === $replayedWithNewLimit, 'Size policy changed a committed replay');
    $differentBytes = $work . '/different-bytes';
    file_put_contents($differentBytes, substr_replace($bytes, 'X', 0, 1));
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip',
        ['path' => $differentBytes, 'name' => $name]), 'An oversized replay must still verify the bytes');
    attachmentExpect(413, attachmentRequest($base, 'POST', $route . '101', $writer, 'new-after-size-change', $file),
        'New upload after size policy tightened');

    // At the application boundary the real model must reject a fresh upload
    // before consuming bytes, even if the HTTP server has buffered the body.
    require_once $root . '/app/api/Model/ApiIdempotencyModel.php';
    require_once $root . '/app/api/Model/ItemAttachmentModel.php';
    $oversizedInput = fopen('php://memory', 'w+b');
    attachmentCheck(is_resource($oversizedInput), 'Cannot open the synthetic input stream');
    try {
        attachmentCheck(fwrite($oversizedInput, $bytes) === strlen($bytes) && rewind($oversizedInput), 'Cannot prepare synthetic input');
        $uploadSettings = (new TeampassClasses\ConfigManager\ConfigManager())->getAllSettings();
        $uploadSettings['upload_maxfilesize'] = '0.1M';
        (new ItemAttachmentModel())->upload(
            101,
            ['stream' => $oversizedInput, 'name' => $name, 'length' => strlen($bytes)],
            'unread-lowered-limit',
            ['id' => 41, 'username' => 'attachment-test-41'],
            $uploadSettings,
            'initial'
        );
        throw new RuntimeException('A new upload was accepted above the configured limit');
    } catch (ItemAttachmentApiRefusal $e) {
        attachmentCheck($e->getCode() === 413 && ftell($oversizedInput) === 0,
            'Wrong refusal or the oversized upload body was consumed');
    } finally {
        fclose($oversizedInput);
    }

    DB::update(prefixTable('misc'), ['valeur' => '1mb'], 'type = %s AND intitule = %s', 'admin', 'upload_maxfilesize');
    DB::update(prefixTable('misc'), ['valeur' => 'pdf'], 'type = %s AND intitule = %s', 'admin', 'upload_docext');
    [, $replayedWithNewExtensions] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file),
        'Completed replay after extension policy tightened');
    attachmentCheck($created === $replayedWithNewExtensions, 'Extension policy changed a committed replay');
    attachmentExpect(415, attachmentRequest($base, 'POST', $route . '101', $writer, 'new-after-extension-change', $file),
        'New upload after extension policy tightened');
    DB::update(prefixTable('misc'), ['valeur' => 'txt'], 'type = %s AND intitule = %s', 'admin', 'upload_docext');
    file_put_contents($source, str_repeat('y', strlen($bytes)));
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file), 'Different bytes under the same key');
    file_put_contents($source, $bytes);
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '104', $writer, 'round-trip', $file), 'Different item under the same key');
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip',
        ['path' => $source, 'name' => 'different-name.txt']), 'Different name under the same key');
    foreach (['files', 'log_items', 'items_revisions', 'websocket_events', 'api_idempotency'] as $table) {
        attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable($table)) === 1, 'Replay repeated side effects in ' . $table);
    }

    [, $restrictedBody] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '102', $writer, 'restricted', $file), 'Restricted item owner upload');
    $restrictedFile = json_decode($restrictedBody, true)['id'];
    $event = DB::queryFirstRow('SELECT event_type, payload FROM %b ORDER BY increment_id DESC LIMIT 1', prefixTable('websocket_events'));
    $eventPayload = json_decode($event['payload'], true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck($event['event_type'] === 'folder_items_changed' && $eventPayload['folder_id'] === 10
        && array_keys($eventPayload) === ['folder_id', 'server_timestamp'], 'Folder event revealed restricted item or author metadata');
    attachmentExpect(200, attachmentRequest($base, 'GET', $download . '102&file_id=' . $restrictedFile, $reader), 'Access via an AD role restriction');
    attachmentExpect(404, attachmentRequest($base, 'GET', $download . '102&file_id=' . $restrictedFile, $other), 'Missing item restriction despite a sharekey');
    attachmentExpect(404, attachmentRequest($base, 'POST', $route . '102', $other, 'restricted-denied', $file), 'Restricted upload');

    [, $personalBody] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '103', $writer, 'personal', $file), 'Personal child upload');
    $personalId = json_decode($personalBody, true)['id'];
    $owners = DB::queryFirstColumn('SELECT user_id FROM %b WHERE object_id = %i ORDER BY user_id', prefixTable('sharekeys_files'), $personalId);
    attachmentCheck(array_map('intval', $owners) === [41, (int) TP_USER_ID], 'Personal attachment sharekey escaped the owning tree');
    [, $personalBytes] = attachmentExpect(200, attachmentRequest($base, 'GET', $download . '103&file_id=' . $personalId, $writer), 'Personal download');
    attachmentCheck($personalBytes === $bytes, 'Personal download changed the file');
    DB::insert(prefixTable('users_groups'), ['user_id' => 42, 'group_id' => 21]);
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '103', $reader), 'Foreign personal child despite direct grant');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 41, 'group_id' => 21]);
    attachmentExpect(404, attachmentRequest($base, 'POST', $route . '103', $writer, 'personal', $file), 'Replay after personal permission revoked');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = %i', 41);
    DB::insert(prefixTable('nested_tree'), ['id' => 22, 'parent_id' => 0, 'title' => '42',
        'nleft' => 3, 'nright' => 6, 'personal_folder' => 1]);
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '103', $writer), 'Ambiguous personal ownership');
    DB::delete(prefixTable('nested_tree'), 'id = %i', 22);

    // A second tab with an older heartbeat must not shorten the remaining delay.
    $deadline = time() + 73;
    foreach ([$deadline, $deadline - 40] as $expiry) {
        DB::insert(prefixTable('items_edition'), ['item_id' => 104, 'user_id' => 41,
            'timestamp' => $expiry - getEditionLockHeartbeatTimeout()]);
    }
    $beforeUpload = time();
    [, , $lockHeaders] = attachmentExpect(423, attachmentRequest($base, 'POST', $route . '104', $writer, 'active-editor', $file), 'Live edit lock');
    attachmentCheck(preg_match('/^Retry-After: (\d+)\r?$/mi', $lockHeaders, $delay) === 1
        && (int) $delay[1] >= $deadline - time() && (int) $delay[1] <= $deadline - $beforeUpload,
        'A same-account browser edit must report the longest remaining heartbeat');
    DB::delete(prefixTable('items_edition'), 'item_id = %i', 104);
    [$first, $second] = [
        attachmentRequest($base, 'POST', $route . '104', $writer, 'same-time', $file),
        attachmentRequest($secondBase, 'POST', $route . '104', $writer, 'same-time', $file),
    ];
    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $first);
    curl_multi_add_handle($multi, $second);
    do {
        curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 0.1);
        }
    } while ($running > 0);
    $states = [];
    foreach ([$first, $second] as $request) {
        $states[] = attachmentResult($request, curl_multi_getcontent($request))[0];
        curl_multi_remove_handle($multi, $request);
    }
    curl_multi_close($multi);
    sort($states);
    attachmentCheck(in_array($states, [[201, 201], [201, 409]], true), 'Unexpected concurrent upload outcomes');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 104', prefixTable('files')) === 1,
        'Concurrent HTTP requests created duplicates');

    // Fail after the blob was renamed. The rolled-back upload must be retryable with the same key.
    $trigger = prefixTable('attachment_fault');
    DB::query("CREATE TRIGGER %b BEFORE INSERT ON %b FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'",
        $trigger, prefixTable('log_items'));
    try {
        attachmentExpect(500, attachmentRequest($base, 'POST', $route . '105', $writer, 'rolled-back', $file), 'Failure after blob publication');
    } finally {
        DB::query('DROP TRIGGER %b', $trigger);
    }
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 105', prefixTable('files')) === 0,
        'Rolled-back upload left a row');
    attachmentCheck(count(glob($uploadDir . '/' . TP_FILE_PREFIX . '*')) === 4, 'Rolled-back upload left a blob');
    attachmentExpect(201, attachmentRequest($base, 'POST', $route . '105', $writer, 'rolled-back', $file), 'Retry after rollback');

    // Terminate a separate PHP worker after it has moved the blob and before it can commit.
    $pending = itemAttachmentPendingDirectory(realpath($uploadDir));
    [$interruptedServer, $interruptedBase] = attachmentServer($root, $work);
    $servers[] = $interruptedServer;
    $interrupted = attachmentRequest($interruptedBase, 'POST', $route . '106', $writer, 'interrupted', $file);
    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $interrupted);
    DB::query('CREATE TRIGGER %b BEFORE INSERT ON %b FOR EACH ROW DO SLEEP(6)', $trigger, prefixTable('log_items'));
    try {
        $markers = [];
        $deadline = microtime(true) + 4;
        do {
            curl_multi_exec($multi, $running);
            $markers = glob($pending . '/*.pending');
            if ($running > 0 && $markers === []) {
                curl_multi_select($multi, 0.02);
            }
        } while ($running > 0 && $markers === [] && microtime(true) < $deadline);
        attachmentCheck(count($markers) === 1 && $running > 0, 'Did not reach the pre-commit publication window');
        $orphanMarker = $markers[0];
        $orphan = basename($orphanMarker, '.pending');
        $orphanBlob = $uploadDir . '/' . TP_FILE_PREFIX . $orphan;
        $deadline = microtime(true) + 1;
        while (!is_file($orphanBlob) && microtime(true) < $deadline) {
            clearstatcache(true, $orphanBlob);
            usleep(1000);
        }
        attachmentCheck(is_file($orphanBlob), 'Interrupted upload did not publish its blob');
        $plaintextStages = glob($pending . '/*.upload');
        attachmentCheck(is_array($plaintextStages) && count($plaintextStages) === 1,
            'The request did not use a private plaintext stage');
        $orphanStage = $plaintextStages[0];
        attachmentCheck(proc_terminate($interruptedServer['process'], 9), 'Cannot terminate the interrupted worker');
    } finally {
        curl_multi_remove_handle($multi, $interrupted);
        curl_multi_close($multi);
        DB::query('DROP TRIGGER %b', $trigger);
    }
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 106', prefixTable('files')) === 0,
        'Interrupted worker committed the attachment');
    [, , $retryHeaders] = attachmentExpect(409, attachmentRequest($base, 'POST', $route . '106', $writer, 'interrupted', $file), 'Retry during abandoned lease');
    attachmentCheck(stripos($retryHeaders, 'Retry-After:') !== false, 'Abandoned lease lacks Retry-After');
    DB::update(prefixTable('api_idempotency'), ['locked_until' => time() - 1], 'status = %s', 'processing');
    attachmentExpect(201, attachmentRequest($secondBase, 'POST', $route . '106', $writer, 'interrupted', $file), 'Takeover after interrupted upload');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 106', prefixTable('files')) === 1,
        'Lease takeover created duplicates');

    // Reconcile actual interrupted storage and a marker left after successful commit.
    $committedMarker = $pending . '/' . base64_decode($stored, true) . '.pending';
    $partial = $pending . '/' . bin2hex(random_bytes(8)) . '.part';
    foreach ([$committedMarker, $orphanMarker, $orphanBlob, $orphanStage, $partial] as $path) {
        touch($path, time() - 86401);
    }
    itemAttachmentPurgePending(['path_to_upload_folder' => $uploadDir], time() - 86400);
    attachmentCheck(is_file($storedPath) && !file_exists($orphanBlob)
        && !file_exists($committedMarker) && !file_exists($orphanMarker) && !file_exists($orphanStage)
        && !file_exists($partial) && glob($pending . '/*.upload') === [], 'Publication reconciliation failed');

    DB::update(prefixTable('items'), ['deleted_at' => time(), 'inactif' => 1], 'id = %i', 101);
    attachmentExpect(404, attachmentRequest($base, 'GET', $target, $writer), 'Attachment of a deleted item');
    attachmentExpect(404, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file), 'Replay for a deleted item');

    attachmentExpect(201, attachmentRequest($base, 'POST', $route . '107', $readOnly, 'personal-readonly-account', $file),
        'Read-only account retains edit access to its own personal folder');
    DB::insert(prefixTable('users_groups_forbidden'), ['user_id' => 45, 'group_id' => 30]);
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '107', $readOnly), 'Explicit denial also covers personal folders');
    DB::delete(prefixTable('users_groups_forbidden'), 'user_id = %i', 45);
    DB::update(prefixTable('users'), ['personal_folder' => 0], 'id = %i', 45);
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '107', $readOnly), 'Personal folder disabled with the same JWT');
    DB::update(prefixTable('users'), ['personal_folder' => 1], 'id = %i', 45);
    DB::update(prefixTable('api'), ['allowed_to_update' => 0], 'user_id = %i', 45);
    attachmentExpect(403, attachmentRequest($base, 'POST', $route . '107', $readOnly, 'personal-update-revoked', $file),
        'API update permission revoked even on a personal item');
    // Keep the shared-item read-only check independent of the revoked API grant.
    DB::update(prefixTable('api'), ['allowed_to_update' => 1], 'user_id = %i', 45);

    $visibleBeforeRevocation = attachmentRace($work, 'list', 110, 42, static function () use ($base, $route, $writer, $file): void {
        DB::update(prefixTable('items'), ['restricted_to' => '41'], 'id = %i', 110);
        attachmentExpect(201, attachmentRequest($base, 'POST', $route . '110', $writer, 'after-revocation', $file),
            'Upload after the concurrent restriction change');
    });
    attachmentCheck($visibleBeforeRevocation === [], 'Earlier authorization disclosed a later attachment');
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '110', $reader), 'Fresh request after concurrent revocation');

    $ownerPublic = DB::queryFirstField('SELECT public_key FROM %b WHERE id = %i', prefixTable('users'), 41);
    DB::insert(prefixTable('sharekeys_items'), ['object_id' => 109, 'user_id' => 41,
        'share_key' => encryptUserObjectKey(base64_encode(random_bytes(16)), $ownerPublic)]);
    $concurrentUploadId = null;
    $move = attachmentRace($work, 'move', 109, 41, static function () use ($base, $route, $writer, $file, &$concurrentUploadId): void {
        [, $response] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '109', $writer, 'during-move', $file),
            'Upload during personal-to-shared move preparation');
        $concurrentUploadId = json_decode($response, true)['id'];
    });
    attachmentCheck($move['state'] === 'conflict' && str_contains($move['detail'], 'modified by another request'),
        'Personal-to-shared move accepted a stale attachment key list');
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '109', $reader), 'Conflicting move keeps the item personal');
    $retriedMove = attachmentRace($work, 'move', 109, 41, static function (): void {});
    attachmentCheck($retriedMove === ['state' => 'moved', 'files_count' => 1], 'Retried move did not redistribute attachment keys');
    [, $afterMoveBytes] = attachmentExpect(200,
        attachmentRequest($base, 'GET', $download . '109&file_id=' . $concurrentUploadId, $reader), 'Download after retried move');
    attachmentCheck(hash('sha256', $bytes) === hash('sha256', $afterMoveBytes), 'Move changed attachment bytes');

    foreach ([null, '', '0'] as $unfinished) {
        DB::insert(prefixTable('background_tasks'), ['item_id' => 111, 'finished_at' => $unfinished]);
        [, , $busyHeaders] = attachmentExpect(409, attachmentRequest($base, 'POST', $route . '111', $writer, 'pending-item', $file),
            'An unfinished item task must block a new attachment');
        attachmentCheck(stripos($busyHeaders, 'Retry-After: 2') !== false, 'An unfinished task must report the retry interval');
        DB::update(prefixTable('background_tasks'), ['finished_at' => (string) time()], 'item_id = %i', 111);
    }
    $exactName = ' leading and trailing.txt ';
    $exactFile = ['path' => $source, 'name' => $exactName];
    [, , $initialHeaders] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '111', $writer), 'Initial vault generation');
    attachmentCheck(stripos($initialHeaders, 'X-TeamPass-Recovery-Generation: initial') !== false, 'Initial generation is missing');
    [, $exactUpload] = attachmentExpect(201,
        attachmentRequest($base, 'POST', $route . '111', $writer, 'pending-item', $exactFile, 'initial'),
        'Completed item tasks no longer block upload');
    $exactId = json_decode($exactUpload, true)['id'];
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '111', $writer, 'pending-item',
        ['path' => $source, 'name' => trim($exactName)]), 'Changing only filename spaces changes the upload intent');
    [, $exactList] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '111', $writer), 'Normalized filename listing');
    attachmentCheck(json_decode($exactList, true)[0]['name'] === trim($exactName), 'The listing did not normalize filename spaces');
    attachmentCheck(DB::queryFirstField('SELECT name FROM %b WHERE id = %i', prefixTable('files'), $exactId)
        === 'b64-utf8_' . base64_encode(trim($exactName)), 'The upload did not use the Web filename format');
    [, $exactBytes, $exactHeaders] = attachmentExpect(200,
        attachmentRequest($base, 'GET', $download . '111&file_id=' . $exactId, $writer), 'Download exact filename');
    attachmentCheck($exactBytes === $bytes && str_contains($exactHeaders, rawurlencode(trim($exactName))),
        'The download changed the normalized name or bytes');

    foreach (['invalid', '0', null] as $limitValue) {
        DB::delete(prefixTable('misc'), 'type = %s AND intitule = %s', 'admin', 'upload_maxfilesize');
        if ($limitValue !== null) {
            DB::insert(prefixTable('misc'), ['type' => 'admin', 'intitule' => 'upload_maxfilesize', 'valeur' => $limitValue]);
        }
        $retryKey = 'php-limit-' . ($limitValue ?? 'missing');
        attachmentExpect(201, attachmentRequest($base, 'POST', $route . '112', $writer, $retryKey, $file),
            'PHP fallback permits a new upload when the TeamPass setting is unusable');
        attachmentExpect(413, attachmentRequest($base, 'POST', $route . '112', $writer, $retryKey . '-large', $large),
            'PHP fallback still rejects oversized uploads');
    }

    // Both derivations accept the padding of this TeamPass 3.1 file. Its stored size decides.
    $legacyFixtures = json_decode(
        (string) file_get_contents($root . '/tests/Fixtures/phpseclib1_data.json'),
        true,
        flags: JSON_THROW_ON_ERROR
    );
    $legacyFixture = $legacyFixtures['attachment only its size tells'];
    $legacyText = base64_decode($legacyFixture['plaintext'], true);
    $legacyToken = 'legacy-3-1-fixture';
    $legacyBlob = base64_decode($legacyFixture['ciphertext'], true);
    file_put_contents($uploadDir . '/' . TP_FILE_PREFIX . $legacyToken, $legacyBlob);
    DB::insert(prefixTable('files'), [
        'id_item' => 112, 'name' => base64_encode('legacy') . '.txt', 'extension' => 'txt', 'size' => strlen($legacyText),
        'file' => base64_encode($legacyToken), 'status' => TP_ENCRYPTION_NAME, 'confirmed' => 1,
    ]);
    $legacyId = (int) DB::insertId();
    storeUsersShareKey('sharekeys_files', 0, $legacyId, $legacyFixture['key'], false, false, [], -1, 41);
    [, $legacyDownload] = attachmentExpect(200,
        attachmentRequest($base, 'GET', $download . '112&file_id=' . $legacyId, $writer), 'TeamPass 3.1 attachment download');
    attachmentCheck($legacyDownload === $legacyText, 'Legacy attachment did not use the size to select the old key derivation');

    foreach ([113 => 'private-move', 114 => 'private-bulk-move'] as $movingItem => $mode) {
        $justUploadedId = null;
        $move = attachmentRace($work, $mode, $movingItem, 41, static function () use (
            $base, $route, $writer, $file, $movingItem, $mode, &$justUploadedId
        ): void {
            [, $response] = attachmentExpect(201,
                attachmentRequest($base, 'POST', $route . $movingItem, $writer, $mode, $file),
                'Upload just before the Web move acquires the item lock');
            $justUploadedId = (int) json_decode($response, true)['id'];
        });
        attachmentCheck($move === ['state' => 'moved'], 'Shared-to-personal Web move failed');
        $recipients = array_map('intval', DB::queryFirstColumn(
            'SELECT user_id FROM %b WHERE object_id = %i ORDER BY user_id', prefixTable('sharekeys_files'), $justUploadedId
        ));
        $expectedRecipients = $mode === 'private-bulk-move' ? [41] : [(int) TP_USER_ID, 41];
        sort($expectedRecipients);
        attachmentCheck($recipients === $expectedRecipients, 'The Web move changed the existing rules for attachment keys');
        [, $privateBytes] = attachmentExpect(200,
            attachmentRequest($base, 'GET', $download . $movingItem . '&file_id=' . $justUploadedId, $writer),
            'Read the just-uploaded file after the personal move');
        attachmentCheck($privateBytes === $bytes, 'Moving an item to personal storage changed its attachment bytes');
    }

    require_once __DIR__ . '/api_item_attachment_delete_http.php';
    $limited = attachmentToken(41, $signingKey, '21');
    $removedTarget = checkAttachmentDeletion($base, $secondBase, $writer, $reauthorized, $reader, $readOnly, $limited,
        $administrator, $file, $uploadDir, $work);

    $restoredGeneration = bin2hex(random_bytes(16));
    $filesBeforeRestore = DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 112', prefixTable('files'));
    $interruptedByRestore = attachmentRace($work, 'restore-upload', 112, 41, static function () use ($restoredGeneration, $work): void {
        $delete = attachmentRace($work, 'restore-delete', 125, 41, static function () use ($restoredGeneration): void {
            DB::startTransaction();
            DB::query('DELETE FROM %b', prefixTable('api_idempotency'));
            DB::insert(prefixTable('misc'), [
                'type' => 'admin', 'intitule' => 'recovery_generation', 'valeur' => $restoredGeneration,
            ]);
            DB::commit();
        });
        attachmentCheck($delete === ['status' => 409, 'generation' => $restoredGeneration],
            'An in-flight delete did not detect recovery');
    });
    [, , $staleHeaders] = attachmentExpect(409, attachmentRequest($base, 'DELETE', $removedTarget, $writer,
        'remove-one', null, 'initial'), 'Pre-recovery retry after journal invalidation');
    attachmentCheck(stripos($staleHeaders, 'X-TeamPass-Recovery-Generation: ' . $restoredGeneration) !== false
        && (int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 125 AND confirmed = 1', prefixTable('files')) === 1,
        'Recovery conflict lost the current generation or a confirmed file');
    attachmentCheck($interruptedByRestore === ['status' => 409, 'generation' => $restoredGeneration],
        'The upload started before recovery did not recognize the new generation');
    attachmentCheck(DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id_item = 112', prefixTable('files')) === $filesBeforeRestore,
        'A request from the old generation wrote an attachment after recovery');
    [, , $conflictHeaders] = attachmentExpect(409,
        attachmentRequest($base, 'POST', $route . '111', $writer, 'pending-item', $exactFile, 'initial'),
        'Refuse retry with pre-restore generation after replay journal invalidation');
    attachmentCheck(stripos($conflictHeaders, 'X-TeamPass-Recovery-Generation: ' . $restoredGeneration) !== false,
        'Generation conflict must expose the current generation');
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '111', $writer, 'pending-item', $exactFile),
        'An upload without a generation cannot create a duplicate after recovery');
    [, $afterRestore] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '111', $writer), 'List during recovery reconciliation');
    attachmentCheck(count(json_decode($afterRestore, true)) === 1 && json_decode($afterRestore, true)[0]['id'] === $exactId,
        'The restore retry created a duplicate attachment');
    attachmentExpect(201, attachmentRequest($base, 'POST', $route . '111', $writer, 'post-restore', $file, $restoredGeneration),
        'A reconciled client can resume writing in the current vault generation');

    // Reconcile from a fresh list and use a current session without embedded folder IDs.
    $current = attachmentToken(41, $signingKey, '');
    [, $listed, $headers] = attachmentExpect(200, attachmentRequest($base, 'GET', $route . '125', $current),
        'List surviving attachments after recovery');
    $survivors = json_decode($listed, true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck(count($survivors) === 1 && preg_match('/^X-TeamPass-Recovery-Generation: ([a-f0-9]{32})\r?$/mi', $headers, $match)
        && $match[1] === $restoredGeneration, 'Missing current generation after recovery');
    $chosen = $survivors[0]['id'];
    $selected = $download . '125&file_id=' . $chosen;
    $revisionCount = static fn (): int => (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM %b WHERE item_id = 125', prefixTable('items_revisions')
    );
    $beforeRemoval = $revisionCount();
    foreach ([$base, $secondBase] as $attempt => $server) {
        [, $body, $headers] = attachmentExpect(200, attachmentRequest($server, 'DELETE', $selected, $current,
            'reconciled-remove', null, $match[1]), 'Reconciled removal after recovery');
        attachmentCheck(json_decode($body, true) === ['item_id' => 125, 'id' => $chosen, 'deleted' => true]
            && stripos($headers, 'X-TeamPass-Recovery-Generation: ' . $restoredGeneration) !== false
            && (stripos($headers, 'Idempotency-Replayed: true') !== false) === ($attempt === 1)
            && $revisionCount() === $beforeRemoval + 1, 'Removal after recovery was not replayed exactly once');
    }
    attachmentExpect(404, attachmentRequest($base, 'GET', $selected, $current), 'Removed download after recovery');

    require_once __DIR__ . '/api_item_leases_http.php';
    checkItemLeases($base, $secondBase, $writer, $reader, $readOnly, $administrator, $signingKey, $file, $restoredGeneration);

    // A regular API edit must refresh other sessions without sending the edited item.
    DB::insert(prefixTable('items'), ['id' => 115, 'id_tree' => 10, 'label' => 'Before edit']);
    DB::insert(prefixTable('cache'), ['id' => 115]);
    $lastEvent = (int) DB::queryFirstField('SELECT MAX(increment_id) FROM %b', prefixTable('websocket_events'));
    $edit = ['content_type' => 'application/json', 'body' => json_encode(['id' => 115, 'label' => 'After edit', 'revision' => 0])];
    // A newer expired lease must not mask a live editor. A matching revision is insufficient.
    DB::insert(prefixTable('items_edition'), ['item_id' => 115, 'user_id' => 42, 'timestamp' => time()]);
    DB::insert(prefixTable('items_edition'), ['item_id' => 115, 'user_id' => 41, 'timestamp' => time() - 600]);
    $updateRoute = '/api/index.php/v1/item/update';
    $deleteRoute = '/api/index.php/v1/item/delete?id=115';
    DB::update(prefixTable('api'), ['allowed_to_delete' => 1], 'user_id = %i', 41);
    attachmentExpect(403, attachmentRequest($base, 'PUT', $updateRoute, $reader, null, $edit), 'Denied before lock check');
    attachmentExpect(200, attachmentRequest($base, 'GET', $route . '115', $writer), 'Read during edit');
    [, $problem] = attachmentExpect(423, attachmentRequest($base, 'PUT', $updateRoute, $writer, null, $edit), 'Web edit');
    $problem = json_decode($problem, true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck(($problem['code'] ?? '') === 'item_locked' && $problem['status'] === 423
        && array_diff(array_keys($problem), ['type', 'title', 'status', 'detail', 'error', 'code']) === [],
        'Unexpected lock error metadata');
    attachmentExpect(423, attachmentRequest($base, 'DELETE', $deleteRoute, $writer, 'locked-delete'), 'Reserved delete');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b WHERE id = 115 AND revision = 0 AND inactif = 0 AND label = %s',
        prefixTable('items'), 'Before edit') === 1
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE id_item = 115', prefixTable('log_items'))
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE item_id = 115', prefixTable('items_revisions'))
        && !DB::queryFirstField('SELECT 1 FROM %b WHERE increment_id > %i', prefixTable('websocket_events'), $lastEvent),
        'A denied write changed the item, journal, audit or event queue');
    DB::update(prefixTable('items_edition'), ['timestamp' => time() - 600], 'item_id = %i', 115);
    attachmentExpect(200, attachmentRequest($base, 'PUT', '/api/index.php/v1/item/update', $writer, null, $edit),
        'Update via the item API');
    $events = DB::query('SELECT event_type, target_type, target_id, payload FROM %b WHERE increment_id > %i',
        prefixTable('websocket_events'), $lastEvent);
    attachmentCheck(count($events) === 1 && $events[0]['event_type'] === 'folder_items_changed'
        && $events[0]['target_type'] === 'folder' && (int) $events[0]['target_id'] === 10,
        'An API edit must queue one invalidation for its folder');
    $payload = json_decode($events[0]['payload'], true, 512, JSON_THROW_ON_ERROR);
    attachmentCheck($payload['folder_id'] === 10 && array_keys($payload) === ['folder_id', 'server_timestamp'],
        'API edit invalidation exposed item or author metadata');

    require_once __DIR__ . '/api_item_addresses_http.php';
    checkItemAddresses($base, $writer);
    require_once __DIR__ . '/api_read_only_account_http.php';
    checkReadOnlyAccount($base, $signingKey, $readOnly, $writer);
    checkLeaseRevocation($base, $signingKey);
} catch (Throwable $e) {
    foreach ($servers as $server) {
        fwrite(STDERR, (string) file_get_contents($server['errors']));
    }
    throw $e;
} finally {
    unset($first, $second, $request, $interrupted, $multi);
    foreach ($servers as $server) {
        if (proc_get_status($server['process'])['running']) {
            proc_terminate($server['process'], 9);
        }
        proc_close($server['process']);
    }
    try {
        foreach (array_reverse($tables) as $table) {
            DB::query('DROP TABLE IF EXISTS %b', prefixTable($table));
        }
    } finally {
        if ($configWritten) {
            unlink($configFile);
        }
        if (is_file($secretFile)) {
            unlink($secretFile);
        }
        if ($createdSecretsDir) {
            rmdir(TEAMPASS_SECRETS);
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work,
            FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        unset($entries, $entry);
        rmdir($work);
    }
}
echo "Item attachment HTTP, SHA-256, authorization, limits, replay, concurrency and rollback checks passed.\n";
