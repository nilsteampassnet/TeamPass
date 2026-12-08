<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (C) 2009-2026 Teampass.net
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use TeampassClasses\SessionManager\SessionManager;
use TeampassClasses\ConfigManager\ConfigManager;

require_once __DIR__ . '/restore_guard.php';

/** A database-backed checkpoint for the browser upgrade, tied to the plan that created it. */
final class UpgradeWizardCheckpoint
{
    public const CATEGORY_OPERATION = 'perform_nestedtree_categories_population_3.0.0.18';
    public const USERS_SCRIPT = 'upgrade_run_3.0.0_users.php';
    public const ROW = "type = 'upgrade' AND intitule = 'web_checkpoint'";

    private string $table;
    /** @var list<array{string, string}>|null */
    private ?array $manifest = null;
    private ?string $plan = null;
    private bool $recoverCliLock = false;
    private ?string $cliCheckpointRevision = null;
    private ?RuntimeException $lockFailure = null;

    /** A lock or checkpoint read also works after the installer has been removed. */
    public function __construct(private mysqli $db)
    {
        $this->table = '`' . str_replace('`', '``', prefixTable('misc')) . '`';
    }

    /** @return list<array{string, string}> Ordered web migration steps. */
    private function manifest(): array
    {
        return $this->manifest ??= require TEAMPASS_ROOT . '/public/install/upgrade_manifest.php';
    }

    private function plan(): string
    {
        if ($this->plan !== null) {
            return $this->plan;
        }
        $manifest = $this->manifest();
        $files = array_unique([...array_column($manifest, 0), 'upgrade_ajax.php', self::USERS_SCRIPT]);
        $hashes = [];
        foreach ($files as $file) {
            $hash = hash_file('sha256', TEAMPASS_ROOT . '/public/install/' . $file);
            if ($hash === false) {
                throw new RuntimeException('Cannot read the deployed upgrade plan');
            }
            $hashes[$file] = $hash;
        }
        return $this->plan = hash('sha256', json_encode([TP_VERSION, TP_VERSION_MINOR, UPGRADE_MIN_DATE, $manifest, $hashes], JSON_THROW_ON_ERROR));
    }

    /** Read or claim the same per-installation lock used by the command-line upgrade. */
    public static function lockName(): string
    {
        return 'tp-upgrade-' . substr(hash('sha256', DB_NAME . "\0" . DB_PREFIX), 0, 48);
    }

    /** Hold the lock until the checkpoint and the operation's final result have been recorded. */
    public function acquire(bool $resumeRestore = false): bool
    {
        $result = $this->query('SELECT GET_LOCK(?, 0)', [self::lockName()]);
        $value = $result instanceof mysqli_result ? $result->fetch_row()[0] ?? null : null;
        if ($value === null) {
            throw new RuntimeException('Cannot acquire the upgrade lock');
        }

        if ((int) $value !== 1) {
            return false;
        }
        if (!$resumeRestore && tpBackupRestoreIsInProgress()) {
            $this->query('SELECT RELEASE_LOCK(?)', [self::lockName()]);
            return false;
        }

        return true;
    }

    /** Protect long CLI operations and remember the web checkpoint before running them. */
    public function acquireForCli(bool $resumeRestore = false): bool
    {
        $this->extendIdleTimeout();
        if (!$this->acquire($resumeRestore)) {
            return false;
        }
        if ($resumeRestore && tpBackupRestoreIsInProgress()) {
            // The import may have replaced misc. The caller has validated the local restore hold.
            return true;
        }
        try {
            $this->cliCheckpointRevision = $this->completedCheckpointRevision();
        } catch (Throwable $error) {
            $this->db->close();
            throw $error;
        }
        $this->recoverCliLock = true;

        return true;
    }

