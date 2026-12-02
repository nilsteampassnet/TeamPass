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
if ($root === false || is_file($root . '/app/config/settings.php')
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

/** Start an independent production router on a transient loopback port. */
function attachmentServer(string $root, string $work): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    attachmentCheck(is_resource($socket), 'Cannot allocate a loopback port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $errors = $work . '/server-' . bin2hex(random_bytes(6)) . '.log';
    $environment = getenv();
    unset($environment['PHP_CLI_SERVER_WORKERS'], $environment['TEAMPASS_DEBUG']);
    $process = proc_open([
        PHP_BINARY, '-d', 'upload_max_filesize=1200K', '-d', 'post_max_size=2M',
        '-d', 'display_errors=0', '-d', 'apc.enable_cli=0', '-S', $address, '-t', 'public',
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
function attachmentRequest(string $base, string $method, string $target, ?string $jwt = null, ?string $key = null, mixed $parts = null): CurlHandle
{
    $headers = ['Expect:'];
    if ($jwt !== null) {
        $headers[] = 'Authorization: Bearer ' . $jwt;
    }
    if ($key !== null) {
        $headers[] = 'Idempotency-Key: ' . $key;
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
        'misc' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(32), intitule VARCHAR(128), valeur TEXT, updated_at INT',
        'users' => 'id INT PRIMARY KEY, login VARCHAR(100), admin INT DEFAULT 0, disabled INT DEFAULT 0, gestionnaire INT DEFAULT 0,
            deleted_at INT NULL, personal_folder INT DEFAULT 1, read_only INT DEFAULT 0, public_key TEXT,
            last_connexion INT DEFAULT 0, inactivity_warned_at INT NULL',
        'api' => 'user_id INT PRIMARY KEY, enabled INT DEFAULT 1, allowed_to_create INT DEFAULT 1,
            allowed_to_read INT DEFAULT 1, allowed_to_update INT DEFAULT 1, allowed_to_delete INT DEFAULT 0',
        'api_sessions' => 'id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, jti VARCHAR(32), revoked_at INT NULL,
            last_used_at INT, expires_at INT, key_tempo VARCHAR(64), session_aes_key TEXT, encrypted_private_key TEXT',
        'cache_tree' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, data TEXT, visible_folders TEXT,
            folders TEXT, timestamp INT, invalidated_at INT',
        'nested_tree' => 'id INT PRIMARY KEY, parent_id INT, title VARCHAR(100), nleft INT, nright INT, personal_folder INT DEFAULT 0',
        'users_roles' => 'user_id INT, role_id INT, source VARCHAR(8) DEFAULT "manual"',
        'users_groups' => 'user_id INT, group_id INT',
        'users_groups_forbidden' => 'user_id INT, group_id INT',
        'roles_title' => 'id INT PRIMARY KEY',
        'roles_values' => 'role_id INT, folder_id INT, type VARCHAR(4)',
        'restriction_to_roles' => 'item_id INT, role_id INT',
        'items' => 'id INT PRIMARY KEY, id_tree INT, label VARCHAR(100), perso INT DEFAULT 0, restricted_to VARCHAR(255) DEFAULT "",
            inactif INT DEFAULT 0, deleted_at INT NULL, revision INT DEFAULT 0, revision_changed_at INT DEFAULT 0',
        'files' => 'id INT AUTO_INCREMENT PRIMARY KEY, id_item INT, name TEXT, size INT, extension VARCHAR(10), type VARCHAR(255),
            file VARCHAR(50), status VARCHAR(50), confirmed INT, KEY (id_item, confirmed)',
        'sharekeys_files' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, object_id INT, user_id INT, share_key TEXT,
            encryption_version INT DEFAULT 3, UNIQUE KEY (object_id, user_id)',
        'items_edition' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, item_id INT, timestamp INT, user_id INT',
        'background_tasks' => 'increment_id INT AUTO_INCREMENT PRIMARY KEY, item_id INT, finished_at VARCHAR(30)',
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

/** Seed a real RSA-backed API session and sign a synthetic bearer token. */
function attachmentToken(int $id, string $signingKey, string $folders): string
{
    static $pairs = [];
    $pair = $pairs[$id] ??= CryptoManager::generateRSAKeyPair(1024);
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

    $signingKey = bin2hex(random_bytes(32));
    foreach ([
        'api' => '1', 'api_jwt_secret' => $signingKey, 'enable_pf_feature' => '1', 'upload_maxfilesize' => '1mb',
        'upload_docext' => 'txt', 'path_to_upload_folder' => $uploadDir, 'websocket_enabled' => '1',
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
    foreach ([[101, 10, ''], [102, 10, '41'], [103, 21, ''], [104, 10, ''], [105, 10, ''], [106, 10, ''], [107, 30, '']] as [$id, $folder, $restricted]) {
        DB::insert(prefixTable('items'), ['id' => $id, 'id_tree' => $folder, 'label' => 'Synthetic item ' . $id, 'restricted_to' => $restricted]);
    }
    DB::insert(prefixTable('restriction_to_roles'), ['item_id' => 102, 'role_id' => 2]);
    $writer = attachmentToken(41, $signingKey, '10,20,21');
    $reader = attachmentToken(42, $signingKey, '10');
    $other = attachmentToken(43, $signingKey, '10');
    $administrator = attachmentToken(44, $signingKey, '10');
    $readOnly = attachmentToken(45, $signingKey, '10,30');

    [$servers[], $base] = attachmentServer($root, $work);
    [$servers[], $secondBase] = attachmentServer($root, $work);
    $route = '/api/index.php/v1/item/attachments?id=';
    $download = '/api/index.php/v1/item/attachment?id=';
    $source = $work . '/source';
    $name = "R&D - O'Brien - résumé ℿ.txt";
    $bytes = "Synthetic attachment\0\xFF\n" . random_bytes(262145);
    file_put_contents($source, $bytes);
    $file = ['file' => new CURLFile($source, 'application/octet-stream', $name)];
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
    attachmentExpect(415, attachmentRequest($base, 'POST', $route . '101', $writer, 'extension',
        ['file' => new CURLFile($source, 'application/octet-stream', 'synthetic.bin')]), 'Forbidden extension');
    attachmentExpect(400, attachmentRequest($base, 'POST', $route . '101', $writer, 'multi', $file + ['extra' => $file['file']]), 'Multiple parts');
    attachmentExpect(422, attachmentRequest($base, 'POST', $route . '101', $writer, 'empty',
        ['file' => new CURLFile($empty, 'application/octet-stream', 'empty.txt')]), 'Zero-byte upload');
    $large = ['file' => new CURLFile($oversize, 'application/octet-stream', 'large.txt')];
    attachmentExpect(413, attachmentRequest($base, 'POST', $route . '101', $writer, 'large', $large), 'TeamPass upload limit');
    file_put_contents($oversize, str_repeat('x', 1300 * 1024));
    attachmentExpect(413, attachmentRequest($base, 'POST', $route . '101', $writer, 'large', $large), 'PHP file limit');
    file_put_contents($oversize, str_repeat('x', 2 * 1024 * 1024));
    attachmentExpect(413, attachmentRequest($base, 'POST', $route . '101', $writer, 'large', $large), 'PHP body limit');
    attachmentExpect(403, attachmentRequest($base, 'POST', $route . '101', $reader, 'reader', $file), 'No-edit role');
    attachmentExpect(403, attachmentRequest($base, 'POST', $route . '101', $readOnly, 'readonly', $file), 'Read-only account');
    attachmentExpect(404, attachmentRequest($base, 'GET', $route . '101', $administrator), 'Administrator without item access');
    attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable('files')) === 0, 'Refusals created an attachment');

    [, $created, $headers] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file), 'Upload');
    $body = json_decode($created, true, 512, JSON_THROW_ON_ERROR);
    $fileId = (int) $body['id'];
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
    file_put_contents($source, str_repeat('y', strlen($bytes)));
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file), 'Different bytes under the same key');
    file_put_contents($source, $bytes);
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '104', $writer, 'round-trip', $file), 'Different item under the same key');
    attachmentExpect(409, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip',
        ['file' => new CURLFile($source, 'application/octet-stream', 'different-name.txt')]), 'Different name under the same key');
    foreach (['files', 'log_items', 'items_revisions', 'websocket_events', 'api_idempotency'] as $table) {
        attachmentCheck((int) DB::queryFirstField('SELECT COUNT(*) FROM %b', prefixTable($table)) === 1, 'Replay repeated side effects in ' . $table);
    }

    [, $restrictedBody] = attachmentExpect(201, attachmentRequest($base, 'POST', $route . '102', $writer, 'restricted', $file), 'Restricted item owner upload');
    $restrictedFile = json_decode($restrictedBody, true)['id'];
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

    DB::insert(prefixTable('items_edition'), ['item_id' => 104, 'user_id' => 42, 'timestamp' => time()]);
    [, , $lockHeaders] = attachmentExpect(409, attachmentRequest($base, 'POST', $route . '104', $writer, 'active-editor', $file), 'Live edit lock');
    attachmentCheck(stripos($lockHeaders, 'Retry-After:') !== false, 'Edit conflict lacks Retry-After');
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
    foreach ([$committedMarker, $orphanMarker, $orphanBlob, $partial] as $path) {
        touch($path, time() - 86401);
    }
    itemAttachmentPurgePending(['path_to_upload_folder' => $uploadDir], time() - 86400);
    attachmentCheck(is_file($storedPath) && !file_exists($orphanBlob)
        && !file_exists($committedMarker) && !file_exists($orphanMarker) && !file_exists($partial), 'Publication reconciliation failed');

    DB::update(prefixTable('items'), ['deleted_at' => time(), 'inactif' => 1], 'id = %i', 101);
    attachmentExpect(404, attachmentRequest($base, 'GET', $target, $writer), 'Attachment of a deleted item');
    attachmentExpect(404, attachmentRequest($base, 'POST', $route . '101', $writer, 'round-trip', $file), 'Replay for a deleted item');

    attachmentExpect(201, attachmentRequest($base, 'POST', $route . '107', $readOnly, 'personal-readonly-account', $file),
        'Read-only account retains edit access to its own personal folder');
    DB::update(prefixTable('api'), ['allowed_to_update' => 0], 'user_id = %i', 45);
    attachmentExpect(403, attachmentRequest($base, 'POST', $route . '107', $readOnly, 'personal-update-revoked', $file),
        'API update permission revoked even on a personal item');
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
