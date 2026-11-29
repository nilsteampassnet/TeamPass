<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (C) 2009-2026 Teampass.net
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Defuse\Crypto\Key;
use Encryption\Crypt\aesctr;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
$port = (int) getenv('TEAMPASS_WIZARD_TEST_PORT');
$settingsFile = $root . '/app/config/settings.php';
if ($port < 1024 || !extension_loaded('curl') || file_exists($settingsFile)) {
    throw new RuntimeException('Use a disposable checkout and set TEAMPASS_WIZARD_TEST_PORT to an isolated local MariaDB instance.');
}

require $root . '/app/vendor/autoload.php';
require $root . '/app/config/include.php';
define('TEAMPASS_FUNCTIONS_ONLY', true);
require $root . '/app/sources/main.functions.php';
require $root . '/public/install/tp.functions.php';
require $root . '/public/install/install-steps/install.functions.php';
require $root . '/public/install/libs/aesctr.php';
require $root . '/app/sources/upgrade_wizard.php';

$database = 'tp_wizard_test_' . bin2hex(random_bytes(6));
$password = 'Synthetic-only-Password!';
$db = new mysqli('127.0.0.1', 'root', '', '', $port);
$keyPath = TEAMPASS_SECRETS . '/wizard-fixture.key';
$server = null;
$createdDatabase = false;
if (file_exists($keyPath)) {
    throw new RuntimeException('Use a disposable checkout without an existing wizard fixture key.');
}