    /** Check ownership before writing, recovering a dropped CLI connection when safe. */
    public function requireLock(): void
    {
        if ($this->lockFailure !== null) {
            throw $this->lockFailure;
        }
        try {
            $result = $this->query('SELECT IS_USED_LOCK(?) = CONNECTION_ID()', [self::lockName()]);
            if ($result instanceof mysqli_result && (int) ($result->fetch_row()[0] ?? 0) === 1) {
                return;
            }
        } catch (RuntimeException) {
            // A proxy can drop the connection and release its lock even with a long session timeout.
        }
        if ($this->recoverCliLock) {
            try {
                $this->reconnectCliLock();
                return;
            } catch (Throwable $error) {
                // A failed recovery must also stop the CLI's automatic rollback path.
                $this->lockFailure = new RuntimeException('The shared upgrade lock was lost: ' . $error->getMessage(), previous: $error);
                throw $this->lockFailure;
            }
        }
        throw new RuntimeException('The shared upgrade lock was lost. Check the database connection before resuming.');
    }

    private function extendIdleTimeout(): void
    {
        // MySQL 8.4 rejects the uncast GREATEST() result with error 1232.
        if ($this->db->query('SET SESSION wait_timeout = CAST(GREATEST(@@SESSION.wait_timeout, 86400) AS UNSIGNED)') === false) {
            throw new RuntimeException('Cannot extend the idle timeout for the shared upgrade lock.');
        }
    }

    private function completedCheckpointRevision(): ?string
    {
        $state = $this->read();
        if ($state !== null && $state['phase'] !== 'complete') {
            throw new RuntimeException('A web upgrade is unfinished. Complete it in the wizard. Use "Restart from the first script" if review is required, or restore the pre-upgrade backup. See docs/install/upgrade.md.');
        }

        return $state['revision'] ?? null;
    }

    private function reconnectCliLock(): void
    {
        $previous = $this->db;
        $this->db = self::openDatabaseConnection();
        try {
            $this->extendIdleTimeout();
            if (!$this->acquire()) {
                throw new RuntimeException('Another upgrade request is running.');
            }
            if ($this->completedCheckpointRevision() !== $this->cliCheckpointRevision) {
                throw new RuntimeException('The web upgrade checkpoint changed. Check the current upgrade state before resuming.');
            }
        } catch (Throwable $error) {
            $this->db->close();
            $this->db = $previous;
            throw $error;
        }
        $previous->close();
    }

    /** Read the checkpoint, refusing ambiguous or unreadable state. */
    public function read(): ?array
    {
        $result = $this->db->query("SELECT valeur FROM {$this->table} WHERE " . self::ROW . ' LIMIT 2');
        if (!$result instanceof mysqli_result || $result->num_rows > 1) {
            throw new RuntimeException('Cannot read a unique upgrade checkpoint');
        }
        $row = $result->fetch_row();
        if ($row === null) {
            return null;
        }
        $state = json_decode($row[0], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || !is_string($state['plan'] ?? null) || !is_string($state['revision'] ?? null)
            || !is_string($state['phase'] ?? null) || !is_int($state['index'] ?? null)
            || !is_int($state['batch'] ?? null) || !is_int($state['start'] ?? null)
            || !is_int($state['attempts'] ?? null)
            || !is_int($state['usersToNotify'] ?? null) || !is_bool($state['usersDone'] ?? null)
            || !is_bool($state['pending'] ?? null) || !is_string($state['session'] ?? null)
            || !in_array($state['maintenance'] ?? null, ['', '0', '1'], true)) {
            throw new RuntimeException('Invalid upgrade checkpoint');
        }

        return $state;
    }

    /** Persist only workflow metadata under the lock, including on legacy tables without a unique key. */
    public function save(array $state, bool $insert = false): void
    {
        $sql = $insert ? "INSERT INTO {$this->table} (type, intitule, valeur) VALUES ('upgrade', 'web_checkpoint', ?)"
            : "UPDATE {$this->table} SET valeur = ? WHERE " . self::ROW;
        if ($this->query($sql, [json_encode($state, JSON_THROW_ON_ERROR)]) !== 1) {
            throw new RuntimeException('Cannot save the upgrade checkpoint');
        }
    }

