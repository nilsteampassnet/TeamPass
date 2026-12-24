<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (C) 2009-2026 Teampass.net
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Defuse\Crypto\Key;
use Symfony\Component\Process\Process;

/** Exercise the CLI against the disposable schema and instance key prepared by the wizard test. */
function wizardTestCliRollback(string $root, string $keyPath, mysqli $db): void
{
    require_once $root . '/app/sources/upgrade_cli.functions.php';

    $misc = prefixTable('misc');
    $items = prefixTable('items');
    $users = prefixTable('users');
    $newTable = prefixTable('rollback_fixture_new');
    $migrationTable = prefixTable('email_oauth_state');
    $legacySchema = '1792993330';
    $master = Key::loadFromAsciiSafeString((string) file_get_contents($keyPath));
    foreach (['teampass_version' => '3.2.3', 'teampass_version_full' => '3.2.3.3', 'teampass_schema_level' => $legacySchema,
        'upgrade_timestamp' => $legacySchema, 'maintenance_mode' => '1', 'path_to_files_folder' => TEAMPASS_STORAGE . '/files',
        'bck_script_passkey' => Crypto::encrypt(bin2hex(random_bytes(20)), $master)] as $name => $value) {
        DB::insertUpdate($misc, ['type' => 'admin', 'intitule' => $name, 'valeur' => $value], ['valeur' => $value]);
    }
    DB::update($users, ['pw' => Crypto::encrypt('synthetic-system-key', $master)], 'id = %i', TP_USER_ID);
    DB::update($items, ['label' => 'Before upgrade'], 'id = %i', 1);
    // This table was added by the 3.2.4 migration and is absent from the source release.
    DB::query('DROP TABLE IF EXISTS %b', $migrationTable);
    $csrf = $root . '/app/includes/libraries/csrfp/libs/csrfp.config.php';
    if (!is_file($csrf)) {
        copy($root . '/app/includes/libraries/csrfp/libs/csrfp.config.sample.php', $csrf);
    }
    $cli = static function (string ...$command) use ($root): Process {
        // "revert" takes no file check, so it does not accept the option either
        $skip = $command[0] === 'revert' ? [] : ['--skip-file-check'];
        $process = new Process([PHP_BINARY, $root . '/app/scripts/upgrade-cli.php', ...$command, ...$skip,
            '--yes', '--no-email', '--wait-tasks=0'], $root);
        $process->setTimeout(90);

        return $process;
    };
    $expectExit = static function (Process $process, int $code, string $description): void {
        wizardTest($process->run() === $code, $description . ': ' . $process->getOutput() . $process->getErrorOutput());
    };
    $assertRestored = static function () use ($items, $legacySchema, $newTable, $migrationTable): void {
        $state = tpUpgradeCliReadDbState();
        wizardTest($state['db_version_full'] === '3.2.3.3' && $state['db_schema_level'] === $legacySchema
            && $state['upgrade_timestamp'] === (int) $legacySchema && $state['maintenance_mode'] === '1',
            'Rollback did not restore the old release and leave maintenance enabled');
        $tables = tpUpgradeCliListTables(DB_PREFIX);
        wizardTest(DB::queryFirstField('SELECT label FROM %b WHERE id=1', $items) === 'Before upgrade'
            && !in_array($newTable, $tables, true) && !in_array($migrationTable, $tables, true) && !tpBackupRestoreIsInProgress(),
            'Rollback did not restore the saved data, remove the new table and release the hold');
    };

    $expectExit($cli('run'), 0, 'Fixture upgrade could not complete');
    wizardTest(in_array($migrationTable, tpUpgradeCliListTables(DB_PREFIX), true), 'Upgrade did not create its new table');
    $runId = tpUpgradeCliRunIds()[0];
    $run = tpUpgradeCliJournalLoad($runId);
    $archive = $run['backup']['file'];
    DB::update($items, ['label' => 'After upgrade'], 'id = %i', 1);
    DB::query('CREATE TABLE %b (id INT) ENGINE=InnoDB', $newTable);
    DB::query('CREATE TABLE rollback_fixture_outside_prefix (id INT) ENGINE=InnoDB');

    // Classic restore still revokes a token whose authorizing administrator loses access.
    $authorization = tpRestoreAuthorizationCreate(1, 'admin', $archive, '', basename($archive), 0, '', '', [], 3600, []);
    wizardTest($authorization['success'], 'Could not prepare a classic restore authorization');
    $classicRestore = new Process([PHP_BINARY, $root . '/app/scripts/restore.php', '--file', $archive,
        '--auth-token', $authorization['token'], '--force-disconnect'], $root);
    DB::update($users, ['disabled' => 1], 'id = %i', 1);
    $expectExit($classicRestore, 35, 'Classic restore accepted a disabled administrator');

    // A legacy upgrade token must go through the same administrator check.
    $legacy = tpRestoreAuthorizationCreate(0, 'upgrade-cli', $archive, '', basename($archive), 0, '', '',
        ['source' => 'upgrade_cli', 'run_id' => $runId], 3600, []);
    wizardTest($legacy['success'], 'Could not prepare a legacy upgrade authorization');
    $legacyRestore = new Process([PHP_BINARY, $root . '/app/scripts/restore.php', '--file', $archive,
        '--auth-token', $legacy['token'], '--force-disconnect'], $root);
    $expectExit($legacyRestore, 35, 'Classic restore skipped the administrator check for a legacy upgrade token');
    wizardTest(str_contains($legacyRestore->getErrorOutput(), 'The authorizing administrator is no longer eligible.'),
        'Classic restore did not report the normal administrator denial');

    $installer = $root . '/public/install';
    $removedInstaller = $root . '/public/install-wizard-fixture';
    wizardTest(!file_exists($removedInstaller) && rename($installer, $removedInstaller), 'Could not stage installer removal');
    try {
        $original = (string) file_get_contents($archive);
        file_put_contents($archive, 'Synthetic archive change', FILE_APPEND);
        $expectExit($cli('revert', $runId), 30, 'Rollback accepted a changed archive');
        file_put_contents($archive, $original);
        wizardTest(DB::queryFirstField('SELECT label FROM %b WHERE id=1', $items) === 'After upgrade'
            && !tpBackupRestoreIsInProgress(), 'Rejected archive changed application data or left a hold');

        $revert = $cli('revert', $runId);
        $db->query('LOCK TABLES ' . $items . ' READ');
        try {
            $revert->start();
            $deadline = microtime(true) + 15;
            while (!tpBackupRestoreIsInProgress() && $revert->isRunning() && microtime(true) < $deadline) {
                usleep(20000);
            }
            wizardTest(tpBackupRestoreIsInProgress() && $revert->isRunning(),
                'Rollback did not reach its persistent hold: ' . $revert->getOutput() . $revert->getErrorOutput());
            $taskLock = new BackgroundTaskLock(TASKS_LOCK_FILE);
            wizardTest(!$taskLock->acquire()
                && (int) $db->execute_query('SELECT IS_USED_LOCK(?)', [UpgradeWizardCheckpoint::lockName()])->fetch_row()[0] > 0
                && (int) $db->execute_query('SELECT IS_USED_LOCK(?)', [tpBackupDatabaseLockName()])->fetch_row()[0] > 0,
                'Rollback released an exclusion lock before finishing the import');
        } finally {
            $revert->stop(0, 9);
            $db->query('UNLOCK TABLES');
        }

        // Model the point where a terminated DDL import has already removed both settings and users.
        DB::query('SET SESSION FOREIGN_KEY_CHECKS=0');
        DB::query('DROP TABLE %b, %b', $misc, $users);
        DB::query('SET SESSION FOREIGN_KEY_CHECKS=1');
        wizardTest(!UpgradeWizardCheckpoint::connect()->acquire(), 'Wizard acquired the upgrade lock during a pending restore');
        $expectExit($cli('resume', $runId), 20, 'CLI upgrade resumed over a partial restore');
        $expectExit($cli('revert', '20000101T000000-00000000'), 20, 'Another run claimed the restore hold');

        // A failed retry should log the exception type and location, then leave the hold intact.
        $holdPath = tpBackupRestoreGuardPath();
        $originalHold = (string) file_get_contents($holdPath);
        $hold = json_decode($originalHold, true, 64, JSON_THROW_ON_ERROR);
        $wrongCandidate = Crypto::encrypt('synthetic-backup-key', Key::createNewRandomKey());
        try {
            Crypto::decrypt($wrongCandidate, $master);
            throw new RuntimeException('An unrelated key decrypted the fixture candidate');
        } catch (WrongKeyOrModifiedCiphertextException $exception) {
            $exceptionMessage = $exception->getMessage();
        }
        $hold['key_candidates'] = [$wrongCandidate];
        file_put_contents($holdPath, json_encode($hold, JSON_THROW_ON_ERROR));
        try {
            $failedRetry = $cli('revert', $runId);
            $expectExit($failedRetry, 50, 'Rollback accepted a key candidate from another instance');
            $runLog = (string) file_get_contents(tpUpgradeCliJournalLoad($runId)['log_file']);
            $pattern = '~Rollback stopped by ' . preg_quote(WrongKeyOrModifiedCiphertextException::class, '~')
                . ' at [\w.-]+\.php:[1-9][0-9]*~';
            foreach ([$failedRetry->getErrorOutput(), $runLog] as $diagnostic) {
                wizardTest(preg_match($pattern, $diagnostic) === 1 && !str_contains($diagnostic, $exceptionMessage),
                    'Rollback did not report a safe exception diagnostic');
            }
            wizardTest(tpBackupRestoreIsInProgress(), 'Failed retry removed the interrupted restore hold');
        } finally {
            file_put_contents($holdPath, $originalHold);
        }

        file_put_contents($archive, 'Synthetic archive change', FILE_APPEND);
        $expectExit($cli('revert', $runId), 30, 'Rollback resumed using a changed archive');
        wizardTest(tpBackupRestoreIsInProgress(), 'Rejected archive cleared the interrupted restore hold');
        file_put_contents($archive, $original);
        $expectExit($cli('revert', $runId), 40, 'Rollback could not finish from its persistent hold');
        $assertRestored();
        wizardTest(tpUpgradeCliJournalLoad($runId)['status'] === 'reverted'
            && DB::queryFirstField('SELECT COUNT(*) FROM rollback_fixture_outside_prefix') !== null,
            'Rollback lost its completion status or touched a table outside the installation prefix');
    } finally {
        wizardTest(rename($removedInstaller, $installer), 'Could not restore the fixture installer directory');
    }

    // A failing migration takes the same protected import path without reacquiring its task lock.
    $step = $installer . '/upgrade_run_3.2.3.php';
    $original = (string) file_get_contents($step);
    $failure = <<<'PHP'
<?php
require_once __DIR__ . '/../../app/sources/main.functions.php';
loadClasses('DB');
DB::update(prefixTable('items'), ['label' => 'Failed migration'], 'id = %i', 1);
DB::query('CREATE TABLE %b (id INT) ENGINE=InnoDB', prefixTable('rollback_fixture_new'));
echo '[{"finish":"0","error":"Synthetic migration failure"}]';
PHP;
    try {
        file_put_contents($step, $failure);
        $expectExit($cli('run'), 40, 'Automatic rollback did not restore the database after a migration failed');
        $assertRestored();
    } finally {
        file_put_contents($step, $original);
    }
}