function wizardTest(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

try {
    $db->query("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
    $createdDatabase = true;
    $db->select_db($database);
    $db->set_charset('utf8mb4');
    DB::$host = '127.0.0.1';
    DB::$port = $port;
    DB::$user = 'root';
    DB::$password = '';
    DB::$dbName = $database;
    DB::$encoding = 'utf8mb4';

    $installerPath = $root . '/public/install/install-steps/run.step5.php';
    $code = (string) file_get_contents($installerPath);
    $code = substr($code, strpos($code, 'class DatabaseInstaller'));
    $code = str_replace('__DIR__', var_export(dirname($installerPath), true), $code);
    $code = str_replace('new PasswordManager', 'new \\TeampassClasses\\PasswordManager\\PasswordManager', $code);
    eval($code);
    define('DB_PREFIX', 'wizard_test_');
    foreach (installAllowedActions('step5') as $action) {
        if (in_array($action, ['utf8', 'migrateToUtf8mb4', 'checkAndSetInnoDBEngine'], true)) {
            continue;
        }
        $installer = new DatabaseInstaller(['action' => $action, 'tablePrefix' => DB_PREFIX], [
            'teampassUrl' => 'https://old.example.test', 'adminPassword' => $password,
            'adminEmail' => 'admin@example.test', 'adminName' => 'Fixture', 'adminLastname' => 'Admin',
        ]);
        wizardTest($installer->handleAction()['success'], 'Could not install test table for ' . $action);
    }

    $misc = prefixTable('misc');
    $users = prefixTable('users');
    foreach (['teampass_version' => '3.2.3', 'teampass_version_full' => '3.2.3.3', 'maintenance_mode' => '0'] as $name => $value) {
        DB::insertUpdate($misc, ['type' => 'admin', 'intitule' => $name, 'valeur' => $value], ['valeur' => $value]);
    }
    DB::update($users, ['public_key' => 'synthetic-public-key'], 'id = %i', 1);
    if ((int) DB::queryFirstField('SELECT COUNT(*) FROM ' . $users . ' WHERE id = %i', TP_USER_ID) === 0) {
        $systemUser = DB::queryFirstRow('SELECT * FROM ' . $users . ' WHERE id = %i', 1);
        DB::insert($users, ['id' => TP_USER_ID, 'login' => 'TP'] + $systemUser);
    }
    DB::insert(prefixTable('items'), ['id' => 1, 'label' => 'Fixture', 'pw' => '', 'pw_iv' => '']);
    DB::insert(prefixTable('sharekeys_items'), ['user_id' => TP_USER_ID, 'object_id' => 1, 'share_key' => 'synthetic-sharekey']);

    if (!is_dir(TEAMPASS_SECRETS)) {
        mkdir(TEAMPASS_SECRETS, 0700);
    }
    file_put_contents($keyPath, Key::createNewRandomKey()->saveToAsciiSafeString());
    $settings = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_USER' => 'root', 'DB_PASSWD' => '',
        'DB_NAME' => $database, 'DB_PREFIX' => DB_PREFIX, 'DB_ENCODING' => 'utf8mb4', 'DB_SSL' => false,
        'DB_CONNECT_OPTIONS' => [], 'SECUREFILE' => basename($keyPath), 'UPGRADE_SEND_EMAILS' => false];
    $config = "<?php\n";
    foreach ($settings as $name => $value) {
        $config .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ");\n";
    }
    file_put_contents($settingsFile, $config);

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = new Process([PHP_BINARY, '-d', 'disable_functions=exec', '-S', $address, '-t', 'public'], $root);
    $server->start();
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $probe = @stream_socket_client('tcp://' . $address, timeout: 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            break;
        }
        usleep(20000);
    }

    $curl = curl_init();
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 30]);
    $http = static function (string $file, array $post = [], array $headers = []) use ($curl, $address): array {
        curl_setopt($curl, CURLOPT_URL, 'http://' . $address . '/install/' . $file);
        curl_setopt($curl, CURLOPT_POST, $post !== []);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        if ($post !== []) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = curl_exec($curl);

        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $body];
    };
    $login = static function () use ($http, $password): array {
        $http('upgrade.php');
        [$status, $body] = $http('upgrade_ajax.php', ['type' => 'step0', 'login' => 'admin',
            'pwd' => base64_encode(aesctr::encrypt($password, 'cpm', 128))]);
        $result = json_decode($body, true)[0] ?? [];
        wizardTest($status === 200 && ($result['error'] ?? null) === '', 'Wizard sign-in failed');
        [$status, $body] = $http('upgrade.php', ['step' => '1', 'infotmp' => $result['info']]);
        wizardTest($status === 200 && preg_match('/id="upgrade_csrf" value="([a-f0-9]{64})"/', $body, $match) === 1, 'No wizard CSRF token');

        return [$match[1], $result['info']];
    };
    wizardTest($http('upgrade_scripts_manager.php', ['upgrade_csrf' => 'untrusted'])[0] === 403, 'Status accepted an unauthenticated request');
    [, $anonymousReview] = $http('upgrade.php?step=6');
    wizardTest(!str_contains($anonymousReview, 'id="setup-permissions-data"'), 'An unauthenticated visitor reached the permission review');
    [$csrf, $info] = $login();
    $send = static function (string $file, array $post = [], int $expected = 200) use ($http, &$csrf): array {
        [$status, $body] = $http($file, ['upgrade_csrf' => $csrf] + $post);
        $result = json_decode($body, true)[0] ?? null;
        wizardTest($status === $expected && is_array($result), "Unexpected {$file} response for " . ($post['type'] ?? 'status') . " (HTTP {$status})");

        return $result;
    };
    $saved = static fn (): array => json_decode(DB::queryFirstField('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE ' . UpgradeWizardCheckpoint::ROW), true, flags: JSON_THROW_ON_ERROR);
    $store = static function (array $state) use ($misc): void {
        DB::update($misc, ['valeur' => json_encode($state, JSON_THROW_ON_ERROR)], UpgradeWizardCheckpoint::ROW);
    };
    $apply = static function (array $step, int $expected = 200) use ($send, &$info): array {
        return $send($step['file'], ['revision' => $step['revision'], 'type' => $step['operation'],
            'start' => $step['start'], 'total' => $step['start'], 'nb' => 1000, 'info' => $info], $expected);
    };

    $prepare = $send('upgrade_ajax.php', ['type' => 'step2', 'fullurl' => 'https://wizard.example.test']);
    wizardTest(($prepare['checkpoint']['phase'] ?? null) === 'manifest' && $saved()['maintenance'] === '0', 'Preparation failed to save its checkpoint');
    wizardTest($http('upgrade_scripts_manager.php', ['upgrade_csrf' => 'wrong'])[0] === 403, 'Status ignored CSRF');
    $cli = new Process([PHP_BINARY, 'app/scripts/upgrade-cli.php', 'run', '--yes'], $root);
    wizardTest($cli->run() === 60 && str_contains($cli->getErrorOutput(), 'web upgrade is unfinished'), 'CLI did not respect the web checkpoint');

    $initial = $send('upgrade_scripts_manager.php');
    $connection = new mysqli('127.0.0.1', 'root', '', $database, $port);
    $lock = 'tp-upgrade-' . substr(hash('sha256', $database . "\0" . DB_PREFIX), 0, 48);
    $connection->execute_query('SELECT GET_LOCK(?, 0)', [$lock]);
    wizardTest($send('upgrade_scripts_manager.php')['state'] === 'busy', 'Status did not detect a running upgrade');
    $connection->close();

    // Discard the successful response as a browser would after losing it to a proxy.
    $apply($initial);
    $next = $send('upgrade_scripts_manager.php');
    wizardTest($next['index'] === $initial['index'] + 1, 'Server did not retain a completed request');
    $apply($initial, 409);
    wizardTest($send('upgrade_scripts_manager.php')['revision'] === $next['revision'], 'A duplicate request advanced the migration');
    [$csrf, $info] = $login();
    wizardTest($send('upgrade_scripts_manager.php')['revision'] === $next['revision'], 'Reauthentication lost the migration checkpoint');

    $pending = $saved();
    $pending['pending'] = true;
    $pending['attempts'] = 1;
    $store($pending);
    wizardTest($send('upgrade_scripts_manager.php')['state'] === 'review', 'Unverified legacy step was offered for replay');
    $apply($next, 409);
    $pending['pending'] = false;
    $pending['attempts'] = 0;
    $store($pending);

    $step = $next;
    while ($step['phase'] === 'manifest' && $step['file'] !== 'upgrade_run_3.2.4.php') {
        $result = $apply($step);
        wizardTest(isset($result['checkpoint']), 'A migration returned no checkpoint for ' . $step['file'] . ' / ' . $step['operation']);
        $step = $result['checkpoint'];
    }
    wizardTest($step['file'] === 'upgrade_run_3.2.4.php', 'Did not reach the OAuth2 migration');
    $db->query("ALTER TABLE `{$users}` DROP INDEX oauth2_identity, DROP COLUMN oauth2_identity, ADD COLUMN oauth2_identity VARCHAR(20) NULL");
    $pending = $saved();
    $pending['pending'] = true;
    $pending['attempts'] = 1;
    $store($pending);
    wizardTest($send('upgrade_scripts_manager.php')['state'] === 'review', 'Incompatible OAuth2 schema was offered for replay');
    $apply($step, 409);
    $db->query("ALTER TABLE `{$users}` MODIFY oauth2_identity CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL");
    wizardTest($send('upgrade_scripts_manager.php')['state'] === 'ready', 'Compatible partial OAuth2 schema was not resumable');
    $result = $apply($step);
    wizardTest(isset($result['checkpoint']), 'The verified OAuth2 replay did not complete');
    wizardTest($db->query("SHOW INDEX FROM `{$users}` WHERE Key_name = 'oauth2_identity' AND Non_unique = 0")->num_rows === 1, 'OAuth2 replay did not add its unique index');
    $categories = $apply($result['checkpoint'])['checkpoint'];
    $usersStep = $apply($categories)['checkpoint'];
    wizardTest($usersStep['phase'] === 'users', 'Categories did not produce a single confirmed success');
    $send('upgrade_ajax.php', ['type' => 'wizard_users_done', 'revision' => $usersStep['revision']], 409);
    $legacy = $send($usersStep['file'], ['step' => 'step1', 'number' => '', 'info' => $info,
        'revision' => $usersStep['revision'], 'tp_user_done' => 0]);
    wizardTest(($legacy['next'] ?? null) === 'step2' && ($legacy['data'] ?? null) === '', 'Test user flow did not complete without uninitialized users');
    wizardTest($send('upgrade_scripts_manager.php')['state'] === 'review', 'The legacy response was treated as recoverable');
    $completeUsers = $send('upgrade_ajax.php', ['type' => 'wizard_users_done', 'revision' => $legacy['checkpoint']['revision']]);
    $finalize = $completeUsers['checkpoint'];
    [, $prematureReview] = $http('upgrade.php', ['step' => '6']);
    wizardTest(!str_contains($prematureReview, 'id="setup-permissions-data"'), 'An unfinished checkpoint opened the permission review');
    $csrfConfig = $root . '/app/includes/libraries/csrfp/libs/csrfp.config.php';
    $originalConfig = '<?php return ["fixture" => true];';
    if (PHP_OS_FAMILY !== 'Windows') {
        if (is_file($csrfConfig)) {
            chmod($csrfConfig, 0600);
        }
        file_put_contents($csrfConfig, $originalConfig);
        chmod($csrfConfig, 0440);
        clearstatcache(true, $csrfConfig);
        wizardTest(!is_writable($csrfConfig) && is_writable(dirname($csrfConfig)), 'The CSRF fixture must have a read-only config in a writable directory');
        $csrfDirectory = dirname($csrfConfig);
        $directoryMode = fileperms($csrfDirectory) & 0777;
        chmod($csrfDirectory, 0550);
        try {
            $failure = $send('upgrade_ajax.php', ['type' => 'step5', 'revision' => $finalize['revision']], 500);
            wizardTest(($failure['code'] ?? '') === 'csrf_configuration', 'The configuration failure was not identified');
            wizardTest(!$saved()['pending'] && $saved()['phase'] === 'finalize', 'A confirmed pre-write failure blocked finalization');
            wizardTest(file_get_contents($csrfConfig) === $originalConfig, 'A failed replacement changed the old CSRF configuration');
        } finally {
            chmod($csrfDirectory, $directoryMode);
        }
        $finalize = $send('upgrade_scripts_manager.php');
    }
    $send('upgrade_ajax.php', ['type' => 'step5', 'revision' => $finalize['revision'], 'url_path' => 'https://wizard.example.test']);
    if (PHP_OS_FAMILY !== 'Windows') {
        clearstatcache(true, $csrfConfig);
        wizardTest(str_contains((string) file_get_contents($csrfConfig), 'https://wizard.example.test/assets/lib/csrfp/csrfprotector.js'), 'The read-only CSRF configuration was not replaced');
        wizardTest((fileperms($csrfConfig) & 0777) === 0600, 'The new CSRF configuration is not private');
        $backups = glob($csrfConfig . '.*') ?: [];
        $matches = array_filter($backups, static fn (string $path): bool => file_get_contents($path) === $originalConfig && (fileperms($path) & 0777) === 0600);
        wizardTest($matches !== [], 'The original CSRF configuration was not backed up privately');
    }
    wizardTest($send('upgrade_scripts_manager.php')['phase'] === 'complete', 'Finalization was not confirmed');
    wizardTest((string) DB::queryFirstField("SELECT valeur FROM {$misc} WHERE intitule = 'maintenance_mode' AND type = 'admin'") === '0', 'Initial maintenance value was not restored');
    $completed = $saved();
    // A new wizard session has authorization but lacks the permission flag issued by step 5.
    $login();
    [$reviewStatus, $review] = $http('upgrade.php?step=6');
    wizardTest($reviewStatus === 200 && preg_match('~id="setup-permissions-data" type="application/json">(.*?)</script>~s', $review, $reviewData) === 1,
        'The completed database checkpoint did not open the permission review in a new session');
    $permissionToken = json_decode($reviewData[1], true, flags: JSON_THROW_ON_ERROR)['csrf'];
    [$permissionStatus, $permissionResponse] = $http('permissions.php', ['flow' => 'upgrade', 'action' => 'probe'], ['X-CSRF-Token: ' . $permissionToken]);
    wizardTest($permissionStatus === 400 && (json_decode($permissionResponse, true)['error'] ?? '') === 'INVALID_ACTION',
        'The permission review authorization was not saved to the session');
    wizardTest($saved() === $completed, 'Opening the permission review changed the completed upgrade checkpoint');
    $store(array_replace($completed, ['plan' => str_repeat('0', 64)]));
    [, $staleReview] = $http('upgrade.php', ['step' => '6']);
    wizardTest(!str_contains($staleReview, 'id="setup-permissions-data"'), 'A stale session grant opened the permission review for a different upgrade plan');
    $store($completed);
    echo "Wizard status, locking, lost response, reauthentication, verified replay and finalization passed.\n";
} finally {
    if ($server !== null) {
        $server->stop();
        if (isset($step) && (!isset($finalize) || $saved()['phase'] !== 'complete')) {
            fwrite(STDERR, $server->getErrorOutput());
        }
    }
    if (is_file($settingsFile)) {
        unlink($settingsFile);
    }
    if (is_file($keyPath)) {
        unlink($keyPath);
    }
    if ($createdDatabase) {
        $db->query("DROP DATABASE `{$database}`");
    }
}