    /** Create a checkpoint before the first prepare write and retain the original maintenance mode. */
    public function prepare(string $maintenance, bool $legacy): array
    {
        $engine = $this->query(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [prefixTable('misc')]
        );
        if (!$engine instanceof mysqli_result || ($engine->fetch_row()[0] ?? null) !== 'InnoDB') {
            self::stop(409, 'The settings table must use InnoDB for a resumable upgrade.');
        }
        return [
            'plan' => $this->plan(),
            'revision' => bin2hex(random_bytes(16)),
            'phase' => 'prepare',
            'index' => 0,
            'batch' => 1,
            'start' => 0,
            'attempts' => 0,
            'usersToNotify' => 0,
            'usersDone' => false,
            'pending' => false,
            'session' => $legacy ? self::sessionMarker() : '',
            'maintenance' => $maintenance,
        ];
    }

    /** Check that both the deployed plan and any required legacy session still match. */
    public function compatible(array $state): bool
    {
        return hash_equals($this->plan(), $state['plan'])
            && ($state['phase'] === 'complete' || $state['session'] === '' || hash_equals($state['session'], self::sessionMarker()));
    }

    /** A non-secret marker avoids storing the session identifier itself with the database. */
    private static function sessionMarker(): string
    {
        return hash('sha256', session_id());
    }

    /** Describe the only next operation the server will accept. */
    public function step(array $state): array
    {
        return match ($state['phase']) {
            'prepare' => ['upgrade_ajax.php', 'step2'],
            'conversion' => ['upgrade_ajax.php', 'step3'],
            'manifest' => $this->manifest()[$state['index']] ?? ['', 'unknown migration'],
            'categories' => ['upgrade_ajax.php', self::CATEGORY_OPERATION],
            'users', 'users_active' => [self::USERS_SCRIPT, 'user migration'],
            'finalize' => ['upgrade_ajax.php', 'step5'],
            'complete' => ['', ''],
            default => throw new RuntimeException('Invalid upgrade phase'),
        };
    }

    /** Publish a read-only status. A legacy flow must retain its own response and session. */
    public function status(array $state): array
    {
        $compatible = $this->compatible($state);
        [$file, $operation] = $compatible ? $this->step($state) : ['', 'checkpoint from another plan or session'];
        $review = !$compatible || ($file === '' && $state['phase'] !== 'complete')
            || ($state['pending'] && !$this->canReplay($state)) || $state['phase'] === 'users_active';

        return [
            'state' => $review ? 'review' : 'ready',
            'phase' => $state['phase'],
            'revision' => $review ? '' : $state['revision'],
            'restartRevision' => $review || $state['phase'] === 'complete' ? $state['revision'] : '',
            'file' => $file,
            'operation' => $operation,
            'index' => $state['index'],
            'start' => $state['start'],
            'batch' => $state['batch'],
            'total' => count($this->manifest()),
        ];
    }

    /** Advance only after a verified operation response; issue a new revision for every batch. */
    public function advance(array $state, string $phase, ?int $next = null): array
    {
        if ($phase === 'manifest' && $state['phase'] === 'manifest') {
            if ($next === null) {
                ++$state['index'];
                $state['batch'] = 1;
                $state['start'] = 0;
                if ($state['index'] === count($this->manifest())) {
                    $phase = 'categories';
                }
            } else {
                ++$state['batch'];
                $state['start'] = $next;
            }
        }
        $state['phase'] = $phase;
        $state['pending'] = false;
        $state['attempts'] = 0;
        $state['revision'] = bin2hex(random_bytes(16));
        $this->save($state);

        return $state;
    }

