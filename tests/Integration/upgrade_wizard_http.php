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
$dbPassword = (string) getenv('TEAMPASS_WIZARD_TEST_PASSWORD');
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
$db = new mysqli('127.0.0.1', 'root', $dbPassword, '', $port);
$keyPath = TEAMPASS_SECRETS . '/wizard-fixture.key';
$server = null;
$peer = null;
$holder = null;
$router = $root . '/.wizard-test-router.php';
$signal = $root . '/.wizard-test-lock';
$createdDatabase = false;
$passed = false;
if (file_exists($keyPath) || file_exists($router) || file_exists($signal)) {
    throw new RuntimeException('Use a disposable checkout without an existing wizard fixture key.');
}

function wizardTest(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

/** Start an HTTP worker so concurrent requests exercise the real PHP session handler. */
function wizardStartServer(string $root, ?string $router = null): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $args = [PHP_BINARY, '-d', 'disable_functions=exec', '-S', $address, '-t', 'public'];
    if ($router !== null) {
        $args[] = $router;
    }
    $server = new Process($args, $root);
    $server->start();
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $probe = @stream_socket_client('tcp://' . $address, timeout: 0.1);
        if (is_resource($probe)) {
            fclose($probe);

            return [$server, $address];
        }
        usleep(20000);
    }
    $server->stop();
    throw new RuntimeException('The test HTTP worker did not start: ' . $server->getErrorOutput());
}

