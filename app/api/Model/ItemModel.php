<?php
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
 * @version    API
 *
 * @file      ItemModel.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\NestedTree\NestedTree;
use TeampassClasses\ConfigManager\ConfigManager;
use voku\helper\AntiXSS;

require_once __DIR__ . '/../../sources/renewal_logic.php';
require_once __DIR__ . '/../../sources/item_addresses.php';
require_once __DIR__ . '/ItemEditionModel.php';

class ItemModel
{
    /**
     * Message returned when the current item password cannot be recovered.
     * Both causes are actionable by the client: the sharekey may not have been
     * distributed yet by the background fan-out, or it may need a repair.
     */
    private const PASSWORD_RECOVERY_ERROR = 'The current item password cannot be decrypted. '
        . 'Retry once its encryption keys have been distributed to your account, '
        . 'or ask an administrator to run the encryption keys repair task.';

    /**
     * Per-request memo of the current cleartext password recovered for an update.
     *
     * Recovering it costs one RSA-4096 decryption, and the LAPR ownership guard and
     * the password-history block both need it on the same item within one request.
     *
     * @var array{item_id: int, password: string}|null
     */
    private ?array $currentPasswordMemo = null;

    /**
     * Get the list of items to return
     *
     * @param string $sqlExtra WHERE clause, may contain MeekroDB placeholders (%s, ...)
     * @param integer $limit
     * @param string $userPrivateKey
     * @param integer $userId
     * @param bool $showItem Kept for caller compatibility — access is now logged on every path
     * @param integer $offset Pagination offset — only applied when a limit is set
     * @param array $sqlParams Values bound to the placeholders in $sqlExtra, in order
     * @param array|null $settings Request settings when available
     *
     * @return array
     */
    public function getItems(
        string $sqlExtra,
        int $limit,
        string $userPrivateKey,
        int $userId,
        bool $showItem = false,
        int $offset = 0,
        array $sqlParams = [],
        ?array $settings = null
    ): array {
        // Fetch user's public key (migration-aware decryption) once.
        $userPublicKey = '';
        $userRoles = '';
        $userKeyRow = DB::queryFirstRow(
            'SELECT public_key, admin FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
        if ($userKeyRow !== null) {
            $userPublicKey = (string) $userKeyRow['public_key'];
        }
        // Administrators never read item content: stop before any sharekey is opened.
        // This is the payload choke point of item/get, item/inFolders and item/changes.
        if ((int) ($userKeyRow['admin'] ?? 0) === 1) {
            return [];
        }
        // Roles (field visibility) live in the dedicated users_roles table; the
        // ';'-separated 'fonction_id' exposed elsewhere (api/index.php, core.php) is a
        // derived GROUP_CONCAT alias, not a physical column on the users table.
        // Every source counts, as in the web interface: manual, LDAP and OAuth2 groups.
        $userRolesRow = DB::queryFirstRow(
            'SELECT GROUP_CONCAT(DISTINCT role_id ORDER BY role_id SEPARATOR ";") AS fonction_id
             FROM ' . prefixTable('users_roles') . ' WHERE user_id = %i',
            $userId
        );
        $userRoles = $userRolesRow !== null ? (string) ($userRolesRow['fonction_id'] ?? '') : '';

        // Load settings once to know whether custom fields are enabled
        $settings ??= (new ConfigManager())->getAllSettings();
        $itemExtraFields = (int) ($settings['item_extra_fields'] ?? 0) === 1;

        // Item-level restriction (items.restricted_to / restriction_to_roles). Applied here
        // rather than in each controller because every API read path funnels through this
        // method: item/get, item/inFolders and item/changes. Neither folder membership nor the
        // presence of a sharekey expresses the restriction — restricting an item leaves the
        // excluded user's sharekey in place — so without this the API returned the plaintext
        // password of an item the web refused to open (GHSA-gxc6-rgv6-wx99).
        $folderAccessModel = new FolderAccessModel();
        $itemRestrictionSql = $folderAccessModel->getItemRestrictionSqlConstraint('i', $userId);

        // Get items
        $rows = DB::query(
            "SELECT i.id, i.label, i.description, i.pw, i.pw_iv, i.url, i.id_tree, i.login, i.email,
                i.viewed_no, i.fa_icon, i.inactif, i.perso, i.favicon_url, i.anyone_can_modify,
                i.revision, i.revision_changed_at, i.renewal_period,
                t.title as folder_label,
                io.secret as otp_secret,
                io.algorithm as otp_algorithm,
                io.digits as otp_digits,
                io.period as otp_period,
                (SELECT GROUP_CONCAT(tg.tag SEPARATOR ', ') 
                 FROM " . prefixTable('tags') . " AS tg 
                 WHERE tg.item_id = i.id) as tags
            FROM " . prefixTable('items') . " AS i
            LEFT JOIN " . prefixTable('nested_tree') . " AS t ON (t.id = i.id_tree)
            LEFT JOIN " . prefixTable('items_otp') . " AS io ON (io.item_id = i.id)".
            $sqlExtra . $itemRestrictionSql .
            " ORDER BY i.id ASC" .
            ($limit > 0 ? " LIMIT " . ($offset > 0 ? $offset . ", " : "") . $limit : ''),
            ...$sqlParams
        );
        
        $ret = [];
        foreach ($rows as $row) {
            // An item without a password has no sharekey and never will: clearing the password
            // deletes them. It is complete as it is. Skipping it made item/changes wait for a
            // key that never comes, which froze the caller's cursor. Access does not rest on
            // the sharekey: the caller's folder scope and the restriction above both apply.
            $pwd = '';
            if (empty($row['pw']) === false) {
                $userKey = DB::queryFirstRow(
                    'SELECT share_key, increment_id
                    FROM ' . prefixTable('sharekeys_items') . '
                    WHERE user_id = %i AND object_id = %i',
                    $userId,
                    $row['id']
                );
                if ($userKey === null) {
                    // The sharekey is still being distributed: this item is not readable yet
                    continue;
                }

                // Get password (migration-aware: upgrades phpseclib v1 sharekeys to v3 on access)
                try {
                    $pwd = base64_decode(
                        (string) doDataDecryption(
                            $row['pw'],
                            decryptUserObjectKeyWithMigration(
                                $userKey['share_key'],
                                $userPrivateKey,
                                $userPublicKey,
                                (int) $userKey['increment_id'],
                                'sharekeys_items'
                            ),
                            (string) ($row['pw_iv'] ?? '')
                        )
                    );
                } catch (Exception $e) {
                    error_log('[API] ItemModel::getItems decryption error for item ' . $row['id'] . ': ' . $e->getMessage());
                    // Skip this item — decryption failed (e.g. legacy sharekey not yet migrated)
                    continue;
                }
            }
            

            // get path to item
            $tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');
            $arbo = $tree->getPath($row['id_tree'], false);
            $path = '';
            foreach ($arbo as $elem) {
                if (empty($path) === true) {
                    $path = htmlspecialchars(stripslashes(html_entity_decode($elem->title, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES);
                } else {
                    $path .= '/' . htmlspecialchars(stripslashes(html_entity_decode($elem->title, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES);
                }
            }

            // Get TOTP
            if (empty($row['otp_secret']) === false) {
                $decryptedTotp = cryption(
                    $row['otp_secret'],
                    '',
                    'decrypt'
                );
                $row['otp_secret'] = $decryptedTotp['string'];
            }

            // Custom fields attached to this item (only if the feature is enabled)
            $itemFields = $itemExtraFields === true
                ? $this->getItemCustomFields((int) $row['id'], (int) $row['id_tree'], $userId, $userPrivateKey, $userPublicKey, $userRoles)
                : [];

            array_push(
                $ret,
                [
                    'id' => (int) $row['id'],
                    'revision' => (int) $row['revision'],
                    'revision_changed_at' => $row['revision_changed_at'] === null
                        ? null
                        : (int) $row['revision_changed_at'],
                    'label' => $row['label'],
                    'description' => $row['description'],
                    'pwd' => $pwd,
                    'url' => $row['url'],
                    'login' => $row['login'],
                    'email' => $row['email'],
                    'viewed_no' => (int) $row['viewed_no'],
                    'fa_icon' => $row['fa_icon'],
                    'inactif' => (int) $row['inactif'],
                    'perso' => (int) $row['perso'],
                    'id_tree' => (int) $row['id_tree'],
                    'folder_label' => $row['folder_label'],
                    'path' => empty($path) === true ? '' : $path,
                    'totp' => $row['otp_secret'],
                    'totp_algorithm' => empty($row['otp_algorithm']) === false
                        ? (string) $row['otp_algorithm']
                        : ITEM_TOTP_DEFAULT_ALGORITHM,
                    'totp_digits' => empty($row['otp_digits']) === false
                        ? (int) $row['otp_digits']
                        : ITEM_TOTP_DEFAULT_DIGITS,
                    'totp_period' => empty($row['otp_period']) === false
                        ? (int) $row['otp_period']
                        : ITEM_TOTP_DEFAULT_PERIOD,
                    'favicon_url' => $row['favicon_url'],
                    'tags' => $row['tags'],
                    'anyone_can_modify' => $row['anyone_can_modify'],
                    'renewal_period' => (int) $row['renewal_period'],
                    'fields' => $itemFields,
                ]
            );

            // Audit trail: the decrypted password is returned to the client, so log the
            // access for every lookup path (id, label, description, inFolders) — not only
            // get-by-id. logItems() tags API context (tp_src=api) and dedupes within 5s.
            logItems(
                [],
                (int) $row['id'],
                $row['label'] ?? '',
                (int) $userId,
                'at_shown',
                ''
            );
        }

        return $ret;
    }
    //end getItems()

    /**
     * Count items matching a WHERE clause — pagination total (X-Total-Count).
     *
     * The count is taken before the per-item sharekey filtering performed in
     * getItems(): it is the number of matching items in accessible folders,
     * not the number of items the user can currently decrypt.
     *
     * @param string $sqlExtra WHERE clause referencing the 'i' items alias only,
     *                         may contain MeekroDB placeholders (%s, ...)
     * @param array $sqlParams Values bound to the placeholders in $sqlExtra, in order
     * @param int|null $userId Current user; when given, the same item-level restriction
     *                         predicate getItems() applies is counted too, so the total
     *                         cannot advertise items the caller is restricted from
     *
     * @return int
     */
    public function countItems(string $sqlExtra, array $sqlParams = [], ?int $userId = null): int
    {
        $itemRestrictionSql = '';
        if ($userId !== null) {
            $folderAccessModel = new FolderAccessModel();
            $itemRestrictionSql = $folderAccessModel->getItemRestrictionSqlConstraint('i', $userId);
        }

        return (int) DB::queryFirstField(
            'SELECT COUNT(*) FROM ' . prefixTable('items') . ' AS i ' . $sqlExtra . $itemRestrictionSql,
            ...$sqlParams
        );
    }
    //end countItems()

    /**
     * Bounds of the change journal.
     *
     * The lowest revision still stored tells whether a client cursor is old enough to have
     * lost entries to retention; the highest is the cursor a full resynchronization adopts.
     *
     * @return array{min: int|null, max: int} Null min when the journal is empty
     */
    public function getRevisionBounds(): array
    {
        $row = DB::queryFirstRow(
            'SELECT MIN(revision) AS min_revision, MAX(revision) AS max_revision
            FROM ' . prefixTable('items_revisions')
        );

        if ($row === null || $row['min_revision'] === null) {
            return ['min' => null, 'max' => 0];
        }

        return [
            'min' => (int) $row['min_revision'],
            'max' => (int) $row['max_revision'],
        ];
    }
    //end getRevisionBounds()

    /**
     * Changes a client must apply to its cache since a given cursor.
     *
     * The journal is the scan target — not the items table — because it is the only place
     * where an item that was hard deleted, or that left the caller's folders, still leaves
     * a trace. Items are joined afterwards to resolve what the caller can currently read.
     *
     * @param int    $since             Client cursor, exclusive
     * @param int    $limit             Maximum journal entries scanned
     * @param string $journalScopeSql   Scope clause on the journal alias 'r', starting with AND
     * @param string $itemVisibilitySql Access clause on the items alias 'i', starting with AND
     * @param string $userPrivateKey    Caller private key, to decrypt the payloads
     * @param int    $userId            Caller id
     *
     * @return array{cursor: int, has_more: bool, changed: array, removed: array}
     */
    public function getItemChanges(
        int $since,
        int $limit,
        string $journalScopeSql,
        string $itemVisibilitySql,
        string $userPrivateKey,
        int $userId
    ): array {
        // 1. Scan the journal window.
        $journalRows = DB::query(
            'SELECT r.revision, r.item_id, r.action, r.changed_at
            FROM ' . prefixTable('items_revisions') . ' AS r
            WHERE r.revision > %i' . $journalScopeSql . '
            ORDER BY r.revision ASC
            LIMIT %i',
            $since,
            $limit
        );

        $scannedRevisions = array_map(static fn (array $row): int => (int) $row['revision'], $journalRows);
        $hasMore = count($journalRows) >= $limit;

        if ($journalRows === []) {
            return [
                'cursor' => $since,
                'has_more' => false,
                'changed' => [],
                'removed' => [],
            ];
        }

        // 2. One entry per item: three edits since the cursor are one download.
        $winners = itemRevisionDedupeScan($journalRows);
        $candidateIds = array_keys($winners);

        // 3. Resolve the current state. Two queries: what the caller can read, and what
        //    still exists at all — the difference tells a purge from a lost access.
        $visibleItemIds = [];
        $deletedItemIds = [];
        $readableRows = DB::query(
            'SELECT i.id, i.deleted_at
            FROM ' . prefixTable('items') . ' AS i
            WHERE i.id IN %li' . $itemVisibilitySql,
            $candidateIds
        );
        foreach ($readableRows as $row) {
            $visibleItemIds[(int) $row['id']] = true;
            if (empty($row['deleted_at']) === false) {
                $deletedItemIds[(int) $row['id']] = true;
            }
        }

        $existingItemIds = [];
        $existingRows = DB::query(
            'SELECT id FROM ' . prefixTable('items') . ' WHERE id IN %li',
            $candidateIds
        );
        foreach ($existingRows as $row) {
            $existingItemIds[(int) $row['id']] = true;
        }

        // 4. Classify.
        $removed = [];
        $toDeliver = [];
        foreach ($winners as $itemId => $row) {
            $verdict = itemRevisionClassifyScanRow(
                (int) $itemId,
                $visibleItemIds,
                isset($existingItemIds[(int) $itemId]),
                isset($deletedItemIds[(int) $itemId])
            );

            if ($verdict['classification'] === 'removed') {
                $removed[] = [
                    'id' => (int) $itemId,
                    'revision' => (int) $row['revision'],
                    'revision_changed_at' => (int) $row['changed_at'],
                    'reason' => $verdict['reason'],
                ];
                continue;
            }

            $toDeliver[(int) $itemId] = (int) $row['revision'];
        }

        // 5. Materialize the payloads, reusing the very code path item/get uses so the feed
        //    stays byte-consistent with it: sharekeys, custom fields, TOTP and audit log.
        $changed = [];
        if ($toDeliver !== []) {
            $changed = $this->getItems(
                'WHERE i.id IN %li' . $itemVisibilitySql,
                0,
                $userPrivateKey,
                $userId,
                false,
                0,
                [array_keys($toDeliver)]
            );

            // The journal winner defines the cursor contract. A concurrent later update may
            // already be visible in items, so explicitly keep the revision/timestamp pair from
            // the winning journal row scanned by this page.
            foreach ($changed as &$item) {
                $changedItemId = (int) $item['id'];
                if (isset($winners[$changedItemId]) === true) {
                    $item['revision'] = (int) $winners[$changedItemId]['revision'];
                    $item['revision_changed_at'] = (int) $winners[$changedItemId]['changed_at'];
                }
            }
            unset($item);
        }

        // 6. An item whose sharekeys are still being distributed cannot be handed over yet.
        //    Its revision must hold the cursor back, or the client would never see it.
        $delivered = [];
        foreach ($changed as $item) {
            $delivered[(int) $item['id']] = true;
        }
        $undeliverable = [];
        foreach ($toDeliver as $itemId => $revision) {
            if (isset($delivered[$itemId]) === false) {
                $undeliverable[] = $revision;
            }
        }

        $cursor = itemRevisionResolveCursor($since, $scannedRevisions, $undeliverable);

        // Entries held back are offered again on the next call.
        if ($undeliverable !== []) {
            $hasMore = true;
            $changed = array_values(array_filter(
                $changed,
                static fn (array $item): bool => (int) ($item['revision'] ?? 0) <= $cursor
            ));
            $removed = array_values(array_filter(
                $removed,
                static fn (array $entry): bool => (int) $entry['revision'] <= $cursor
            ));
        }

        return [
            'cursor' => $cursor,
            'has_more' => $hasMore,
            'changed' => $changed,
            'removed' => $removed,
        ];
    }
    //end getItemChanges()

    /**
     * Main function to add a new item to the database.
     * It handles data preparation, validation, password checks, folder settings,
     * item creation, and post-insertion tasks (like logging, sharing, and tagging).
     *
     * @param array<string, mixed> $arrItemParams Item fields and authenticated user context
     * @param ApiIdempotencyModel|null $idempotencyModel Persistent idempotency coordinator
     * @param array<string, mixed>|null $idempotencyReservation Acquired reservation
     * @return array<string, mixed> Success or error response
     */
    public function addItem(
        array $arrItemParams,
        ?ApiIdempotencyModel $idempotencyModel = null,
        ?array $idempotencyReservation = null
    ) : array
    {
        $transactionStarted = false;
        try {
            include_once API_ROOT_PATH . '/../sources/main.functions.php';

            // Extract parameters
            $folderId = (int) $arrItemParams['folder_id'];
            $label = (string) $arrItemParams['label'];
            $password = (string) $arrItemParams['password'];
            $tags = (string) ($arrItemParams['tags'] ?? '');
            $fields = (isset($arrItemParams['fields']) && is_array($arrItemParams['fields'])) ? $arrItemParams['fields'] : [];
            $userId = (int) $arrItemParams['id'];
            $username = (string) $arrItemParams['username'];

            // Load config
            $configManager = new ConfigManager();
            $SETTINGS = $configManager->getAllSettings();

            // Step 1: Prepare data and sanitize inputs
            $data = $this->prepareData($arrItemParams);
            $data = $this->validateData($data); // Step 2: Sanitize the data

            if (empty($data['totp']) === false) {
                $otpConfiguration = normalizeItemTotpConfiguration(
                    $data['totp'],
                    $data['totpAlgorithm'],
                    $data['totpDigits'],
                    $data['totpPeriod']
                );
                $data['totp'] = $otpConfiguration['secret'];
                $data['totpAlgorithm'] = $otpConfiguration['algorithm'];
                $data['totpDigits'] = $otpConfiguration['digits'];
                $data['totpPeriod'] = $otpConfiguration['period'];
            }

            // Realign the values extracted above on the sanitized ones: they feed the duplicate
            // check, the tags and the WebSocket event, which must all see what is actually stored.
            $label = $data['label'];
            $tags = $data['tags'];

            // Step 3: Validate password rules (length, emptiness)
            $this->validatePassword($password, $SETTINGS);

            // Step 4: Check folder settings for permission checks
            $itemInfos = $this->getFolderSettings($folderId);

            // Step 5: Ensure the password meets folder complexity requirements
            // Capture the score to reuse it — avoids running zxcvbn a second time on the ciphertext
            $complexityLevel = $this->checkPasswordComplexity($password, array_merge($itemInfos, ['folderId' => $folderId]), isUpdate: false);

            // Step 6: Check for duplicates in the system
            $this->checkForDuplicates($label, $SETTINGS, $itemInfos);

            // Step 6b: Resolve the optional item-level restriction (users and roles)
            $restriction = $this->resolveCreateRestriction(
                $arrItemParams['restricted_to'] ?? null,
                $arrItemParams['restricted_to_roles'] ?? null,
                $folderId,
                $userId,
                $itemInfos,
                $SETTINGS
            );
            $data['restrictedTo'] = implode(';', $restriction['users']);

            // Step 7: Encrypt password if provided
            // Keep the plaintext for the post-insert security-posture refresh (reuse hashing).
            $plaintextPasswordForHealth = $password;
            $cryptedData = $this->encryptPassword($password);
            $passwordKey = $cryptedData['passwordKey'];
            $password = $cryptedData['encrypted'];
            $passwordIv = $cryptedData['meta'] ?? '';

            // Generate favicon URL if URL is provided and favicon_url is empty
            if (empty($data['url']) === false) {
                $data['favicon_url'] = $this->getFaviconUrl($data['url']);
            }

            // Keep the complete persistent mutation atomic, including the replay result. External
            // favicon resolution and all validation deliberately happened before this transaction.
            DB::startTransaction();
            $transactionStarted = true;
            if ($idempotencyModel !== null && $idempotencyReservation !== null) {
                $idempotencyModel->lockReservation($idempotencyReservation);
            }

            // Step 8: Insert the new item into the database
            $newID = $this->insertNewItem(
                $data,
                $password,
                $itemInfos,
                $complexityLevel,
                $passwordIv,
                $idempotencyReservation === null ? null : (int) $idempotencyReservation['id']
            );

            foreach ($restriction['roles'] as $restrictedRoleId) {
                DB::insert(
                    prefixTable('restriction_to_roles'),
                    [
                        'role_id' => $restrictedRoleId,
                        'item_id' => $newID,
                    ]
                );
            }

            // Step 9: Handle post-insert tasks (logging, sharing, tagging, custom fields)
            $fieldsForTasks = $this->handlePostInsertTasks(
                $newID,
                $itemInfos,
                $folderId,
                $passwordKey,
                $userId,
                $username,
                $tags,
                $fields,
                $data,
                $SETTINGS,
                false
            );

            updateCacheTable('add_value', $newID, $userId);

            // Notify WebSocket subscribers viewing this folder. The author is not excluded: an API
            // client is never the author's web session, which would otherwise not see the item.
            emitItemEvent('created', $newID, $folderId, $label, $username, null);

            $revisionMetadata = getItemRevisionMetadata((int) $newID);
            if ($revisionMetadata['revision'] <= 0 || $revisionMetadata['revision_changed_at'] === null) {
                throw new RuntimeException('The item creation revision could not be persisted.');
            }

            // Success response
            $response = [
                'error' => false,
                'message' => 'Item added successfully',
                'newId' => $newID,
                'revision' => $revisionMetadata['revision'],
                'revision_changed_at' => $revisionMetadata['revision_changed_at'],
            ];

            if ($idempotencyModel !== null && $idempotencyReservation !== null) {
                $idempotencyModel->completeReservation($idempotencyReservation, $newID, 201, $response);
            }

            DB::commit();
            $transactionStarted = false;

            // The detached handler uses another database connection, so enqueue and launch it
            // only after the item and its idempotency replay result are visible.
            if ((int) $itemInfos['personal_folder'] === 0) {
                storeTask('new_item', $userId, 0, $folderId, $newID, $passwordKey, $fieldsForTasks, []);
            }

            // Cache refreshes and external side effects stay outside the SQL transaction. An
            // idempotent replay returns before the model and therefore never repeats them.
            refreshItemHealthAfterSave((int) $newID, $userId, (string) $plaintextPasswordForHealth, $SETTINGS);
            emitItemSyslog($SETTINGS, $newID, $label, 'at_creation', $username);

            return $response;
        } catch (Throwable $e) {
            if ($transactionStarted === true) {
                DB::rollback();
                resetItemRevisionMemo();
            }

            if ($e instanceof InvalidArgumentException || $e instanceof UnexpectedValueException) {
                return [
                    'error' => true,
                    'error_header' => 'HTTP/1.1 422 Unprocessable Entity',
                    'error_message' => $e->getMessage(),
                ];
            }

            error_log(
                '[API] ItemModel::addItem failed for user '
                . (int) ($arrItemParams['id'] ?? 0)
                . ' [' . get_class($e) . ':' . (int) $e->getCode() . ']'
                . ' ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine()
            );

            return [
                'error' => true,
                'error_header' => 'HTTP/1.1 500 Internal Server Error',
                'error_message' => 'An internal error occurred while creating the item.',
            ];
        }
    }

    /**
     * Generate favicon URL using Google service
     * 
     * @param string $url Website URL
     * @return string|null Favicon URL
     */
    private function getFaviconUrl(string $url): ?string
    {
        try {
            $parsedUrl = parse_url($url);
            if (!isset($parsedUrl['host'])) {
                return null;
            }
            
            $domain = $parsedUrl['host'];
            
            // Quick DNS validation (very fast, ~50-100ms)
            if (!$this->isValidDomain($domain)) {
                return null;
            }
            
            // Google's service handles the rest gracefully
            return 'https://www.google.com/s2/favicons?domain=' . $domain . '&sz=32';
            
        } catch (Exception $e) {
            // Silent fail
            error_log('Favicon URL generation failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Validate domain using DNS lookup only
     * Very fast check (~50ms) without HTTP overhead
     * 
     * @param string $domain Domain to validate
     * @return bool True if domain has valid DNS records
     */
    private function isValidDomain(string $domain): bool
    {
        // Check for A or AAAA DNS records
        return checkdnsrr($domain, 'A') || checkdnsrr($domain, 'AAAA');
    }

    /**
     * Prepares the data array for processing by combining all inputs.
     * @param array $arrItemParams - Array of item parameters
     * @return array - Returns the prepared data
     */
    private function prepareData(
        array $arrItemParams
    ) : array {
        return [
            'folderId' => (int) $arrItemParams['folder_id'],
            'label' => (string) $arrItemParams['label'],
            'password' => (string) $arrItemParams['password'],
            'description' => (string) ($arrItemParams['description'] ?? ''),
            'login' => (string) ($arrItemParams['login'] ?? ''),
            'email' => (string) ($arrItemParams['email'] ?? ''),
            'tags' => (string) ($arrItemParams['tags'] ?? ''),
            'anyoneCanModify' => (int) ($arrItemParams['anyone_can_modify'] ?? 0),
            'renewalPeriod' => renewalValidatePeriod($arrItemParams['renewal_period'] ?? 0),
            'url' => (string) ($arrItemParams['url'] ?? ''),
            // Constrain the icon to safe Font Awesome class characters (letters, digits, space, underscore, hyphen)
            'icon' => (string) preg_replace('/[^a-zA-Z0-9 _-]/', '', (string) ($arrItemParams['icon'] ?? '')),
            'totp' => (string) ($arrItemParams['totp'] ?? ''),
            'totpAlgorithm' => (string) ($arrItemParams['totp_algorithm'] ?? ITEM_TOTP_DEFAULT_ALGORITHM),
            'totpDigits' => (int) ($arrItemParams['totp_digits'] ?? ITEM_TOTP_DEFAULT_DIGITS),
            'totpPeriod' => (int) ($arrItemParams['totp_period'] ?? ITEM_TOTP_DEFAULT_PERIOD),
            'favicon_url' => '',
        ];
    }

    /**
     * Neutralizes the item fields that are later rendered as HTML.
     *
     * This method used to hand its data to dataSanitizer() and throw the result away, so the
     * API stored every field exactly as the client sent it. The web form encodes the same
     * fields before storing them (see items.queries.php), and the renderers - items list,
     * recycle bin - rely on that: a label is inserted into the page markup as-is. An API
     * client could therefore store an item label carrying an event handler and have it execute
     * in the browser of anyone listing the folder or opening the recycle bin
     * (GHSA-r298-6mxv-j9hc).
     *
     * Each field gets the same treatment as its web counterpart, so both paths store the same
     * bytes. 'password' and 'totp' are deliberately left untouched: they are secrets, never
     * rendered as markup, and must keep their exact value.
     *
     * @param array $data - Data to be sanitized
     * @return array - The sanitized data, to be used in place of the input
     */
    private function validateData(array $data) : array
    {
        self::validateAddresses($data);

        // Fully encoded: rendered as plain text by the clients.
        foreach (['label', 'login'] as $field) {
            $data[$field] = (string) filter_var($data[$field], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        }

        // Existing entities are kept, as for label and login: a client may send back what it read.
        $data['tags'] = htmlspecialchars($data['tags'], double_encode: false);
        $data['email'] = (string) filter_var(htmlspecialchars_decode($data['email']), FILTER_SANITIZE_EMAIL);
        $data['url'] = $this->sanitizeItemUrl($data['url']);

        // Rich text: keep the markup the editor produces, drop what is executable.
        $antiXss = new AntiXSS();
        $data['description'] = (string) $antiXss->xss_clean($data['description']);

        return $data;
    }

    /**
     * Reject lossy address changes and identify legacy fields to omit from an update.
     *
     * @return array<string, string>
     */
    private static function validateAddresses(array $input, array $stored = []): array
    {
        $addresses = checkItemAddressEncoding($input, $stored);
        if ($addresses['error'] !== null) {
            throw new InvalidArgumentException($addresses['error'] === 'item_email_ascii_required'
                ? 'Use an ASCII email address. International domain names must be in Punycode.'
                : 'Use an ASCII URL. Use Punycode for the domain and percent-encode non-ASCII characters in the path, query and fragment.');
        }

        return $addresses['unchanged'];
    }

    /**
     * Cleans a user-supplied URL before it is stored.
     *
     * Mirrors the web path: a javascript:/data:/vbscript: URL is script execution as soon as
     * the item card renders it as a link, so it is dropped rather than stored.
     *
     * @param string $url - Raw URL
     * @return string - URL safe to store, empty when the scheme is dangerous
     */
    private function sanitizeItemUrl(string $url) : string
    {
        $url = (string) filter_var(htmlspecialchars_decode($url), FILTER_SANITIZE_URL);

        if ($url !== '' && preg_match('#^\s*(?:javascript|data|vbscript)\s*:#i', $url) === 1) {
            return '';
        }

        return $url;
    }

    /**
     * Validates the password against length and empty password rules.
     * Throws an exception if validation fails.
     * @param string $password - The password to validate
     * @param array $SETTINGS - Global settings from configuration
     * @throws Exception - If the password is invalid
     */
    private function validatePassword(string $password, array $SETTINGS) : void
    {
        if ($this->isPasswordEmptyAllowed($password, $SETTINGS['create_item_without_password'])) {
            throw new InvalidArgumentException('Empty password is not allowed');
        }

        if (strlen($password) > $SETTINGS['pwd_maximum_length']) {
            throw new InvalidArgumentException('Password is too long (max allowed is ' . $SETTINGS['pwd_maximum_length'] . ' characters)');
        }
    }

    /**
     * Decrypt an item password for a change-detection comparison only.
     *
     * Used by the LAPR ownership guard so a client resending the unchanged
     * password is not reported as a conflict. Returns a sentinel that can never
     * equal a submitted password when the value cannot be recovered, so an
     * undecryptable item fails closed (the update is treated as a change).
     *
     * @param int    $itemId         Item id
     * @param int    $userId         Caller id
     * @param string $userPrivateKey Caller RSA private key (cleartext)
     * @param array  $currentItem    Current items row
     * @return string Cleartext password, or a non-matchable sentinel
     */
    private function getItemPasswordForComparison(
        int $itemId,
        int $userId,
        string $userPrivateKey,
        array $currentItem
    ): string {
        try {
            return $this->getItemPasswordForUpdate(
                $itemId,
                $userId,
                $userPrivateKey,
                $currentItem
            );
        } catch (Exception $e) {
            // Deliberately broad: this guard must never turn a crypto-layer failure into a
            // 500. Anything that prevents the comparison is reported as "the value changed",
            // which is the safe answer for an item LAPR owns.
            error_log('[API] ItemModel password comparison failed for item ' . $itemId . ': ' . $e->getMessage());

            return "\0lapr-undecryptable";
        }
    }

    /**
     * Recover the current cleartext password before an API password update.
     *
     * The migration-aware sharekey path is mandatory. Any missing or unusable key fails
     * before the caller mutates the item, so a successful password update never knowingly
     * creates a gap in the encrypted password history. The result is memoized for the
     * request so an item asking for it twice pays for a single RSA decryption.
     *
     * @param int    $itemId         Item id
     * @param int    $userId         Caller id
     * @param string $userPrivateKey Caller RSA private key (cleartext)
     * @param array  $currentItem    Current items row
     *
     * @return string Current cleartext password
     * @throws UnexpectedValueException When the password cannot be recovered safely
     */
    private function getItemPasswordForUpdate(
        int $itemId,
        int $userId,
        string $userPrivateKey,
        array $currentItem
    ): string {
        // One RSA-4096 decryption per request is enough: on a LAPR-managed item the
        // ownership guard and the password-history block ask for the same value.
        if ($this->currentPasswordMemo !== null && $this->currentPasswordMemo['item_id'] === $itemId) {
            return $this->currentPasswordMemo['password'];
        }

        if (empty($currentItem['pw']) === true) {
            return '';
        }

        $userKey = DB::queryFirstRow(
            'SELECT share_key, increment_id
            FROM ' . prefixTable('sharekeys_items') . '
            WHERE user_id = %i AND object_id = %i',
            $userId,
            $itemId
        );
        if ($userKey === null) {
            throw new UnexpectedValueException(self::PASSWORD_RECOVERY_ERROR);
        }

        $userPublicKey = (string) DB::queryFirstField(
            'SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
        if ($userPublicKey === '') {
            throw new UnexpectedValueException(self::PASSWORD_RECOVERY_ERROR);
        }

        $objectKey = decryptUserObjectKeyWithMigration(
            (string) $userKey['share_key'],
            $userPrivateKey,
            $userPublicKey,
            (int) $userKey['increment_id'],
            'sharekeys_items'
        );
        if ($objectKey === '') {
            throw new UnexpectedValueException(self::PASSWORD_RECOVERY_ERROR);
        }

        $password = teampassDecryptPasswordValue(
            (string) $currentItem['pw'],
            $objectKey,
            (int) ($currentItem['pw_len'] ?? 0),
            (string) ($currentItem['pw_iv'] ?? '')
        );
        if ($password === '' && (int) ($currentItem['pw_len'] ?? 0) > 0) {
            throw new UnexpectedValueException(self::PASSWORD_RECOVERY_ERROR);
        }

        $this->currentPasswordMemo = ['item_id' => $itemId, 'password' => $password];

        return $password;
    }

    /**
     * Retrieves folder-specific settings, including permission to modify and create items.
     * @param int $folderId - The folder ID to fetch settings for
     * @return array - Returns an array with folder-specific permissions
     */
    private function getFolderSettings(int $folderId) : array
    {
        $dataFolderSettings = DB::queryFirstRow(
            'SELECT nt.bloquer_creation, nt.bloquer_modification,
            CASE WHEN COUNT(personal_root.id) > 0 THEN 1 ELSE nt.personal_folder END AS personal_folder
            FROM ' . prefixTable('nested_tree') . ' AS nt
            LEFT JOIN ' . prefixTable('nested_tree') . ' AS personal_root
                ON personal_root.personal_folder = 1
                AND nt.nleft >= personal_root.nleft
                AND nt.nright <= personal_root.nright
            WHERE nt.id = %i
            GROUP BY nt.id, nt.bloquer_creation, nt.bloquer_modification, nt.personal_folder',
            $folderId
        );

        if ($dataFolderSettings === false || $dataFolderSettings === null) {
            return ['personal_folder' => 0, 'no_complex_check_on_modification' => 0, 'no_complex_check_on_creation' => 0];
        }

        return [
            'personal_folder' => $dataFolderSettings['personal_folder'],
            'no_complex_check_on_modification' => (int) $dataFolderSettings['personal_folder'] === 1 ? 1 : (int) $dataFolderSettings['bloquer_modification'],
            'no_complex_check_on_creation' => (int) $dataFolderSettings['personal_folder'] === 1 ? 1 : (int) $dataFolderSettings['bloquer_creation'],
        ];
    }

    /**
     * Validates the item-level restriction requested on creation and returns what to store.
     *
     * The web form only offers folder members, but its handler stores whatever it receives.
     * The API checks it server-side instead (assertRestrictionEntriesAllowed()). The author is
     * always kept in the user list (itemRestrictionUsersWithAuthor()).
     *
     * The restriction is an authorization filter only: it does not change who receives a
     * sharekey, exactly like the web.
     *
     * @param mixed $requestedUsers Requested user ids (restricted_to), null when absent
     * @param mixed $requestedRoles Requested role ids (restricted_to_roles), null when absent
     * @param int   $folderId       Target folder
     * @param int   $authorId       User creating the item
     * @param array $itemInfos      Folder settings from getFolderSettings()
     * @param array $SETTINGS       Instance settings
     * @return array{users: int[], roles: int[]} Ids to store, both empty when nothing is restricted
     * @throws InvalidArgumentException When the restriction cannot be applied
     */
    private function resolveCreateRestriction(
        $requestedUsers,
        $requestedRoles,
        int $folderId,
        int $authorId,
        array $itemInfos,
        array $SETTINGS
    ) : array
    {
        $userIds = itemRestrictionNormalizeRequestedIds($requestedUsers, 'restricted_to');
        $roleIds = itemRestrictionNormalizeRequestedIds($requestedRoles, 'restricted_to_roles');
        if (count($userIds) === 0 && count($roleIds) === 0) {
            return ['users' => [], 'roles' => []];
        }

        $this->assertRestrictionEntriesAllowed($userIds, $roleIds, $folderId, $authorId, $itemInfos, $SETTINGS);

        return [
            'users' => itemRestrictionUsersWithAuthor($userIds, $roleIds, $authorId),
            'roles' => $roleIds,
        ];
    }

    /**
     * Resolves a restriction change requested on update.
     *
     * Each list that is sent replaces the stored one, an empty list clears it, an absent (or null)
     * list keeps it. Only the entries the request ADDS are validated: an entry already stored stays
     * accepted as is, so a read-modify-write client resending the current lists is never refused
     * because a listed user was disabled since, and lifting a restriction is always possible. The
     * caller is kept in the user list whenever a restriction remains, like the web edit form.
     *
     * @param int   $itemId      Item being updated
     * @param array $params      Request parameters
     * @param array $currentItem Current items row
     * @param int   $folderId    Folder the item will be in after this update
     * @param int   $callerId    User performing the update
     * @param array $SETTINGS    Instance settings
     * @return array{users: int[], roles: int[], previous_users: int[], previous_roles: int[]}|null
     *         What to store, or null when the request changes nothing
     * @throws InvalidArgumentException When an added entry cannot be applied
     */
    private function resolveUpdateRestriction(
        int $itemId,
        array $params,
        array $currentItem,
        int $folderId,
        int $callerId,
        array $SETTINGS
    ) : ?array
    {
        $currentUserIds = itemRestrictionParseIdList(
            isset($currentItem['restricted_to']) === true ? (string) $currentItem['restricted_to'] : null
        );
        $currentRoleIds = array_values(array_unique(array_map(
            'intval',
            DB::queryFirstColumn(
                'SELECT role_id FROM ' . prefixTable('restriction_to_roles') . ' WHERE item_id = %i',
                $itemId
            )
        )));

        $userIds = isset($params['restricted_to']) === true
            ? itemRestrictionNormalizeRequestedIds($params['restricted_to'], 'restricted_to')
            : $currentUserIds;
        $roleIds = isset($params['restricted_to_roles']) === true
            ? itemRestrictionNormalizeRequestedIds($params['restricted_to_roles'], 'restricted_to_roles')
            : $currentRoleIds;

        $this->assertRestrictionEntriesAllowed(
            array_values(array_diff($userIds, $currentUserIds)),
            array_values(array_diff($roleIds, $currentRoleIds)),
            $folderId,
            $callerId,
            $this->getFolderSettings($folderId),
            $SETTINGS
        );
        $userIds = itemRestrictionUsersWithAuthor($userIds, $roleIds, $callerId);

        $sortedUserIds = $userIds;
        $sortedCurrentUserIds = $currentUserIds;
        $sortedRoleIds = $roleIds;
        $sortedCurrentRoleIds = $currentRoleIds;
        sort($sortedUserIds);
        sort($sortedCurrentUserIds);
        sort($sortedRoleIds);
        sort($sortedCurrentRoleIds);
        if ($sortedUserIds === $sortedCurrentUserIds && $sortedRoleIds === $sortedCurrentRoleIds) {
            return null;
        }

        return [
            'users' => $userIds,
            'roles' => $roleIds,
            'previous_users' => $currentUserIds,
            'previous_roles' => $currentRoleIds,
        ];
    }

    /**
     * Readable form of a restriction for the item history, the way the web logs it:
     * user full names (login when empty), then role titles.
     *
     * @param int[] $userIds Restricted user ids
     * @param int[] $roleIds Restricted role ids
     * @return string Comma-separated list, empty when nothing is restricted
     */
    private function describeRestriction(array $userIds, array $roleIds): string
    {
        $labels = [];
        if (count($userIds) > 0) {
            foreach (DB::query(
                'SELECT login, name, lastname FROM ' . prefixTable('users') . ' WHERE id IN %li ORDER BY id',
                $userIds
            ) as $user) {
                $fullName = trim((string) $user['name'] . ' ' . (string) $user['lastname']);
                $labels[] = $fullName !== '' ? $fullName : (string) $user['login'];
            }
        }
        if (count($roleIds) > 0) {
            foreach (DB::queryFirstColumn(
                'SELECT title FROM ' . prefixTable('roles_title') . ' WHERE id IN %li ORDER BY title',
                $roleIds
            ) as $roleTitle) {
                $labels[] = (string) $roleTitle;
            }
        }

        return implode(', ', $labels);
    }

    /**
     * Refuses restriction entries that would not do what the client asked.
     *
     * A restriction naming someone who cannot open the folder would never grant them anything,
     * and the client would not find out; a role must grant access to the folder, like the roles
     * the web form offers. Nothing to check when both lists are empty.
     *
     * @param int[] $userIds   User ids to check
     * @param int[] $roleIds   Role ids to check
     * @param int   $folderId  Folder the item is (or will be) in
     * @param int   $callerId  User performing the request (already authorized on the folder)
     * @param array $itemInfos Folder settings from getFolderSettings()
     * @param array $SETTINGS  Instance settings
     * @return void
     * @throws InvalidArgumentException When an entry cannot be applied
     */
    private function assertRestrictionEntriesAllowed(
        array $userIds,
        array $roleIds,
        int $folderId,
        int $callerId,
        array $itemInfos,
        array $SETTINGS
    ) : void
    {
        if (count($userIds) === 0 && count($roleIds) === 0) {
            return;
        }

        if ((int) ($SETTINGS['restricted_to'] ?? 0) !== 1) {
            throw new InvalidArgumentException('Item restriction is disabled on this instance.');
        }
        if (count($roleIds) > 0 && (int) ($SETTINGS['restricted_to_roles'] ?? 0) !== 1) {
            throw new InvalidArgumentException('Role restriction is disabled on this instance.');
        }
        if ((int) $itemInfos['personal_folder'] === 1) {
            throw new InvalidArgumentException('An item in a personal folder cannot be restricted.');
        }

        // Each restricted user must be able to open the folder, resolved exactly like that
        // user's own API session (getUserCompleteData() + buildUserFoldersList()). Administrators
        // are refused as the web form does: they never read items.
        $systemUserIds = [(int) OTV_USER_ID, (int) TP_USER_ID, (int) SSH_USER_ID, (int) API_USER_ID];
        $authModel = null;
        foreach ($userIds as $restrictedUserId) {
            if ($restrictedUserId === $callerId) {
                continue;
            }

            $userRow = in_array($restrictedUserId, $systemUserIds, true) === true
                ? null
                : getUserCompleteData(null, $restrictedUserId);
            $canOpenFolder = false;
            if (is_array($userRow) === true
                && (int) ($userRow['admin'] ?? 0) === 0
                && (int) ($userRow['disabled'] ?? 0) === 0
            ) {
                if ($authModel === null) {
                    require_once API_ROOT_PATH . '/Model/AuthModel.php';
                    $authModel = new AuthModel();
                }
                $canOpenFolder = in_array($folderId, $authModel->buildUserFoldersList($userRow)['folders'], true);
            }

            if ($canOpenFolder === false) {
                throw new InvalidArgumentException(
                    'restricted_to: user ' . $restrictedUserId
                    . ' cannot be given this item (unknown, disabled, administrator or without access to the folder).'
                );
            }
        }

        // Each restricted role must grant access to the folder: the roles the web form offers.
        if (count($roleIds) > 0) {
            $folderRoleIds = array_map(
                'intval',
                DB::queryFirstColumn(
                    'SELECT DISTINCT role_id FROM ' . prefixTable('roles_values') . '
                    WHERE folder_id = %i AND role_id IN %li AND type IN ("W", "ND", "NE", "NDNE", "R")',
                    $folderId,
                    $roleIds
                )
            );
            $refusedRoleIds = array_values(array_diff($roleIds, $folderRoleIds));
            if (count($refusedRoleIds) > 0) {
                throw new InvalidArgumentException(
                    'restricted_to_roles: role ' . $refusedRoleIds[0] . ' has no access to this folder.'
                );
            }
        }
    }

    /**
     * Validates that the password meets the complexity requirements of the folder.
     * Throws an exception if the password is too weak.
     * Returns the computed complexity level so the caller can reuse it without a second zxcvbn pass.
     * @param string $password - The plaintext password to check
     * @param array $itemInfos - Folder settings including password complexity requirements
     * @param bool $isUpdate - Use the editing exception when changing an existing password
     * @return int - The computed complexity level (one of TP_PW_STRENGTH_*)
     * @throws Exception - If the password is unassessable or its complexity is insufficient
     */
    private function checkPasswordComplexity(string $password, array $itemInfos, bool $isUpdate) : int
    {
        // Check existence first
        if (isset($itemInfos['folderId']) === false) {
            throw new InvalidArgumentException('Folder ID is missing');
        }

        // Cast to integer for strict validation
        $folderId = (int) $itemInfos['folderId'];

        // Validate value
        if ($folderId <= 0) {
            throw new InvalidArgumentException('Invalid folder ID for complexity check');
        }

        $folderComplexity = DB::queryFirstRow(
            'SELECT valeur
            FROM ' . prefixTable('misc') . '
            WHERE type = %s AND intitule = %i',
            'complex',
            $itemInfos['folderId']
        );

        $requested_folder_complexity = $folderComplexity !== null ? (int) $folderComplexity['valeur'] : 0;

        $passwordStrength = evaluatePasswordStrengthSafely($password);
        if ($passwordStrength['success'] === false) {
            throw new InvalidArgumentException(
                'Password strength could not be evaluated. The password must be valid UTF-8 text.'
            );
        }
        $passwordStrengthScore = convertPasswordStrength((int) $passwordStrength['score']);

        $bypassComplexity = (int) $itemInfos[$isUpdate ? 'no_complex_check_on_modification' : 'no_complex_check_on_creation'];
        if ($passwordStrengthScore < $requested_folder_complexity && $bypassComplexity === 0) {
            throw new InvalidArgumentException('Password strength is too low');
        }

        return $passwordStrengthScore;
    }

    /**
     * Checks if an item with the same label already exists in the folder.
     * Throws an exception if duplicates are not allowed.
     * @param string $label - The label of the item to check for duplicates
     * @param array $SETTINGS - Global settings for duplicate items
     * @param array $itemInfos - Folder-specific settings
     * @throws Exception - If a duplicate item is found and not allowed
     */
    private function checkForDuplicates(string $label, array $SETTINGS, array $itemInfos) : void
    {
        DB::queryFirstRow(
            'SELECT * FROM ' . prefixTable('items') . '
            WHERE label = %s AND inactif = %i',
            $label,
            0
        );

        if (DB::count() > 0 && (
	     (isset($SETTINGS['duplicate_item']) && (int) $SETTINGS['duplicate_item'] === 0)
	     && (int) $itemInfos['personal_folder'] === 0)
        ) {
            throw new InvalidArgumentException('Similar item already exists. Duplicates are not allowed.');
        }
    }

    /**
     * Encrypts the password using the system's encryption function.
     * Returns an array containing both the encrypted password and the encryption key.
     * @param string $password - The password to encrypt
     * @return array - Returns the encrypted password and the encryption key
     */
    private function encryptPassword(string $password) : array
    {
        $cryptedStuff = doDataEncryption($password);
        return [
            'encrypted' => $cryptedStuff['encrypted'],
            'passwordKey' => $cryptedStuff['objectKey'],
            'meta' => $cryptedStuff['meta'],
        ];
    }

    /**
     * Inserts the new item into the database with all its associated data.
     * @param array $data - The item data to insert
     * @param string $password - The encrypted password
     * @param array $itemInfos - Folder-specific settings
     * @param int $complexityLevel - Complexity level computed from the plaintext password by checkPasswordComplexity()
     * @param string $passwordIv - v2 metadata (pw_iv) returned by encryptPassword(); empty for legacy data
     * @param int|null $idempotencyId Durable create reservation identifier
     * @return int - Returns the ID of the newly created item
     */
    private function insertNewItem(
        array $data,
        string $password,
        array $itemInfos,
        int $complexityLevel,
        string $passwordIv = '',
        ?int $idempotencyId = null
    ) : int
    {
        include_once API_ROOT_PATH . '/../sources/main.functions.php';

        $itemData = [
            'label' => $data['label'],
            'description' => $data['description'],
            'pw' => $password,
            'pw_iv' => $passwordIv,
            'pw_len' => strlen($data['password']),
            'email' => $data['email'],
            'url' => $data['url'],
            'id_tree' => $data['folderId'],
            'login' => $data['login'],
            'inactif' => 0,
            'restricted_to' => (string) ($data['restrictedTo'] ?? ''),
            'perso' => $itemInfos['personal_folder'],
            'anyone_can_modify' => $data['anyoneCanModify'],
            'renewal_period' => $data['renewalPeriod'],
            'complexity_level' => $complexityLevel,
            'encryption_type' => 'teampass_aes',
            'fa_icon' => $data['icon'],
            'item_key' => uniqidReal(50),
            'created_at' => time(),
            'favicon_url' => $data['favicon_url'],
        ];
        if ($idempotencyId !== null) {
            $itemData['api_idempotency_id'] = $idempotencyId;
        }

        DB::insert(
            prefixTable('items'),
            $itemData
        );

        $newItemId = DB::insertId();

        // Handle TOTP if provided
        if (empty($data['totp']) === false) {
            $encryptedSecret = cryption(
                $data['totp'],
                '',
                'encrypt'
            );

            DB::insert(
                prefixTable('items_otp'),
                array(
                    'item_id' => $newItemId,
                    'secret' => $encryptedSecret['string'],
                    'algorithm' => $data['totpAlgorithm'],
                    'digits' => $data['totpDigits'],
                    'period' => $data['totpPeriod'],
                    'phone_number' => '',
                    'timestamp' => time(),
                    'enabled' => 1,
                )
            );
        }

        return $newItemId;
    }

    /**
     * Handles tasks that need to be performed after the item is inserted:
     * 1. Stores sharing keys
     * 2. Logs the item creation
     * 3. Adds tags to the item
     * 4. Stores custom fields and returns their keys for the post-commit fan-out task
     * @param int $newID - The ID of the newly created item
     * @param array $itemInfos - Folder-specific settings
     * @param int $folderId - Folder ID of the item
     * @param string $passwordKey - The encryption key for the item
     * @param int $userId - ID of the user creating the item
     * @param string $username - Username of the creator
     * @param string $tags - Tags to be associated with the item
     * @param array $data - The original data used to create the item (including the label)
     * @param array $SETTINGS - System settings for logging and task creation
     * @param bool $emitSyslog - Whether logItems() may emit the external syslog datagram
     * @return array<int, array<string, mixed>> Field keys for the background fan-out task
     */
    private function handlePostInsertTasks(
        int $newID,
        array $itemInfos,
        int $folderId,
        string $passwordKey,
        int $userId,
        string $username,
        string $tags,
        array $fields,
        array $data,
        array $SETTINGS,
        bool $emitSyslog = true
    ) : array {
        // Create share keys for the creator
        storeUsersShareKey(
            'sharekeys_items',
            (int) $itemInfos['personal_folder'],
            (int) $newID,
            $passwordKey,
            true,
            false,
            [],
            -1,
            $userId
        );

        // Log the item creation
        logItems(
            $SETTINGS,
            $newID,
            $data['label'],
            $userId,
            'at_creation',
            $username,
            null,
            null,
            null,
            null,
            $emitSyslog,
            true
        );

        // Add tags to the item
        $this->addTags($newID, $tags);

        // Store custom fields and return their object keys to the post-commit caller.
        $fieldsForTasks = $this->handleCustomFieldsOnCreate($newID, $folderId, $fields, $userId, $itemInfos, $SETTINGS);

        return $fieldsForTasks;
    }


    /**
     * Splits the tags string into individual tags and inserts them into the database.
     *
     * Tags are stored one per row in a varchar(30) column. TeamPass uses whitespace as the
     * canonical separator (web UI, browser extension); commas are also accepted for robustness
     * and to round-trip the comma-separated GET response. Each tag is trimmed, lowercased and
     * capped at 30 characters to avoid silent truncation or strict-mode INSERT failures.
     *
     * @param int $newID - The ID of the item to associate tags with
     * @param string $tags - A whitespace- or comma-separated string of tags
     */
    private function addTags(int $newID, string $tags) : void
    {
        $tagsArray = preg_split('/[\s,]+/', $tags, -1, PREG_SPLIT_NO_EMPTY);
        if ($tagsArray === false) {
            return;
        }
        foreach ($tagsArray as $tag) {
            $tag = mb_substr(trim($tag), 0, 30);
            if ($tag !== '') {
                DB::insert(
                    prefixTable('tags'),
                    ['item_id' => $newID, 'tag' => mb_strtolower($tag)]
                );
            }
        }
    }


    /**
     * Return the custom field IDs available for a folder.
     *
     * A folder is linked to top-level categories (categories_folders); the actual fields are
     * the child categories (parent_id IN those categories). Used to restrict writes/reads to
     * the fields that legitimately belong to the item's folder.
     *
     * Fields limited to roles the user does not hold are left out.
     *
     * @param int $folderId
     * @param int $userId User writing the fields
     * @return int[] List of field (category) IDs
     */
    private function getFolderFieldIds(int $folderId, int $userId): array
    {
        $catRows = DB::query(
            'SELECT id_category FROM ' . prefixTable('categories_folders') . ' WHERE id_folder = %i',
            $folderId
        );
        if (DB::count() === 0) {
            return [];
        }
        $arrCatList = array_map('intval', array_column($catRows, 'id_category'));

        $fieldRows = DB::query(
            'SELECT id FROM ' . prefixTable('categories') . ' WHERE parent_id IN %li',
            $arrCatList
        );

        return array_values(array_intersect(
            array_map('intval', array_column($fieldRows, 'id')),
            customFieldsVisibleIds(implode(';', getUserRoles($userId)))
        ));
    }


    /**
     * Read and decrypt the custom fields attached to an item.
     *
     * Only fields whose category is associated to the item's folder are returned. Encrypted
     * fields are decrypted with migration-aware sharekey handling and base64-decoded to return
     * clean plaintext (same convention as the password path). A field without an available
     * sharekey returns an empty value rather than leaking ciphertext.
     *
     * @param int    $itemId         Item ID
     * @param int    $folderId       Folder the item belongs to
     * @param int    $userId         Requesting user ID
     * @param string $userPrivateKey User private key (already decrypted)
     * @param string $userPublicKey  User public key
     * @param string $userRoles      Requesting user roles (';'-separated, from fonction_id)
     *
     * @return array<int, array{id:int, title:string, type:string, masked:int, value:string}>
     */
    private function getItemCustomFields(int $itemId, int $folderId, int $userId, string $userPrivateKey, string $userPublicKey, string $userRoles = ''): array
    {
        // Categories associated to the item's folder
        $catRows = DB::query(
            'SELECT id_category FROM ' . prefixTable('categories_folders') . ' WHERE id_folder = %i',
            $folderId
        );
        if (DB::count() === 0) {
            return [];
        }
        $arrCatList = array_map('intval', array_column($catRows, 'id_category'));

        // Field values for this item, restricted to the folder's categories
        $rows = DB::query(
            'SELECT i.id AS object_id, i.field_id AS field_id, i.data AS data, i.data_iv AS data_iv,
                i.encryption_type AS encryption_type, c.encrypted_data AS encrypted_data,
                c.title AS title, c.type AS type, c.masked AS masked,
                c.role_visibility AS role_visibility
            FROM ' . prefixTable('categories_items') . ' AS i
            INNER JOIN ' . prefixTable('categories') . ' AS c ON (i.field_id = c.id)
            WHERE i.item_id = %i AND c.parent_id IN %li',
            $itemId,
            $arrCatList
        );

        $fields = [];
        foreach ($rows as $row) {
            // Enforce field role-based visibility (same rule as the web item card and
            // core.php "LOAD CATEGORIES"): never return a field restricted to roles the
            // requesting user does not hold, otherwise its decrypted value leaks (#5176).
            // 'all' = visible to every role.
            if (
                $row['role_visibility'] !== 'all'
                && count(
                    array_intersect(
                        explode(';', $userRoles),
                        explode(',', (string) $row['role_visibility'])
                    )
                ) === 0
            ) {
                continue;
            }

            $value = '';
            // The stored row is what decides, not the category flag: a value encrypted while
            // the field was flagged "encrypted" stays encrypted after the flag is turned off
            // (#5161). Trusting the flag returns the raw ciphertext as the field value, which a
            // read-modify-write client then writes back as plaintext (#5342).
            $isEncrypted = $row['encryption_type'] !== 'not_set';

            if ($isEncrypted === true) {
                $userKey = DB::queryFirstRow(
                    'SELECT share_key, increment_id
                    FROM ' . prefixTable('sharekeys_fields') . '
                    WHERE user_id = %i AND object_id = %i',
                    $userId,
                    $row['object_id']
                );
                // Decrypt only when a sharekey is available; otherwise leave the value empty
                if (DB::count() > 0) {
                    try {
                        $value = (string) base64_decode(
                            (string) doDataDecryption(
                                $row['data'],
                                decryptUserObjectKeyWithMigration(
                                    $userKey['share_key'],
                                    $userPrivateKey,
                                    $userPublicKey,
                                    (int) $userKey['increment_id'],
                                    'sharekeys_fields'
                                ),
                                (string) ($row['data_iv'] ?? '')
                            )
                        );
                    } catch (Exception $e) {
                        error_log('[API] ItemModel::getItemCustomFields decryption error for field ' . $row['field_id'] . ': ' . $e->getMessage());
                        $value = '';
                    }
                }
            } else {
                $value = (string) $row['data'];
            }

            $fields[] = [
                'id' => (int) $row['field_id'],
                'title' => (string) $row['title'],
                'type' => (string) $row['type'],
                'masked' => (int) $row['masked'],
                'value' => $value,
            ];
        }

        return $fields;
    }


    /**
     * Insert the provided custom fields for a newly created item.
     *
     * Encrypt-before-INSERT for fields flagged as encrypted, create the share keys
     * synchronously, and collect the field object keys so the caller can pass them to the
     * background task (other users' keys). Only fields belonging to the item's folder and with
     * a non-empty value are stored.
     *
     * @param int   $newID     New item ID
     * @param int   $folderId  Folder the item belongs to
     * @param array $fields    Normalized fields: [ ['id'=>int,'value'=>string], ... ]
     * @param int   $userId    Creator user ID
     * @param array $itemInfos Folder settings (incl. personal_folder flag)
     * @param array $SETTINGS  Global settings
     *
     * @return array<int, array{object_id:int, object_key:string}> Field keys for the background task
     */
    private function handleCustomFieldsOnCreate(int $newID, int $folderId, array $fields, int $userId, array $itemInfos, array $SETTINGS): array
    {
        $fieldsForTasks = [];

        if (
            empty($fields) === true
            || isset($SETTINGS['item_extra_fields']) === false
            || (int) $SETTINGS['item_extra_fields'] !== 1
        ) {
            return $fieldsForTasks;
        }

        // Security: only store fields that legitimately belong to the item's folder
        $allowedFieldIds = $this->getFolderFieldIds($folderId, $userId);
        if (empty($allowedFieldIds) === true) {
            return $fieldsForTasks;
        }

        foreach ($fields as $field) {
            $fieldId = (int) ($field['id'] ?? 0);
            $value = (string) ($field['value'] ?? '');

            if ($fieldId <= 0 || $value === '' || in_array($fieldId, $allowedFieldIds, true) === false) {
                continue;
            }

            $cat = DB::queryFirstRow(
                'SELECT encrypted_data FROM ' . prefixTable('categories') . ' WHERE id = %i',
                $fieldId
            );
            if ($cat === null) {
                continue;
            }

            if ((int) $cat['encrypted_data'] === 1) {
                // Encrypt before INSERT so plaintext never lands in DB
                $cryptedStuff = doDataEncryption($value);

                DB::insert(
                    prefixTable('categories_items'),
                    [
                        'item_id' => $newID,
                        'field_id' => $fieldId,
                        'data' => $cryptedStuff['encrypted'],
                        'data_iv' => $cryptedStuff['meta'],
                        'encryption_type' => 'teampass_aes',
                    ]
                );
                $newObjectId = (int) DB::insertId();

                // Create share keys (other users are also covered by the background task)
                storeUsersShareKey(
                    'sharekeys_fields',
                    (int) $itemInfos['personal_folder'],
                    $newObjectId,
                    $cryptedStuff['objectKey'],
                    true,
                    false,
                    [],
                    -1,
                    $userId
                );

                $fieldsForTasks[] = [
                    'object_id' => $newObjectId,
                    'object_key' => $cryptedStuff['objectKey'],
                ];
            } else {
                DB::insert(
                    prefixTable('categories_items'),
                    [
                        'item_id' => $newID,
                        'field_id' => $fieldId,
                        'data' => $value,
                        'data_iv' => '',
                        'encryption_type' => 'not_set',
                    ]
                );
            }
        }

        return $fieldsForTasks;
    }


    /**
     * Create or update the provided custom fields for an existing item.
     *
     * For each field: insert it if absent, otherwise compare against the current (decrypted)
     * value and update only when it changed. Encrypted fields are re-encrypted and their share
     * keys refreshed synchronously for all eligible users — consistent with how the API refreshes
     * the password share keys on update. Empty values are ignored (a field is not cleared).
     *
     * @param int    $itemId         Item ID
     * @param int    $folderId       Effective folder ID (target folder if the item is moved)
     * @param array  $fields         Normalized fields: [ ['id'=>int,'value'=>string], ... ]
     * @param array  $userData       User data from JWT token (id, username)
     * @param string $userPrivateKey User private key (already decrypted)
     * @param array  $SETTINGS       Global settings
     *
     * @return void
     */
    private function handleCustomFieldsOnUpdate(int $itemId, int $folderId, array $fields, array $userData, string $userPrivateKey, array $SETTINGS): void
    {
        if (
            empty($fields) === true
            || isset($SETTINGS['item_extra_fields']) === false
            || (int) $SETTINGS['item_extra_fields'] !== 1
        ) {
            return;
        }

        $userId = (int) $userData['id'];
        $allowedFieldIds = $this->getFolderFieldIds($folderId, $userId);
        if (empty($allowedFieldIds) === true) {
            return;
        }

        $username = (string) ($userData['username'] ?? '');
        $personal = (int) $this->getFolderSettings($folderId)['personal_folder'];

        // User public key (needed to decrypt the current encrypted values for comparison)
        $userPublicKey = '';
        $userKeyRow = DB::queryFirstRow(
            'SELECT public_key FROM ' . prefixTable('users') . ' WHERE id = %i',
            $userId
        );
        if ($userKeyRow !== null) {
            $userPublicKey = (string) $userKeyRow['public_key'];
        }

        foreach ($fields as $field) {
            $fieldId = (int) ($field['id'] ?? 0);
            $value = (string) ($field['value'] ?? '');

            if ($fieldId <= 0 || $value === '' || in_array($fieldId, $allowedFieldIds, true) === false) {
                continue;
            }

            $existing = DB::queryFirstRow(
                'SELECT i.id AS object_id, i.data AS data, i.data_iv AS data_iv, i.encryption_type AS encryption_type,
                    c.encrypted_data AS encrypted_data, c.title AS title
                FROM ' . prefixTable('categories_items') . ' AS i
                INNER JOIN ' . prefixTable('categories') . ' AS c ON (i.field_id = c.id)
                WHERE i.item_id = %i AND i.field_id = %i',
                $itemId,
                $fieldId
            );

            // New field value for this item
            if ($existing === null) {
                if ((int) $this->isFieldEncrypted($fieldId) === 1) {
                    $cryptedStuff = doDataEncryption($value);
                    DB::insert(
                        prefixTable('categories_items'),
                        [
                            'item_id' => $itemId,
                            'field_id' => $fieldId,
                            'data' => $cryptedStuff['encrypted'],
                            'data_iv' => $cryptedStuff['meta'],
                            'encryption_type' => 'teampass_aes',
                        ]
                    );
                    $newObjectId = (int) DB::insertId();
                    storeUsersShareKey(
                        'sharekeys_fields',
                        $personal,
                        $newObjectId,
                        $cryptedStuff['objectKey'],
                        false,
                        true,
                        [],
                        -1,
                        $userId
                    );
                } else {
                    DB::insert(
                        prefixTable('categories_items'),
                        [
                            'item_id' => $itemId,
                            'field_id' => $fieldId,
                            'data' => $value,
                            'data_iv' => '',
                            'encryption_type' => 'not_set',
                        ]
                    );
                }
                logItems($SETTINGS, $itemId, '', $userId, 'at_modification', $username, 'at_field');
                continue;
            }

            // Field already exists — compare current value, update only if it changed
            $objectId = (int) $existing['object_id'];
            $oldValue = '';

            if ($existing['encryption_type'] !== 'not_set') {
                $userKey = DB::queryFirstRow(
                    'SELECT share_key, increment_id
                    FROM ' . prefixTable('sharekeys_fields') . '
                    WHERE user_id = %i AND object_id = %i',
                    $userId,
                    $objectId
                );
                if (DB::count() > 0) {
                    $oldValue = (string) base64_decode(
                        (string) doDataDecryption(
                            $existing['data'],
                            decryptUserObjectKeyWithMigration(
                                $userKey['share_key'],
                                $userPrivateKey,
                                $userPublicKey,
                                (int) $userKey['increment_id'],
                                'sharekeys_fields'
                            ),
                            (string) ($existing['data_iv'] ?? '')
                        )
                    );
                }
            } else {
                $oldValue = (string) $existing['data'];
            }

            if ($value === $oldValue) {
                continue;
            }

            if ((int) $existing['encrypted_data'] === 1) {
                $cryptedStuff = doDataEncryption($value);
                DB::update(
                    prefixTable('categories_items'),
                    [
                        'data' => $cryptedStuff['encrypted'],
                        'data_iv' => $cryptedStuff['meta'],
                        'encryption_type' => 'teampass_aes',
                    ],
                    'item_id = %i AND field_id = %i',
                    $itemId,
                    $fieldId
                );
                storeUsersShareKey(
                    'sharekeys_fields',
                    $personal,
                    $objectId,
                    $cryptedStuff['objectKey'],
                    false,
                    true,
                    [],
                    -1,
                    $userId
                );
            } else {
                DB::update(
                    prefixTable('categories_items'),
                    [
                        'data' => $value,
                        'data_iv' => '',
                        'encryption_type' => 'not_set',
                    ],
                    'item_id = %i AND field_id = %i',
                    $itemId,
                    $fieldId
                );
            }

            logItems($SETTINGS, $itemId, (string) $existing['title'], $userId, 'at_modification', $username, 'at_field : ' . (string) $existing['title']);
        }
    }


    /**
     * Whether a field (category) is flagged as encrypted.
     *
     * @param int $fieldId
     * @return int 1 if encrypted, 0 otherwise
     */
    private function isFieldEncrypted(int $fieldId): int
    {
        $cat = DB::queryFirstRow(
            'SELECT encrypted_data FROM ' . prefixTable('categories') . ' WHERE id = %i',
            $fieldId
        );

        return ($cat !== null && (int) $cat['encrypted_data'] === 1) ? 1 : 0;
    }


    private function isPasswordEmptyAllowed($password, $create_item_without_password)
    {
        if (
            empty($password) === true
            && null !== $create_item_without_password
            && (int) $create_item_without_password !== 1
        ) {
            return true;
        }
        return false;
    }

    /**
     * Main function to update an existing item in the database.
     * It handles data validation, password encryption, folder permission checks,
     * and updates the item with the provided fields.
     *
     * @param int $itemId The ID of the item to update
     * @param array $params Array of parameters to update
     * @param array $userData User data from JWT token
     * @param string $userPrivateKey User's private key for encryption
     * @return array Returns success or error response
     */
    public function updateItem(
        int $itemId,
        array $params,
        array $userData,
        string $userPrivateKey
    ): array
    {
        $this->currentPasswordMemo = null;

        try {
            include_once API_ROOT_PATH . '/../sources/main.functions.php';
            include_once API_ROOT_PATH . '/../sources/lapr.functions.php';
            include_once API_ROOT_PATH . '/../sources/item_update_logic.php';

            // Load config
            $configManager = new ConfigManager();
            $SETTINGS = $configManager->getAllSettings();

            // Load current item data
            $editionGuard = \EditionLockGuard::acquire('items_edition', $itemId, 2);
            if ($editionGuard === null) {
                return [
                    'error' => true,
                    'error_message' => 'Another operation on this item is in progress. Try again.',
                    'error_header' => 'HTTP/1.1 409 Conflict',
                ];
            }
            $currentItem = DB::queryFirstRow(
                'SELECT * FROM ' . prefixTable('items') . ' WHERE id = %i',
                $itemId
            );

            if (DB::count() === 0) {
                return [
                    'error' => true,
                    'error_message' => 'Item not found',
                    'error_header' => 'HTTP/1.1 404 Not Found',
                ];
            }

            // The folder or restriction may have changed while waiting for the web editor guard.
            $access = new FolderAccessModel();
            $sourceFolderId = (int) $currentItem['id_tree'];
            if (!$access->canAccessItemInFolder($userData, $sourceFolderId, $itemId)
                || !$access->satisfiesItemRestriction($itemId, (int) $userData['id'], true)
                || !$access->canEditInFolder($sourceFolderId, (int) $userData['id'])) {
                return [
                    'error' => true,
                    'error_message' => 'Access denied to this item',
                    'error_header' => 'HTTP/1.1 403 Forbidden',
                ];
            }
            if (ItemEditionModel::blocksWrite($itemId, $userData)) {
                return ItemEditionModel::locked();
            }

            // Optimistic concurrency. A client that edited offline sends the revision its
            // edit was based on; if the server has moved on since, the write is refused
            // rather than silently overwriting whatever changed in the meantime.
            // Omitting the field keeps the previous last-writer-wins behaviour.
            if (isset($params['revision']) === true && $params['revision'] !== '') {
                $expectedRevision = (int) $params['revision'];
                $currentRevision = (int) ($currentItem['revision'] ?? 0);

                if ($expectedRevision !== $currentRevision) {
                    return [
                        'error' => true,
                        'error_message' => 'The item was modified since revision ' . $expectedRevision
                            . '. Current revision is ' . $currentRevision . '.',
                        'error_header' => 'HTTP/1.1 409 Conflict',
                    ];
                }
            }

            $params = array_diff_key($params, self::validateAddresses($params, $currentItem));
            $laprRelations = laprGetItemRelations([$itemId], $SETTINGS);
            $laprRelation = $laprRelations[$itemId] ?? [];
            $laprIsManaged = (bool) ($laprRelation['is_managed'] ?? false);
            $laprIsCredential = (bool) ($laprRelation['is_credential'] ?? false);

            if ($laprIsManaged === true) {
                $laprLoginChanged = isset($params['login'])
                    && (string) filter_var((string) $params['login'], FILTER_SANITIZE_FULL_SPECIAL_CHARS)
                        !== (string) ($currentItem['login'] ?? '');
                // Mirror the web handler: only an actual change is a conflict, so a
                // read-modify-write client resending the unchanged password is not
                // rejected. A password that cannot be decrypted fails closed.
                $laprPasswordChanged = isset($params['password'])
                    && (string) $params['password'] !== ''
                    && itemPasswordHasChanged(
                        $this->getItemPasswordForComparison(
                            $itemId,
                            (int) $userData['id'],
                            $userPrivateKey,
                            $currentItem
                        ),
                        (string) $params['password']
                    );
                if ($laprLoginChanged === true || $laprPasswordChanged === true) {
                    return [
                        'error' => true,
                        'error_message' => 'This item is managed by LAPR. Rotate its password through LAPR or remove the managed account first.',
                        'error_header' => 'HTTP/1.1 409 Conflict',
                    ];
                }
            }

            // LAPR reads item passwords server-side through the TP_USER key chain, which
            // never covers personal items — moving a linked item into a personal folder
            // would silently break every future rotation or endpoint connection.
            if (($laprIsManaged === true || $laprIsCredential === true)
                && isset($params['folder_id'])
                && (int) $params['folder_id'] !== (int) $currentItem['id_tree']
                && (int) ($this->getFolderSettings((int) $params['folder_id'])['personal_folder'] ?? 0) === 1
            ) {
                return [
                    'error' => true,
                    'error_message' => 'This item is linked to LAPR and cannot be moved to a personal folder. Remove the managed account or linked endpoint first.',
                    'error_header' => 'HTTP/1.1 409 Conflict',
                ];
            }

            // Prepare update data
            $updateData = [];
            $passwordKey = null;
            $newPassword = null;
            $encryptedPreviousPassword = null;
            $passwordChanged = false;
            $hasTotpUpdate = array_key_exists('totp', $params)
                || array_key_exists('totp_algorithm', $params)
                || array_key_exists('totp_digits', $params)
                || array_key_exists('totp_period', $params);
            // Set when the request actually relocates the item, whatever the transition type.
            $moveContext = null;
            // Set on a shared-to-personal move: the other users' keys must go with it.
            $restrictSharekeysToOwner = false;

            // Handle folder_id change
            if (isset($params['folder_id'])) {
                $newFolderId = (int) $params['folder_id'];
                $folderAccessModel = new FolderAccessModel();

                if ($folderAccessModel->canUseFolder($userData, (int) $currentItem['id_tree']) === false) {
                    return [
                        'error' => true,
                        'error_message' => 'Access denied to the source folder',
                        'error_header' => 'HTTP/1.1 403 Forbidden',
                    ];
                }

                if ($folderAccessModel->canUseFolder($userData, $newFolderId) === false) {
                    return [
                        'error' => true,
                        'error_message' => 'Access denied to the target folder',
                        'error_header' => 'HTTP/1.1 403 Forbidden',
                    ];
                }

                if ($folderAccessModel->isFolderReadOnlyForUser($newFolderId, (int) $userData['id'])) {
                    return [
                        'error' => true,
                        'error_message' => 'Access denied: target folder is read-only',
                        'error_header' => 'HTTP/1.1 403 Forbidden',
                    ];
                }

                $sourceItemInfos = $this->getFolderSettings($sourceFolderId);
                $targetItemInfos = $this->getFolderSettings($newFolderId);
                // A folder_id equal to the current one is a no-op, not a move.
                $isActualMove = $newFolderId !== $sourceFolderId;

                // A move takes the item out of its folder: like the web move_item, it needs the
                // delete right there. The edit right checked by the controller lets ND through,
                // and a move to the caller's personal folder also strips every other user's keys
                // (GHSA-q47m-rvr6-jqw7).
                if (
                    $isActualMove === true
                    && $folderAccessModel->canDeleteInFolder($sourceFolderId, (int) $userData['id']) === false
                ) {
                    return [
                        'error' => true,
                        'error_message' => 'Access denied: you are not allowed to move items out of this folder',
                        'error_header' => 'HTTP/1.1 403 Forbidden',
                    ];
                }

                // The destination needs the edit right too, as in move_item: the not-read-only
                // check above lets NE and NDNE through, and a move can carry content changes.
                if (
                    $isActualMove === true
                    && $folderAccessModel->canEditInFolder($newFolderId, (int) $userData['id']) === false
                ) {
                    return [
                        'error' => true,
                        'error_message' => 'Access denied: you are not allowed to edit items in the target folder',
                        'error_header' => 'HTTP/1.1 403 Forbidden',
                    ];
                }

                if (
                    $isActualMove === true
                    && (int) $sourceItemInfos['personal_folder'] === 1
                    && (int) $targetItemInfos['personal_folder'] === 0
                ) {
                    // This transition commits its own transaction, so a validation failure on
                    // another field could no longer be undone afterwards. Only fields that would
                    // actually be written conflict — unknown extra keys in the payload are ignored
                    // here exactly as they are by the rest of updateItem().
                    $conflictingUpdateFields = array_intersect(
                        array_keys($params),
                        [
                            'label', 'password', 'description', 'login', 'email', 'url', 'tags',
                            'anyone_can_modify', 'icon', 'fields', 'renewal_period',
                            'totp', 'totp_algorithm', 'totp_digits', 'totp_period',
                            'restricted_to', 'restricted_to_roles',
                        ]
                    );
                    if (empty($conflictingUpdateFields) === false) {
                        return [
                            'error' => true,
                            'error_message' => 'A personal-to-shared move must be requested separately from other item updates. '
                                . 'Remove: ' . implode(', ', $conflictingUpdateFields) . '.',
                            'error_header' => 'HTTP/1.1 422 Unprocessable Entity',
                        ];
                    }

                    try {
                        $moveResult = movePersonalItemToSharedFolderSynchronously(
                            $itemId,
                            $newFolderId,
                            (int) $userData['id'],
                            $userPrivateKey
                        );
                    } catch (UnexpectedValueException $exception) {
                        error_log(
                            '[API] Personal-to-shared item move rejected for item ' . $itemId
                            . ': ' . $exception->getMessage()
                        );
                        return [
                            'error' => true,
                            'error_message' => 'The item cannot be moved because one or more encryption keys are missing or invalid.',
                            'error_header' => 'HTTP/1.1 422 Unprocessable Entity',
                        ];
                    } catch (RuntimeException $exception) {
                        // Concurrent change detected under the row lock. Must stay AFTER the
                        // UnexpectedValueException catch, which is a RuntimeException subclass.
                        error_log(
                            '[API] Personal-to-shared item move conflicted for item ' . $itemId
                            . ': ' . $exception->getMessage()
                        );
                        return [
                            'error' => true,
                            'error_message' => 'The item was modified by another request. Please retry the move.',
                            'error_header' => 'HTTP/1.1 409 Conflict',
                        ];
                    } catch (InvalidArgumentException $exception) {
                        error_log(
                            '[API] Personal-to-shared item move refused for item ' . $itemId
                            . ': ' . $exception->getMessage()
                        );
                        return [
                            'error' => true,
                            'error_message' => 'This item cannot be moved to the requested folder.',
                            'error_header' => 'HTTP/1.1 422 Unprocessable Entity',
                        ];
                    }

                    $moveContext = [
                        'source_folder_id' => (int) $moveResult['source_folder_id'],
                        'source_folder_title' => (string) $moveResult['source_folder_title'],
                        'target_folder_id' => (int) $moveResult['target_folder_id'],
                        'target_folder_title' => (string) $moveResult['target_folder_title'],
                    ];

                    // Keep the in-memory row aligned for the standard response and cache refresh.
                    $currentItem['id_tree'] = $newFolderId;
                    $currentItem['perso'] = 0;
                } else {
                    // Shared to personal: only the owner (and the recovery accounts) may keep a key,
                    // exactly as the web move does (SEC-8 invariant). Refuse before writing anything
                    // when the caller lacks one of the keys, otherwise the owner would lose the object.
                    if (
                        $isActualMove === true
                        && (int) $sourceItemInfos['personal_folder'] === 0
                        && (int) $targetItemInfos['personal_folder'] === 1
                    ) {
                        if (userHoldsEveryItemSharekey($itemId, (int) $userData['id']) === false) {
                            return [
                                'error' => true,
                                'error_message' => 'The item cannot be moved to a personal folder because your encryption keys for it are not all available yet. '
                                    . 'Retry once they have been distributed to your account, or ask an administrator to run the encryption keys repair task.',
                                'error_header' => 'HTTP/1.1 422 Unprocessable Entity',
                            ];
                        }
                        $restrictSharekeysToOwner = true;
                    }

                    $updateData['id_tree'] = $newFolderId;
                    $updateData['perso'] = (int) $targetItemInfos['personal_folder'];

                    // Every other transition is a plain folder change, but it is still a move:
                    // it deserves the same audit trail, counters and WebSocket events.
                    if ($isActualMove === true) {
                        $moveContext = [
                            'source_folder_id' => $sourceFolderId,
                            'source_folder_title' => $this->getFolderTitle($sourceFolderId),
                            'target_folder_id' => $newFolderId,
                            'target_folder_title' => $this->getFolderTitle($newFolderId),
                        ];
                    }
                }
            }

            // Each field is stored the way the web form stores it, so an update cannot
            // reintroduce the markup that validateData() strips on creation
            // (GHSA-r298-6mxv-j9hc).
            if (array_key_exists('renewal_period', $params)) {
                $updateData['renewal_period'] = renewalValidatePeriod($params['renewal_period']);
                if (($laprIsManaged || $laprIsCredential)
                    && $updateData['renewal_period'] !== (int) ($currentItem['renewal_period'] ?? 0)
                ) {
                    return [
                        'error' => true,
                        'error_message' => 'Ordinary password renewal does not apply to items linked to LAPR.',
                        'error_header' => 'HTTP/1.1 409 Conflict',
                    ];
                }
            }

            // Item-level restriction (#5476), checked against the folder the item ends up in.
            $restrictionUpdate = null;
            if (isset($params['restricted_to']) === true || isset($params['restricted_to_roles']) === true) {
                $restrictionUpdate = $this->resolveUpdateRestriction(
                    $itemId,
                    $params,
                    $currentItem,
                    (int) ($updateData['id_tree'] ?? $currentItem['id_tree']),
                    (int) $userData['id'],
                    $SETTINGS
                );
                if ($restrictionUpdate !== null) {
                    $updateData['restricted_to'] = implode(';', $restrictionUpdate['users']);
                }
            }

            $fieldsDefinitions = [
                'label'             => ['db_key' => 'label', 'type' => 'encoded'],
                'description'       => ['db_key' => 'description', 'type' => 'richtext'],
                'login'             => ['db_key' => 'login', 'type' => 'encoded'],
                'email'             => ['db_key' => 'email', 'type' => 'email'],
                'url'               => ['db_key' => 'url', 'type' => 'url'],
                'icon'              => ['db_key' => 'fa_icon', 'type' => 'icon'],
                'anyone_can_modify' => ['db_key' => 'anyone_can_modify', 'type' => 'int'],
                'favicon_url' => ['db_key' => 'favicon_url', 'type' => 'url']
            ];
            foreach ($fieldsDefinitions as $paramKey => $def) {
                if (isset($params[$paramKey])) {
                    // No default arm on purpose: every type above is handled, and a type added
                    // later without its own arm must fail loudly rather than silently store the
                    // client value verbatim.
                    $updateData[$def['db_key']] = match($def['type']) {
                        'int'      => (int) $params[$paramKey],
                        'icon'     => (string) preg_replace('/[^a-zA-Z0-9 _-]/', '', (string) $params[$paramKey]),
                        'encoded'  => (string) filter_var((string) $params[$paramKey], FILTER_SANITIZE_FULL_SPECIAL_CHARS),
                        'email'    => (string) filter_var(htmlspecialchars_decode((string) $params[$paramKey]), FILTER_SANITIZE_EMAIL),
                        'url'      => $this->sanitizeItemUrl((string) $params[$paramKey]),
                        'richtext' => (string) (new AntiXSS())->xss_clean((string) $params[$paramKey]),
                    };
                }
            }

            // Regenerate the favicon only when this request actually changes the URL. Resolving
            // one costs a DNS lookup, and a read-modify-write client resends the URL unchanged
            // on every save.
            if (isset($params['url'])
                && isset($params['favicon_url']) === false
                && (string) ($updateData['url'] ?? '') !== (string) ($currentItem['url'] ?? '')
            ) {
                $updateData['favicon_url'] = empty($updateData['url']) === true
                    ? ''
                    : $this->getFaviconUrl((string) $updateData['url']);
            }

            // Handle password update
            if (isset($params['password']) && !empty($params['password'])) {
                $newPassword = (string) $params['password'];

                // Validate password length
                if (strlen($newPassword) > $SETTINGS['pwd_maximum_length']) {
                    return [
                        'error' => true,
                        'error_message' => 'Password is too long (max allowed is ' . $SETTINGS['pwd_maximum_length'] . ' characters)',
                        'error_header' => 'HTTP/1.1 400 Bad Request',
                    ];
                }

                $currentPassword = $this->getItemPasswordForUpdate(
                    $itemId,
                    (int) $userData['id'],
                    $userPrivateKey,
                    $currentItem
                );

                if (itemPasswordHasChanged($currentPassword, $newPassword) === true) {
                    // Prepare the history ciphertext before mutating the item. A master-key
                    // failure therefore cannot produce a successful update with no old_value.
                    $previousValue = cryption($currentPassword, '', 'encrypt');
                    if (($previousValue['error'] ?? true) !== false
                        || empty($previousValue['string']) === true
                    ) {
                        throw new RuntimeException('Failed to prepare encrypted password history.');
                    }
                    $encryptedPreviousPassword = (string) $previousValue['string'];

                    // Get folder ID for complexity check
                    $folderId = isset($updateData['id_tree']) ? $updateData['id_tree'] : $currentItem['id_tree'];

                    // Get folder settings
                    $itemInfos = $this->getFolderSettings((int) $folderId);

                    // Check password complexity — capture score to avoid re-running zxcvbn on the ciphertext
                    $complexityLevel = $this->checkPasswordComplexity($newPassword, array_merge($itemInfos, ['folderId' => $folderId]), isUpdate: true);

                    // Encrypt password
                    $cryptedData = $this->encryptPassword($newPassword);
                    $passwordKey = $cryptedData['passwordKey'];
                    $updateData['pw'] = $cryptedData['encrypted'];
                    $updateData['pw_iv'] = $cryptedData['meta'] ?? '';
                    $updateData['pw_len'] = strlen($newPassword);
                    $updateData['complexity_level'] = $complexityLevel;
                    $passwordChanged = true;
                }
            }

            $otpConfiguration = null;
            $currentOtp = [];
            $currentOtpExists = false;
            if ($hasTotpUpdate === true && !(array_key_exists('totp', $params) && empty($params['totp']))) {
                $currentOtp = DB::queryFirstRow(
                    'SELECT secret, algorithm, digits, period, enabled, phone_number
                    FROM ' . prefixTable('items_otp') . '
                    WHERE item_id = %i',
                    $itemId
                );
                $currentOtpExists = DB::count() > 0;
                if (isset($params['totp']) && empty($params['totp']) === false) {
                    $totpInput = (string) $params['totp'];
                } elseif ($currentOtpExists === true) {
                    $decryptedSecret = cryption(
                        (string) $currentOtp['secret'],
                        '',
                        'decrypt'
                    );
                    $totpInput = (string) ($decryptedSecret['string'] ?? '');
                } else {
                    throw new InvalidArgumentException('A TOTP secret is required before its profile can be configured.');
                }

                $otpConfiguration = normalizeItemTotpConfiguration(
                    $totpInput,
                    (string) ($params['totp_algorithm']
                        ?? $currentOtp['algorithm']
                        ?? ITEM_TOTP_DEFAULT_ALGORITHM),
                    (int) ($params['totp_digits']
                        ?? $currentOtp['digits']
                        ?? ITEM_TOTP_DEFAULT_DIGITS),
                    (int) ($params['totp_period']
                        ?? $currentOtp['period']
                        ?? ITEM_TOTP_DEFAULT_PERIOD)
                );
            }
            
            // A password change is audited on its own (at_pw), and so is a restriction change
            // (at_restriction). The generic at_modification entry must therefore describe only
            // what else the request touched, otherwise a combined update would report the
            // password twice and hide the rest.
            $hasNonPasswordUpdate = count(array_diff(
                    array_keys($updateData),
                    ['pw', 'pw_iv', 'pw_len', 'complexity_level', 'restricted_to']
                )) > 0
                || $hasTotpUpdate === true
                || isset($params['tags'])
                || (isset($params['fields']) && is_array($params['fields']));

            $hasGeneralUpdate = empty($updateData) === false || $hasNonPasswordUpdate === true;

            // Update the item
            if (empty($updateData) === false || $hasTotpUpdate === true) {
                $updateData['updated_at'] = time();

                // The folder change and the key purge are one step: an item must never become
                // personal while other users still hold its keys. Likewise the user and role
                // halves of a restriction change land together, never one without the other.
                $useTransaction = $restrictSharekeysToOwner === true || $restrictionUpdate !== null;
                if ($useTransaction === true) {
                    DB::startTransaction();
                }
                try {
                    DB::update(
                        prefixTable('items'),
                        $updateData,
                        'id = %i',
                        $itemId
                    );
                    if ($restrictSharekeysToOwner === true) {
                        deleteForeignItemSharekeys($itemId, (int) $userData['id']);
                    }
                    if ($restrictionUpdate !== null) {
                        DB::delete(prefixTable('restriction_to_roles'), 'item_id = %i', $itemId);
                        foreach ($restrictionUpdate['roles'] as $restrictedRoleId) {
                            DB::insert(
                                prefixTable('restriction_to_roles'),
                                [
                                    'role_id' => $restrictedRoleId,
                                    'item_id' => $itemId,
                                ]
                            );
                        }
                    }
                    if ($useTransaction === true) {
                        DB::commit();
                    }
                } catch (Throwable $e) {
                    if ($useTransaction === true) {
                        DB::rollback();
                    }
                    throw $e;
                }

                // Handle TOTP update. Profile-only updates reuse the encrypted
                // secret already attached to the item.
                if ($otpConfiguration !== null) {
                    $encryptedSecret = cryption(
                        $otpConfiguration['secret'],
                        '',
                        'encrypt'
                    );
                    
                    DB::insertUpdate(
                        prefixTable('items_otp'),
                        [
                            'item_id' => $itemId,
                            'secret' => $encryptedSecret['string'],
                            'algorithm' => $otpConfiguration['algorithm'],
                            'digits' => $otpConfiguration['digits'],
                            'period' => $otpConfiguration['period'],
                            'phone_number' => $currentOtpExists === true
                                ? (string) $currentOtp['phone_number']
                                : '',
                            'timestamp' => time(),
                            'enabled' => $currentOtpExists === true
                                ? (int) $currentOtp['enabled']
                                : 1,
                        ]
                    );
                }
                if (array_key_exists('totp', $params) && empty($params['totp'])) {
                    DB::delete(
                        prefixTable('items_otp'),
                        'item_id = %i',
                        $itemId
                    );
                }
            }
            
            // Handle tags update
            if (isset($params['tags'])) {
                // Delete existing tags
                DB::delete(
                    prefixTable('tags'),
                    'item_id = %i',
                    $itemId
                );

                // Add new tags — encoded because a tag is rendered as markup. Existing entities
                // are kept, so resending the tags as read does not encode them twice.
                $this->addTags($itemId, htmlspecialchars((string) $params['tags'], double_encode: false));
            }

            // Handle custom fields update
            if (isset($params['fields']) && is_array($params['fields'])) {
                $effectiveFolderId = isset($updateData['id_tree'])
                    ? (int) $updateData['id_tree']
                    : (int) $currentItem['id_tree'];
                $this->handleCustomFieldsOnUpdate($itemId, $effectiveFolderId, $params['fields'], $userData, $userPrivateKey, $SETTINGS);
            }

            // If password was updated, update share keys
            if ($passwordKey !== null) {
                // Get folder ID (either new or current)
                $folderId = isset($updateData['id_tree']) ? $updateData['id_tree'] : $currentItem['id_tree'];

                // Get folder settings
                $itemInfos = $this->getFolderSettings((int) $folderId);

                // Update share keys for all users with access
                storeUsersShareKey(
                    'sharekeys_items',
                    (int) $itemInfos['personal_folder'],
                    $itemId,
                    $passwordKey,
                    false,
                    true,
                    [],
                    -1,
                    $userData['id']
                );

                // Refresh the caller's security posture so the "needs attention" shield reflects
                // the new password without waiting for a manual dashboard scan (only the breach
                // status is reset when the dashboard is off).
                refreshItemHealthAfterSave(
                    $itemId,
                    (int) $userData['id'],
                    (string) $newPassword,
                    $SETTINGS
                );
            }

            $label = isset($updateData['label']) ? $updateData['label'] : $currentItem['label'];
            if (is_array($moveContext)) {
                finalizeItemMoveSideEffects(
                    $SETTINGS,
                    $itemId,
                    (string) $label,
                    (int) $userData['id'],
                    (string) $userData['username'],
                    $moveContext['source_folder_id'],
                    $moveContext['source_folder_title'],
                    $moveContext['target_folder_id'],
                    $moveContext['target_folder_title']
                );
            }

            if (isset($updateData['renewal_period']) && $updateData['renewal_period'] !== (int) ($currentItem['renewal_period'] ?? 0)) {
                logItems($SETTINGS, $itemId, (string) $label, (int) $userData['id'], 'at_modification',
                    (string) $userData['username'], 'at_renewal_period : ' . (int) ($currentItem['renewal_period'] ?? 0) . ' => ' . $updateData['renewal_period']);
            }

            if ($passwordChanged === true) {
                logItems(
                    $SETTINGS,
                    $itemId,
                    (string) $label,
                    (int) $userData['id'],
                    'at_modification',
                    (string) $userData['username'],
                    'at_pw',
                    TP_ENCRYPTION_NAME,
                    null,
                    (string) $encryptedPreviousPassword
                );
            }

            // Same reason format as the other web field changes ('previous => new'). Through
            // logItems() it also bumps the revision, so an offline client that was just
            // excluded receives its out_of_scope tombstone from item/changes.
            if ($restrictionUpdate !== null) {
                logItems(
                    $SETTINGS,
                    $itemId,
                    (string) $label,
                    (int) $userData['id'],
                    'at_modification',
                    (string) $userData['username'],
                    'at_restriction : '
                        . $this->describeRestriction($restrictionUpdate['previous_users'], $restrictionUpdate['previous_roles'])
                        . ' => '
                        . $this->describeRestriction($restrictionUpdate['users'], $restrictionUpdate['roles'])
                );
            }

            // Independent of the password entry above: a request that changed the label and
            // the password must leave both traces, as the web handler does.
            if (is_array($moveContext) === false && $hasNonPasswordUpdate === true) {
                logItems($SETTINGS, $itemId, $label, $userData['id'], 'at_modification', $userData['username']);
            }

            if (is_array($moveContext) === false && $hasGeneralUpdate === true) {
                updateCacheTable('update_value', $itemId, (int) $userData['id']);
                // A restriction change can remove access to the item. Invalidate the
                // folder without disclosing item metadata, including to the author's other sessions.
                emitItemEvent('updated', $itemId, (int) $currentItem['id_tree'], (string) $label,
                    (string) $userData['username'], invalidateFolderOnly: true);
            }

            $revisionMetadata = getItemRevisionMetadata($itemId);
            try {
                ItemEditionModel::finishWrite($itemId, $sourceFolderId, $userData);
            } catch (Throwable) {
                // The update is already committed. Let the lease expire rather than inviting a duplicate write.
                error_log('TeamPass could not release an API edit lease after a successful item update.');
            }

            // Success response
            return [
                'error' => false,
                'message' => 'Item updated successfully',
                'item_id' => $itemId,
                'revision' => $revisionMetadata['revision'],
                'revision_changed_at' => $revisionMetadata['revision_changed_at'],
            ];

        } catch (InvalidArgumentException | UnexpectedValueException $e) {
            // Validation failures carry a message that is safe and useful to the client.
            return [
                'error' => true,
                'error_header' => 'HTTP/1.1 422 Unprocessable Entity',
                'error_message' => $e->getMessage(),
            ];
        } catch (Exception $e) {
            // Anything else (database errors above all) must not surface its message to the
            // client: it can expose SQL fragments or schema details. Log it server-side instead.
            error_log('[API] ItemModel::updateItem failed for item ' . $itemId . ': ' . $e->getMessage());
            return [
                'error' => true,
                'error_header' => 'HTTP/1.1 500 Internal Server Error',
                'error_message' => 'An internal error occurred while updating the item.',
            ];
        }
    }

    /**
     * Return a folder title, or an empty string when the folder no longer exists.
     *
     * @param int $folderId Folder identifier
     * @return string
     */
    private function getFolderTitle(int $folderId): string
    {
        $folder = DB::queryFirstRow(
            'SELECT title FROM ' . prefixTable('nested_tree') . ' WHERE id = %i',
            $folderId
        );

        return $folder === null ? '' : (string) $folder['title'];
    }

    /**
     * Main function to delete an existing item in the database.
     *
     * @param int $itemId The ID of the item to delete
     * @param array $userData User data from JWT token
     * @param int|null $expectedRevision Optional optimistic-concurrency precondition
     * @param ApiIdempotencyModel|null $idempotencyModel Persistent idempotency coordinator
     * @param array<string, mixed>|null $idempotencyReservation Acquired reservation
     * @return array Returns success or error response
     */
    public function deleteItem(
        int $itemId,
        array $userData,
        ?int $expectedRevision = null,
        ?ApiIdempotencyModel $idempotencyModel = null,
        ?array $idempotencyReservation = null
    ): array
    {
        $transactionStarted = false;
        try {
            include_once API_ROOT_PATH . '/../sources/main.functions.php';
            include_once API_ROOT_PATH . '/../sources/lapr.functions.php';

            // Load config
            $configManager = new ConfigManager();
            $SETTINGS = $configManager->getAllSettings();

            $editionGuard = \EditionLockGuard::acquire('items_edition', $itemId, 2);
            if ($editionGuard === null) {
                return [
                    'error' => true,
                    'error_message' => 'Another operation on this item is in progress. Try again.',
                    'error_header' => 'HTTP/1.1 409 Conflict',
                ];
            }
            DB::startTransaction();
            $transactionStarted = true;
            if ($idempotencyModel !== null && $idempotencyReservation !== null) {
                $idempotencyModel->lockReservation($idempotencyReservation);
            }

            // Lock the item row and perform the revision check immediately before mutation.
            $currentItem = DB::queryFirstRow(
                'SELECT * FROM ' . prefixTable('items') . ' WHERE id = %i FOR UPDATE',
                $itemId
            );

            if (DB::count() === 0) {
                DB::rollback();
                return [
                    'error' => true,
                    'error_message' => 'Item not found',
                    'error_header' => 'HTTP/1.1 404 Not Found',
                ];
            }

            // The controller checks authorization before reserving the idempotency key. Repeat
            // it under the item row lock so a concurrent move cannot invalidate that decision.
            $folderAccessModel = new FolderAccessModel();
            if ($folderAccessModel->canAccessItemInFolder(
                $userData,
                (int) $currentItem['id_tree'],
                $itemId
            ) === false || $folderAccessModel->canDeleteInFolder(
                (int) $currentItem['id_tree'],
                (int) $userData['id']
            ) === false || $folderAccessModel->satisfiesItemRestriction(
                $itemId,
                (int) $userData['id']
            ) === false) {
                DB::rollback();
                return [
                    'error' => true,
                    'error_message' => 'Access denied: you are not allowed to delete this item',
                    'error_header' => 'HTTP/1.1 403 Forbidden',
                ];
            }

            if (ItemEditionModel::blocksWrite($itemId, $userData)) {
                DB::rollback();
                return ItemEditionModel::locked();
            }

            if ($expectedRevision !== null && $expectedRevision !== (int) ($currentItem['revision'] ?? 0)) {
                DB::rollback();
                return [
                    'error' => true,
                    'error_message' => 'The item was modified since revision ' . $expectedRevision . '.',
                    'error_header' => 'HTTP/1.1 409 Conflict',
                ];
            }

            $laprRelations = laprGetItemRelations([$itemId], $SETTINGS);
            $laprRelation = $laprRelations[$itemId] ?? [];
            if ((bool) ($laprRelation['is_managed'] ?? false) === true
                || (bool) ($laprRelation['is_credential'] ?? false) === true
            ) {
                DB::rollback();
                return [
                    'error' => true,
                    'error_message' => 'This item is linked to LAPR. Remove the managed account or linked endpoint first.',
                    'error_header' => 'HTTP/1.1 409 Conflict',
                ];
            }

            // delete item consists in disabling it
            DB::update(
                prefixTable('items'),
                array(
                    'inactif' => '1',
                    'deleted_at' => time(),
                ),
                'id = %i',
                $itemId
            );

            logItems(
                $SETTINGS,
                $itemId,
                $currentItem['label'],
                $userData['id'],
                'at_delete',
                $userData['username'],
                null,
                null,
                null,
                null,
                false,
                true
            );

            updateCacheTable('delete_value', $itemId);

            // Author not excluded: the API caller is never the author's web session
            emitItemEvent(
                'deleted',
                $itemId,
                (int) $currentItem['id_tree'],
                (string) $currentItem['label'],
                (string) $userData['username'],
                null
            );

            ItemEditionModel::finishWrite($itemId, (int) $currentItem['id_tree'], $userData);
            $revisionMetadata = getItemRevisionMetadata($itemId);
            if ($revisionMetadata['revision'] <= (int) ($currentItem['revision'] ?? 0)
                || $revisionMetadata['revision_changed_at'] === null
            ) {
                throw new RuntimeException('The item deletion revision could not be persisted.');
            }
            $response = [
                'error' => false,
                'message' => 'Item deleted successfully',
                'item_id' => $itemId,
                'revision' => $revisionMetadata['revision'],
                'revision_changed_at' => $revisionMetadata['revision_changed_at'],
            ];

            if ($idempotencyModel !== null && $idempotencyReservation !== null) {
                $idempotencyModel->completeReservation($idempotencyReservation, $itemId, 200, $response);
            }

            DB::commit();
            $transactionStarted = false;

            // Keep the external syslog datagram outside the SQL transaction. Replays return
            // the stored response above the model and therefore never emit it again.
            emitItemSyslog(
                $SETTINGS,
                $itemId,
                (string) $currentItem['label'],
                'at_delete',
                (string) $userData['username']
            );

            return $response;
        } catch (Throwable $e) {
            if ($transactionStarted === true) {
                DB::rollback();
                resetItemRevisionMemo();
            }

            error_log(
                '[API] ItemModel::deleteItem failed for item '
                . $itemId
                . ' [' . get_class($e) . ':' . (int) $e->getCode() . ']'
                . ' ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine()
            );

            return [
                'error' => true,
                'error_header' => 'HTTP/1.1 500 Internal Server Error',
                'error_message' => 'An internal error occurred while deleting the item.',
            ];
        }
    }

}