    /** Check the session and CSRF token shared by the authenticated wizard pages. */
    public static function authorize(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        SessionManager::getSession();
        $token = $_SESSION['upgrade_csrf'] ?? '';
        $submitted = $_POST['upgrade_csrf'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SESSION['user_granted'] ?? '') !== '1'
            || !is_string($token) || $token === '' || !is_string($submitted) || !hash_equals($token, $submitted)) {
            self::stop(403, 'The upgrade session is invalid. Sign in to the upgrade wizard again.');
        }
    }

    /**
     * Sign a probe for the busy state, which must be readable while PHP has locked
     * the encrypted session. Detailed status and every write still require the session.
     */
    public static function statusProof(): string
    {
        $token = $_SESSION['upgrade_csrf'] ?? '';
        if (($_SESSION['user_granted'] ?? '') !== '1' || !is_string($token) || $token === '' || session_id() === '') {
            return '';
        }
        $expires = time() + 86400;

        return $expires . '.' . self::signStatusProof(session_id(), $token, (string) $expires);
    }

    /** Validate the probe against the original session cookie without opening the session. */
    public static function authorizeStatusProbe(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        $sessionId = $_COOKIE[session_name()] ?? '';
        $token = $_POST['upgrade_csrf'] ?? '';
        $proof = $_POST['upgrade_status_proof'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($sessionId) || $sessionId === ''
            || !is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || !is_string($proof) || preg_match('/\A([0-9]{10})\.([a-f0-9]{64})\z/', $proof, $parts) !== 1
            || (int) $parts[1] < time()
            || !hash_equals(self::signStatusProof($sessionId, $token, $parts[1]), $parts[2])) {
            self::stop(403, 'The upgrade session is invalid. Sign in to the upgrade wizard again.');
        }
    }

    private static function signStatusProof(string $sessionId, string $token, string $expires): string
    {
        $key = file_get_contents(TEAMPASS_SECRETS . '/' . SECUREFILE);
        if ($key === false || $key === '') {
            throw new RuntimeException('Cannot read the upgrade status signing key');
        }

        return hash_hmac('sha256', "teampass-upgrade-status\0" . $sessionId . "\0" . $token . "\0" . $expires, $key);
    }

    /** Open a checkpoint connection for a write authorized by the current installer session. */
    public static function connectAuthorized(): self
    {
        self::authorize();

        return self::connect();
    }

    /** Use a separate connection so legacy scripts can close theirs before reporting success. */
    public static function connect(): self
    {
        return new self(self::openDatabaseConnection());
    }

    private static function openDatabaseConnection(): mysqli
    {
        $db = new mysqli(DB_HOST, DB_USER, defuseReturnDecrypted(DB_PASSWD), DB_NAME, (int) DB_PORT);
        $db->set_charset(DB_ENCODING);
        $db->autocommit(true);

        return $db;
    }

    /** Stop the request with a generic diagnostic and no response body from the migration script. */
    public static function stop(int $status, string $message, ?string $code = null): never
    {
        http_response_code($status);
        $response = ['error' => $message];
        if ($code !== null) {
            $response['code'] = $code;
        }
        echo json_encode([$response], JSON_THROW_ON_ERROR);
        exit;
    }

    /** @param list<string> $parameters SQL parameter values. */
    private function query(string $sql, array $parameters): mysqli_result|int
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Cannot prepare the upgrade checkpoint query');
        }
        try {
            if (!$statement->execute($parameters)) {
                throw new RuntimeException('Cannot execute the upgrade checkpoint query');
            }
            if ($statement->field_count === 0) {
                return $statement->affected_rows;
            }
            $result = $statement->get_result();
            if ($result === false) {
                throw new RuntimeException('Cannot read the upgrade checkpoint result');
            }

            return $result;
        } finally {
            $statement->close();
        }
    }

    /** Atomically claim the expected revision and record a possible write before running the script. */
    public function claim(string $file, string $operation, bool $confirmUsers = false): array
    {
        if (!$this->acquire()) {
            self::stop(409, 'An upgrade or database restore is in progress.');
        }
        $state = $this->read();
        $revision = $_POST['revision'] ?? '';
        if ($state === null || !$this->compatible($state) || !is_string($revision)
            || !hash_equals($state['revision'], $revision) || $this->step($state) !== [$file, $operation]
            || ($state['pending'] && !$this->canReplay($state))) {
            self::stop(409, 'This operation does not match the current upgrade checkpoint.');
        }
        if ($state['phase'] === 'manifest' && (($_POST['start'] ?? '') !== (string) $state['start']
            || ($_POST['nb'] ?? '') !== '1000' || ($_POST['total'] ?? '') !== (string) $state['start'])) {
            self::stop(409, 'This batch does not match the current upgrade checkpoint.');
        }
        if ($operation === 'user migration') {
            $step = $_POST['step'] ?? '';
            $allowed = $confirmUsers ? $state['phase'] === 'users_active' && $state['usersDone']
                : !$state['usersDone'] && ($state['phase'] === 'users' ? $step === 'step1'
                    : in_array($step, ['step1', 'step2', 'step3', 'step4', 'step5', 'step6', 'send_pwd_by_email'], true));
            if (!$allowed) {
                self::stop(409, 'The user migration has not reached this step.');
            }
        }
        if ($state['session'] !== '' && ($operation === 'user_id' || ($operation === 'user migration'
            && !$confirmUsers && ($_POST['step'] ?? '') !== 'send_pwd_by_email'))) {
            $info = $_POST['info'] ?? '';
            $decoded = is_string($info) ? base64_decode($info, true) : false;
            $credentials = $decoded === false ? null : json_decode($decoded, true);
            if (!is_array($credentials) || !is_string($credentials[1] ?? null) || $credentials[1] === ''
                || (int) ($credentials[2] ?? 0) !== (int) ($_SESSION['user_id'] ?? -1)) {
                self::stop(409, 'Return to the original legacy upgrade page to continue.');
            }
        }
        $state['pending'] = true;
        ++$state['attempts'];
        $this->save($state);

        return $state;
    }

    /** Verify the prerequisites for one replay of the audited, additive 3.2.4 script. */
    private function canReplay(array $state): bool
    {
        if ($state['phase'] !== 'manifest' || $state['attempts'] !== 1
            || $this->step($state) !== ['upgrade_run_3.2.4.php', 'user_id']) {
            return false;
        }

        // The script preserves existing settings with INSERT IGNORE and adds missing schema
        // objects. Check the uniqueness it relies on and reject an incompatible OAuth2 layout.
        $keys = $this->query(
            'SELECT COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            [prefixTable('misc'), 'uk_type_intitule']
        );
        if (!$keys instanceof mysqli_result) {
            return false;
        }
        $settingsKey = $keys->fetch_all(MYSQLI_NUM);
        if (count($settingsKey) !== 2 || $settingsKey[0][0] !== 'type' || $settingsKey[1][0] !== 'intitule'
            || (int) $settingsKey[0][1] !== 0 || $settingsKey[0][2] !== null || $settingsKey[1][2] !== null) {
            return false;
        }
        $columns = $this->query(
            'SELECT COLUMN_TYPE, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [prefixTable('users'), 'oauth2_identity']
        );
        $indexes = $this->query(
            'SELECT COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [prefixTable('users'), 'oauth2_identity']
        );
        if (!$columns instanceof mysqli_result || !$indexes instanceof mysqli_result) {
            return false;
        }
        $column = $columns->fetch_row();
        if ($column === null) {
            return $indexes->num_rows === 0;
        }
        if ($column !== ['char(64)', 'ascii_bin', 'YES']) {
            return false;
        }
        $index = $indexes->fetch_row();

        return $index === null || ($indexes->num_rows === 1 && $index[0] === 'oauth2_identity'
            && (int) $index[1] === 0 && $index[2] === null);
    }

    /** Verify version writes and record completion with the maintenance change in one transaction. */
    private function finish(array $state): array
    {
        $this->db->begin_transaction();
        try {
            $result = $this->db->query("SELECT intitule, valeur FROM {$this->table} WHERE type = 'admin'
                AND intitule IN ('teampass_version', 'teampass_version_full', 'teampass_schema_level')");
            if (!$result instanceof mysqli_result || $result->num_rows !== 3) {
                throw new RuntimeException('Cannot verify the database version');
            }
            $version = array_column($result->fetch_all(MYSQLI_ASSOC), 'valeur', 'intitule');
            if (($version['teampass_version'] ?? '') !== TP_VERSION
                || ($version['teampass_version_full'] ?? '') !== TP_VERSION . '.' . TP_VERSION_MINOR
                || ($version['teampass_schema_level'] ?? '') !== (string) UPGRADE_MIN_DATE) {
                throw new RuntimeException('Database version does not match the upgrade target');
            }
            if ($state['maintenance'] !== '') {
                $this->query("UPDATE {$this->table} SET valeur = ? WHERE type = 'admin' AND intitule = 'maintenance_mode'", [$state['maintenance']]);
            }
            $updated = $this->advance($state, 'complete');
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
        ConfigManager::invalidateCache();
        $_SESSION['setup_permissions_ready'] = 'upgrade';
        unset($_SESSION['setup_permissions_csrf']);

        return $updated;
    }

    /** Observe completion after legacy scripts return or exit, while the upgrade lock is still held. */
    public function track(array $state, string $successPhase, bool $batch = false): void
    {
        ignore_user_abort(true);
        ob_start();
        $level = ob_get_level();
        register_shutdown_function(function () use ($state, $successPhase, $batch, $level): void {
            $fatal = error_get_last();
            if (ob_get_level() !== $level || ($fatal !== null && in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true))
                || (int) http_response_code() >= 400) {
                return;
            }
            $response = json_decode((string) ob_get_contents(), true);
            if (!is_array($response) || count($response) !== 1 || ($response[0]['error'] ?? null) !== '') {
                [$file, $operation] = $this->step($state);
                error_log('TeamPass could not confirm upgrade step ' . $file . ' (' . $operation . ', batch ' . $state['batch'] . ')');
                return;
            }
            $next = null;
            if ($batch) {
                $finish = $response[0]['finish'] ?? null;
                // Some historical scripts concatenate a boolean false into the envelope.
                if (!in_array($finish, ['', '0', '1'], true)) {
                    return;
                }
                if ($finish !== '1') {
                    $cursor = $response[0]['next'] ?? null;
                    if (!is_string($cursor) || ($cursor !== '' && !ctype_digit($cursor))) {
                        return;
                    }
                    $next = (int) $cursor;
                }
            } elseif ($successPhase === 'users_active') {
                $userStep = $_POST['step'] ?? '';
                if ($userStep === 'send_pwd_by_email') {
                    if (($response[0]['finish'] ?? null) !== '1' || $state['usersToNotify'] < 1) {
                        return;
                    }
                    --$state['usersToNotify'];
                    $state['usersDone'] = $state['usersToNotify'] === 0;
                } elseif (($response[0]['finish'] ?? null) !== '0') {
                    return;
                } elseif ($userStep === 'step1' && ($response[0]['data'] ?? '') !== '') {
                    ++$state['usersToNotify'];
                } elseif ($userStep === 'step1' && ($response[0]['next'] ?? null) === 'step2') {
                    $state['usersDone'] = $state['usersToNotify'] === 0;
                }
            }
            try {
                $updated = $successPhase === 'complete' ? $this->finish($state) : null;
                if (session_status() === PHP_SESSION_ACTIVE && !session_write_close()) {
                    throw new RuntimeException('Could not write the upgrade session');
                }
                $updated ??= $this->advance($state, $successPhase, $next);
                $response[0]['checkpoint'] = $this->status($updated);
                // Only the successful caller can advance a legacy user migration.
                if ($successPhase === 'users_active') {
                    $response[0]['checkpoint']['revision'] = $updated['revision'];
                }
                $body = json_encode($response, JSON_THROW_ON_ERROR);
                ob_clean();
                echo $body;
            } catch (Throwable $error) {
                ob_clean();
                http_response_code(500);
                error_log('TeamPass upgrade checkpoint write failed: ' . get_class($error) . ': ' . $error->getMessage());
                echo '[{"error":"Could not confirm the upgrade checkpoint."}]';
            }
        });
    }
}