try {
    $db->query("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4");
    $createdDatabase = true;
    $db->select_db($database);
    $db->set_charset('utf8mb4');
    DB::$host = '127.0.0.1';
    DB::$port = $port;
    DB::$user = 'root';
    DB::$password = $dbPassword;
    DB::$dbName = $database;
    DB::$encoding = 'utf8mb4';

    $installerPath = $root . '/public/install/install-steps/run.step5.php';
    $code = (string) file_get_contents($installerPath);
    $code = substr($code, strpos($code, 'class DatabaseInstaller'));
    $code = str_replace('__DIR__', var_export(dirname($installerPath), true), $code);
    $code = str_replace('new PasswordManager', 'new \\TeampassClasses\\PasswordManager\\PasswordManager', $code);
    eval($code);
    define('DB_PREFIX', 'wizard_test_');
    define('DB_NAME', $database);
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

    // A copied attachment can share its storage token with another item.
    $files = prefixTable('files');
    $hasFileIndex = static fn (): bool => $db->query(
        "SHOW INDEX FROM `{$files}` WHERE Key_name = 'idx_files_file' AND Column_name = 'file' AND Seq_in_index = 1 AND Non_unique = 1"
    )->num_rows === 1;
    wizardTest($hasFileIndex(), 'Fresh install did not index attachment references');
    $db->query("ALTER TABLE `{$files}` DROP INDEX idx_files_file");

    $logItems = prefixTable('log_items');
    $hasActivityIndex = static fn (): bool => $db->query(
        "SHOW INDEX FROM `{$logItems}` WHERE Key_name = 'idx_log_items_user_action'
            AND Column_name = 'action' AND Seq_in_index = 2 AND Sub_part = 30"
    )->num_rows === 1;
    wizardTest($hasActivityIndex(), 'Fresh install did not index the action prefix');
    // On COMPACT tables the 3.1 upgrade could not index the full utf8mb4 action column.
    $db->query("ALTER TABLE `{$logItems}` DROP INDEX idx_log_items_user_action,
        DROP INDEX log_items_item_action_user_idx, ROW_FORMAT=COMPACT");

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
    $settings = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_USER' => 'root', 'DB_PASSWD' => $dbPassword,
        'DB_NAME' => $database, 'DB_PREFIX' => DB_PREFIX, 'DB_ENCODING' => 'utf8mb4', 'DB_SSL' => false,
        'DB_CONNECT_OPTIONS' => [], 'SECUREFILE' => basename($keyPath)];
    $config = "<?php\n";
    foreach ($settings as $name => $value) {
        if (!defined($name)) {
            define($name, $value);
        }
        $config .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ");\n";
    }
    file_put_contents($settingsFile, $config);

    [$server, $address] = wizardStartServer($root);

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
    $login = static function () use ($http, $password, &$proof): array {
        $http('upgrade.php?skip_file_check=1');
        [$status, $body] = $http('upgrade_ajax.php', ['type' => 'step0', 'login' => 'admin',
            'pwd' => base64_encode(aesctr::encrypt($password, 'cpm', 128))]);
        $result = json_decode($body, true)[0] ?? [];
        wizardTest($status === 200 && ($result['error'] ?? null) === '', 'Wizard sign-in failed');
        // What the new assistant receives, without any other page
        wizardTest($http('upgrade_scripts_manager.php', ['upgrade_csrf' => $result['csrf'], 'upgrade_status_proof' => $result['proof']])[0] === 200,
            'The tokens given by the sign-in were refused');
        [$status, $body] = $http('upgrade.php', ['step' => '1', 'infotmp' => $result['info']]);
        wizardTest($status === 200 && preg_match('/id="upgrade_csrf" value="([a-f0-9]{64})"/', $body, $match) === 1, 'No wizard CSRF token');
        wizardTest(preg_match('/id="upgrade_status_proof" value="([0-9]+\.[a-f0-9]{64})"/', $body, $proofMatch) === 1,
            'No wizard status proof');
        $proof = $proofMatch[1];

        return [$match[1], $result['info']];
    };
    wizardTest($http('upgrade_scripts_manager.php', ['upgrade_csrf' => 'untrusted'])[0] === 403, 'Status accepted an unauthenticated request');
    [, $anonymousReview] = $http('upgrade.php?step=6');
    wizardTest(!str_contains($anonymousReview, 'id="setup-permissions-data"') && str_contains($anonymousReview, '"finish":false,"permissionsCsrf":""'),
        'An unauthenticated visitor reached the permission review');
    $dumps = static fn (): array => glob($root . '/storage/files/sql-backup-*.sql') ?: [];
    wizardTest($http('upgrade_ajax.php', ['type' => 'perform_database_dump'])[0] === 403 && $dumps() === [],
        'An unauthenticated visitor wrote a database dump');
    [$csrf, $info] = $login();
    wizardTest($http('upgrade_ajax.php', ['type' => 'perform_database_dump', 'upgrade_csrf' => str_repeat('0', 64)])[0] === 403 && $dumps() === [],
        'The database dump ignored CSRF');
    $dump = json_decode($http('upgrade_ajax.php', ['type' => 'perform_database_dump', 'upgrade_csrf' => $csrf])[1], true)[0] ?? [];
    wizardTest(($dump['error'] ?? null) === '' && count($dumps()) === 1, 'The administrator could not write a database dump');
    array_map('unlink', $dumps());
    $send = static function (string $file, array $post = [], int $expected = 200) use ($http, &$csrf, &$proof): array {
        if ($file === 'upgrade_scripts_manager.php') {
            $post += ['upgrade_status_proof' => $proof];
        }
        [$status, $body] = $http($file, ['upgrade_csrf' => $csrf] + $post);
        $result = json_decode($body, true)[0] ?? null;
        wizardTest($status === $expected && is_array($result), "Unexpected {$file} response for " . ($post['type'] ?? 'status') . " (HTTP {$status})");

        return $result;
    };
    // MariaDB may still hold the previous request's lock when its HTTP response arrives.
    // Like the wizard, poll only the read-only status endpoint while it reports busy.
    $readCheckpoint = static function (?array $status = null) use ($send): array {
        $deadline = microtime(true) + 5;
        $status ??= $send('upgrade_scripts_manager.php');
        while (($status['state'] ?? null) === 'busy') {
            wizardTest(microtime(true) < $deadline, 'Upgrade status remained busy for five seconds');
            usleep(20000);
            $status = $send('upgrade_scripts_manager.php');
        }
        wizardTest(in_array($status['state'] ?? null, ['ready', 'review'], true) && is_string($status['revision'] ?? null),
            'Status did not return an upgrade checkpoint');

        return $status;
    };
    $saved = static fn (): array => json_decode(DB::queryFirstField('SELECT valeur FROM ' . prefixTable('misc') . ' WHERE ' . UpgradeWizardCheckpoint::ROW), true, flags: JSON_THROW_ON_ERROR);
    $store = static function (array $state) use ($misc): void {
        DB::update($misc, ['valeur' => json_encode($state, JSON_THROW_ON_ERROR)], UpgradeWizardCheckpoint::ROW);
    };
    $apply = static function (array $step, int $expected = 200) use ($send, &$info): array {
        return $send($step['file'], ['revision' => $step['revision'], 'type' => $step['operation'],
            'start' => $step['start'], 'total' => $step['start'], 'nb' => 1000, 'info' => $info], $expected);
    };

    // No task starts between the copy of the files and the upgrade: only a running one may block.
    $taskCheck = static function (?array $task) use ($send, $root): array {
        $table = prefixTable('background_tasks');
        DB::query('DELETE FROM ' . $table);
        if ($task !== null) {
            DB::insert($table, $task + ['created_at' => time(), 'process_type' => 'fixture', 'arguments' => '{}']);
        }
        $checks = array_column($send('upgrade_ajax.php', ['type' => 'step1', 'abspath' => $root])['checks'], null, 'id');
        DB::query('DELETE FROM ' . $table);

        return [$checks['upg-chk-tasks']['status'], $checks['upg-chk-tasks']['found']];
    };
    foreach ([
        'none' => [null, ['ok', '']],
        'waiting' => [['is_in_progress' => 0], ['ok', '1 waiting, for after the upgrade']],
        'running' => [['is_in_progress' => 1, 'updated_at' => time()], ['error', '1 running']],
        'abandoned' => [['is_in_progress' => 1, 'updated_at' => time() - 86400], ['ok', '']],
        'finished' => [['is_in_progress' => -1, 'updated_at' => time(), 'finished_at' => time()], ['ok', '']],
    ] as $case => [$task, $expected]) {
        wizardTest($taskCheck($task) === $expected, 'Wrong check of the background tasks: ' . $case);
    }

    $preparation = ['type' => 'step2', 'fullurl' => 'https://wizard.example.test'];
    $setting = static function (string $name, string $value) use ($misc): void {
        DB::insertUpdate($misc, ['type' => 'admin', 'intitule' => $name, 'valeur' => $value], ['valeur' => $value]);
    };
    $setting('utf8_enabled', '0');
    foreach (['2.1.25' => 'conversion', '2.1.26' => 'manifest', '3.2.1' => 'manifest'] as $version => $phase) {
        $setting('teampass_version', $version);
        wizardTest($send('upgrade_ajax.php', $preparation)['checkpoint']['phase'] === $phase, 'UTF-8 conversion changed for ' . $version);
        DB::delete($misc, UpgradeWizardCheckpoint::ROW);
        $setting('maintenance_mode', '0');
    }
    $setting('utf8_enabled', '1');
    $setting('teampass_version', '3.2.3');
    $send('upgrade_ajax.php', $preparation + ['no_maintenance_mode' => 1]);
    wizardTest($saved()['maintenance'] === '' && (string) DB::queryFirstField(
        "SELECT valeur FROM {$misc} WHERE intitule = 'maintenance_mode' AND type = 'admin'"
    ) === '0', 'Preparation ignored the maintenance opt-out');
    DB::delete($misc, UpgradeWizardCheckpoint::ROW);
    $previousSiteUrl = 'https://old.example.test/path\\with"quotes"';
    $setting('cpassman_url', $previousSiteUrl);
    $prepare = $send('upgrade_ajax.php', $preparation);
    wizardTest(($prepare['checkpoint']['phase'] ?? null) === 'manifest' && $saved()['maintenance'] === '0', 'Preparation failed to save its checkpoint');
    wizardTest($prepare['info'] === 'Site URL updated from ' . $previousSiteUrl . ' to ' . $preparation['fullurl'],
        'The site URL message escaped quotes or backslashes twice');
    $originalPlan = $saved();
    $store(array_replace($originalPlan, ['session' => str_repeat('1', 64), 'pending' => true, 'attempts' => 1]));
    $legacyReview = $readCheckpoint();
    $send('upgrade_ajax.php', ['type' => 'wizard_restart', 'revision' => $legacyReview['restartRevision']]);
    wizardTest(strlen($saved()['session']) === 64 && $saved()['session'] !== str_repeat('1', 64),
        'Restart lost the legacy session requirement after the recorded database version changed');
    $store($originalPlan);
    wizardTest($http('upgrade_scripts_manager.php', ['upgrade_csrf' => str_repeat('0', 64), 'upgrade_status_proof' => $proof])[0] === 403, 'Status ignored CSRF');
    $send('upgrade_scripts_manager.php', ['upgrade_status_proof' => 'invalid'], 403);
    $cli = new Process([PHP_BINARY, 'app/scripts/upgrade-cli.php', 'run', '--yes', '--skip-file-check'], $root);
    wizardTest($cli->run() === 60 && str_contains($cli->getErrorOutput(), 'Restart from the first script'), 'CLI did not point to web checkpoint recovery');

    $initial = $readCheckpoint();
    $connection = new mysqli('127.0.0.1', 'root', $dbPassword, $database, $port);
    $lock = new UpgradeWizardCheckpoint($connection);
    wizardTest($lock->acquire(), 'Could not acquire the fixture advisory lock');
    $lock->requireLock();
    wizardTest($send('upgrade_scripts_manager.php')['state'] === 'busy', 'Status did not detect a running upgrade');
    $send('upgrade_ajax.php', ['type' => 'wizard_restart', 'revision' => $initial['revision']], 409);
    // Reproduce the server closing the advisory-lock connection, as after wait_timeout.
    $db->query('KILL CONNECTION ' . (int) $connection->thread_id);
    $lostLock = false;
    try {
        $lock->requireLock();
    } catch (RuntimeException $error) {
        $lostLock = str_contains($error->getMessage(), 'shared upgrade lock was lost');
    }
    wizardTest($lostLock, 'A timed-out lock connection was accepted before a migration');
    $connection->close();

    file_put_contents($router, <<<'PHP'
<?php
if ($_SERVER['REQUEST_URI'] !== '/wizard-test-lock') {
    return false;
}
require __DIR__ . '/app/sources/main.functions.php';
loadClasses();
\TeampassClasses\SessionManager\SessionManager::getSession();
require __DIR__ . '/app/sources/upgrade_wizard.php';
$checkpoint = UpgradeWizardCheckpoint::connect();
if (($_SESSION['user_granted'] ?? '') !== '1' || !$checkpoint->acquire()) {
    http_response_code(409);
    return;
}
$db = new mysqli(DB_HOST, DB_USER, DB_PASSWD, DB_NAME, DB_PORT);
$db->query('LOCK TABLES `' . prefixTable('misc') . '` WRITE');
$signal = __DIR__ . '/.wizard-test-lock';
touch($signal);
$deadline = microtime(true) + 12;
while (file_exists($signal) && microtime(true) < $deadline) {
    clearstatcache(true, $signal);
    usleep(20000);
}
echo 'released';
PHP);
    [$peer, $peerAddress] = wizardStartServer($root, $router);
    $cookies = curl_getinfo($curl, CURLINFO_COOKIELIST);
    $cookie = array_values(array_filter($cookies, static fn (string $value): bool => str_contains($value, "\t" . session_name() . "\t")));
    wizardTest(count($cookie) === 1, 'The browser did not receive the wizard session cookie');
    $sessionCookie = explode("\t", $cookie[0]);
    $holder = new Process([PHP_BINARY, '-r',
        'echo file_get_contents($argv[1], false, stream_context_create(["http" => ["header" => "Cookie: " . $argv[2]]]));',
        'http://' . $peerAddress . '/wizard-test-lock', $sessionCookie[5] . '=' . $sessionCookie[6]], $root);
    $holder->start();
    for ($attempt = 0; $attempt < 150 && !is_file($signal); ++$attempt) {
        clearstatcache(true, $signal);
        usleep(20000);
    }
    wizardTest(is_file($signal), 'The concurrent HTTP worker did not acquire both locks');
    $started = microtime(true);
    $busy = $send('upgrade_scripts_manager.php');
    wizardTest($busy['state'] === 'busy' && microtime(true) - $started < 5,
        'Status waited for the active migration session instead of reporting busy');
    unlink($signal);
    wizardTest($holder->wait() === 0 && $holder->getOutput() === 'released', 'The concurrent HTTP worker did not finish');
    wizardTest($readCheckpoint($busy)['revision'] === $initial['revision'], 'Polling after a busy response lost the checkpoint');

    // Discard the successful response as a browser would after losing it to a proxy.
    $apply($initial);
    $next = $readCheckpoint();
    wizardTest($next['state'] === 'ready' && $next['index'] === $initial['index'] + 1, 'Server did not retain a completed request');
    $apply($initial, 409);
    $afterDuplicate = $readCheckpoint();
    wizardTest($afterDuplicate['state'] === 'ready', 'The checkpoint required review after a duplicate request');
    wizardTest($afterDuplicate['revision'] === $next['revision'] && $saved()['revision'] === $next['revision'],
        'A duplicate request advanced the migration');
    $oldProof = $proof;
    [$csrf, $info] = $login();
    wizardTest($readCheckpoint()['revision'] === $next['revision'], 'Reauthentication lost the migration checkpoint');
    $send('upgrade_scripts_manager.php', ['upgrade_status_proof' => $oldProof], 403);

    $pending = $saved();
    $pending['pending'] = true;
    $pending['attempts'] = 1;
    $store($pending);
    $reviewCheckpoint = $readCheckpoint();
    wizardTest($reviewCheckpoint['state'] === 'review' && $reviewCheckpoint['restartRevision'] === $next['revision'],
        'Unverified legacy step did not offer an explicit restart');
    $apply($next, 409);
    $restart = ['type' => 'wizard_restart', 'revision' => $reviewCheckpoint['restartRevision']];
    wizardTest($http('upgrade_ajax.php', $restart + ['upgrade_csrf' => 'invalid'])[0] === 403, 'Restart ignored CSRF');
    $send('upgrade_ajax.php', ['type' => 'wizard_restart', 'revision' => $initial['revision']], 409);
    $reset = $send('upgrade_ajax.php', $restart)['checkpoint'];
    wizardTest($reset['phase'] === 'manifest' && $reset['index'] === 0 && $saved()['maintenance'] === '0',
        'The restart skipped preparation or lost the initial maintenance setting');
    $send('upgrade_ajax.php', $restart, 409);
    $apply($initial, 409);

    $store(array_replace($saved(), ['plan' => str_repeat('0', 64), 'pending' => true, 'attempts' => 1]));
    $mismatch = $send('upgrade_ajax.php', $preparation)['checkpoint'];
    wizardTest($mismatch['state'] === 'review' && $mismatch['revision'] === '', 'Different plan was allowed to continue');
    $reset = $send('upgrade_ajax.php', ['type' => 'wizard_restart', 'revision' => $mismatch['restartRevision']])['checkpoint'];
    wizardTest($reset['index'] === 0 && $saved()['plan'] !== str_repeat('0', 64) && $saved()['maintenance'] === '0',
        'Restart did not adopt the deployed plan or preserve maintenance');

    $step = $reset;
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
    wizardTest($readCheckpoint()['state'] === 'review', 'Incompatible OAuth2 schema was offered for replay');
    $apply($step, 409);
    $db->query("ALTER TABLE `{$users}` MODIFY oauth2_identity CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL");
    wizardTest($readCheckpoint()['state'] === 'ready', 'Compatible partial OAuth2 schema was not resumable');
    $result = $apply($step);
    wizardTest(isset($result['checkpoint']), 'The verified OAuth2 replay did not complete');
    wizardTest($db->query("SHOW INDEX FROM `{$users}` WHERE Key_name = 'oauth2_identity' AND Non_unique = 0")->num_rows === 1, 'OAuth2 replay did not add its unique index');
    $setting('email_from_name', 'Soci&eacute;t&eacute;');
    $db->query("CREATE TRIGGER wizard_fail_cosmetic_setting BEFORE UPDATE ON `{$misc}` FOR EACH ROW
        BEGIN IF OLD.intitule = 'email_from_name' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Wizard cosmetic fixture'; END IF; END");
    try {
        $categories = $apply($result['checkpoint'])['checkpoint'];
        // The scripts of the later lines follow 3.2.4 in the manifest.
        while ($categories['phase'] === 'manifest') {
            $migration = $apply($categories);
            wizardTest(isset($migration['checkpoint']), 'A migration returned no checkpoint for ' . $categories['file'] . ' / ' . $categories['operation']);
            $categories = $migration['checkpoint'];
        }
        wizardTest($categories['phase'] === 'categories', 'A cosmetic migration failure blocked the upgrade');
        wizardTest($hasFileIndex(), 'Upgrade did not index attachment references');
        wizardTest($hasActivityIndex(), 'Upgrade did not index the action prefix on a COMPACT journal');
        wizardTest(str_contains($server->getErrorOutput(), 'sanitizeLegacySettingEntities failed: '), 'The cosmetic failure was not logged');
    } finally {
        $db->query('DROP TRIGGER wizard_fail_cosmetic_setting');
    }
    $usersStep = $apply($categories)['checkpoint'];
    wizardTest($usersStep['phase'] === 'users', 'Categories did not produce a single confirmed success');
    $send('upgrade_ajax.php', ['type' => 'wizard_users_done', 'revision' => $usersStep['revision']], 409);
    $legacy = $send($usersStep['file'], ['step' => 'step1', 'number' => '', 'info' => $info,
        'revision' => $usersStep['revision'], 'tp_user_done' => 0]);
    wizardTest(($legacy['next'] ?? null) === 'step2' && ($legacy['data'] ?? null) === '', 'Test user flow did not complete without uninitialized users');
    wizardTest($readCheckpoint()['state'] === 'review', 'The legacy response was treated as recoverable');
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
        $finalize = $readCheckpoint();
    }
    $finalizeRequest = ['type' => 'step5', 'revision' => $finalize['revision'], 'url_path' => 'https://wizard.example.test'];
    $readyToFinalize = $saved();
    $db->query("CREATE TRIGGER wizard_change_final_version BEFORE UPDATE ON `{$misc}` FOR EACH ROW
        BEGIN IF OLD.intitule = 'teampass_version_full' THEN SET NEW.valeur = '0.0.0'; END IF; END");
    try {
        $verificationFailure = $send('upgrade_ajax.php', $finalizeRequest, 500);
        wizardTest(($verificationFailure['error'] ?? '') === 'Could not confirm the upgrade checkpoint.'
            && str_contains($server->getErrorOutput(), 'RuntimeException: Database version does not match the upgrade target'),
            'The finalization error lost its exception message or exposed it in the HTTP response');
    } finally {
        $db->query('DROP TRIGGER wizard_change_final_version');
        $store($readyToFinalize);
    }
    $send('upgrade_ajax.php', $finalizeRequest);
    if (PHP_OS_FAMILY !== 'Windows') {
        clearstatcache(true, $csrfConfig);
        wizardTest(str_contains((string) file_get_contents($csrfConfig), 'https://wizard.example.test/assets/lib/csrfp/csrfprotector.js'), 'The read-only CSRF configuration was not replaced');
        wizardTest((fileperms($csrfConfig) & 0777) === 0600, 'The new CSRF configuration is not private');
        $backups = glob($csrfConfig . '.*') ?: [];
        $matches = array_filter($backups, static fn (string $path): bool => file_get_contents($path) === $originalConfig && (fileperms($path) & 0777) === 0600);
        wizardTest($matches !== [], 'The original CSRF configuration was not backed up privately');
    }
    wizardTest($readCheckpoint()['phase'] === 'complete', 'Finalization was not confirmed');
    wizardTest((string) DB::queryFirstField("SELECT valeur FROM {$misc} WHERE intitule = 'maintenance_mode' AND type = 'admin'") === '0', 'Initial maintenance value was not restored');
    $completed = $saved();
    // A new wizard session has authorization but lacks the permission flag issued by step 5.
    [$csrf, $info] = $login();
    // The assistant of the new interface is served by default, the former one on request
    $assistant = static function (string $address) use ($http): array {
        [$status, $body] = $http($address);
        wizardTest($status === 200 && preg_match('~id="tp-data">(.*?)</script>~s', $body, $data) === 1, 'The new assistant was not served');

        return json_decode($data[1], true, 512, JSON_THROW_ON_ERROR);
    };
    $newReview = $assistant('upgrade.php?step=6');
    wizardTest($newReview['finish'] === true && preg_match('/^[a-f0-9]{64}$/', $newReview['permissionsCsrf']) === 1,
        'The completed database checkpoint did not open the last step of the new assistant');
    [$reviewStatus, $review] = $http('upgrade.php?step=6&ui=classic');
    wizardTest($reviewStatus === 200 && preg_match('~id="setup-permissions-data" type="application/json">(.*?)</script>~s', $review, $reviewData) === 1,
        'The completed database checkpoint did not open the permission review in a new session');
    $permissionToken = json_decode($reviewData[1], true, flags: JSON_THROW_ON_ERROR)['csrf'];
    [$permissionStatus, $permissionResponse] = $http('permissions.php', ['flow' => 'upgrade', 'action' => 'probe'], ['X-CSRF-Token: ' . $permissionToken]);
    wizardTest($permissionStatus === 400 && (json_decode($permissionResponse, true)['error'] ?? '') === 'INVALID_ACTION',
        'The permission review authorization was not saved to the session');
    wizardTest($saved() === $completed, 'Opening the permission review changed the completed upgrade checkpoint');
    $store(array_replace($completed, ['plan' => str_repeat('0', 64)]));
    [$stalePermissionStatus] = $http('permissions.php', ['flow' => 'upgrade', 'action' => 'probe'], ['X-CSRF-Token: ' . $permissionToken]);
    wizardTest($stalePermissionStatus === 403, 'A previous permission grant survived a changed upgrade plan');
    [, $staleReview] = $http('upgrade.php', ['step' => '6']);
    wizardTest(!str_contains($staleReview, 'id="setup-permissions-data"'), 'A stale session grant opened the permission review for a different upgrade plan');
    $store($completed);
    $resumeComplete = $send('upgrade_ajax.php', $preparation)['checkpoint'];
    wizardTest($resumeComplete['phase'] === 'complete' && $resumeComplete['restartRevision'] === $completed['revision'],
        'The completed upgrade did not offer a restart');
    $setting('maintenance_mode', '1');
    $db->query("CREATE TRIGGER wizard_fail_maintenance BEFORE UPDATE ON `{$misc}` FOR EACH ROW
        BEGIN IF OLD.intitule = 'maintenance_mode' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Wizard diagnostic fixture'; END IF; END");
    try {
        $diagnostic = $send('upgrade_ajax.php', ['type' => 'wizard_restart', 'revision' => $completed['revision']], 500);
        wizardTest(str_contains($diagnostic['diagnostic'] ?? '', 'Wizard diagnostic fixture')
            && str_contains($server->getErrorOutput(), 'Wizard diagnostic fixture'), 'The authenticated browser or server log lost the fatal diagnostic');
        wizardTest($saved()['phase'] === 'prepare', 'Failed preparation did not save a recoverable restart');
    } finally {
        $db->query('DROP TRIGGER wizard_fail_maintenance');
    }
    $resetCompleted = $send('upgrade_ajax.php', $preparation)['checkpoint'];
    wizardTest($resetCompleted['phase'] === 'manifest' && $resetCompleted['index'] === 0 && $saved()['maintenance'] === '1',
        'Restart after completion did not use the current maintenance setting');

    $store($completed);
    $lockName = UpgradeWizardCheckpoint::lockName();
    $owner = static function () use ($db, $lockName): ?int {
        $value = $db->execute_query('SELECT IS_USED_LOCK(?)', [$lockName])->fetch_row()[0];

        return $value === null ? null : (int) $value;
    };
    // Both KILL and a client disconnect can return before MariaDB releases the lock.
    $waitForUnlock = static function () use ($owner): void {
        $deadline = microtime(true) + 5;
        while ($owner() !== null) {
            wizardTest(microtime(true) < $deadline, 'The disconnected fixture session kept its database lock');
            usleep(20000);
        }
    };
    $killOwner = static function () use ($db, $owner, $waitForUnlock): void {
        $id = $owner();
        wizardTest($id !== null, 'The fixture has no lock owner to disconnect');
        $db->query('KILL CONNECTION ' . $id);
        $waitForUnlock();
    };
    $cliConnection = new mysqli(DB_HOST, DB_USER, $dbPassword, DB_NAME, DB_PORT);
    $cliConnection->query('SET SESSION wait_timeout = 2');
    $cliConnectionId = $cliConnection->thread_id;
    $cliLock = new UpgradeWizardCheckpoint($cliConnection);
    wizardTest($cliLock->acquireForCli(), 'Could not acquire the CLI lock with a short timeout');
    wizardTest((int) $cliConnection->query('SELECT @@SESSION.wait_timeout')->fetch_row()[0] >= 86400,
        'The CLI did not extend the lock connection idle timeout');
    sleep(4);
    $cliLock->requireLock();
    wizardTest($owner() === $cliConnectionId, 'The CLI lock connection did not survive the original timeout');

    // Let the server expire the connection once more, as a proxy could during a long subprocess.
    $cliConnection->query('SET SESSION wait_timeout = 2');
    sleep(4);
    wizardTest($owner() === null, 'The fixture connection did not expire');
    $cliLock->requireLock();
    $recovered = $owner();
    wizardTest($recovered !== null && $recovered !== $cliConnectionId, 'The CLI did not safely take the lock again');
    unset($cliLock);
    $waitForUnlock();

    foreach ([
        ['state' => array_replace($completed, ['phase' => 'manifest']), 'message' => 'web upgrade is unfinished'],
        ['state' => array_replace($completed, ['revision' => bin2hex(random_bytes(16))]), 'message' => 'web upgrade checkpoint changed'],
    ] as $case) {
        $cliLock = UpgradeWizardCheckpoint::connect();
        wizardTest($cliLock->acquireForCli(), 'Could not acquire the CLI lock for the checkpoint replay test');
        $killOwner();
        $store($case['state']);
        $failure = '';
        try {
            $cliLock->requireLock();
        } catch (RuntimeException $error) {
            $failure = $error->getMessage();
        }
        wizardTest(str_contains($failure, $case['message']), 'CLI recovery ignored changes to the web checkpoint');
        $waitForUnlock();
        $store($completed);
    }

    $cliLock = UpgradeWizardCheckpoint::connect();
    wizardTest($cliLock->acquireForCli(), 'Could not acquire the CLI lock before the competing request test');
    $killOwner();
    wizardTest((int) $db->execute_query('SELECT GET_LOCK(?, 5)', [$lockName])->fetch_row()[0] === 1,
        'The competing request could not claim the lock');
    try {
        $failure = '';
        try {
            $cliLock->requireLock();
        } catch (RuntimeException $error) {
            $failure = $error->getMessage();
        }
        wizardTest(str_contains($failure, 'Another upgrade request is running.') && $owner() === $db->thread_id,
            'CLI recovery ignored a competing upgrade request');
    } finally {
        $db->execute_query('SELECT RELEASE_LOCK(?)', [$lockName]);
    }
    $retryFailure = '';
    try {
        $cliLock->requireLock();
    } catch (RuntimeException $error) {
        $retryFailure = $error->getMessage();
    }
    wizardTest($retryFailure === $failure && $owner() === null, 'A failed recovery let the CLI enter automatic rollback');

    $installer = $root . '/public/install';
    $removedInstaller = $root . '/public/install-wizard-fixture';
    wizardTest(!file_exists($removedInstaller) && rename($installer, $removedInstaller), 'Could not stage installer removal in the fixture');
    try {
        $revert = new Process([PHP_BINARY, 'app/scripts/upgrade-cli.php', 'revert', '20000101T000000-00000000', '--yes'], $root);
        wizardTest($revert->run() === 2 && str_contains($revert->getOutput() . $revert->getErrorOutput(), 'Unknown run 20000101T000000-00000000'),
            'CLI revert could not reach its journal after the installer was removed');
    } finally {
        wizardTest(rename($removedInstaller, $installer), 'Could not restore the fixture installer directory');
    }

    require __DIR__ . '/../Fixtures/upgrade_cli_rollback_database.php';
    wizardTestCliRollback($root, $keyPath, $db);

    $passed = true;
    echo "Wizard recovery, shared locks and manual and automatic CLI rollback passed.\n";
} finally {
    if (is_file($signal)) {
        unlink($signal);
    }
    $holder?->stop();
    $peer?->stop();
    if (is_file($router)) {
        unlink($router);
    }
    if ($server !== null) {
        $server->stop();
        if (!$passed) {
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
