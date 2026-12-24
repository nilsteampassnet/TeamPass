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
 * @file      utilities.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */
use TiBeN\CrontabManager\CrontabJob;
use TiBeN\CrontabManager\CrontabAdapter;
use TiBeN\CrontabManager\CrontabRepository;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use EZimuel\PHPSecureSession;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\NestedTree\NestedTree;

// Load functions
require_once 'main.functions.php';
require_once __DIR__ . '/backup.functions.php';
require_once __DIR__ . '/health.logs.functions.php';
require_once __DIR__ . '/folder_list_logic.php';
require_once __DIR__ . '/logs_filter_logic.php';
require_once __DIR__ . '/recycle_bin_logic.php';
require_once __DIR__ . '/attachment_purge.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');


// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
// Instantiate the class with posted data
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);
// Handle the case
echo $checkUserAccess->caseHandler();
if (
    $checkUserAccess->userAccessPage('utilities') === false ||
    $checkUserAccess->checkSession() === false
) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// --------------------------------- //

// Load tree
$tree = new NestedTree(prefixTable('nested_tree'), 'id', 'parent_id', 'title');

// Prepare POST variables
$post_type = filter_input(INPUT_POST, 'type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
// Read raw, like an encrypted payload: each field is sanitized after decoding.
// FILTER_SANITIZE_FULL_SPECIAL_CHARS acts as htmlentities() and stored "é" as "&eacute;".
$post_data = filter_input(INPUT_POST, 'data', FILTER_UNSAFE_RAW);
$post_key = filter_input(INPUT_POST, 'key', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

// Construction de la requ?te en fonction du type de valeur
if (null !== $post_type) {
    switch ($post_type) {
            //CASE list of recycled elements
        case 'recycled_bin_elements':
    // Check KEY
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    } elseif ($session->get('user-read_only') === 1) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_not_allowed_to'),
            ),
            'encode'
        );
        break;
    }

    // Deleted folders (recycled bin) - stored in misc (type folder_deleted).
    // Only the ones the caller may see (GHSA-4jq3-w38q-6wrq).
    $deletedFolders = tpRecycleBinVisibleDeletedFolders(tpGetDeletedFoldersFromMisc());
    $deletedFolderIds = array_keys($deletedFolders);

    // Build full paths for deleted folders (mix of deleted ancestors + existing parents)
    $deletedFolderParentIds = array();
    foreach ($deletedFolders as $df) {
        $deletedFolderParentIds[] = (int) ($df['parent_id'] ?? 0);
    }
    $pathIdsToFetch = array_values(array_unique(array_filter($deletedFolderParentIds, static function ($v) {
        return (int) $v > 0;
    })));
    $existingPaths = tpGetNestedTreeFolderPaths($pathIdsToFetch);

    $deletedPathsMemo = array();

    // Precompute deleted items count per deleted folder (direct count, then compute subtree count in PHP)
    // IMPORTANT: for items belonging to a deleted folder, older instances may have inactif=1 without deleted_at set.
    // We count deleted items based on inactif only.
    $directDeletedItemsCount = array();
    if (empty($deletedFolderIds) === false) {
        $rowsCounts = DB::query(
            'SELECT id_tree, COUNT(*) AS cnt
            FROM ' . prefixTable('items') . '
            WHERE id_tree IN %li
              AND inactif = %i
            GROUP BY id_tree',
            $deletedFolderIds,
            1
        );
        foreach ($rowsCounts as $rowCount) {
            $directDeletedItemsCount[(int) $rowCount['id_tree']] = (int) $rowCount['cnt'];
        }
    }

    $deletedChildren = tpBuildDeletedFoldersChildrenMap($deletedFolders);

    // Retrieve deletion date/user for deleted folders.
    // - Date is stored in misc.created_at (available in tpGetDeletedFoldersFromMisc())
    // - User is inferred from items logs (at_delete) in the same folder (and, if needed, inherited from children)
    $directDeletionInfo = tpGetDirectDeletionInfoForDeletedFoldersFromItemsLogs($deletedFolderIds);
    $resolvedDeletionInfoMemo = array();

    // Load users related to deletion info
    $deletedByUserIds = array();
    foreach ($deletedFolderIds as $dfId) {
        $info = tpResolveDeletedFolderDeletionInfo((int) $dfId, $deletedFolders, $deletedChildren, $directDeletionInfo, $resolvedDeletionInfoMemo);
        if ($info['user_id'] !== null && (int) $info['user_id'] > 0) {
            $deletedByUserIds[(int) $info['user_id']] = true;
        }
    }

    $usersById = array();
    if (empty($deletedByUserIds) === false) {
        $rowsUsers = DB::query(
            'SELECT id, login, name, lastname
            FROM ' . prefixTable('users') . '
            WHERE id IN %li',
            array_map('intval', array_keys($deletedByUserIds))
        );
        foreach ($rowsUsers as $rowUser) {
            $usersById[(int) $rowUser['id']] = array(
                'login' => (string) ($rowUser['login'] ?? ''),
                'name' => trim((string) ($rowUser['name'] ?? '') . ' ' . (string) ($rowUser['lastname'] ?? '')),
            );
        }
    }
    $subtreeCountMemo = array();

    // Decode stored labels once for the recycle bin's text-only renderer.
    $asDisplayText = static fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // Build folders array with full path + count of deleted items in this folder subtree
    $arrFolders = array();
    foreach ($deletedFolders as $folderId => $folderInfo) {
        $path = tpBuildDeletedFolderPath((int) $folderId, $deletedFolders, $existingPaths, $deletedPathsMemo);
        if ($path === '') {
            $path = (string) ($folderInfo['title'] ?? '');
        }

        $itemsCount = tpComputeDeletedFolderSubtreeItemsCount((int) $folderId, $deletedChildren, $directDeletedItemsCount, $subtreeCountMemo);

        $info = tpResolveDeletedFolderDeletionInfo((int) $folderId, $deletedFolders, $deletedChildren, $directDeletionInfo, $resolvedDeletionInfoMemo);
        $deletedAt = (int) ($folderInfo['deleted_at'] ?? 0);
        if ($info['date'] !== null && (int) $info['date'] > 0) {
            $deletedAt = (int) $info['date'];
        }

        $deletedByUserId = $info['user_id'] !== null ? (int) $info['user_id'] : 0;
        $deletedByLogin = '';
        $deletedByName = '';
        if ($deletedByUserId > 0 && isset($usersById[$deletedByUserId]) === true) {
            $deletedByLogin = (string) $usersById[$deletedByUserId]['login'];
            $deletedByName = (string) $usersById[$deletedByUserId]['name'];
        }

        $arrFolders[] = array(
            'id' => (int) $folderId,
            'label' => $asDisplayText((string) ($folderInfo['title'] ?? '')),
            'path' => $asDisplayText($path),
            'items_count' => (int) $itemsCount,
            'date' => $deletedAt > 0 ? date($SETTINGS['date_format'], $deletedAt) : '',
            'login' => $asDisplayText($deletedByLogin),
            'name' => $asDisplayText($deletedByName),
        );
    }

    // Sort folders by path for readability
    usort($arrFolders, static function ($a, $b) {
        return strcmp((string) $a['path'], (string) $b['path']);
    });

    // Deleted items (only if the parent folder still exists).
    // If the folder was deleted too, the item must be restored by restoring the folder (to avoid restoring an "invisible" item).
    $arrItems = array();
    $rows = DB::query(
        'SELECT u.login as login, u.name as name, u.lastname as lastname,
        i.id as id, i.label as label,
        i.id_tree as id_tree, l.date as date, n.title as folder_title,
        a.del_enabled as del_enabled, a.del_value as del_value, a.del_type as del_type
        FROM ' . prefixTable('log_items') . ' as l
        INNER JOIN ' . prefixTable('items') . ' as i ON (l.id_item=i.id)
        LEFT JOIN ' . prefixTable('users') . ' as u ON (l.id_user=u.id)
        INNER JOIN ' . prefixTable('nested_tree') . ' as n ON (i.id_tree=n.id)
        LEFT JOIN ' . prefixTable('automatic_del') . ' as a ON (l.id_item = a.item_id)
        WHERE l.action = %s
        AND TRIM(COALESCE(i.deleted_at, "")) <> ""
        AND ' . tpRecycleBinItemScopeSql('i') . '
        ORDER BY l.id_item ASC, CAST(l.date AS UNSIGNED) DESC',
        'at_delete'
    );

    // Prepare paths for existing folders
    $treeIds = array();
    foreach ($rows as $record) {
        if (isset($record['id_tree']) === true) {
            $treeIds[] = (int) $record['id_tree'];
        }
    }
    $treeIds = array_values(array_unique($treeIds));
    $existingFolderPaths = tpGetNestedTreeFolderPaths($treeIds);

    // Build items array (one row per item)
    $prev_id = '';
    foreach ($rows as $record) {
        if ($record['id'] !== $prev_id) {
            $folderId = (int) $record['id_tree'];

            $folderTitle = (string) ($record['folder_title'] ?? '');
            $folderPath = $existingFolderPaths[$folderId] ?? $folderTitle;

            $itemLabel = (string) ($record['label'] ?? '');
            $itemPath = ($folderPath !== '' ? $folderPath . ' / ' : '') . $itemLabel;

            $arrItems[] = array(
                'id' => (int) $record['id'],
                'label' => $asDisplayText($itemLabel),
                'path' => $asDisplayText($itemPath),
                'date' => date($SETTINGS['date_format'], (int) $record['date']),
                'login' => $asDisplayText((string) ($record['login'] ?? '')),
                'name' => $asDisplayText(trim((string) ($record['name'] ?? '') . ' ' . (string) ($record['lastname'] ?? ''))),
                'folder_label' => $asDisplayText($folderTitle),
                'folder_path' => $asDisplayText($folderPath),
                'del_enabled' => (bool) $record['del_enabled'],
                'del_value' => (int) $record['del_type'] === 1 ? (int) $record['del_value'] : $record['del_value'],
                'del_type' => (int) $record['del_type'],
            );
        }
        $prev_id = $record['id'];
    }

    // send data
    echo prepareExchangedData(
        array(
            'error' => false,
            'message' => '',
            'folders' => $arrFolders,
            'items' => $arrItems,
        ),
        'encode'
    );
    break;
        //CASE recycle selected recycled elements
        case 'restore_selected_objects':
    // Check KEY
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    } elseif ($session->get('user-read_only') === 1) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_not_allowed_to'),
            ),
            'encode'
        );
        break;
    }

    // decrypt and retrieve data in JSON format
    $dataReceived = prepareExchangedData(
        $post_data,
        'decode'
    );

    // Prepare variables
    $post_folders = filter_var_array($dataReceived['folders'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    $post_items = filter_var_array($dataReceived['items'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);

    // Deleted folders index (from misc). The caller selects among the folders they may see,
    // and their visible subfolders follow (GHSA-4jq3-w38q-6wrq). The full index still drives
    // the restoration of missing ancestors below: they come back as empty containers.
    $deletedFolders = tpGetDeletedFoldersFromMisc();
    $visibleDeletedFolders = tpRecycleBinVisibleDeletedFolders($deletedFolders);
    $deletedChildren = tpBuildDeletedFoldersChildrenMap($visibleDeletedFolders);

    // Restore folders
    $foldersSelectedSubtree = array();
    foreach ($post_folders as $folderIdRaw) {
        $folderId = (int) $folderIdRaw;
        if ($folderId <= 0 || isset($visibleDeletedFolders[$folderId]) === false) {
            continue;
        }

        $subtree = tpCollectDeletedFolderSubtree($folderId, $deletedChildren);
        foreach ($subtree as $fid) {
            $foldersSelectedSubtree[$fid] = true;
        }
    }

    // Ensure parent chain exists for each restored folder (restore ancestors only if needed)
    $foldersToInsert = $foldersSelectedSubtree;
    foreach (array_keys($foldersSelectedSubtree) as $fid) {
        $parent = (int) ($deletedFolders[$fid]['parent_id'] ?? 0);
        while ($parent > 0) {
            // If parent exists in tree, stop climbing
            $parentExists = DB::queryFirstField(
                'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE id = %i',
                $parent
            );
            if (empty($parentExists) === false) {
                break;
            }

            // If parent is not in deleted folders, stop (cannot restore further)
            if (isset($deletedFolders[$parent]) === false) {
                break;
            }

            // Add the parent folder to insertion set
            if (isset($foldersToInsert[$parent]) === false) {
                $foldersToInsert[$parent] = true;
            }

            $parent = (int) ($deletedFolders[$parent]['parent_id'] ?? 0);
        }
    }

    $folderIdsToInsert = array_map('intval', array_keys($foldersToInsert));

    // Sort folders to insert: parents first
    $depthMemo = array();
    usort($folderIdsToInsert, static function ($a, $b) use ($deletedFolders, &$depthMemo) {
        $da = tpGetDeletedFolderDepth((int) $a, $deletedFolders, $depthMemo);
        $db = tpGetDeletedFolderDepth((int) $b, $deletedFolders, $depthMemo);
        if ($da === $db) {
            return $a <=> $b;
        }
        return $da <=> $db;
    });

    // Default folder complexity (low)
    $defaultComplexity = defined('TP_PW_STRENGTH_1') ? (int) TP_PW_STRENGTH_1 : 1;

    foreach ($folderIdsToInsert as $fid) {
        if (isset($deletedFolders[$fid]) === false) {
            continue;
        }

        // Skip if folder already exists (was restored by another selection)
        $exists = DB::queryFirstField(
            'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE id = %i',
            $fid
        );
        if (empty($exists) === false) {
            // Ensure complexity exists (some instances may have lost it)
            tpEnsureFolderComplexity($fid, $defaultComplexity);
            continue;
        }

        $fd = $deletedFolders[$fid];
        $parentId = (int) ($fd['parent_id'] ?? 0);

        // If parent doesn't exist (and was not restored), attach to root to avoid a broken tree
        if ($parentId > 0) {
            $parentExists = DB::queryFirstField(
                'SELECT id FROM ' . prefixTable('nested_tree') . ' WHERE id = %i',
                $parentId
            );
            if (empty($parentExists) === true && isset($foldersToInsert[$parentId]) === false) {
                $parentId = 0;
            }
        }

        $insertData = array(
            'id' => (int) $fid,
            'parent_id' => (int) $parentId,
            'title' => (string) ($fd['title'] ?? ''),
            'nleft' => 0,
            'nright' => 0,
            'nlevel' => 0,
            'bloquer_creation' => (int) ($fd['bloquer_creation'] ?? 0),
            'bloquer_modification' => (int) ($fd['bloquer_modification'] ?? 0),
            'deletion_protected' => (int) ($fd['deletion_protected'] ?? 0),
            'personal_folder' => (int) ($fd['personal_folder'] ?? 0),
            'renewal_period' => (int) ($fd['renewal_period'] ?? 0),
            'categories' => (string) ($fd['categories'] ?? ''),
        );

        // Optional fields (available in newer folder_deleted format)
        if (isset($fd['fa_icon']) === true) {
            $insertData['fa_icon'] = (string) $fd['fa_icon'];
        }
        if (isset($fd['fa_icon_selected']) === true) {
            $insertData['fa_icon_selected'] = (string) $fd['fa_icon_selected'];
        }
        if (isset($fd['color']) === true) {
            $insertData['color'] = folderColor($fd['color']);
        }
        if (isset($fd['is_template']) === true) {
            $insertData['is_template'] = (int) $fd['is_template'];
        }

        DB::insert(prefixTable('nested_tree'), $insertData);

        // Ensure folder complexity exists (required for item editability)
        tpEnsureFolderComplexity($fid, $defaultComplexity);
    }

    // Remove restored folders from recycled bin (misc folder_deleted entries)
    foreach ($folderIdsToInsert as $fid) {
        DB::delete(
            prefixTable('misc'),
            'type = %s AND intitule = %s',
            'folder_deleted',
            'f' . (int) $fid
        );
    }

    // Restore items that belong to restored folders that were explicitly selected (folder subtree)
    $folderIdsToRestoreItems = array_map('intval', array_keys($foldersSelectedSubtree));
    if (empty($folderIdsToRestoreItems) === false) {
        DB::update(
            prefixTable('items'),
            array(
                'inactif' => 0,
                'deleted_at' => null,
            ),
            'id_tree IN %li',
            $folderIdsToRestoreItems
        );

        // Log restored items
$items = DB::query(
    'SELECT id, label
    FROM ' . prefixTable('items') . '
    WHERE id_tree IN %li',
    $folderIdsToRestoreItems
);
foreach ($items as $item) {
    logItems(
        $SETTINGS,
        (int) $item['id'],
        (string) $item['label'],
        (int) $session->get('user-id'),
        'at_restored',
        (string) $session->get('user-login')
    );
}
}

    // Restore selected items: only the ones still in the recycle bin (GHSA-4jq3-w38q-6wrq)
    foreach (tpRecycledItemIds($post_items) as $itemId) {
        DB::update(
            prefixTable('items'),
            array(
                'inactif' => 0,
                'deleted_at' => null,
            ),
            'id = %i',
            $itemId
        );$itemLabel = DB::queryFirstField(
    'SELECT label
    FROM ' . prefixTable('items') . '
    WHERE id = %i',
    $itemId
);
logItems(
    $SETTINGS,
    $itemId,
    (string) ($itemLabel ?? ''),
    (int) $session->get('user-id'),
    'at_restored',
    (string) $session->get('user-login')
);
}

    // Rebuild tree indexes and update cache
    $tree->rebuild();

    // The restored folders are back for their users, and for the owner of a personal one
    if (empty($folderIdsToInsert) === false) {
        $personalFolderOwners = personalFolderOwnersMap();
        foreach ($folderIdsToInsert as $fid) {
            invalidateCacheForFolderUsers(
                $fid,
                isset($personalFolderOwners[$fid]) === true ? [$personalFolderOwners[$fid]] : []
            );
        }
    }
    updateCacheTable('reload', null);

    // send data
    echo prepareExchangedData(
        array(
            'error' => false,
            'message' => '',
        ),
        'encode'
    );
    break;
        //CASE delete selected recycled elements
        case 'delete_selected_objects':
    // Check KEY
    if ($post_key !== $session->get('key')) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('key_is_not_correct'),
            ),
            'encode'
        );
        break;
    } elseif ($session->get('user-read_only') === 1) {
        echo prepareExchangedData(
            array(
                'error' => true,
                'message' => $lang->get('error_not_allowed_to'),
            ),
            'encode'
        );
        break;
    }

    // decrypt and retrieve data in JSON format
    $dataReceived = prepareExchangedData(
        $post_data,
        'decode'
    );

    // Prepare variables
    $post_folders = filter_var_array($dataReceived['folders'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);
    $post_items = filter_var_array($dataReceived['items'], FILTER_SANITIZE_FULL_SPECIAL_CHARS);

    // Deleted folders index (from misc) - used to delete a full subtree from the recycled bin.
    // The caller selects among the folders they may see (GHSA-4jq3-w38q-6wrq).
    $deletedFolders = tpGetDeletedFoldersFromMisc();
    $visibleDeletedFolders = tpRecycleBinVisibleDeletedFolders($deletedFolders);
    $deletedChildren = tpBuildDeletedFoldersChildrenMap($deletedFolders);

    // Permanently delete FOLDERS (and all deleted subfolders + items they contain)
    $folderIdsToDelete = array();
    foreach ($post_folders as $folderIdRaw) {
        $folderId = (int) $folderIdRaw;
        if ($folderId <= 0 || isset($visibleDeletedFolders[$folderId]) === false) {
            continue;
        }

        // A subtree is purged whole or not at all: never a hidden subfolder or item, and never
        // a hidden subfolder left behind without its parent.
        $subtree = tpCollectDeletedFolderSubtree($folderId, $deletedChildren);
        if (tpRecycleBinCanPurgeSubtree($subtree, $visibleDeletedFolders) === false) {
            continue;
        }
        foreach ($subtree as $fid) {
            $folderIdsToDelete[(int) $fid] = true;
        }
    }
    $folderIdsToDelete = array_map('intval', array_keys($folderIdsToDelete));

    foreach ($folderIdsToDelete as $folderId) {
        // Permanently delete all (soft-deleted) items in this folder
        $items = DB::query(
            'SELECT id
            FROM ' . prefixTable('items') . '
            WHERE id_tree = %i AND inactif = %i',
            $folderId,
            1
        );
        foreach ($items as $item) {
            tpHardDeleteItem((int) $item['id'], $folderId);
        }

        // Delete the folder recycled-bin entry
        DB::delete(
            prefixTable('misc'),
            'type = %s AND intitule = %s',
            'folder_deleted',
            'f' . $folderId
        );
    }

    // Permanently delete ITEMS: only the ones in the recycle bin. A live item id must never reach
    // the hard delete, whatever folder it belongs to (GHSA-4jq3-w38q-6wrq).
    foreach (tpRecycledItemIds($post_items) as $itemId) {
        tpHardDeleteItem($itemId);
    }

    // Rebuild tree indexes and update cache
    $tree->rebuild();
    updateCacheTable('reload', null);

    // send data
    echo prepareExchangedData(
        array(
            'error' => false,
            'message' => '',
        ),
        'encode'
    );
    break;
/*
        * CASE purging logs
        */
        case 'purge_logs':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // decrypt and retrieve data in JSON format
            $dataReceived = prepareExchangedData(
                $post_data,
                'decode'
            );

            if (!is_array($dataReceived)) {
                $dataReceived = [];
            }
            // The purge consumes the very filters the monitoring table was displaying. Feeding it a
            // second, independent form is how an administrator ended up deleting something other
            // than what was on screen.
            $purgeFilter = null;

            if ((int) ($session->get('user-admin') ?? 0) === 1) {
                $filters = logsNormalizeFilters(
                    is_array($dataReceived['filters'] ?? null) === true ? $dataReceived['filters'] : []
                );

                $purgeLogin = null;
                if ($filters['source'] === 'system'
                    && $filters['user_id'] !== null
                    && in_array('failed', $filters['types'], true) === true
                ) {
                    // Historical logins are not stored on the account: attempts before a rename
                    // remain when their submitted login differs from the current one.
                    $purgeUser = DB::queryFirstRow(
                        'SELECT login FROM ' . prefixTable('users') . ' WHERE id = %i',
                        $filters['user_id']
                    );
                    $purgeLogin = $purgeUser === null ? null : (string) $purgeUser['login'];
                }

                $purgeFilter = buildLogsPurgeFilter(
                    $filters,
                    $purgeLogin,
                    [
                        'items' => prefixTable('items'),
                        'users' => prefixTable('users'),
                        'nested_tree' => prefixTable('nested_tree'),
                    ]
                );
            }

            if ($purgeFilter !== null) {
                DB::delete(prefixTable($purgeFilter['table']), '%l', $purgeFilter['where']);
                $counter = DB::affectedRows();

                // send data
                echo prepareExchangedData(
                    array(
                        'error' => false,
                        'message' => '',
                        'nb_deleted' => $counter,
                    ),
                    'encode'
                );

                break;
            }

            // send data
            echo prepareExchangedData(
                array(
                    'error' => true,
                    'message' => $lang->get('error_not_allowed_to'),
                ),
                'encode'
            );

            break;

        //CASE delete a task
        case 'task_delete':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            $post_id = filter_input(INPUT_POST, 'id', FILTER_SANITIZE_NUMBER_INT);

            // Get info about task
            $taskInfo = DB::queryFirstRow(
                'SELECT p.process_type
                FROM ' . prefixTable('background_tasks') . ' as p
                WHERE p.increment_id = %i',
                $post_id
            );
            if (($taskInfo['process_type'] ?? '') === 'secure_send_email') {
                $canCancel = (int) $session->get('user-admin') === 1;
                require_once __DIR__ . '/secure_send_email.php';
                try {
                    $deleted = secureSendEmailDeleteTask((int) $post_id, $canCancel, $SETTINGS);
                    $message = $deleted ? '' : $lang->get($canCancel ? 'secure_send_email_cancel_running' : 'error_not_allowed_to');
                } catch (RuntimeException) {
                    $deleted = false;
                    $message = $lang->get('an_error_occurred');
                }
                echo prepareExchangedData([
                    'error' => !$deleted,
                    'message' => $message,
                ], 'encode');
                break;
            }
            if ($taskInfo !== null) {
                // delete task
                DB::query(
                    'DELETE FROM ' . prefixTable('background_subtasks') . '
                    WHERE task_id = %i',
                    $post_id
                );
                DB::query(
                    'DELETE FROM ' . prefixTable('background_tasks') . '
                    WHERE increment_id = %i',
                    $post_id
                );

                // if user creation then update user status
                if ($taskInfo['process_type'] === 'create_user_keys') {
                    DB::update(
                        prefixTable('users'),
                        array(
                            'ongoing_process_id' => NULL,
                        ),
                        'ongoing_process_id = %i',
                        (int) $post_id
                    );
                }     
            }

            // send data
            echo prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                ),
                'encode'
            );
            break;

        //CASE handle crontab job
        case 'handle_crontab_job':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // get PHP binary path
            $phpBinaryPath = getPHPBinary();

            // Instantiate the adapter and repository
            try {
                $crontabRepository = new CrontabRepository(new CrontabAdapter());
                $results = $crontabRepository->findJobByRegex('/Teampass\ scheduler/');
                if (count($results) === 0) {
                    // Add the job
                    $crontabJob = new CrontabJob();
                    $crontabJob
                        ->setMinutes('*')
                        ->setHours('*')
                        ->setDayOfMonth('*')
                        ->setMonths('*')
                        ->setDayOfWeek('*')
                        ->setTaskCommandLine($phpBinaryPath . ' ' . TEAMPASS_APP . '/sources/scheduler.php')
                        ->setComments('Teampass scheduler');
                    
                    $crontabRepository->addJob($crontabJob);
                    $crontabRepository->persist();
                }
            } catch (Exception $e) {
                // do nothing
                print_r($e);
            }

            // send data
            echo prepareExchangedData(
                array(
                    'error' => false,
                    'message' => '',
                ),
                'encode'
            );
            break;
        //CASE system health report
        case 'get_health_report':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            $now = time();
            $from = $now - 86400;

            // Users exclusions (system accounts, API/OTV/TP, etc.)
            $excludedUserIds = tpGetExcludedUserIds();
            $excludedSql = '';
            if (empty($excludedUserIds) === false) {
                $excludedSql = ' AND id NOT IN (' . implode(',', array_map('intval', $excludedUserIds)) . ')';
            }


            // ------------------------
            // Overview (same base as admin dashboard system health)
            // ------------------------
            $systemHealth = teampassGetSystemHealthOverview($SETTINGS, $lang);
            $encryptionStatus = (string) ($systemHealth['encryption']['status'] ?? 'danger');
            $encryptionText = (string) ($systemHealth['encryption']['text'] ?? $lang->get('error'));
            $sessionsCount = (int) ($systemHealth['sessions']['count'] ?? 0);
            $cronStatus = (string) ($systemHealth['cron']['status'] ?? 'danger');
            $cronText = (string) ($systemHealth['cron']['text'] ?? $lang->get('error'));
            $unknownFilesCount = (int) ($systemHealth['unknown_files']['count'] ?? 0);
            $fileIntegrity = is_array($systemHealth['file_integrity'] ?? null)
                ? $systemHealth['file_integrity']
                : tpFileIntegritySummary(tpFileIntegrityDefaultReport());

            // ------------------------
            // System info (CPU / RAM / Disk / PHP)
            // ------------------------
            $cpuCores = tpGetCpuCores();
            $load = sys_getloadavg();
            $load1 = isset($load[0]) ? round((float) $load[0], 2) : 0.0;
            $load5 = isset($load[1]) ? round((float) $load[1], 2) : 0.0;
            $load15 = isset($load[2]) ? round((float) $load[2], 2) : 0.0;

            $mem = tpGetMemInfo();
            $disk = tpGetDiskInfo(
                array_unique(
                    array_filter(
                        array(
                            TEAMPASS_ROOT,
                            $SETTINGS['path_to_upload_folder'] ?? '',
                            '/',
                        )
                    )
                )
            );

            $phpIni = tpGetPhpIniInfo();
            $opcache = tpGetOpcacheInfo();

            // ------------------------
            // Database health
            // ------------------------
            $dbVersion = (string) DB::queryFirstField('SELECT VERSION()');
            $dbVersionShort = tpFormatDbVersionShort($dbVersion);
            $latStart = microtime(true);
            DB::query('SELECT 1');
            $latencyMs = round((microtime(true) - $latStart) * 1000, 2);

            $dbName = (string) ($SETTINGS['db_name'] ?? '');
            if ($dbName === '') {
                $dbName = (string) DB::queryFirstField('SELECT DATABASE()');
            }

            $dbSizeBytes = (float) DB::queryFirstField(
                'SELECT SUM(data_length + index_length)
                FROM information_schema.TABLES
                WHERE table_schema = %s',
                $dbName
            );
            if ($dbSizeBytes <= 0) {
                try {
                    $st = DB::query('SHOW TABLE STATUS');
                    $sum = 0;
                    foreach ($st as $r) {
                        $sum += (float) ($r['Data_length'] ?? 0) + (float) ($r['Index_length'] ?? 0);
                    }
                    $dbSizeBytes = (float) $sum;
                } catch (Exception $e) {
                    // ignore
                }
            }
            $dbSizeMb = round($dbSizeBytes / 1024 / 1024, 2);

            $tablesOverview = array(
                prefixTable('users'),
                prefixTable('items'),
                prefixTable('sharekeys_items'),
                prefixTable('log_system'),
                prefixTable('log_items'),
                prefixTable('background_tasks_logs'),
            );

            $dbTables = array();
            foreach ($tablesOverview as $tableName) {
                if (tpTableExists($tableName) === false) {
                    continue;
                }

                $tableInfo = tpGetTableInfo($tableName, $dbName);
                $dbTables[] = $tableInfo;
            }

            // Table sizes (top 20)
            $dbTablesTop = tpGetTopTablesInfo(20, $dbName);

            // ------------------------
            // Crypto / Sharekeys health
            // ------------------------
            $sharekeysTables = array(
                'sharekeys_items',
                'sharekeys_files',
                'sharekeys_fields',
                'sharekeys_logs',
                'sharekeys_suggestions',
                'sharekeys_webauthn',
            );

            $sharekeysStats = array();
            $sharekeysOrphans = array();
            $sharekeysOrphansTotal = 0;

            foreach ($sharekeysTables as $t) {
                $tableName = prefixTable($t);
                if (tpTableExists($tableName) === false) {
                    continue;
                }

                $stats = tpGetSharekeysTableStats($tableName);
                if (empty($stats) === false) {
                    $sharekeysStats[] = $stats;
                }

                // Orphans (objects + users)
                $orphans = tpGetSharekeysOrphans($t);
                if ($orphans['orphans_total'] > 0) {
                    $sharekeysOrphans[$t] = $orphans;
                    $sharekeysOrphansTotal += (int) $orphans['orphans_total'];
                }
            }

            // Sharekeys items progress (table sharekeys_items)
            $sharekeysItemsProgress = array(
                'total' => 0,
                'v1' => 0,
                'v3' => 0,
                'percent_v3' => 0,
            );
            foreach ($sharekeysStats as $st) {
                if (($st['table'] ?? '') === prefixTable('sharekeys_items')) {
                    $sharekeysItemsProgress['total'] = (int) ($st['total'] ?? 0);
                    $sharekeysItemsProgress['v1'] = (int) ($st['v1'] ?? 0);
                    $sharekeysItemsProgress['v3'] = (int) ($st['v3'] ?? 0);
                    $sharekeysItemsProgress['percent_v3'] = $sharekeysItemsProgress['total'] > 0
                        ? round(($sharekeysItemsProgress['v3'] / $sharekeysItemsProgress['total']) * 100, 2)
                        : 0;
                    break;
                }
            }


            // Sharekeys items distribution: personal vs shared
            $sharekeysItemsPerso = array();
            if (tpTableExists(prefixTable('sharekeys_items')) === true && tpTableExists(prefixTable('items')) === true) {
                $raw = DB::query(
                    'SELECT i.perso, s.encryption_version, COUNT(*) AS cnt
                    FROM ' . prefixTable('sharekeys_items') . ' s
                    INNER JOIN ' . prefixTable('items') . ' i ON i.id = s.object_id
                    GROUP BY i.perso, s.encryption_version'
                );
                foreach ($raw as $r) {
                    $sharekeysItemsPerso[] = array(
                        'perso' => (int) ($r['perso'] ?? 0),
                        'encryption_version' => (int) ($r['encryption_version'] ?? 0),
                        'count' => (int) ($r['cnt'] ?? 0),
                    );
                }
            }

            // Migration stats table (if exists)
            $migrationStats = array();
            $migrationOverall = array(
                'total_records' => 0,
                'v1_records' => 0,
                'v3_records' => 0,
                'percent_v3' => 0,
            );

            if (tpTableExists(prefixTable('encryption_migration_stats')) === true) {
                $rows = DB::query(
                    'SELECT table_name, total_records, v1_records, v3_records, last_update
                    FROM ' . prefixTable('encryption_migration_stats') . '
                    ORDER BY table_name ASC'
                );
                foreach ($rows as $r) {
                    $total = (int) ($r['total_records'] ?? 0);
                    $v3 = (int) ($r['v3_records'] ?? 0);
                    $percent = $total > 0 ? round(($v3 / $total) * 100, 2) : 0;

                    $migrationStats[] = array(
                        'table_name' => (string) ($r['table_name'] ?? ''),
                        'total_records' => $total,
                        'v1_records' => (int) ($r['v1_records'] ?? 0),
                        'v3_records' => $v3,
                        'percent_v3' => $percent,
                        'last_update' => (string) ($r['last_update'] ?? ''),
                    );

                    $migrationOverall['total_records'] += $total;
                    $migrationOverall['v1_records'] += (int) ($r['v1_records'] ?? 0);
                    $migrationOverall['v3_records'] += $v3;
                }

                if ($migrationOverall['total_records'] > 0) {
                    $migrationOverall['percent_v3'] = round(($migrationOverall['v3_records'] / $migrationOverall['total_records']) * 100, 2);
                }
            }

            // Users migration progress (computed)
            $usersTotal = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE disabled = 0 AND deleted_at IS NULL' . $excludedSql
            );
            // Users with migrated keys (phpseclib v3) - same reference as scripts/repair_phpseclib_migration.php
            $usersV3Keys = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE encryption_version = 3 AND disabled = 0 AND deleted_at IS NULL' . $excludedSql
            );
            // Users flagged as fully migrated (may be out-of-sync depending on migration history)
            $usersV3Flag = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE phpseclibv3_migration_completed = 1 AND disabled = 0 AND deleted_at IS NULL' . $excludedSql
            );

            // Keep the main progress aligned on keys version (v3)
            $usersV3 = $usersV3Keys;
            $usersNotMigrated = $usersTotal - $usersV3;
            $usersPercent = $usersTotal > 0 ? round(($usersV3 / $usersTotal) * 100, 2) : 0;

            // Personal items migration progress
            $usersPersonalMigrated = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE personal_items_migrated = 1 AND disabled = 0 AND deleted_at IS NULL' . $excludedSql
            );
            $usersPersonalPercent = $usersTotal > 0 ? round(($usersPersonalMigrated / $usersTotal) * 100, 2) : 0;

            // Excluded users counts (for UI coherence with main dashboard)
            $excludedCounts = array(
                'system' => 0,
                'deleted' => 0,
                'disabled' => 0,
            );

            if (empty($excludedUserIds) === false) {
                $excludedCounts['system'] = (int) DB::queryFirstField(
                    'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE id IN %li',
                    $excludedUserIds
                );
            }

            // Soft-deleted users (excluding system accounts)
            $excludedCounts['deleted'] = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE deleted_at IS NOT NULL' . $excludedSql
            );

            // Disabled users (excluding system accounts and excluding soft-deleted)
            $excludedCounts['disabled'] = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('users') . ' WHERE disabled = 1 AND deleted_at IS NULL' . $excludedSql
            );


            // Integrity hash check (same algorithm as scripts/fix_integrity_hash.php dry-run)
            $integrity = tpGetIntegrityHashStatus($SETTINGS, $excludedUserIds);

            // Inconsistent users with v1 sharekeys while marked migrated
            $inconsistentUsers = tpGetUsersWithV1SharekeysButMigrated($excludedUserIds);
            $inconsistentUsersCount = count($inconsistentUsers);

            // Users with sharekeys version mismatch
            $usersSharekeysMismatch = tpGetUsersSharekeysVersionMismatch($excludedUserIds);

            // ------------------------
            // Backups status
            // ------------------------
            $backupInfo = tpGetBackupsStatus($SETTINGS);

            // Translate backup summary text keys for UI (keep keys for export)
            if (isset($backupInfo['summary']['text_key']) === true) {
                $backupInfo['summary']['text'] = $lang->get((string) $backupInfo['summary']['text_key']);
            }
            if (isset($backupInfo['directories']) === true && is_array($backupInfo['directories']) === true) {
                foreach (array('scheduled', 'onthefly', 'externalized') as $dirKey) {
                    if (isset($backupInfo['directories'][$dirKey]['summary']['text_key']) === true) {
                        $backupInfo['directories'][$dirKey]['summary']['text'] = $lang->get(
                            (string) $backupInfo['directories'][$dirKey]['summary']['text_key']
                        );
                    }
                }
            }
            if (isset($backupInfo['scheduler']['health_text_key']) === true) {
                $backupInfo['scheduler']['health_text'] = $lang->get(
                    (string) $backupInfo['scheduler']['health_text_key']
                );
            }

            // ------------------------
            // Compare PHP vs Teampass settings
            // ------------------------
            $teampassSettings = tpGetTeampassSettingsForHealth($SETTINGS);
            $systemChecks = tpGetSystemChecks($phpIni, $teampassSettings, $lang);
            $websocketHealth = $systemHealth['websocket'] ?? array();
            $systemChecks[] = array(
                'status' => (string) ($websocketHealth['status'] ?? 'info') === 'disabled'
                    ? 'info'
                    : (string) ($websocketHealth['status'] ?? 'info'),
                'title' => $lang->get('websocket'),
                'text' => (string) ($websocketHealth['text'] ?? $lang->get('health_not_available')),
            );

            // ------------------------
            // Logs (last 24h) - teampass_log_system
            // ------------------------
            $totalLogs = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
                WHERE (date+0) BETWEEN %i AND %i',
                $from,
                $now
            );

            $errorLogs = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
                WHERE type = %s AND (date+0) BETWEEN %i AND %i',
                'error',
                $from,
                $now
            );

            $connectionLogs = (int) DB::queryFirstField(
                'SELECT COUNT(*) FROM ' . prefixTable('log_system') . '
                WHERE type = %s AND (date+0) BETWEEN %i AND %i',
                'user_connection',
                $from,
                $now
            );

            $topLabelsRaw = DB::query(
                'SELECT label, COUNT(*) AS c
                FROM ' . prefixTable('log_system') . '
                WHERE (date+0) BETWEEN %i AND %i
                GROUP BY label
                ORDER BY c DESC
                LIMIT 10',
                $from,
                $now
            );

            $topUsersRaw = DB::query(
                'SELECT qui, COUNT(*) AS c
                FROM ' . prefixTable('log_system') . '
                WHERE (date+0) BETWEEN %i AND %i
                GROUP BY qui
                ORDER BY c DESC
                LIMIT 10',
                $from,
                $now
            );

            
            // Enrich top users with identity (name + lastname) when "qui" is a numeric user id
            $topUserIds = array();
            foreach ($topUsersRaw as $r) {
                $quiStr = (string) ($r['qui'] ?? '');
                if ($quiStr !== '' && ctype_digit($quiStr)) {
                    $topUserIds[] = (int) $quiStr;
                }
            }
            $topUserIds = array_values(array_unique($topUserIds));

            $topUsersIdentity = array();
            if (empty($topUserIds) === false) {
                $usersRaw = DB::query(
                    'SELECT id, name, lastname
                    FROM ' . prefixTable('users') . '
                    WHERE id IN %li',
                    $topUserIds
                );
                foreach ($usersRaw as $u) {
                    $uid = (int) ($u['id'] ?? 0);
                    if ($uid > 0) {
                        $topUsersIdentity[$uid] = array(
                            'name' => (string) ($u['name'] ?? ''),
                            'lastname' => (string) ($u['lastname'] ?? ''),
                        );
                    }
                }
            }
            $recentRaw = DB::query(
                'SELECT type, date, label, qui
                FROM ' . prefixTable('log_system') . '
                WHERE (date+0) BETWEEN %i AND %i
                ORDER BY (date+0) DESC
                LIMIT 50',
                $from,
                $now
            );

            $topLabels = array();
            foreach ($topLabelsRaw as $r) {
                $topLabels[] = array(
                    'label' => (string) ($r['label'] ?? ''),
                    'count' => (int) ($r['c'] ?? 0),
                );
            }

            
            $topUsers = array();
            foreach ($topUsersRaw as $r) {
                $quiStr = (string) ($r['qui'] ?? '');
                $userId = ($quiStr !== '' && ctype_digit($quiStr)) ? (int) $quiStr : 0;

                $identity = $userId > 0 && isset($topUsersIdentity[$userId]) ? $topUsersIdentity[$userId] : array();

                $topUsers[] = array(
                    'qui' => $quiStr,
                    'user_id' => $userId,
                    'user_name' => (string) ($identity['name'] ?? ''),
                    'user_lastname' => (string) ($identity['lastname'] ?? ''),
                    'count' => (int) ($r['c'] ?? 0),
                );
            }

            $recent = array();
            foreach ($recentRaw as $r) {
                $ts = (int) ($r['date'] ?? 0);
                $recent[] = array(
                    'type' => (string) ($r['type'] ?? ''),
                    'date' => $ts,
                    'date_human' => $ts > 0 ? date('Y-m-d H:i:s', $ts) : '',
                    'label' => (string) ($r['label'] ?? ''),
                    'qui' => (string) ($r['qui'] ?? ''),
                );
            }

                        // Corrupted items (last persisted scan)
            $corruptedItemsMeta = teampassCorruptedItemsGetSummary();

            if ((bool) ($corruptedItemsMeta['has_result'] ?? false) === false) {
                $sessionMeta = $session->get('health-corrupted-items-meta');
                if (is_array($sessionMeta) === true) {
                    $corruptedItemsMeta = array_replace_recursive(
                        teampassCorruptedItemsSummaryDefault(),
                        $sessionMeta
                    );
                    $corruptedItemsMeta['has_result'] = true;
                }
            }

            $aesV2Stores = getAesV2MigrationStatus();
            $aesV2Total = 0;
            $aesV2Migrated = 0;
            $aesV2Legacy = 0;
            foreach ($aesV2Stores as $storeStatus) {
                $aesV2Total += $storeStatus['total'];
                $aesV2Migrated += $storeStatus['v2'];
                $aesV2Legacy += $storeStatus['legacy'];
            }
            $aesV2Migration = array(
                'write_enabled' => (int) ($SETTINGS['aes_v2_write_enabled'] ?? 0) === 1,
                'stores' => $aesV2Stores,
                'overall' => array(
                    'legacy' => $aesV2Legacy,
                    'v2' => $aesV2Migrated,
                    'total' => $aesV2Total,
                    'percent' => $aesV2Total > 0 ? (int) round(($aesV2Migrated / $aesV2Total) * 100) : 0,
                    'applicable' => $aesV2Total > 0,
                    'complete' => $aesV2Total > 0 && $aesV2Legacy === 0,
                ),
            );

            // Loaded here only: the LAPR reporting helpers are ~1400 lines of
            // function definitions that no other utilities action needs.
            require_once __DIR__ . '/lapr.functions.php';
            require_once __DIR__ . '/lapr.monitoring.functions.php';

            try {
                $laprHealth = laprBuildMonitoringSnapshot($SETTINGS, $now);
                $laprHealth = laprMonitoringApplyCronStatus($laprHealth, $cronStatus);
            } catch (Throwable $e) {
                error_log('LAPR health report failed: ' . $e->getMessage());
                $laprHealth = laprMonitoringEmptySnapshot(
                    (int) ($SETTINGS['lapr_enabled'] ?? 0) === 1,
                    'query_failed'
                );
                $laprHealth['error'] = true;
                $laprHealth['overall']['status'] = 'danger';
                $laprHealth['overall']['reason'] = 'query_failed';
            }

            $report = array(
                'generated_at' => $now,
                'generated_at_human' => date(
                    (string) ($SETTINGS['date_format'] ?? 'Y-m-d')
                    . ' '
                    . (string) ($SETTINGS['time_format'] ?? 'H:i:s'),
                    $now
                ),
                'export_filename' => $lang->get('health_export_filename'),
                'overview' => array(
                    'encryption' => array(
                        'status' => $encryptionStatus,
                        'text' => $encryptionText,
                        'reason' => (string) ($systemHealth['encryption']['reason'] ?? ''),
                    ),
                    'sessions' => array(
                        'count' => $sessionsCount,
                    ),
                    'cron' => array(
                        'status' => $cronStatus,
                        'text' => $cronText,
                    ),
                    'unknown_files' => array(
                        'count' => $unknownFilesCount,
                    ),
                    'file_integrity' => $fileIntegrity,
                    'migration' => array(
                        'overall' => $migrationOverall,
                        'sharekeys_items' => $sharekeysItemsProgress,
                        'aes_v2' => $aesV2Migration,
                        'users' => array(
                            'total' => $usersTotal,
                            // Main health indicator: migrated keys version (v3)
                            'migrated' => $usersV3,
                            'not_migrated' => $usersNotMigrated,
                            'percent_migrated' => $usersPercent,
                            // Diagnostics (not displayed unless UI uses it)
                            'migrated_keys' => $usersV3Keys,
                            'migrated_flag' => $usersV3Flag,
                            'percent_migrated_flag' => $usersTotal > 0 ? round(($usersV3Flag / $usersTotal) * 100, 2) : 0,
                            'excluded' => $excludedCounts,
                        ),
                        'personal_items' => array(
                            'total' => $usersTotal,
                            'migrated' => $usersPersonalMigrated,
                            'percent_migrated' => $usersPersonalPercent,
                        ),
                    ),
                    'findings' => array(
                        'sharekeys_orphans_total' => $sharekeysOrphansTotal,
                        'integrity_missing' => (int) ($integrity['missing'] ?? 0),
                        'integrity_mismatch' => (int) ($integrity['mismatch'] ?? 0),
                        'inconsistent_users' => $inconsistentUsersCount,
                        'backup_status' => (string) ($backupInfo['summary']['status'] ?? 'info'),
                        'lapr_status' => (string) ($laprHealth['overall']['status'] ?? 'info'),
                        'lapr_attention' => (int) ($laprHealth['overall']['attention'] ?? 0),
                    ),
                ),
                'system' => array(
                    'cpu' => array(
                        'cores' => $cpuCores,
                        'load_1' => $load1,
                        'load_5' => $load5,
                        'load_15' => $load15,
                    ),
                    'memory' => $mem,
                    'disk' => $disk,
                    'php' => $phpIni,
                    'opcache' => $opcache,
                    'teampass_settings' => $teampassSettings,
                    'checks' => $systemChecks,
                    'websocket' => $systemHealth['websocket'] ?? array(),
                ),
                'database' => array(
                    'version' => $dbVersionShort,
                    'version_full' => $dbVersion,
                    'latency_ms' => $latencyMs,
                    'size_mb' => $dbSizeMb,
                    'tables_overview' => $dbTables,
                    'tables_top' => $dbTablesTop,
                ),
                'crypto' => array(
                    'aes_v2' => $aesV2Migration,
                    'corrupted_items' => $corruptedItemsMeta,
                    'sharekeys' => array(
                        'tables' => $sharekeysStats,
                        'items_perso' => $sharekeysItemsPerso,
                        'orphans' => $sharekeysOrphans,
                        'orphans_total' => $sharekeysOrphansTotal,
                    ),
                    'migration_stats' => $migrationStats,
                    'integrity_hash' => $integrity,
                    'inconsistent_users' => $inconsistentUsers,
                    'users_sharekeys_mismatch' => $usersSharekeysMismatch,
                ),
                'backups' => $backupInfo,
                'lapr' => $laprHealth,
                'logs' => array(
                    'from' => $from,
                    'to' => $now,
                    'total' => $totalLogs,
                    'errors' => $errorLogs,
                    'connections' => $connectionLogs,
                    'top_labels' => $topLabels,
                    'top_users' => $topUsers,
                    'recent' => $recent,
                    'runtime_context' => tpHealthBuildRuntimeLogsContext($SETTINGS),
                ),
            );

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'report' => $report,
                ),
                'encode'
            );
            break;

        // File integrity scan (asynchronous, read-only)
        case 'health_start_file_integrity_scan':
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('key_is_not_correct')),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('error_not_allowed_to')),
                    'encode'
                );
                break;
            } elseif ($session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('error_not_allowed_to')),
                    'encode'
                );
                break;
            }

            $fileIntegrityEnqueueHandle = tpOpenRuntimeFile(tpFileIntegrityEnqueueLockPath(TEAMPASS_ROOT));
            if (
                $fileIntegrityEnqueueHandle === false
                || @flock($fileIntegrityEnqueueHandle, LOCK_EX) === false
            ) {
                if (is_resource($fileIntegrityEnqueueHandle)) {
                    fclose($fileIntegrityEnqueueHandle);
                }
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('health_file_integrity_queue_failed')),
                    'encode'
                );
                break;
            }

            try {
                $fileIntegrityTask = DB::queryFirstRow(
                    'SELECT increment_id, status, is_in_progress
                    FROM ' . prefixTable('background_tasks') . '
                    WHERE process_type = %s
                    AND is_in_progress IN (0, 1)
                    AND (finished_at IS NULL OR finished_at = %s OR finished_at = %s)
                    ORDER BY increment_id DESC
                    LIMIT 1',
                    'file_integrity_scan',
                    '',
                    '0'
                );

                if (is_array($fileIntegrityTask) === false) {
                    DB::insert(prefixTable('background_tasks'), [
                        'created_at' => (string) time(),
                        'process_type' => 'file_integrity_scan',
                        'arguments' => json_encode([
                            'author' => (int) $session->get('user-id'),
                        ], JSON_UNESCAPED_SLASHES),
                        'is_in_progress' => 0,
                        'status' => 'new',
                    ]);
                    $fileIntegrityTaskId = (int) DB::insertId();
                    triggerBackgroundHandler();
                } else {
                    $fileIntegrityTaskId = (int) $fileIntegrityTask['increment_id'];
                }
            } finally {
                flock($fileIntegrityEnqueueHandle, LOCK_UN);
                fclose($fileIntegrityEnqueueHandle);
            }

            $fileIntegritySummary = tpFileIntegrityLoadSummary(TEAMPASS_ROOT);
            $fileIntegritySummary['running'] = true;
            $fileIntegritySummary['status'] = 'running';
            echo prepareExchangedData(
                array(
                    'error' => false,
                    'task_id' => $fileIntegrityTaskId,
                    'summary' => $fileIntegritySummary,
                ),
                'encode'
            );
            break;

        case 'health_get_file_integrity_status':
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('key_is_not_correct')),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('error_not_allowed_to')),
                    'encode'
                );
                break;
            }

            $fileIntegrityLatestTask = DB::queryFirstRow(
                'SELECT increment_id, status, is_in_progress, output, error_message, finished_at
                FROM ' . prefixTable('background_tasks') . '
                WHERE process_type = %s
                ORDER BY increment_id DESC
                LIMIT 1',
                'file_integrity_scan'
            );
            $fileIntegritySummary = tpFileIntegrityLoadSummary(TEAMPASS_ROOT);
            $fileIntegrityTaskStatus = '';
            $fileIntegrityTaskError = '';
            if (is_array($fileIntegrityLatestTask)) {
                $fileIntegrityTaskStatus = (string) ($fileIntegrityLatestTask['status'] ?? '');
                $fileIntegrityTaskError = (string) ($fileIntegrityLatestTask['error_message'] ?? '');
                $fileIntegrityTaskActive = in_array((int) ($fileIntegrityLatestTask['is_in_progress'] ?? -1), [0, 1], true)
                    && empty($fileIntegrityLatestTask['finished_at']);
                if ($fileIntegrityTaskActive) {
                    $fileIntegritySummary['running'] = true;
                    $fileIntegritySummary['status'] = 'running';
                } elseif (
                    $fileIntegrityTaskStatus === 'failed'
                    && (int) ($fileIntegrityLatestTask['finished_at'] ?? 0) >= (int) ($fileIntegritySummary['completed_at'] ?? 0)
                ) {
                    $fileIntegritySummary['status'] = 'error';
                    $fileIntegritySummary['last_error'] = $fileIntegrityTaskError;
                    $fileIntegritySummary['failed_at'] = (int) ($fileIntegrityLatestTask['finished_at'] ?? 0);
                }
            }

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'summary' => $fileIntegritySummary,
                    'task_status' => $fileIntegrityTaskStatus,
                    'task_error' => $fileIntegrityTaskError,
                ),
                'encode'
            );
            break;

        case 'health_get_file_integrity_issues':
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('key_is_not_correct')),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('error_not_allowed_to')),
                    'encode'
                );
                break;
            }

            $fileIntegrityRequest = prepareExchangedData($post_data, 'decode');
            $fileIntegrityCategory = is_array($fileIntegrityRequest)
                ? (string) ($fileIntegrityRequest['category'] ?? 'modified')
                : 'modified';
            $fileIntegrityOffset = is_array($fileIntegrityRequest)
                ? (int) ($fileIntegrityRequest['offset'] ?? 0)
                : 0;
            $fileIntegrityLimit = is_array($fileIntegrityRequest)
                ? (int) ($fileIntegrityRequest['limit'] ?? 100)
                : 100;
            $fileIntegritySummary = tpFileIntegrityLoadSummary(TEAMPASS_ROOT);
            if ((bool) ($fileIntegritySummary['has_result'] ?? false) === false) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('health_file_integrity_no_result')),
                    'encode'
                );
                break;
            }
            $fileIntegrityReport = tpFileIntegrityLoadReport(
                TEAMPASS_ROOT,
                (string) ($fileIntegritySummary['scan_id'] ?? '')
            );
            if ((bool) ($fileIntegrityReport['has_result'] ?? false) === false) {
                echo prepareExchangedData(
                    array('error' => true, 'message' => $lang->get('health_file_integrity_report_invalid')),
                    'encode'
                );
                break;
            }

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'page' => tpFileIntegrityIssuePage(
                        $fileIntegrityReport,
                        $fileIntegrityCategory,
                        $fileIntegrityOffset,
                        $fileIntegrityLimit
                    ),
                    'cleanup_plan' => tpFileIntegrityCleanupCommands(TEAMPASS_ROOT, $fileIntegrityReport),
                    'permissions_plan' => tpFilePermissionsRemediationCommands(
                        TEAMPASS_ROOT,
                        is_array($fileIntegrityReport['permissions'] ?? null)
                            ? $fileIntegrityReport['permissions']
                            : []
                    ),
                    'permissions_state' => tpFilePermissionsRemediationState(
                        is_array($fileIntegrityReport['permissions'] ?? null)
                            ? $fileIntegrityReport['permissions']
                            : []
                    ),
                ),
                'encode'
            );
            break;

        // Corrupted items scan (on-demand)
        case 'health_scan_corrupted_items':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            } elseif ($session->get('user-read_only') === 1) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            // RSA decryption of every item sharekey can exceed the default execution limit.
            // This pattern is consistent with items.queries.php, ldap.queries.php, etc.
            set_time_limit(0);

            $limit = 2000;
            try {
                $scanPayload = teampassCorruptedItemsRunScan($limit);
                $summary = is_array($scanPayload['summary'] ?? null) === true ? $scanPayload['summary'] : teampassCorruptedItemsSummaryDefault();
                $scanResult = is_array($scanPayload['scan_result'] ?? null) === true ? $scanPayload['scan_result'] : [];

                $session->set('health-corrupted-items-meta', $summary);
                $session->set('health-corrupted-items-list', (array) ($scanResult['items'] ?? array()));

                echo prepareExchangedData(
                    array(
                        'error' => false,
                        'result' => $summary,
                    ),
                    'encode'
                );
            } catch (Exception $e) {
                $message = $e->getMessage();
                if ($message === 'Corrupted items scan script is missing.') {
                    $message = sprintf($lang->get('health_corrupted_script_missing_fmt'), __DIR__ . '/../scripts/scan_corrupted_items.php');
                } elseif ($message === 'Corrupted items scan script is invalid.') {
                    $message = $lang->get('health_corrupted_script_invalid');
                }

                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $message,
                    ),
                    'encode'
                );
            }
            break;

        case 'health_get_corrupted_items_list':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            $meta = teampassCorruptedItemsGetSummary();
            $items = teampassCorruptedItemsGetItems(true);

            if ((bool) ($meta['has_result'] ?? false) === false) {
                $meta = $session->get('health-corrupted-items-meta');
                $items = $session->get('health-corrupted-items-list');

                if (is_array($meta) === false) {
                    echo prepareExchangedData(
                        array(
                            'error' => true,
                            'message' => $lang->get('health_corrupted_no_result'),
                        ),
                        'encode'
                    );
                    break;
                }
            }

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'meta' => $meta,
                    'items' => is_array($items) ? $items : array(),
                ),
                'encode'
            );
            break;

        // Runtime logs (on-demand check)
        case 'health_check_runtime_logs':
            // Check KEY
            if ($post_key !== $session->get('key')) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('key_is_not_correct'),
                    ),
                    'encode'
                );
                break;
            } elseif ($checkUserAccess->userAccessPage('utilities.health') === false) {
                echo prepareExchangedData(
                    array(
                        'error' => true,
                        'message' => $lang->get('error_not_allowed_to'),
                    ),
                    'encode'
                );
                break;
            }

            $dataReceived = prepareExchangedData($post_data, 'decode');
            $lines = (int) ($dataReceived['lines'] ?? 200);
            if ($lines < 10) {
                $lines = 10;
            } elseif ($lines > 1000) {
                $lines = 1000;
            }

            echo prepareExchangedData(
                array(
                    'error' => false,
                    'result' => tpHealthReadRuntimeLogs($SETTINGS, $lines),
                ),
                'encode'
            );
            break;

    }
}


/**
 * Parse "folder_deleted" misc value (legacy CSV or JSON).
 *
 * Legacy format (comma-separated): id, parent_id, title, nleft, nright, nlevel, bloquer_creation, bloquer_modification, personal_folder, renewal_period
 */
function tpParseFolderDeletedValeur(string $valeur): array
{
    $valeur = trim($valeur);
    if ($valeur === '') {
        return array();
    }

    // JSON format (preferred)
    if (substr($valeur, 0, 1) === '{') {
        $decoded = json_decode($valeur, true);
        if (is_array($decoded) === true && json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
    }

    // Legacy CSV format
    $parts = array_map('trim', explode(',', $valeur));

    return array(
        'id' => (int) $parts[0],
        'parent_id' => (int) ($parts[1] ?? 0),
        'title' => (string) ($parts[2] ?? ''),
        'nleft' => (int) ($parts[3] ?? 0),
        'nright' => (int) ($parts[4] ?? 0),
        'nlevel' => (int) ($parts[5] ?? 0),
        'bloquer_creation' => (int) ($parts[6] ?? 0),
        'bloquer_modification' => (int) ($parts[7] ?? 0),
        'personal_folder' => (int) ($parts[8] ?? 0),
        'renewal_period' => (int) ($parts[9] ?? 0),
    );
}

/**
 * Fetch full paths for existing folders from nested_tree (id => "A / B / C").
 */
function tpGetNestedTreeFolderPaths(array $folderIds): array
{
    if (empty($folderIds) === true) {
        return array();
    }

    $folderIds = array_values(array_unique(array_map('intval', $folderIds)));

    $rows = DB::query(
        'SELECT node.id,
           GROUP_CONCAT(parent.title ORDER BY parent.nlevel SEPARATOR " / ") AS path
        FROM ' . prefixTable('nested_tree') . ' AS node
        JOIN ' . prefixTable('nested_tree') . ' AS parent
          ON parent.nleft <= node.nleft AND parent.nright >= node.nright
        WHERE node.id IN %li
        GROUP BY node.id',
        $folderIds
    );

    $paths = array();
    foreach ($rows as $row) {
        $paths[(int) $row['id']] = (string) $row['path'];
    }

    return $paths;
}

/**
 * Build the full path for a deleted folder by walking through misc folder_deleted and existing nested_tree.
 */
function tpBuildDeletedFolderPath(int $folderId, array $deletedFolders, array $existingPaths, array &$memo): string
{
    if (isset($memo[$folderId]) === true) {
        return (string) $memo[$folderId];
    }

    // If the folder exists in nested_tree (should not happen for deleted folders, but safe)
    if (isset($existingPaths[$folderId]) === true) {
        $memo[$folderId] = (string) $existingPaths[$folderId];
        return (string) $memo[$folderId];
    }

    if (isset($deletedFolders[$folderId]) === false) {
        $memo[$folderId] = '';
        return '';
    }

    $title = (string) $deletedFolders[$folderId]['title'];
    $parentId = (int) $deletedFolders[$folderId]['parent_id'];

    $parentPath = '';
    if ($parentId > 0) {
        if (isset($existingPaths[$parentId]) === true) {
            $parentPath = (string) $existingPaths[$parentId];
        } elseif (isset($deletedFolders[$parentId]) === true) {
            $parentPath = tpBuildDeletedFolderPath($parentId, $deletedFolders, $existingPaths, $memo);
        }
    }

    if ($parentPath !== '') {
        $memo[$folderId] = $parentPath . ' / ' . $title;
    } else {
        $memo[$folderId] = $title;
    }

    return (string) $memo[$folderId];
}

/**
 * Read deleted folders from misc table (type folder_deleted) and return a normalized map:
 *   [folderId => ['id'=>..,'parent_id'=>..,'title'=>.., ...]]
 *
 * Supports both legacy "csv" format and JSON format.
 */
function tpGetDeletedFoldersFromMisc(): array
{
    $deletedFolders = array();

    $rows = DB::query(
        'SELECT intitule, valeur, created_at
        FROM ' . prefixTable('misc') . '
        WHERE type = %s',
        'folder_deleted'
    );

    foreach ($rows as $record) {
        $folderData = tpParseFolderDeletedValeur((string) $record['valeur']);
        if (empty($folderData) === true || empty($folderData['id']) === true) {
            continue;
        }

        $folderId = (int) $folderData['id'];
        $deletedFolders[$folderId] = $folderData;
        $deletedFolders[$folderId]['id'] = $folderId;
        $deletedFolders[$folderId]['parent_id'] = (int) ($folderData['parent_id'] ?? 0);
        $deletedFolders[$folderId]['title'] = (string) ($folderData['title'] ?? '');
        // Deletion timestamp (created_at from misc)
        $deletedFolders[$folderId]['deleted_at'] = (int) ($record['created_at'] ?? 0);
    }

    return $deletedFolders;
}

/**
 * Build a parent => children index from deleted folders.
 *
 * @return array<int, array<int>>
 */
function tpBuildDeletedFoldersChildrenMap(array $deletedFolders): array
{
    $children = array();

    foreach ($deletedFolders as $folderId => $folderData) {
        $parentId = (int) ($folderData['parent_id'] ?? 0);
        if ($parentId <= 0) {
            continue;
        }

        if (isset($children[$parentId]) === false) {
            $children[$parentId] = array();
        }
        $children[$parentId][] = (int) $folderId;
    }

    return $children;
}

/**
 * Collect the full subtree of a deleted folder (folder itself + deleted descendants).
 *
 * @return array<int>
 */
function tpCollectDeletedFolderSubtree(int $rootFolderId, array $childrenMap): array
{
    if ($rootFolderId <= 0) {
        return array();
    }

    $seen = array();
    $stack = array((int) $rootFolderId);

    while (empty($stack) === false) {
        $id = (int) array_pop($stack);
        if ($id <= 0 || isset($seen[$id]) === true) {
            continue;
        }

        $seen[$id] = true;

        if (isset($childrenMap[$id]) === true) {
            foreach ($childrenMap[$id] as $childId) {
                $stack[] = (int) $childId;
            }
        }
    }

    return array_map('intval', array_keys($seen));
}

/**
 * Compute deleted items count for a deleted folder subtree.
 */
function tpComputeDeletedFolderSubtreeItemsCount(int $folderId, array $childrenMap, array $directCounts, array &$memo): int
{
    if (isset($memo[$folderId]) === true) {
        return (int) $memo[$folderId];
    }

    $count = (int) ($directCounts[$folderId] ?? 0);

    if (isset($childrenMap[$folderId]) === true) {
        foreach ($childrenMap[$folderId] as $childId) {
            $count += tpComputeDeletedFolderSubtreeItemsCount((int) $childId, $childrenMap, $directCounts, $memo);
        }
    }

    $memo[$folderId] = $count;

    return $count;
}

/**
 * Retrieve direct deletion information (date and user) for deleted folders from items logs.
 *
 * The folder deletion itself is stored in `misc` (type=folder_deleted) but doesn't store the user.
 * When a folder is deleted, Teampass logs deletion for each item with action `at_delete`.
 * We infer the folder deletion actor from the latest `at_delete` log among items directly inside the folder.
 *
 * @return array<int, array{user_id:int, date:int}>
 */
function tpGetDirectDeletionInfoForDeletedFoldersFromItemsLogs(array $folderIds): array
{
    if (empty($folderIds) === true) {
        return array();
    }

    $folderIds = array_values(array_unique(array_map('intval', $folderIds)));

    $rows = DB::query(
        'SELECT m.folder_id AS folder_id, m.max_date AS max_date, MIN(l.id_user) AS id_user
        FROM (
            SELECT i.id_tree AS folder_id, MAX(CAST(l.date AS UNSIGNED)) AS max_date
            FROM ' . prefixTable('log_items') . ' AS l
            INNER JOIN ' . prefixTable('items') . ' AS i ON (l.id_item = i.id)
            WHERE l.action = %s
              AND i.id_tree IN %li
            GROUP BY i.id_tree
        ) AS m
        INNER JOIN ' . prefixTable('log_items') . ' AS l ON (l.action = %s AND CAST(l.date AS UNSIGNED) = m.max_date)
        INNER JOIN ' . prefixTable('items') . ' AS i ON (l.id_item = i.id AND i.id_tree = m.folder_id)
        GROUP BY m.folder_id, m.max_date',
        'at_delete',
        $folderIds,
        'at_delete'
    );

    $map = array();
    foreach ($rows as $row) {
        $folderId = (int) ($row['folder_id'] ?? 0);
        if ($folderId <= 0) {
            continue;
        }

        $map[$folderId] = array(
            'user_id' => (int) ($row['id_user'] ?? 0),
            'date' => (int) ($row['max_date'] ?? 0),
        );
    }

    return $map;
}

/**
 * Resolve deletion date/user for a deleted folder.
 *
 * Priority:
 *  - If deletion info exists in the misc JSON payload (future-proof)
 *  - Else infer from direct items logs (same folder)
 *  - Else inherit from first descendant folder that has the info
 *
 * @param array<int, array<string, mixed>> $deletedFolders
 * @param array<int, array<int>> $childrenMap
 * @param array<int, array{user_id:int, date:int}> $directDeletionInfo
 * @param array<int, array{user_id:int|null, date:int|null}> $memo
 *
 * @return array{user_id:int|null, date:int|null}
 */
function tpResolveDeletedFolderDeletionInfo(
    int $folderId,
    array $deletedFolders,
    array $childrenMap,
    array $directDeletionInfo,
    array &$memo
): array {
    if (isset($memo[$folderId]) === true) {
        return $memo[$folderId];
    }

    $resolved = array(
        'user_id' => null,
        'date' => null,
    );

    $fd = $deletedFolders[$folderId] ?? null;
    if (is_array($fd) === true) {
        // Date
        if (isset($fd['deleted_at']) === true && is_numeric($fd['deleted_at']) === true && (int) $fd['deleted_at'] > 0) {
            $resolved['date'] = (int) $fd['deleted_at'];
        } elseif (isset($fd['created_at']) === true && is_numeric($fd['created_at']) === true && (int) $fd['created_at'] > 0) {
            $resolved['date'] = (int) $fd['created_at'];
        }

        // User id (future-proof if stored in JSON payload)
        foreach (array('deleted_by', 'deleted_by_user_id', 'user_id', 'id_user') as $key) {
            if (isset($fd[$key]) === true && is_numeric($fd[$key]) === true && (int) $fd[$key] > 0) {
                $resolved['user_id'] = (int) $fd[$key];
                break;
            }
        }
    }

    // Direct logs
    if ($resolved['user_id'] === null && isset($directDeletionInfo[$folderId]) === true) {
        $uid = (int) $directDeletionInfo[$folderId]['user_id'];
        if ($uid > 0) {
            $resolved['user_id'] = $uid;
        }
        if ($resolved['date'] === null) {
            $dt = (int) $directDeletionInfo[$folderId]['date'];
            if ($dt > 0) {
                $resolved['date'] = $dt;
            }
        }
    }

    // Inherit from children if still missing
    if (($resolved['user_id'] === null || $resolved['date'] === null) && isset($childrenMap[$folderId]) === true) {
        foreach ($childrenMap[$folderId] as $childId) {
            $childInfo = tpResolveDeletedFolderDeletionInfo((int) $childId, $deletedFolders, $childrenMap, $directDeletionInfo, $memo);
            if ($resolved['user_id'] === null && $childInfo['user_id'] !== null) {
                $resolved['user_id'] = $childInfo['user_id'];
            }
            if (($resolved['date'] === null || (int) $resolved['date'] <= 0) && $childInfo['date'] !== null && (int) $childInfo['date'] > 0) {
                $resolved['date'] = $childInfo['date'];
            }

            if ($resolved['user_id'] !== null && $resolved['date'] !== null) {
                break;
            }
        }
    }

    $memo[$folderId] = $resolved;

    return $resolved;
}

/**
 * Compute a folder depth in deleted folders graph (used to restore parents first).
 */
function tpGetDeletedFolderDepth(int $folderId, array $deletedFolders, array &$memo): int
{
    if (isset($memo[$folderId]) === true) {
        return (int) $memo[$folderId];
    }

    if (isset($deletedFolders[$folderId]) === false) {
        $memo[$folderId] = 0;
        return 0;
    }

    $parentId = (int) ($deletedFolders[$folderId]['parent_id'] ?? 0);
    if ($parentId <= 0 || isset($deletedFolders[$parentId]) === false) {
        $memo[$folderId] = 0;
        return 0;
    }

    $memo[$folderId] = 1 + tpGetDeletedFolderDepth($parentId, $deletedFolders, $memo);
    return (int) $memo[$folderId];
}

/**
 * Ensure a folder has a password complexity policy (misc: type=complex).
 * Required for correct item editability after folder restore.
 */
function tpEnsureFolderComplexity(int $folderId, int $defaultComplexity): void
{
    if ($folderId <= 0) {
        return;
    }

    $row = DB::queryFirstRow(
        'SELECT valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %i',
        'complex',
        $folderId
    );

    if (isset($row['valeur']) === false) {
        DB::insert(
            prefixTable('misc'),
            array(
                'type' => 'complex',
                'intitule' => (int) $folderId,
                'valeur' => (int) $defaultComplexity,
            )
        );
        return;
    }

    if (trim((string) $row['valeur']) === '') {
        DB::update(
            prefixTable('misc'),
            array(
                'valeur' => (int) $defaultComplexity,
            ),
            'type = %s AND intitule = %i',
            'complex',
            $folderId
        );
    }
}

/**
 * Keep the recycled folders the session user may see (see recycle_bin_logic.php).
 *
 * @param array<int, array<string, mixed>> $deletedFolders Output of tpGetDeletedFoldersFromMisc()
 * @return array<int, array<string, mixed>>
 */
function tpRecycleBinVisibleDeletedFolders(array $deletedFolders): array
{
    $session = SessionManager::getSession();

    return recycleBinVisibleDeletedFolders(
        $deletedFolders,
        (int) $session->get('user-admin') === 1,
        (array) ($session->get('user-accessible_folders') ?? array()),
        (array) ($session->get('user-personal_folders') ?? array())
    );
}

/**
 * Build the SQL predicate limiting recycled items to the ones the session user may see
 * (see recycle_bin_logic.php).
 *
 * @param string $itemAlias SQL alias of the items table
 */
function tpRecycleBinItemScopeSql(string $itemAlias): string
{
    $session = SessionManager::getSession();
    $userId = (int) $session->get('user-id');
    $isAdmin = (int) $session->get('user-admin') === 1;

    return recycleBinItemScopeSql(
        $itemAlias,
        $isAdmin,
        (array) ($session->get('user-accessible_folders') ?? array()),
        $userId,
        $isAdmin === true ? array() : securityPostureUserRoleIds($userId),
        prefixTable('restriction_to_roles')
    );
}

/**
 * Tell whether the session user may permanently delete a recycled folder subtree: they must see
 * every folder of it and every soft-deleted item it holds (see recycle_bin_logic.php).
 *
 * @param array<int> $subtree Output of tpCollectDeletedFolderSubtree() on the full index
 * @param array<int, array<string, mixed>> $visibleDeletedFolders Output of tpRecycleBinVisibleDeletedFolders()
 */
function tpRecycleBinCanPurgeSubtree(array $subtree, array $visibleDeletedFolders): bool
{
    if (recycleBinSubtreeIsVisible($subtree, $visibleDeletedFolders) === false) {
        return false;
    }

    $session = SessionManager::getSession();
    if ((int) $session->get('user-admin') === 1) {
        return true;
    }
    $userId = (int) $session->get('user-id');

    $hiddenItems = DB::queryFirstField(
        'SELECT COUNT(*)
        FROM ' . prefixTable('items') . ' AS i
        WHERE i.id_tree IN %li AND i.inactif = %i
        AND NOT ' . itemRestrictionSqlPredicate(
            $userId,
            securityPostureUserRoleIds($userId),
            'i',
            prefixTable('restriction_to_roles')
        ),
        array_map('intval', $subtree),
        1
    );

    return (int) $hiddenItems === 0;
}

/**
 * Keep only the posted item ids that the recycle bin lists to the caller: soft-deleted items
 * of an existing folder, within the caller's scope. Purging or restoring any other id is
 * refused silently (GHSA-4jq3-w38q-6wrq).
 *
 * @param array<int|string, mixed> $rawIds Item ids posted by the client
 * @return list<int>
 */
function tpRecycledItemIds(array $rawIds): array
{
    $ids = array();
    foreach ($rawIds as $rawId) {
        $itemId = is_scalar($rawId) === true ? (int) $rawId : 0;
        if ($itemId > 0) {
            $ids[$itemId] = true;
        }
    }
    if (count($ids) === 0) {
        return array();
    }

    $recycled = DB::queryFirstColumn(
        'SELECT i.id
        FROM ' . prefixTable('items') . ' AS i
        INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)
        WHERE i.id IN %li AND i.inactif = %i AND TRIM(COALESCE(i.deleted_at, %s)) <> %s
        AND ' . tpRecycleBinItemScopeSql('i'),
        array_keys($ids),
        1,
        '',
        ''
    );

    return array_values(array_map('intval', $recycled));
}

/**
 * Permanently delete an item and its dependent records.
 */
function tpHardDeleteItem(int $itemId, ?int $deletedFolderId = null): void
{
    global $SETTINGS;

    if ($itemId <= 0) {
        return;
    }

    DB::startTransaction();
    try {
        // A restore or a second purge may have finished since the selection was checked.
        $folder = DB::queryFirstField(
            'SELECT id_tree FROM ' . prefixTable('items') . ' WHERE id = %i AND inactif = 1 FOR UPDATE',
            $itemId
        );
        if ($folder === null || ($deletedFolderId === null
            ? tpRecycledItemIds([$itemId]) === []
            : (int) $folder !== $deletedFolderId)) {
            DB::rollback();
            return;
        }

        $actorId = (int) (SessionManager::getSession()->get('user-id') ?? 0);
        if (bumpItemRevision($itemId, 'purged', $actorId, (int) $folder) <= 0) {
            throw new RuntimeException('Could not journal the item purge');
        }
        $tokens = purgeItemAttachmentRows($itemId);
        tpDeleteItemRecords($itemId);
        DB::commit();
    } catch (Throwable $e) {
        DB::rollback();
        throw $e;
    }
    cleanupPurgedItemAttachments($tokens, (string) ($SETTINGS['path_to_upload_folder'] ?? ''));
}

/**
 * Remove the remaining records of a locked, authorized recycled item.
 */
function tpDeleteItemRecords(int $itemId): void
{
    // Delete item logs
    DB::delete(prefixTable('log_items'), 'id_item = %i', $itemId);

    // Delete deletion policy (if any)
    DB::delete(prefixTable('automatic_del'), 'item_id = %i', $itemId);

    // Delete OTP data
    DB::delete(prefixTable('items_otp'), 'item_id = %i', $itemId);

    // Delete edition / change history
    DB::delete(prefixTable('items_change'), 'item_id = %i', $itemId);
    DB::delete(prefixTable('items_edition'), 'item_id = %i', $itemId);

    // Delete KB link
    DB::delete(prefixTable('kb_items'), 'item_id = %i', $itemId);

    // Delete sharekeys for the item itself
    DB::delete(prefixTable('sharekeys_items'), 'object_id = %i', $itemId);

    // Delete custom fields and their sharekeys
    $fields = DB::query(
        'SELECT id
        FROM ' . prefixTable('categories_items') . '
        WHERE item_id = %i',
        $itemId
    );
    foreach ($fields as $field) {
        DB::delete(prefixTable('sharekeys_fields'), 'object_id = %i', (int) $field['id']);
    }
    DB::delete(prefixTable('categories_items'), 'item_id = %i', $itemId);

    // Delete passkeys and their sharekeys
    DB::query(
        'DELETE FROM ' . prefixTable('sharekeys_webauthn') . '
        WHERE object_id IN (SELECT id FROM ' . prefixTable('webauthn_credentials') . ' WHERE item_id = %i)',
        $itemId
    );
    DB::delete(prefixTable('webauthn_credentials'), 'item_id = %i', $itemId);

    // Finally delete the item itself
    DB::delete(prefixTable('items'), 'id = %i', $itemId);
}

/**
 * ------------------------------
 * Utilities / Health helpers
 * ------------------------------
 */

function tpFormatDbVersionShort(string $version): string
{
    $version = trim($version);
    if ($version === '') {
        return '';
    }

    // Typical MariaDB example: 11.4.7-MariaDB-0ubuntu0.24.04.1
    if (preg_match('/^(\d+(?:\.\d+){1,3})-(MariaDB|MySQL)/i', $version, $m) === 1) {
        return $m[1] . '-' . $m[2];
    }

    // Fallback: keep first numeric part
    if (preg_match('/^(\d+(?:\.\d+){1,3})/', $version, $m) === 1) {
        return $m[1];
    }

    return $version;
}

function tpGetCpuCores(): int
{
    $detected = 1;
    $cpuinfo = '/proc/cpuinfo';
    if (is_readable($cpuinfo) === true) {
        $content = @file_get_contents($cpuinfo);
        if ($content !== false) {
            preg_match_all('/^processor\s*:/m', $content, $m);
            $count = count($m[0]);
            if ($count > 0) {
                $detected = $count;
            }
        }
    }

    $env = getenv('NUMBER_OF_PROCESSORS');
    if ($detected === 1 && $env !== false && (int) $env > 0) {
        $detected = (int) $env;
    }

    // Respect container CPU quotas instead of always reporting host capacity.
    $quotaFiles = array(
        array('/sys/fs/cgroup/cpu.max', true),
        array('/sys/fs/cgroup/cpu/cpu.cfs_quota_us', false),
    );
    foreach ($quotaFiles as $quotaDefinition) {
        [$quotaPath, $isV2] = $quotaDefinition;
        if (is_readable($quotaPath) === false) {
            continue;
        }

        if ($isV2 === true) {
            $parts = preg_split('/\s+/', trim((string) file_get_contents($quotaPath)));
            if (is_array($parts) === false || count($parts) < 2 || $parts[0] === 'max') {
                continue;
            }
            $quota = (int) $parts[0];
            $period = (int) $parts[1];
        } else {
            $periodPath = '/sys/fs/cgroup/cpu/cpu.cfs_period_us';
            if (is_readable($periodPath) === false) {
                continue;
            }
            $quota = (int) trim((string) file_get_contents($quotaPath));
            $period = (int) trim((string) file_get_contents($periodPath));
        }

        if ($quota > 0 && $period > 0) {
            $detected = min($detected, max(1, (int) ceil($quota / $period)));
        }
    }

    return max(1, $detected);
}

function tpGetMemInfo(): array
{
    $meminfo = '/proc/meminfo';
    $result = array(
        'total_mb' => 0,
        'available_mb' => 0,
        'used_mb' => 0,
        'used_percent' => 0,
        'swap_total_mb' => 0,
        'swap_free_mb' => 0,
        'source' => 'unavailable',
    );

    if (is_readable($meminfo) === true) {
        $lines = @file($meminfo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines !== false) {
            $vals = array();
            foreach ($lines as $line) {
                if (preg_match('/^(\w+):\s+(\d+)\s+kB$/', $line, $m) === 1) {
                    $vals[$m[1]] = (int) $m[2];
                }
            }

            $totalKb = (int) ($vals['MemTotal'] ?? 0);
            $availKb = (int) ($vals['MemAvailable'] ?? 0);
            $swapTotalKb = (int) ($vals['SwapTotal'] ?? 0);
            $swapFreeKb = (int) ($vals['SwapFree'] ?? 0);

            $totalMb = (int) round($totalKb / 1024);
            $availMb = (int) round($availKb / 1024);
            $usedMb = max(0, $totalMb - $availMb);

            $result['total_mb'] = $totalMb;
            $result['available_mb'] = $availMb;
            $result['used_mb'] = $usedMb;
            $result['used_percent'] = $totalMb > 0 ? round(($usedMb / $totalMb) * 100, 2) : 0;
            $result['swap_total_mb'] = (int) round($swapTotalKb / 1024);
            $result['swap_free_mb'] = (int) round($swapFreeKb / 1024);
            $result['source'] = 'host';
        }
    }

    $cgroupCandidates = array(
        array('/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory.current', 'cgroup_v2'),
        array('/sys/fs/cgroup/memory/memory.limit_in_bytes', '/sys/fs/cgroup/memory/memory.usage_in_bytes', 'cgroup_v1'),
    );
    foreach ($cgroupCandidates as $candidate) {
        [$limitPath, $usagePath, $source] = $candidate;
        if (is_readable($limitPath) === false || is_readable($usagePath) === false) {
            continue;
        }

        $limitRaw = trim((string) file_get_contents($limitPath));
        $usageRaw = trim((string) file_get_contents($usagePath));
        if ($limitRaw === 'max' || ctype_digit($limitRaw) === false || ctype_digit($usageRaw) === false) {
            continue;
        }

        $limitBytes = (int) $limitRaw;
        $usageBytes = (int) $usageRaw;
        $hostBytes = (int) $result['total_mb'] * 1024 * 1024;
        if ($limitBytes <= 0 || ($hostBytes > 0 && $limitBytes >= $hostBytes)) {
            continue;
        }

        $totalMb = max(1, (int) round($limitBytes / 1024 / 1024));
        $usedMb = max(0, min($totalMb, (int) round($usageBytes / 1024 / 1024)));
        $result['total_mb'] = $totalMb;
        $result['used_mb'] = $usedMb;
        $result['available_mb'] = max(0, $totalMb - $usedMb);
        $result['used_percent'] = round(($usedMb / $totalMb) * 100, 2);
        $result['source'] = $source;
        break;
    }

    return $result;
}

function tpGetDiskInfo(array $paths): array
{
    $out = array();
    $seen = array();

    foreach ($paths as $p) {
        $p = trim((string) $p);
        if ($p === '') {
            continue;
        }

        $real = realpath($p);
        if ($real === false) {
            // fallback to root directory of the path
            $real = realpath(dirname($p));
        }
        if ($real === false) {
            $real = '/';
        }

        $stat = @stat($real);
        $filesystemKey = $stat !== false
            ? 'dev:' . (string) $stat['dev']
            : 'path:' . $real;

        if (isset($seen[$filesystemKey]) === true) {
            $index = (int) $seen[$filesystemKey];
            if (in_array($real, $out[$index]['paths'], true) === false) {
                $out[$index]['paths'][] = $real;
            }
            continue;
        }
        $seen[$filesystemKey] = count($out);

        $total = @disk_total_space($real);
        $free = @disk_free_space($real);

        if ($total === false || $free === false || $total <= 0) {
            $out[] = array(
                'path' => $real,
                'paths' => array($real),
                'total_gb' => 0,
                'free_gb' => 0,
                'used_percent' => 0,
            );
            continue;
        }

        $used = $total - $free;
        $usedPercent = round(($used / $total) * 100, 2);

        $out[] = array(
            'path' => $real,
            'paths' => array($real),
            'total_gb' => round($total / 1024 / 1024 / 1024, 2),
            'free_gb' => round($free / 1024 / 1024 / 1024, 2),
            'used_percent' => $usedPercent,
        );
    }

    return $out;
}

function tpGetPhpIniInfo(): array
{
    $keys = array(
        'memory_limit',
        'max_execution_time',
        'max_input_time',
        'post_max_size',
        'upload_max_filesize',
        'max_file_uploads',
        'max_input_vars',
        'default_socket_timeout',
        'date.timezone',
    );

    $ini = array();
    foreach ($keys as $k) {
        $ini[$k] = (string) ini_get($k);
    }

    return array(
        'version' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'runtime_scope' => PHP_SAPI === 'cli' ? 'cli' : 'web',
        'ini' => $ini,
    );
}

function tpGetOpcacheInfo(): array
{
    $enabled = extension_loaded('Zend OPcache') === true;

    $out = array(
        'enabled' => $enabled,
        'configuration' => array(),
        'status' => array(),
    );

    if ($enabled === false) {
        return $out;
    }

    if (function_exists('opcache_get_configuration') === true) {
        $cfg = @opcache_get_configuration();
        if (is_array($cfg) === true) {
            $directives = $cfg['directives'];
            // Keep only a small subset
            $wanted = array(
                'opcache.enable',
                'opcache.enable_cli',
                'opcache.memory_consumption',
                'opcache.interned_strings_buffer',
                'opcache.max_accelerated_files',
                'opcache.revalidate_freq',
                'opcache.validate_timestamps',
                'opcache.save_comments',
                'opcache.jit',
                'opcache.jit_buffer_size',
            );
            foreach ($wanted as $w) {
                if (isset($directives[$w]) === true) {
                    $out['configuration'][$w] = $directives[$w];
                }
            }
        }
    }

    if (function_exists('opcache_get_status') === true) {
        $st = @opcache_get_status(false);
        if (is_array($st) === true) {
            $mem = $st['memory_usage'] ?? array();
            $stats = $st['opcache_statistics'] ?? array();

            $out['status'] = array(
                'opcache_enabled' => (bool) ($st['opcache_enabled'] ?? true),
                'cache_full' => (bool) ($st['cache_full'] ?? false),
                'used_memory_mb' => isset($mem['used_memory']) ? round(((float) $mem['used_memory']) / 1024 / 1024, 2) : 0,
                'free_memory_mb' => isset($mem['free_memory']) ? round(((float) $mem['free_memory']) / 1024 / 1024, 2) : 0,
                'wasted_memory_mb' => isset($mem['wasted_memory']) ? round(((float) $mem['wasted_memory']) / 1024 / 1024, 2) : 0,
                'num_cached_scripts' => (int) ($stats['num_cached_scripts'] ?? 0),
                'hits' => (int) ($stats['hits'] ?? 0),
                'misses' => (int) ($stats['misses'] ?? 0),
                'blacklist_misses' => (int) ($stats['blacklist_misses'] ?? 0),
                'oom_restarts' => (int) ($stats['oom_restarts'] ?? 0),
                'hash_restarts' => (int) ($stats['hash_restarts'] ?? 0),
                'manual_restarts' => (int) ($stats['manual_restarts'] ?? 0),
            );
        }
    }

    return $out;
}

function tpTableExists(string $tableName): bool
{
    $count = (int) DB::queryFirstField(
        'SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE table_schema = DATABASE() AND table_name = %s',
        $tableName
    );

    return $count > 0;
}

function tpColumnExists(string $tableName, string $columnName): bool
{
    $count = (int) DB::queryFirstField(
        'SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s',
        $tableName,
        $columnName
    );

    return $count > 0;
}

function tpGetTableInfo(string $tableName, string $dbName = ''): array
{
    $tableName = trim($tableName);
    if ($tableName === '') {
        return array(
            'name' => '',
            'engine' => '',
            'rows' => 0,
            'size_mb' => 0,
            'free_mb' => 0,
            'fragmentation_ratio' => 0,
            'status' => 'info',
        );
    }

    if ($dbName === '') {
        $dbName = (string) DB::queryFirstField('SELECT DATABASE()');
    }

    $row = array();

    // Preferred: information_schema (more consistent across engines)
    try {
        $row = (array) DB::queryFirstRow(
            'SELECT table_name, engine, table_rows, data_length, index_length, data_free
            FROM information_schema.TABLES
            WHERE table_schema = %s AND table_name = %s',
            $dbName,
            $tableName
        );
    } catch (Exception $e) {
        $row = array();
    }

    // Fallback: SHOW TABLE STATUS (works when information_schema is filtered)
    if (empty($row) === true) {
        try {
            $st = (array) DB::queryFirstRow('SHOW TABLE STATUS LIKE %s', $tableName);
            if (empty($st) === false) {
                $row = array(
                    'table_name' => (string) ($st['Name'] ?? $tableName),
                    'engine' => (string) ($st['Engine'] ?? ''),
                    'table_rows' => (int) ($st['Rows'] ?? 0),
                    'data_length' => (float) ($st['Data_length'] ?? 0),
                    'index_length' => (float) ($st['Index_length'] ?? 0),
                    'data_free' => (float) ($st['Data_free'] ?? 0),
                );
            }
        } catch (Exception $e) {
            // ignore
        }
    }

    $sizeBytes = (float) (($row['data_length'] ?? 0) + ($row['index_length'] ?? 0));
    $sizeMb = round($sizeBytes / 1024 / 1024, 2);
    $freeMb = round(((float) ($row['data_free'] ?? 0)) / 1024 / 1024, 2);

    $ratio = 0;
    if ($sizeBytes > 0) {
        $ratio = round((((float) ($row['data_free'] ?? 0)) / $sizeBytes), 4);
    }

    $status = 'success';
    if ($freeMb >= 50 && $ratio >= 0.2) {
        $status = 'warning';
    }

    return array(
        'name' => (string) ($row['table_name'] ?? $tableName),
        'engine' => (string) ($row['engine'] ?? ''),
        'rows' => (int) ($row['table_rows'] ?? 0),
        'size_mb' => $sizeMb,
        'free_mb' => $freeMb,
        'fragmentation_ratio' => $ratio,
        'status' => $status,
    );
}


function tpGetTopTablesInfo(int $limit = 20, string $dbName = ''): array
{
    if ($dbName === '') {
        $dbName = (string) DB::queryFirstField('SELECT DATABASE()');
    }

    $prefix = prefixTable('users');
    $prefix = str_replace('`', '', $prefix);
    $prefix = substr($prefix, 0, -strlen('users'));

    $rows = array();

    // Preferred: information_schema
    try {
        $rows = DB::query(
            'SELECT table_name, engine, table_rows, data_length, index_length, data_free
            FROM information_schema.TABLES
            WHERE table_schema = %s AND table_name LIKE %ss
            ORDER BY (data_length + index_length) DESC
            LIMIT %i',
            $dbName,
            $prefix . '%',
            $limit
        );
    } catch (Exception $e) {
        $rows = array();
    }

    // Fallback: SHOW TABLE STATUS
    if (empty($rows) === true) {
        try {
            $st = DB::query('SHOW TABLE STATUS LIKE %s', $prefix . '%');
            $rows = array();
            foreach ($st as $r) {
                $rows[] = array(
                    'table_name' => (string) ($r['Name'] ?? ''),
                    'engine' => (string) ($r['Engine'] ?? ''),
                    'table_rows' => (int) ($r['Rows'] ?? 0),
                    'data_length' => (float) ($r['Data_length'] ?? 0),
                    'index_length' => (float) ($r['Index_length'] ?? 0),
                    'data_free' => (float) ($r['Data_free'] ?? 0),
                );
            }
        } catch (Exception $e) {
            $rows = array();
        }
    }

    // Last resort: no prefix filter
    if (empty($rows) === true) {
        try {
            $rows = DB::query(
                'SELECT table_name, engine, table_rows, data_length, index_length, data_free
                FROM information_schema.TABLES
                WHERE table_schema = %s
                ORDER BY (data_length + index_length) DESC
                LIMIT %i',
                $dbName,
                $limit
            );
        } catch (Exception $e) {
            $rows = array();
        }
    }

    // Final fallback: SHOW TABLE STATUS without filter (works even without information_schema privileges)
    if (empty($rows) === true) {
        try {
            $st = DB::query('SHOW TABLE STATUS');
            $rows = array();
            foreach ($st as $r) {
                $rows[] = array(
                    'table_name' => (string) ($r['Name'] ?? ''),
                    'engine' => (string) ($r['Engine'] ?? ''),
                    'table_rows' => (int) ($r['Rows'] ?? 0),
                    'data_length' => (float) ($r['Data_length'] ?? 0),
                    'index_length' => (float) ($r['Index_length'] ?? 0),
                    'data_free' => (float) ($r['Data_free'] ?? 0),
                );
            }

            usort($rows, static function (array $a, array $b): int {
                $sizeA = (float) ($a['data_length'] + $a['index_length']);
                $sizeB = (float) ($b['data_length'] + $b['index_length']);
                return $sizeB <=> $sizeA;
            });

            $rows = array_slice($rows, 0, $limit);
        } catch (Exception $e) {
            $rows = array();
        }
    }

    $out = array();
    foreach ($rows as $r) {
        $sizeBytes = (float) (($r['data_length'] ?? 0) + ($r['index_length'] ?? 0));
        $sizeMb = round($sizeBytes / 1024 / 1024, 2);
        $freeMb = round(((float) ($r['data_free'] ?? 0)) / 1024 / 1024, 2);
        $ratio = $sizeBytes > 0 ? round((((float) ($r['data_free'] ?? 0)) / $sizeBytes), 4) : 0;

        $status = 'success';
        if ($freeMb >= 50 && $ratio >= 0.2) {
            $status = 'warning';
        }

        $out[] = array(
            'name' => (string) ($r['table_name'] ?? ''),
            'engine' => (string) ($r['engine'] ?? ''),
            'rows' => (int) ($r['table_rows'] ?? 0),
            'size_mb' => $sizeMb,
            'free_mb' => $freeMb,
            'fragmentation_ratio' => $ratio,
            'status' => $status,
        );
    }

    return $out;
}


function tpGetSharekeysTableStats(string $tableName): array
{
    if (tpColumnExists($tableName, 'encryption_version') === false) {
        return array();
    }

    $row = DB::queryFirstRow(
        'SELECT
            COUNT(*) AS total,
            SUM(encryption_version = 1) AS v1,
            SUM(encryption_version = 3) AS v3,
            SUM(encryption_version IS NULL) AS nulls
        FROM ' . $tableName
    );

    return array(
        'table' => $tableName,
        'total' => (int) ($row['total'] ?? 0),
        'v1' => (int) ($row['v1'] ?? 0),
        'v3' => (int) ($row['v3'] ?? 0),
        'nulls' => (int) ($row['nulls'] ?? 0),
    );
}

/**
 * Identifies and counts orphaned records in sharekeys tables.
 * Orphans are records linked to non-existent objects, non-existent users, 
 * or inactive/deleted users.
 * * @param string $shortTableName The short name of the sharekey table (e.g., 'sharekeys_items').
 * @return array{missing_object: ?int, missing_user: int, inactive_user: int, orphans_total: int}
 */
function tpGetSharekeysOrphans(string $shortTableName): array
{
    $shortTableName = trim($shortTableName);
    $tableName = prefixTable($shortTableName);
    
    if (tpTableExists($tableName) === false) {
        return array('missing_object' => null, 'missing_user' => 0, 'inactive_user' => 0, 'orphans_total' => 0);
    }

    $missingObject = null;
    $missingUser = 0;
    $inactiveUser = 0;

    // Identify missing users (records with user_id not found in users table)
    $missingUser = (int) DB::queryFirstField(
        'SELECT COUNT(*)
        FROM ' . $tableName . ' s
        LEFT JOIN ' . prefixTable('users') . ' u ON u.id = s.user_id
        WHERE u.id IS NULL'
    );

    // Soft-deleted/disabled users are not considered "orphans" here as the user record still exists.
    // Sharekeys may be needed if the account is restored/re-enabled.

    $missingObject = null;
    $targetTable = '';

    // Determine target object table based on sharekey context
    switch ($shortTableName) {
        case 'sharekeys_items':
            $targetTable = 'items';
            break;
        case 'sharekeys_files':
            $targetTable = 'files';
            break;
        case 'sharekeys_suggestions':
            $targetTable = 'suggestion';
            break;
        case 'sharekeys_fields':
            $targetTable = 'categories_items';
            break;
        case 'sharekeys_webauthn':
            $targetTable = 'webauthn_credentials';
            break;
    }

    // Identify missing objects if the target table exists
    if (!empty($targetTable) && tpTableExists(prefixTable($targetTable))) {
        $missingObject = (int) DB::queryFirstField(
            'SELECT COUNT(*)
            FROM ' . $tableName . ' s
            LEFT JOIN ' . prefixTable($targetTable) . ' o ON o.id = s.object_id
            WHERE o.id IS NULL'
        );
    }

    $orphansTotal = $missingUser;
    if ($missingObject !== null) {
        $orphansTotal += $missingObject;
    }

    return array(
        'missing_object' => $missingObject,
        'missing_user' => $missingUser,
        'inactive_user' => $inactiveUser,
        'orphans_total' => $orphansTotal,
    );
}


function tpGetExcludedUserIds(): array
{
    return teampassGetSystemAccountIds();
}

function tpGetIntegrityHashStatus(array $SETTINGS, array $excludedUserIds = array()): array
{
    $out = array(
        'available' => false,
        'missing' => 0,
        'mismatch' => 0,
        'ok' => 0,
        'details' => array(
            'missing_seed' => 0,
            'missing_public_key' => 0,
            'missing_stored_hash' => 0,
            'mismatch_raw' => 0,
            'mismatch_even_trim' => 0,
        ),
        'users' => array(),
        'error' => '',
    );

    // Resolve secure file path
    $TEAMPASS_SECRETS = '';
    $secureFile = '';

    if (defined('TEAMPASS_SECRETS') === true) {
        $TEAMPASS_SECRETS = (string) constant('TEAMPASS_SECRETS');
    } else {
        $TEAMPASS_SECRETS = (string) ($SETTINGS['TEAMPASS_SECRETS'] ?? '');
    }

    if (defined('SECUREFILE') === true) {
        $secureFile = (string) constant('SECUREFILE');
    } else {
        $secureFile = (string) ($SETTINGS['securefile'] ?? '');
    }

    $fullPath = rtrim($TEAMPASS_SECRETS, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $secureFile;

    if ($TEAMPASS_SECRETS === '' || $secureFile === '' || is_readable($fullPath) === false) {
        $out['error'] = 'secure_file_not_readable';
        return $out;
    }

    if (class_exists('Defuse\\Crypto\\Key') === false) {
        $out['error'] = 'defuse_key_class_missing';
        return $out;
    }

    $serverSecret = '';
    try {
        $key = \Defuse\Crypto\Key::loadFromAsciiSafeString((string) file_get_contents($fullPath));
        $serverSecret = $key->saveToAsciiSafeString();
    } catch (Throwable $e) {
        $out['error'] = 'secure_file_invalid';
        return $out;
    }

    $out['available'] = true;

    $excludedSql = '';
    if (empty($excludedUserIds) === false) {
        $excludedSql = ' AND id NOT IN (' . implode(',', array_map('intval', $excludedUserIds)) . ')';
    }

    $users = DB::query(
        'SELECT id, login, user_derivation_seed, public_key, key_integrity_hash
        FROM ' . prefixTable('users') . '
        WHERE disabled = 0 AND deleted_at IS NULL' . $excludedSql
    );

    $maxListed = 50;
    foreach ($users as $u) {
        $id = (int) ($u['id'] ?? 0);
        $login = (string) ($u['login'] ?? '');

        $seed = (string) ($u['user_derivation_seed'] ?? '');
        $pub = (string) ($u['public_key'] ?? '');
        $stored = (string) ($u['key_integrity_hash'] ?? '');

        $seedTrim = trim($seed);
        $pubTrim = trim($pub);

        if ($seedTrim === '') {
            $out['details']['missing_seed']++;
            $out['missing']++;
            if (count($out['users']) < $maxListed) {
                $out['users'][] = array('id' => $id, 'login' => $login, 'reason' => 'missing_seed');
            }
            continue;
        }
        if ($pubTrim === '') {
            $out['details']['missing_public_key']++;
            $out['missing']++;
            if (count($out['users']) < $maxListed) {
                $out['users'][] = array('id' => $id, 'login' => $login, 'reason' => 'missing_public_key');
            }
            continue;
        }
        if (trim($stored) === '') {
            $out['details']['missing_stored_hash']++;
            $out['missing']++;
            if (count($out['users']) < $maxListed) {
                $out['users'][] = array('id' => $id, 'login' => $login, 'reason' => 'missing_hash');
            }
            continue;
        }

        $expectedRaw = hash_hmac('sha256', $seed . $pub, $serverSecret);
        $expectedTrim = hash_hmac('sha256', $seedTrim . $pubTrim, $serverSecret);

        if (hash_equals($expectedRaw, trim($stored)) === true) {
            $out['ok']++;
            continue;
        }

        $out['details']['mismatch_raw']++;

        // Some instances have stray spaces (seen in some migrations)
        if (hash_equals($expectedTrim, trim($stored)) === true) {
            $out['details']['mismatch_even_trim']++;
            // Still considered mismatch as it requires clean-up
        }

        $out['mismatch']++;
        if (count($out['users']) < $maxListed) {
            $out['users'][] = array('id' => $id, 'login' => $login, 'reason' => 'mismatch');
        }
    }

    return $out;
}

function tpGetUsersWithV1SharekeysButMigrated(array $excludedUserIds = array()): array
{
    $sharekeysSources = tpGetSharekeysUserUnionSources(1);
    if ($sharekeysSources === '') {
        return array();
    }

    $excludedSql = '';
    if (empty($excludedUserIds) === false) {
        $excludedSql = ' AND u.id NOT IN (' . implode(',', array_map('intval', $excludedUserIds)) . ')';
    }

    $sql = '
        SELECT u.id, u.login, SUM(t.cnt) AS v1_sharekeys
        FROM ' . prefixTable('users') . ' u
        INNER JOIN (
            ' . $sharekeysSources . '
        ) t ON t.user_id = u.id
        WHERE (u.encryption_version = 3 OR u.phpseclibv3_migration_completed = 1)
        AND u.disabled = 0 AND u.deleted_at IS NULL
        ' . $excludedSql . '
        GROUP BY u.id, u.login
        HAVING v1_sharekeys > 0
        ORDER BY v1_sharekeys DESC
        LIMIT 100
    ';

    $rows = DB::query($sql);

    $out = array();
    foreach ($rows as $r) {
        $out[] = array(
            'id' => (int) ($r['id'] ?? 0),
            'login' => (string) ($r['login'] ?? ''),
            'v1_sharekeys' => (int) ($r['v1_sharekeys'] ?? 0),
        );
    }

    return $out;
}

/**
 * Returns unioned sources to count v1/v3 sharekeys by user.
 * $targetVersion: 1 or 3
 *
 * Only non-empty keys count, as in the phpseclib v3 migration itself: a blanked row (the "I no
 * longer remember my previous password" reset keeps its version) holds no key to migrate, so
 * counting it reported a user as inconsistent forever.
 */
function tpGetSharekeysUserUnionSources(int $targetVersion): string
{
    $tables = array(
        'sharekeys_items',
        'sharekeys_files',
        'sharekeys_fields',
        'sharekeys_logs',
        'sharekeys_suggestions',
    );

    $parts = array();
    foreach ($tables as $t) {
        $tableName = prefixTable($t);
        if (tpTableExists($tableName) === false) {
            continue;
        }
        if (tpColumnExists($tableName, 'encryption_version') === false) {
            continue;
        }

        // safe: table names come from a fixed list + prefixTable
        $parts[] = 'SELECT user_id, COUNT(*) AS cnt FROM ' . $tableName . ' WHERE encryption_version = ' . (int) $targetVersion . ' AND share_key != "" GROUP BY user_id';
    }

    return implode("\nUNION ALL\n", $parts);
}

function tpGetUsersSharekeysVersionMismatch(array $excludedUserIds = array()): array
{
    $out = array(
        'v3_users_with_v1_sharekeys' => array(),
        'v1_users_with_v3_sharekeys' => array(),
    );

    $excludedSql = '';
    if (empty($excludedUserIds) === false) {
        $excludedSql = ' AND u.id NOT IN (' . implode(',', array_map('intval', $excludedUserIds)) . ')';
    }

    $v1Sources = tpGetSharekeysUserUnionSources(1);
    if ($v1Sources !== '') {
        $sql = '
            SELECT u.id, u.login, SUM(t.cnt) AS sharekeys
            FROM ' . prefixTable('users') . ' u
            INNER JOIN (
                ' . $v1Sources . '
            ) t ON t.user_id = u.id
            WHERE u.encryption_version = 3
            AND u.disabled = 0 AND u.deleted_at IS NULL
            ' . $excludedSql . '
            GROUP BY u.id, u.login
            HAVING sharekeys > 0
            ORDER BY sharekeys DESC
            LIMIT 50
        ';
        $rows = DB::query($sql);
        foreach ($rows as $r) {
            $out['v3_users_with_v1_sharekeys'][] = array(
                'id' => (int) ($r['id'] ?? 0),
                'login' => (string) ($r['login'] ?? ''),
                'sharekeys' => (int) ($r['sharekeys'] ?? 0),
            );
        }
    }

    $v3Sources = tpGetSharekeysUserUnionSources(3);
    if ($v3Sources !== '') {
        $sql = '
            SELECT u.id, u.login, SUM(t.cnt) AS sharekeys
            FROM ' . prefixTable('users') . ' u
            INNER JOIN (
                ' . $v3Sources . '
            ) t ON t.user_id = u.id
            WHERE u.encryption_version = 1
            AND u.disabled = 0 AND u.deleted_at IS NULL
            ' . $excludedSql . '
            GROUP BY u.id, u.login
            HAVING sharekeys > 0
            ORDER BY sharekeys DESC
            LIMIT 50
        ';
        $rows = DB::query($sql);
        foreach ($rows as $r) {
            $out['v1_users_with_v3_sharekeys'][] = array(
                'id' => (int) ($r['id'] ?? 0),
                'login' => (string) ($r['login'] ?? ''),
                'sharekeys' => (int) ($r['sharekeys'] ?? 0),
            );
        }
    }

    return $out;
}

/**
 * Health module helper: retrieve a Teampass "settings" value.
 * - If tpGetSettingsValue() exists (backups module loaded), use it.
 * - Else fallback to reading teampass_misc (type='settings').
 */
function tpHealthGetSettingsValue(string $key, string $default = ''): string
{
    $key = trim($key);
    if ($key === '') {
        return $default;
    }

    if (function_exists('tpGetSettingsValue') === true) {
        return (string) tpGetSettingsValue($key, $default);
    }

    // Fallback: read settings from misc table (no dependency on backups module)
    if (function_exists('tpTableExists') === false || function_exists('prefixTable') === false) {
        return $default;
    }
    if (tpTableExists(prefixTable('misc')) === false) {
        return $default;
    }

    $val = DB::queryFirstField(
        'SELECT valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s
        LIMIT 1',
        'settings',
        $key
    );

    if ($val === null) {
        return $default;
    }

    $s = (string) $val;
    return $s === '' ? $default : $s;
}

/**
 * Returns the default directory for on-the-fly backups (storage/onthefly).
 * Duplicated from backups.queries.php because utilities.queries.php is a
 * standalone script with its own include chain.
 */
function tpHealthGetOntheflyBackupDefaultDir(): string
{
    return defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/onthefly' : __DIR__ . '/../../storage/onthefly';
}

function tpGetBackupsStatus(array $SETTINGS): array
{
    $now = time();

    // Ensure backup metadata helpers are available (used by backups module)
    $backupFunctionsPath = __DIR__ . '/backup.functions.php';
    if (is_file($backupFunctionsPath) === true) {
        require_once $backupFunctionsPath;
    }

    // On-the-fly backups directory
    $ontheflyDir = rtrim(tpHealthGetOntheflyBackupDefaultDir(), '/');

    // Scheduled output dir is configurable; default is storage/backups
    $scheduledDir = defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/backups' : __DIR__ . '/../../storage/backups';
    $scheduledDir = (string) tpHealthGetSettingsValue('bck_scheduled_output_dir', $scheduledDir);
    if ($scheduledDir === '') {
        $scheduledDir = defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/backups' : __DIR__ . '/../../storage/backups';
    }
    $scheduledDir = rtrim((string) $scheduledDir, '/');

    $externalizedEnabled = (int) tpHealthGetSettingsValue('bck_externalized_enabled', '0');
    $externalizedDestinationType = function_exists('tpBackupResolveExternalizedDestinationType') === true
        ? tpBackupResolveExternalizedDestinationType((string) tpHealthGetSettingsValue('bck_externalized_destination_type', 'local_directory'))
        : (string) tpHealthGetSettingsValue('bck_externalized_destination_type', 'local_directory');
    $externalizedDir = (string) tpHealthGetSettingsValue('bck_externalized_target_dir', '');

    // Expected values (current instance)
    $expectedSchemaLevel = function_exists('tpGetSchemaLevel') === true ? (string) tpGetSchemaLevel() : '';
    $expectedTpFilesVersion = function_exists('tpGetTpFilesVersion') === true ? (string) tpGetTpFilesVersion() : '';

    // ------------------------
    // List files (all + latest)
    // ------------------------
    $scheduledAll = tpListBackupSqlFiles($scheduledDir, true, 0);
    $ontheflyAll = tpListBackupSqlFiles($ontheflyDir, false, 0);
    $externalizedAll = tpListExternalizedBackupFilesForHealth(
        $externalizedDestinationType,
        $externalizedDir,
        $SETTINGS,
        0
    );

    $scheduledLatest = tpListBackupSqlFiles($scheduledDir, true, 10);
    $ontheflyLatest = tpListBackupSqlFiles($ontheflyDir, false, 10);
    $externalizedLatest = isset($externalizedAll['error']) === true
        ? $externalizedAll
        : array_slice($externalizedAll, 0, 10);

    // ------------------------
    // Orphan metadata (.meta.json) monitoring
    // ------------------------
    $scheduledMetaOrphans = function_exists('tpListOrphanBackupMetaFiles') ? count(tpListOrphanBackupMetaFiles($scheduledDir)) : 0;
    $ontheflyMetaOrphans = function_exists('tpListOrphanBackupMetaFiles') ? count(tpListOrphanBackupMetaFiles($ontheflyDir)) : 0;
    $externalizedMetaOrphans = (
        $externalizedDestinationType === 'local_directory'
        && $externalizedDir !== ''
        && is_dir($externalizedDir) === true
        && function_exists('tpListOrphanBackupMetaFiles') === true
    ) ? count(tpListOrphanBackupMetaFiles($externalizedDir)) : 0;

    // ------------------------
    // Build directory health (stats are computed on ALL files)
    // ------------------------
    $scheduledDirHealth = tpBuildBackupDirHealth(
        $scheduledDir,
        'health_backup_scheduled',
        $scheduledLatest,
        $scheduledMetaOrphans,
        array(
            'all_files' => $scheduledAll,
            'expected_schema_level' => $expectedSchemaLevel,
            'expected_tp_files_version' => $expectedTpFilesVersion,
        )
    );

    $ontheflyDirHealth = tpBuildBackupDirHealth(
        $ontheflyDir,
        'health_backup_onthefly',
        $ontheflyLatest,
        $ontheflyMetaOrphans,
        array(
            'all_files' => $ontheflyAll,
            'expected_schema_level' => $expectedSchemaLevel,
            'expected_tp_files_version' => $expectedTpFilesVersion,
        )
    );

    $externalizedDirHealth = tpBuildBackupDirHealth(
        $externalizedDir,
        'health_backup_externalized',
        $externalizedLatest,
        $externalizedMetaOrphans,
        array(
            'all_files' => $externalizedAll,
            'expected_schema_level' => $expectedSchemaLevel,
            'expected_tp_files_version' => $expectedTpFilesVersion,
        )
    );
    $externalizedDirHealth['enabled'] = $externalizedEnabled === 1;
    $externalizedDirHealth['destination_type'] = $externalizedDestinationType;
    if ($externalizedEnabled !== 1) {
        $externalizedDirHealth['summary']['status'] = 'info';
        $externalizedDirHealth['summary']['text_key'] = 'health_backup_no_data';
    }

    // ------------------------
    // Summary: last backup age (best effort across all dirs)
    // ------------------------
    $lastMtime = 0;
    $summaryLists = array($scheduledAll, $ontheflyAll);
    if ($externalizedEnabled === 1) {
        $summaryLists[] = $externalizedAll;
    }
    foreach ($summaryLists as $list) {
        if (isset($list['error']) === true || empty($list) === true) {
            continue;
        }
        foreach ($list as $f) {
            $mt = (int) ($f['mtime'] ?? 0);
            if ($mt > $lastMtime) {
                $lastMtime = $mt;
            }
        }
    }
    $lastAgeHours = $lastMtime > 0 ? round(($now - $lastMtime) / 3600, 2) : null;

    // ------------------------
    // Scheduler health (settings)
    // ------------------------
    $scheduler = array(
        'enabled' => false,
        'frequency' => 'daily',
        'output_dir' => $scheduledDir,
        'retention_days' => 0,
        'next_run_at' => 0,
        'last_run_at' => 0,
        'last_status' => '',
        'last_message' => '',
        'last_completed_at' => 0,
        'handler_interval_minutes' => 1,
        'overdue_grace_seconds' => 600,
        'health_status' => 'info',
        'health_text_key' => 'health_backup_scheduler_disabled',
    );

    $scheduler['enabled'] = (int) tpHealthGetSettingsValue('bck_scheduled_enabled', '0') === 1;
    $scheduler['frequency'] = (string) tpHealthGetSettingsValue('bck_scheduled_frequency', 'daily');
    $scheduler['output_dir'] = (string) tpHealthGetSettingsValue('bck_scheduled_output_dir', $scheduledDir);
    if ($scheduler['output_dir'] === '') {
        $scheduler['output_dir'] = $scheduledDir;
    }
    $scheduler['retention_days'] = (int) tpHealthGetSettingsValue('bck_scheduled_retention_days', '0');
    $scheduler['next_run_at'] = (int) tpHealthGetSettingsValue('bck_scheduled_next_run_at', '0');
    $scheduler['last_run_at'] = (int) tpHealthGetSettingsValue('bck_scheduled_last_run_at', '0');
    $scheduler['last_status'] = (string) tpHealthGetSettingsValue('bck_scheduled_last_status', '');
    $scheduler['last_message'] = (string) tpHealthGetSettingsValue('bck_scheduled_last_message', '');
    $scheduler['last_completed_at'] = (int) tpHealthGetSettingsValue('bck_scheduled_last_completed_at', '0');
    $scheduler['handler_interval_minutes'] = max(
        1,
        (int) ($SETTINGS['items_ops_job_frequency'] ?? 1)
    );
    $scheduler['overdue_grace_seconds'] = tpHealthGetBackupSchedulerGracePeriod(
        $scheduler['handler_interval_minutes']
    );

    $scheduler['next_run_at_human'] = $scheduler['next_run_at'] > 0 ? date('Y-m-d H:i:s', (int) $scheduler['next_run_at']) : '';
    $scheduler['last_run_at_human'] = $scheduler['last_run_at'] > 0 ? date('Y-m-d H:i:s', (int) $scheduler['last_run_at']) : '';
    $scheduler['last_completed_at_human'] = $scheduler['last_completed_at'] > 0 ? date('Y-m-d H:i:s', (int) $scheduler['last_completed_at']) : '';

    if ($scheduler['enabled'] === true) {
        $failedStatuses = array('failed', 'error', 'failure');
        if (in_array(strtolower($scheduler['last_status']), $failedStatuses, true) === true) {
            $scheduler['health_status'] = 'danger';
            $scheduler['health_text_key'] = 'health_backup_scheduler_failed';
        } elseif (
            $scheduler['next_run_at'] > 0
            && $now > ($scheduler['next_run_at'] + $scheduler['overdue_grace_seconds'])
        ) {
            $scheduler['health_status'] = 'warning';
            $scheduler['health_text_key'] = 'health_backup_scheduler_overdue';
        } elseif ($scheduler['last_completed_at'] === 0) {
            $scheduler['health_status'] = 'warning';
            $scheduler['health_text_key'] = 'health_backup_scheduler_never_completed';
        } else {
            $scheduler['health_status'] = 'success';
            $scheduler['health_text_key'] = 'health_status_ok';
        }
    }

    // ------------------------
    // Latest backups (merged, for quick visibility)
    // ------------------------
    $latest = array();

    if (isset($scheduledLatest['error']) === false && empty($scheduledLatest) === false) {
        foreach ($scheduledLatest as $f) {
            if (is_array($f) === false) {
                continue;
            }
            $f['type'] = 'scheduled';
            $latest[] = $f;
        }
    }

    if (isset($ontheflyLatest['error']) === false && empty($ontheflyLatest) === false) {
        foreach ($ontheflyLatest as $f) {
            if (is_array($f) === false) {
                continue;
            }
            $f['type'] = 'onthefly';
            $latest[] = $f;
        }
    }

    if (isset($externalizedLatest['error']) === false && empty($externalizedLatest) === false) {
        foreach ($externalizedLatest as $f) {
            if (is_array($f) === false) {
                continue;
            }
            $f['type'] = 'externalized';
            $latest[] = $f;
        }
    }

    usort($latest, static function (array $a, array $b): int {
        return ((int) ($b['mtime'] ?? 0)) <=> ((int) ($a['mtime'] ?? 0));
    });
    $latest = array_slice($latest, 0, 10);

    foreach ($latest as $k => $f) {
        $latest[$k]['compatibility'] = tpHealthGetBackupCompatibility(
            $f,
            $expectedSchemaLevel
        );
    }


    // ------------------------
    // Backup history (merged, last 20 backups across scheduled + on-the-fly + externalized)
    // ------------------------
    $backupHistory = array();

    $sources = array(
        array('type' => 'scheduled', 'files' => $scheduledAll),
        array('type' => 'onthefly', 'files' => $ontheflyAll),
        array('type' => 'externalized', 'files' => $externalizedAll),
    );

    foreach ($sources as $src) {
        $type = (string) $src['type'];
        $files = $src['files'];
        if (isset($files['error']) === true || empty($files) === true) {
            continue;
        }

        foreach ($files as $f) {
            if (is_array($f) === false) {
                continue;
            }

            $f['type'] = $type;
            $f['compatibility'] = tpHealthGetBackupCompatibility(
                $f,
                $expectedSchemaLevel
            );

            $backupHistory[] = $f;
        }
    }

    usort($backupHistory, static function (array $a, array $b): int {
        return ((int) ($b['mtime'] ?? 0)) <=> ((int) ($a['mtime'] ?? 0));
    });
    $backupHistory = array_slice($backupHistory, 0, 20);

    // ------------------------
    // Tasks related to backups (background_tasks)
    // ------------------------
    // Note: do not rely on information_schema checks here (some DB accounts may not have access),
    // just try querying and gracefully fallback to empty arrays on error.
    $tasks = array();
    try {
        $rows = DB::query(
            'SELECT created_at, started_at, finished_at, process_type, status, error_message
            FROM ' . prefixTable('background_tasks') . '
            WHERE process_type LIKE %ss OR arguments LIKE %ss
            ORDER BY created_at DESC
            LIMIT 10',
            'backup',
            'backup'
        );
        foreach ($rows as $r) {
            $tasks[] = array(
                'process_type' => (string) ($r['process_type'] ?? ''),
                'status' => (string) ($r['status'] ?? ''),
                'created_at' => (int) ($r['created_at'] ?? 0),
                'created_at_human' => isset($r['created_at']) ? date('Y-m-d H:i:s', (int) $r['created_at']) : '',
                'finished_at' => (int) ($r['finished_at'] ?? 0),
                'finished_at_human' => isset($r['finished_at']) && (int) $r['finished_at'] > 0 ? date('Y-m-d H:i:s', (int) $r['finished_at']) : '',
                'error_message' => (string) ($r['error_message'] ?? ''),
            );
        }
    } catch (Throwable $e) {
        $tasks = array();
    }

    // ------------------------
    // Task logs related to backups (background_tasks_logs)
    // ------------------------
    $taskLogs = array();
    try {
        $rows = DB::query(
            'SELECT created_at, job, status, updated_at, finished_at, treated_objects
            FROM ' . prefixTable('background_tasks_logs') . '
            WHERE job LIKE %ss OR job LIKE %ss
            ORDER BY created_at DESC
            LIMIT 20',
            'backup',
            'bck'
        );
        foreach ($rows as $r) {
            $taskLogs[] = array(
                'created_at' => (int) ($r['created_at'] ?? 0),
                'created_at_human' => isset($r['created_at']) && (int) $r['created_at'] > 0 ? date('Y-m-d H:i:s', (int) $r['created_at']) : '',
                'job' => (string) ($r['job'] ?? ''),
                'status' => (string) ($r['status'] ?? ''),
                'updated_at' => (int) ($r['updated_at'] ?? 0),
                'updated_at_human' => isset($r['updated_at']) && (int) $r['updated_at'] > 0 ? date('Y-m-d H:i:s', (int) $r['updated_at']) : '',
                'finished_at' => (int) ($r['finished_at'] ?? 0),
                'finished_at_human' => isset($r['finished_at']) && (int) $r['finished_at'] > 0 ? date('Y-m-d H:i:s', (int) $r['finished_at']) : '',
                'treated_objects' => isset($r['treated_objects']) ? (string) $r['treated_objects'] : '',
            );
        }
    } catch (Throwable $e) {
        $taskLogs = array();
    }

    // Fallback: if backup executions are not written in background_tasks_logs,
    // reuse background_tasks entries as "logs" to avoid showing an empty block.
    if (empty($taskLogs) === true && empty($tasks) === false) {
        foreach ($tasks as $t) {
            $taskLogs[] = array(
                'created_at' => (int) $t['created_at'],
                'created_at_human' => (string) $t['created_at_human'],
                'job' => (string) $t['process_type'],
                'status' => (string) $t['status'],
                'updated_at' => (int) $t['created_at'],
                'updated_at_human' => (string) $t['created_at_human'],
                'finished_at' => (int) $t['finished_at'],
                'finished_at_human' => (string) $t['finished_at_human'],
                'treated_objects' => '',
            );
        }
    }

    $scheduledStats = isset($scheduledDirHealth['stats']) && is_array($scheduledDirHealth['stats']) ? $scheduledDirHealth['stats'] : array();
    $ontheflyStats = isset($ontheflyDirHealth['stats']) && is_array($ontheflyDirHealth['stats']) ? $ontheflyDirHealth['stats'] : array();
    $externalizedStats = isset($externalizedDirHealth['stats']) && is_array($externalizedDirHealth['stats']) ? $externalizedDirHealth['stats'] : array();
    $externalizedSummaryStats = $externalizedEnabled === 1 ? $externalizedStats : array();

    $totalFiles = (int) ($scheduledStats['total_files'] ?? 0) + (int) ($ontheflyStats['total_files'] ?? 0) + (int) ($externalizedSummaryStats['total_files'] ?? 0);
    $totalCompatible = (int) ($scheduledStats['compatible'] ?? 0) + (int) ($ontheflyStats['compatible'] ?? 0) + (int) ($externalizedSummaryStats['compatible'] ?? 0);
    $anomaliesTotal = (int) ($scheduledStats['anomalies_total'] ?? 0) + (int) ($ontheflyStats['anomalies_total'] ?? 0) + (int) ($externalizedSummaryStats['anomalies_total'] ?? 0);

    $summaryStatus = 'info';
    $summaryTextKey = 'health_backup_no_data';

    if ($totalFiles === 0) {
        $summaryStatus = 'danger';
        $summaryTextKey = 'health_backup_no_files';
    } elseif ($scheduler['enabled'] === true && $scheduler['health_status'] === 'danger') {
        $summaryStatus = 'danger';
        $summaryTextKey = (string) $scheduler['health_text_key'];
    } elseif ($scheduler['enabled'] === true && $scheduler['health_status'] === 'warning') {
        $summaryStatus = 'warning';
        $summaryTextKey = (string) $scheduler['health_text_key'];
    } elseif ($expectedSchemaLevel !== '' && $totalCompatible === 0) {
        $summaryStatus = 'warning';
        $summaryTextKey = 'health_backup_no_compatible_backups';
    } elseif ($anomaliesTotal > 0) {
        $summaryStatus = 'warning';
        $summaryTextKey = 'health_backup_anomalies_found';
    } else {
        $summaryStatus = 'success';
        $summaryTextKey = 'health_status_ok';
    }

    return array(
        'expected_schema_level' => $expectedSchemaLevel,
        'expected_tp_files_version' => $expectedTpFilesVersion,
        'directories' => array(
            'scheduled' => $scheduledDirHealth,
            'onthefly' => $ontheflyDirHealth,
            'externalized' => $externalizedDirHealth,
        ),
        'scheduler' => $scheduler,
        'latest_files' => $latest,
        'backup_history' => $backupHistory,
        'tasks' => $tasks,
        'task_logs' => $taskLogs,
        'summary' => array(
            'status' => $summaryStatus,
            'text_key' => $summaryTextKey,
            'last_backup_age_hours' => $lastAgeHours,
            'anomalies_total' => $anomaliesTotal,
            'total_files' => $totalFiles,
            'total_compatible' => $totalCompatible,
        ),
    );
}


function tpGetBackupDirStatus(string $dir, string $prefix, int $limit = 10, array $options = array()): array
{
    $now = time();

    $labelKey = (string) ($options['label_key'] ?? '');
    $nameRegex = $options['name_regex'] ?? null;
    $allowedSuffixes = $options['allowed_suffixes'] ?? null;

    $files = tpListBackupFiles($dir, $prefix, $limit, array(
        'name_regex' => $nameRegex,
        'allowed_suffixes' => $allowedSuffixes,
    ));

    $summaryStatus = 'info';
    $summaryTextKey = 'health_backup_no_data';
    $lastAgeHours = null;

    if (isset($files['error']) === true) {
        $summaryStatus = 'warning';
        $summaryTextKey = 'health_backup_path_not_readable';
    } elseif (empty($files) === true) {
        $summaryStatus = 'danger';
        $summaryTextKey = 'health_backup_no_files';
    } else {
        $lastMtime = (int) ($files[0]['mtime'] ?? 0);
        if ($lastMtime > 0) {
            $lastAgeHours = round(($now - $lastMtime) / 3600, 2);
            if ($lastAgeHours <= 24) {
                $summaryStatus = 'success';
                $summaryTextKey = 'health_status_ok';
            } else {
                $summaryStatus = 'warning';
                $summaryTextKey = 'health_backup_old_fmt';
            }
        } else {
            $summaryStatus = 'warning';
            $summaryTextKey = 'health_backup_no_data';
        }
    }

    return array(
        'label_key' => $labelKey,
        'path' => $dir,
        'filename_prefix' => $prefix,
        'files' => $files,
        'summary' => array(
            'status' => $summaryStatus,
            'text_key' => $summaryTextKey,
            'last_backup_age_hours' => $lastAgeHours,
        ),
    );
}

function tpListBackupFiles(string $dir, string $prefix, int $limit = 10, array $options = array()): array
{
    $dir = trim($dir);
    if ($dir === '' || is_dir($dir) === false) {
        return array('error' => 'dir_missing');
    }
    if (is_readable($dir) === false) {
        return array('error' => 'dir_not_readable');
    }

    $nameRegex = $options['name_regex'] ?? null;
    $allowedSuffixes = $options['allowed_suffixes'] ?? null;

    $items = array();
    $it = new DirectoryIterator($dir);
    foreach ($it as $f) {
        if ($f->isDot() === true || $f->isFile() === false) {
            continue;
        }

        $name = $f->getFilename();

        if ($prefix !== '' && strpos($name, $prefix) !== 0) {
            continue;
        }

        if (is_string($nameRegex) === true && $nameRegex !== '' && @preg_match($nameRegex, $name) !== 1) {
            continue;
        }

        if (is_array($allowedSuffixes) === true && empty($allowedSuffixes) === false) {
            $match = false;
            foreach ($allowedSuffixes as $suf) {
                $suf = (string) $suf;
                if ($suf !== '' && strcasecmp(substr($name, -strlen($suf)), $suf) === 0) {
                    $match = true;
                    break;
                }
            }
            if ($match === false) {
                continue;
            }
        }

        $items[] = array(
            'name' => $name,
            'mtime' => (int) $f->getMTime(),
            'size_mb' => round(((float) $f->getSize()) / 1024 / 1024, 2),
        );
    }

    usort($items, static function (array $a, array $b): int {
        return ((int) $b['mtime']) <=> ((int) $a['mtime']);
    });

    $items = array_slice($items, 0, $limit);

    foreach ($items as $k => $v) {
        $items[$k]['mtime_human'] = date('Y-m-d H:i:s', (int) $v['mtime']);
    }

    return $items;
}


/**
 * Return externalized backup files for the health view, using the remote provider when available.
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<mixed>
 */
function tpListExternalizedBackupFilesForHealth(string $destinationType, string $targetDir, array $SETTINGS, int $limit = 10): array
{
    $destinationType = function_exists('tpBackupResolveExternalizedDestinationType') === true
        ? tpBackupResolveExternalizedDestinationType($destinationType)
        : $destinationType;

    if ((int) tpHealthGetSettingsValue('bck_externalized_enabled', '0') !== 1) {
        return array();
    }

    if (function_exists('tpBackupListExternalizedBackups') === false) {
        return tpListBackupSqlFiles($targetDir, false, $limit, 'externalized');
    }

    $destinationConfig = tpHealthGetExternalizedDestinationConfig($destinationType, $SETTINGS);

    $listed = tpBackupListExternalizedBackups($destinationType, $targetDir, $SETTINGS, $destinationConfig);
    if ($listed['success'] !== true) {
        return array(
            'error' => $listed['reason'] !== '' ? $listed['reason'] : 'destination_unavailable',
            'destination_type' => $destinationType,
            'path' => $listed['path'] !== '' ? $listed['path'] : $targetDir,
        );
    }

    $items = array();
    foreach ($listed['files'] as $entry) {
        $name = $entry['name'];
        if ($name === '') {
            continue;
        }

        $meta = is_array($entry['metadata'] ?? null) ? (array) $entry['metadata'] : array();
        $path = $entry['path'];
        if (empty($meta) === true && ($entry['remote'] ?? false) !== true && $path !== '' && function_exists('tpReadBackupMetadata') === true) {
            $meta = tpReadBackupMetadata($path);
        }

        $schemaLevel = isset($meta['schema_level']) && is_scalar($meta['schema_level']) ? (string) $meta['schema_level'] : '';
        if ($schemaLevel === '' && ($entry['remote'] ?? false) !== true && $path !== '' && function_exists('tpGetBackupSchemaLevelFromMetaOrFilename') === true) {
            $schemaLevel = (string) tpGetBackupSchemaLevelFromMetaOrFilename($path);
        }

        $tpFilesVersion = isset($meta['tp_files_version']) && is_scalar($meta['tp_files_version']) ? (string) $meta['tp_files_version'] : '';
        if ($tpFilesVersion === '' && ($entry['remote'] ?? false) !== true && $path !== '' && function_exists('tpGetBackupTpFilesVersionFromMeta') === true) {
            $tpFilesVersion = (string) tpGetBackupTpFilesVersionFromMeta($path);
        }

        $comment = isset($meta['comment']) && is_scalar($meta['comment']) ? trim((string) $meta['comment']) : '';
        $mtime = $entry['mtime'];
        $sizeBytes = $entry['size_bytes'];

        $items[] = array(
            'name' => $name,
            'mtime' => $mtime,
            'mtime_human' => $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : '',
            'size_mb' => round(((float) $sizeBytes) / 1024 / 1024, 2),
            'schema_level' => $schemaLevel !== '' ? $schemaLevel : null,
            'tp_files_version' => $tpFilesVersion !== '' ? $tpFilesVersion : null,
            'comment' => $comment !== '' ? $comment : null,
            'metadata_present' => empty($meta) === false,
            'remote' => !empty($entry['remote']),
        );
    }

    usort($items, static function (array $a, array $b): int {
        return $b['mtime'] <=> $a['mtime'];
    });

    if ($limit <= 0) {
        return $items;
    }

    return array_slice($items, 0, $limit);
}

/**
 * Return the externalized destination configuration used by the backup health checks.
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<string, mixed>
 */
function tpHealthGetExternalizedDestinationConfig(string $destinationType, array $SETTINGS): array
{
    if ($destinationType === 'sftp') {
        return tpHealthGetExternalizedSftpConfig($SETTINGS);
    }

    if ($destinationType === 'webdav') {
        return tpHealthGetExternalizedWebdavConfig($SETTINGS);
    }

    if ($destinationType === 's3') {
        return tpHealthGetExternalizedS3Config($SETTINGS);
    }

    return array();
}

/**
 * Return the SFTP destination configuration for the health checks (secrets decrypted).
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<string, mixed>
 */
function tpHealthGetExternalizedSftpConfig(array $SETTINGS): array
{
    $password = tpHealthDecryptSetting('bck_externalized_sftp_password', $SETTINGS);
    $privateKey = tpHealthDecryptSetting('bck_externalized_sftp_private_key', $SETTINGS);
    $privateKeyPassphrase = tpHealthDecryptSetting('bck_externalized_sftp_private_key_passphrase', $SETTINGS);
    $authType = (string) tpHealthGetSettingsValue('bck_externalized_sftp_auth_type', 'password');
    if ($authType !== 'private_key') {
        $authType = 'password';
    }

    return array(
        'host' => (string) tpHealthGetSettingsValue('bck_externalized_sftp_host', ''),
        'port' => max(1, min(65535, (int) tpHealthGetSettingsValue('bck_externalized_sftp_port', '22'))),
        'username' => (string) tpHealthGetSettingsValue('bck_externalized_sftp_username', ''),
        'auth_type' => $authType,
        'password' => $password,
        'private_key' => $privateKey,
        'private_key_passphrase' => $privateKeyPassphrase,
        'password_available' => $password !== '' || (string) tpHealthGetSettingsValue('bck_externalized_sftp_password', '') !== '',
        'private_key_available' => $privateKey !== '' || (string) tpHealthGetSettingsValue('bck_externalized_sftp_private_key', '') !== '',
        'private_key_passphrase_available' => $privateKeyPassphrase !== '' || (string) tpHealthGetSettingsValue('bck_externalized_sftp_private_key_passphrase', '') !== '',
    );
}

/**
 * Return the WebDAV destination configuration for the health checks (password decrypted).
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<string, mixed>
 */
function tpHealthGetExternalizedWebdavConfig(array $SETTINGS): array
{
    $password = tpHealthDecryptSetting('bck_externalized_webdav_password', $SETTINGS);

    return array(
        'url' => (string) tpHealthGetSettingsValue('bck_externalized_webdav_url', ''),
        'username' => (string) tpHealthGetSettingsValue('bck_externalized_webdav_username', ''),
        'password' => $password,
        'password_available' => $password !== '' || (string) tpHealthGetSettingsValue('bck_externalized_webdav_password', '') !== '',
    );
}

/**
 * Return the S3 destination configuration for the health checks (secret key decrypted).
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<string, mixed>
 */
function tpHealthGetExternalizedS3Config(array $SETTINGS): array
{
    $secretKey = tpHealthDecryptSetting('bck_externalized_s3_secret_key', $SETTINGS);

    return array(
        'endpoint' => (string) tpHealthGetSettingsValue('bck_externalized_s3_endpoint', ''),
        'region' => (string) tpHealthGetSettingsValue('bck_externalized_s3_region', 'us-east-1'),
        'bucket' => (string) tpHealthGetSettingsValue('bck_externalized_s3_bucket', ''),
        'access_key' => (string) tpHealthGetSettingsValue('bck_externalized_s3_access_key', ''),
        'secret_key' => $secretKey,
        'secret_key_available' => $secretKey !== '' || (string) tpHealthGetSettingsValue('bck_externalized_s3_secret_key', '') !== '',
        'path_style' => ((int) tpHealthGetSettingsValue('bck_externalized_s3_path_style', '1') === 1) ? 1 : 0,
    );
}

/**
 * Decrypt a stored setting value for the health checks; '' when unset or invalid.
 *
 * @param array<string, mixed> $SETTINGS
 * @return string
 */
function tpHealthDecryptSetting(string $key, array $SETTINGS): string
{
    $stored = (string) tpHealthGetSettingsValue($key, '');
    if ($stored === '' || function_exists('cryption') === false) {
        return '';
    }

    try {
        $decrypted = cryption($stored, '', 'decrypt', $SETTINGS);
        if (($decrypted['error'] ?? false) === false && isset($decrypted['string'])) {
            return (string) $decrypted['string'];
        }
    } catch (Throwable) {
        return '';
    }

    return '';
}

/**
 * List local backup files in a directory, optionally restricted to scheduled backups.
 *
 * @return array<mixed>
 */
function tpListBackupSqlFiles(string $dir, bool $scheduledOnly, int $limit = 10, string $prefix = ''): array
{
    $dir = trim($dir);
    if ($dir === '' || is_dir($dir) === false) {
        return array('error' => 'dir_missing');
    }
    if (is_readable($dir) === false) {
        return array('error' => 'dir_not_readable');
    }

    $dir = rtrim($dir, '/');
    $packageExtension = function_exists('tpBackupGetPackageExtension') === true ? tpBackupGetPackageExtension() : 'tpbackup';
    $effectivePrefix = $prefix !== '' ? $prefix : ($scheduledOnly ? 'scheduled' : '');

    if ($effectivePrefix !== '') {
        $paths = array_values(array_unique(array_merge(
            glob($dir . '/' . $effectivePrefix . '-*.sql') ?: array(),
            glob($dir . '/' . $effectivePrefix . '-*.' . $packageExtension) ?: array()
        )));
    } else {
        $paths = array_values(array_unique(array_merge(
            glob($dir . '/*.sql') ?: array(),
            glob($dir . '/*.' . $packageExtension) ?: array()
        )));
    }

    $items = array();
    foreach ($paths as $fp) {
        if ($fp === '' || is_file($fp) === false) {
            continue;
        }

        $bn = basename($fp);

        if ($scheduledOnly === false && $effectivePrefix === '') {
            // Skip scheduled backups and temporary files (same filters as backups.queries.php)
            if (strpos($bn, 'scheduled-') === 0 || strpos($bn, 'externalized-') === 0) {
                continue;
            }
            if (strpos($bn, 'defuse_temp_') === 0 || strpos($bn, 'defuse_temp_restore_') === 0) {
                continue;
            }
        }

        $comment = null;
        $metadataPresent = false;
        if (function_exists('tpGetBackupCommentFromMeta') === true) {
            $c = (string) tpGetBackupCommentFromMeta($fp);
            $comment = $c !== '' ? $c : null;
        }
        if (function_exists('tpGetBackupMetadataPath') === true) {
            $metadataPresent = is_file((string) tpGetBackupMetadataPath($fp));
        } else {
            $metadataPresent = is_file($fp . '.meta.json');
        }

        $tpFilesVersion = null;
        if (function_exists('tpGetBackupTpFilesVersionFromMeta') === true) {
            $v = (string) tpGetBackupTpFilesVersionFromMeta($fp);
            $tpFilesVersion = $v !== '' ? $v : null;
        }

        $schemaLevel = null;
        if (function_exists('tpGetBackupSchemaLevelFromMetaOrFilename') === true) {
            $sl = (string) tpGetBackupSchemaLevelFromMetaOrFilename($fp);
            $schemaLevel = $sl !== '' ? $sl : null;
        } else {
            if (preg_match('/-sl(\d+)\.sql$/', $bn, $m) === 1) {
                $schemaLevel = (string) $m[1];
            }
        }

        $mtime = (int) filemtime($fp);
        $items[] = array(
            'name' => $bn,
            'mtime' => $mtime,
            'mtime_human' => $mtime > 0 ? date('Y-m-d H:i:s', $mtime) : '',
            'size_mb' => round(((float) filesize($fp)) / 1024 / 1024, 2),
            'schema_level' => $schemaLevel,
            'tp_files_version' => $tpFilesVersion,
            'comment' => $comment,
            'metadata_present' => $metadataPresent,
        );
    }

    usort($items, static function (array $a, array $b): int {
        return ((int) $b['mtime']) <=> ((int) $a['mtime']);
    });

    if ($limit <= 0) {
        return $items;
    }

    return array_slice($items, 0, $limit);
}

function tpGetTeampassSettingsForHealth(array $SETTINGS): array
{
    $wanted = array(
        'timezone',
        'cpassman_url',
        'path_to_upload_folder',
        'upload_maxfilesize',
        'task_maximum_run_time',
        'enable_tasks_manager',
        'tasks_manager_refreshing_period',
        'items_ops_job_frequency',
        'enable_tasks_log',
        'tasks_log_retention_delay',
        'redis_session_enabled',
        'websocket_enabled',
        'websocket_host',
        'websocket_port',
        'aes_v2_write_enabled',
        'bck_scheduled_enabled',
        'bck_scheduled_frequency',
        'bck_script_path',
        'bck_script_filename',
        'api',
        'api_cors_origins',
        'api_require_https',
        'webauthn_provider_enabled',
    );

    $out = array();
    foreach ($wanted as $k) {
        if (isset($SETTINGS[$k]) === true) {
            $out[$k] = $SETTINGS[$k];
        }
    }

    return $out;
}

function tpGetSystemChecks(array $phpIni, array $tpSettings, Language $lang): array
{
    $checks = array();

    // Upload size consistency
    $tpUpload = isset($tpSettings['upload_maxfilesize']) ? tpIniSizeToBytes((string) $tpSettings['upload_maxfilesize']) : 0;
    $phpUpload = isset($phpIni['ini']['upload_max_filesize']) ? tpIniSizeToBytes((string) $phpIni['ini']['upload_max_filesize']) : 0;
    $phpPost = isset($phpIni['ini']['post_max_size']) ? tpIniSizeToBytes((string) $phpIni['ini']['post_max_size']) : 0;

    $limit = 0;
    if ($phpUpload > 0 && $phpPost > 0) {
        $limit = min($phpUpload, $phpPost);
    } elseif ($phpUpload > 0) {
        $limit = $phpUpload;
    } elseif ($phpPost > 0) {
        $limit = $phpPost;
    }

    if ($tpUpload > 0 && $limit > 0 && $tpUpload > $limit) {
        $checks[] = array(
            'status' => 'warning',
            'title' => $lang->get('health_check_upload_limits'),
            'text' => sprintf(
                $lang->get('health_check_upload_limits_mismatch'),
                (string) $tpSettings['upload_maxfilesize'],
                (string) ($phpIni['ini']['upload_max_filesize'] ?? ''),
                (string) ($phpIni['ini']['post_max_size'] ?? '')
            ),
        );
    } else {
        // PHP/TeamPass limits are consistent. Remind that the front web server
        // (nginx client_max_body_size / Apache LimitRequestBody) must allow at
        // least as much, otherwise large uploads are rejected with HTTP 413
        // before PHP ever sees the request. The web-server config is not readable
        // from PHP, so this stays informational.
        $checks[] = array(
            'status' => 'info',
            'title' => $lang->get('health_check_upload_limits'),
            'text' => sprintf(
                $lang->get('health_check_upload_limits_websrv'),
                (string) ($phpIni['ini']['upload_max_filesize'] ?? ''),
                (string) ($phpIni['ini']['post_max_size'] ?? '')
            ),
        );
    }

    // Site URL consistency. Every absolute URL of the application is built from
    // cpassman_url, so a stale value - typically an instance moved from /teampass
    // to the web root - makes all AJAX calls answer 404. Only the path is compared:
    // reaching the same instance through several host names is legitimate, while a
    // path mismatch always breaks the requests.
    $storedUrl = trim((string) ($tpSettings['cpassman_url'] ?? ''));
    if ($storedUrl !== '') {
        $storedPath = rtrim((string) (parse_url($storedUrl, PHP_URL_PATH) ?? ''), '/');

        // This handler is served as <base>/sources/utilities.queries.php
        $scriptPath = str_replace('\\', '/', dirname(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))));
        $requestPath = in_array($scriptPath, array('/', '.', ''), true) === true ? '' : rtrim($scriptPath, '/');

        if ($storedPath !== $requestPath) {
            $checks[] = array(
                'status' => 'danger',
                'title' => $lang->get('health_check_site_url'),
                // Values are escaped client-side when the check is rendered
                'text' => sprintf(
                    $lang->get('health_check_site_url_mismatch'),
                    $storedUrl,
                    $requestPath === '' ? '/' : $requestPath
                ),
            );
        } else {
            $checks[] = array(
                'status' => 'success',
                'title' => $lang->get('health_check_site_url'),
                'text' => $lang->get('health_status_ok'),
            );
        }
    }

    // Execution time consistency
    $tpTaskMax = isset($tpSettings['task_maximum_run_time']) ? (int) $tpSettings['task_maximum_run_time'] : 0;
    $phpExec = isset($phpIni['ini']['max_execution_time']) ? (int) $phpIni['ini']['max_execution_time'] : 0;

    if ($tpTaskMax > 0 && $phpExec > 0 && $phpExec < $tpTaskMax) {
        $checks[] = array(
            'status' => 'warning',
            'title' => $lang->get('health_check_execution_time'),
            'text' => sprintf(
                $lang->get('health_check_execution_time_mismatch'),
                (string) $tpTaskMax,
                (string) $phpExec
            ),
        );
    } else {
        $checks[] = array(
            'status' => 'success',
            'title' => $lang->get('health_check_execution_time'),
            'text' => $lang->get('health_status_ok'),
        );
    }

    // OpenSSL extension — critical for phpseclib RSA performance
    if (extension_loaded('openssl') === false) {
        $checks[] = array(
            'status' => 'danger',
            'title' => $lang->get('health_check_openssl'),
            'text' => $lang->get('health_check_openssl_missing'),
        );
    } else {
        $checks[] = array(
            'status' => 'success',
            'title' => $lang->get('health_check_openssl'),
            'text' => $lang->get('health_status_ok'),
        );
    }

    // OPcache — strongly recommended to avoid per-request PHP recompilation
    $opcacheExtLoaded = extension_loaded('Zend OPcache');
    $opcacheEnabled   = $opcacheExtLoaded && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    if ($opcacheEnabled === false) {
        $checks[] = array(
            'status' => 'warning',
            'title' => $lang->get('health_check_opcache'),
            'text' => $lang->get('health_check_opcache_disabled'),
        );
    } else {
        $opcacheMemMb = (int) ini_get('opcache.memory_consumption');
        if ($opcacheMemMb > 0 && $opcacheMemMb < 128) {
            $checks[] = array(
                'status' => 'warning',
                'title' => $lang->get('health_check_opcache'),
                'text' => sprintf($lang->get('health_check_opcache_low_memory'), (string) $opcacheMemMb),
            );
        } else {
            $checks[] = array(
                'status' => 'success',
                'title' => $lang->get('health_check_opcache'),
                'text' => $lang->get('health_status_ok'),
            );
        }
    }

    // PHP-FPM — informational; recommended for high-concurrency deployments
    $isFpm = PHP_SAPI === 'fpm-fcgi';
    $checks[] = array(
        'status' => $isFpm ? 'success' : 'info',
        'title' => $lang->get('health_check_php_fpm'),
        'text' => $isFpm
            ? $lang->get('health_check_php_fpm_detected')
            : sprintf($lang->get('health_check_php_fpm_info'), PHP_SAPI),
    );

    // APCu — settings cache; eliminates a full DB query for teampass_misc on every request
    $apcuLoaded  = extension_loaded('apcu');
    $apcuEnabled = $apcuLoaded && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN);
    if ($apcuEnabled === false) {
        $checks[] = array(
            'status' => 'warning',
            'title' => $lang->get('health_check_apcu'),
            'text' => $lang->get('health_check_apcu_disabled'),
        );
    } else {
        $checks[] = array(
            'status' => 'success',
            'title' => $lang->get('health_check_apcu'),
            'text' => $lang->get('health_status_ok'),
        );
    }

    // Redis session storage
    $redisExtLoaded      = extension_loaded('redis');
    $redisSessionEnabled = isset($tpSettings['redis_session_enabled']) && $tpSettings['redis_session_enabled'] === '1';
    if ($redisSessionEnabled && $redisExtLoaded === false) {
        $checks[] = array(
            'status' => 'danger',
            'title' => $lang->get('health_check_redis_session'),
            'text' => $lang->get('health_check_redis_ext_missing'),
        );
    } elseif ($redisSessionEnabled) {
        $checks[] = array(
            'status' => 'success',
            'title' => $lang->get('health_check_redis_session'),
            'text' => $lang->get('health_check_redis_session_configured'),
        );
    } else {
        $checks[] = array(
            'status' => 'info',
            'title' => $lang->get('health_check_redis_session'),
            'text' => sprintf($lang->get('health_check_redis_session_info'), PHP_SAPI),
        );
    }

    // WebSocket event table indexes (only relevant when WebSocket is enabled)
    if (isset($tpSettings['websocket_enabled']) && $tpSettings['websocket_enabled'] === '1') {
        $requiredIndexes = array('idx_unprocessed', 'idx_cleanup');
        $missingIndexes  = array();
        foreach ($requiredIndexes as $idxName) {
            $rows = DB::query(
                'SHOW INDEX FROM %l WHERE Key_name = %s',
                prefixTable('websocket_events'),
                $idxName
            );
            if (count($rows) === 0) {
                $missingIndexes[] = $idxName;
            }
        }
        if (count($missingIndexes) > 0) {
            $checks[] = array(
                'status' => 'warning',
                'title' => $lang->get('health_check_ws_indexes'),
                'text' => sprintf($lang->get('health_check_ws_indexes_missing'), implode(', ', $missingIndexes)),
            );
        } else {
            $checks[] = array(
                'status' => 'success',
                'title' => $lang->get('health_check_ws_indexes'),
                'text' => $lang->get('health_status_ok'),
            );
        }
    }

    // API exposure posture (only relevant when the API is enabled)
    if (isset($tpSettings['api']) && (int) $tpSettings['api'] === 1) {
        // Default-open CORS: any origin may call the API from a browser context
        if (trim((string) ($tpSettings['api_cors_origins'] ?? '')) === '') {
            $checks[] = array(
                'status' => 'info',
                'title' => $lang->get('health_check_api_cors_open'),
                'text' => $lang->get('health_check_api_cors_open_message'),
            );
        }

        // Plain-HTTP API: credentials and bearer tokens may travel unencrypted
        if ((int) ($tpSettings['api_require_https'] ?? 0) !== 1) {
            $checks[] = array(
                'status' => 'warning',
                'title' => $lang->get('health_check_api_https_off'),
                'text' => $lang->get('health_check_api_https_off_message'),
            );

            // Passkeys raise the stakes: an intercepted session signs in to third-party sites
            if ((int) ($tpSettings['webauthn_provider_enabled'] ?? 0) === 1) {
                $checks[] = array(
                    'status' => 'warning',
                    'title' => $lang->get('health_check_webauthn_http'),
                    'text' => $lang->get('health_check_webauthn_http_message'),
                );
            }
        }
    }

    // Per-account lockout. 0 disables it, and new installations seeded 0 until the default
    // became 10: an instance installed with an older version may never have been protected.
    if (getBruteforceIntegerSetting($tpSettings, 'nb_bad_authentication', 10, 0) === 0) {
        $checks[] = array(
            'status' => 'warning',
            'title' => $lang->get('health_check_account_lockout_off'),
            'text' => $lang->get('health_check_account_lockout_off_message'),
        );
    }

    // Stalled background queue. A task that stays pending well beyond the drain window
    // means the handler is not being woken up any more — usually a missing cron entry,
    // exec() disabled, or an unwritable storage/logs directory. The visible symptom is
    // silent side effects: notification emails never leave, caches never rebuild.
    // created_at is a varchar(50) holding a unix timestamp: cast explicitly rather than
    // relying on MySQL's implicit string-to-number coercion.
    $tpStalledTasksThreshold = 900;
    $tpStalledTasks = (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('background_tasks') . '
        WHERE is_in_progress = 0
        AND (finished_at IS NULL OR finished_at = "" OR finished_at = 0)
        AND created_at != ""
        AND CAST(created_at AS UNSIGNED) < %i',
        time() - $tpStalledTasksThreshold
    );
    if ($tpStalledTasks > 0) {
        $checks[] = array(
            'status' => 'warning',
            'title' => $lang->get('health_check_pending_tasks'),
            'text' => sprintf(
                $lang->get('health_check_pending_tasks_stalled'),
                (string) $tpStalledTasks,
                (string) ((int) ($tpStalledTasksThreshold / 60))
            ),
        );
    } else {
        $checks[] = array(
            'status' => 'success',
            'title' => $lang->get('health_check_pending_tasks'),
            'text' => $lang->get('health_status_ok'),
        );
    }

    return $checks;
}


function tpHealthNormalizeLogsMode(string $mode): string
{
    $mode = trim(strtolower($mode));

    return in_array($mode, ['auto', 'manual'], true) === true ? $mode : 'auto';
}

function tpHealthSanitizeManualLogPath(string $path): string
{
    return trim(str_replace("\0", '', $path));
}

function tpHealthGetServerSoftware(): string
{
    return isset($_SERVER['SERVER_SOFTWARE']) === true ? trim((string) $_SERVER['SERVER_SOFTWARE']) : '';
}

function tpHealthPhpFpmIsEnabled(): bool
{
    return PHP_SAPI === 'fpm-fcgi';
}

function tpHealthGetRuntimeProcessUser(): string
{
    if (function_exists('posix_geteuid') === true && function_exists('posix_getpwuid') === true) {
        $userInfo = posix_getpwuid(posix_geteuid());
        if (is_array($userInfo) === true && empty($userInfo['name']) === false) {
            return (string) $userInfo['name'];
        }
    }

    $fallback = trim((string) get_current_user());

    return $fallback !== '' ? $fallback : 'www-data';
}

function tpHealthDetectWebServerFamily(string $serverSoftware): string
{
    $serverSoftware = strtolower($serverSoftware);

    if ($serverSoftware === '') {
        return 'unknown';
    }
    if (str_contains($serverSoftware, 'nginx') === true || str_contains($serverSoftware, 'openresty') === true) {
        return 'nginx';
    }
    if (str_contains($serverSoftware, 'apache') === true || str_contains($serverSoftware, 'httpd') === true) {
        return 'apache';
    }
    if (str_contains($serverSoftware, 'litespeed') === true) {
        return 'litespeed';
    }

    return 'other';
}

function tpHealthGetHostHints(array $SETTINGS): array
{
    $host = '';
    if (isset($SETTINGS['cpassman_url']) === true && empty($SETTINGS['cpassman_url']) === false) {
        $parsed = parse_url((string) $SETTINGS['cpassman_url']);
        if (is_array($parsed) === true && isset($parsed['host']) === true) {
            $host = strtolower(trim((string) $parsed['host']));
        }
    }

    $hostSlug = preg_replace('/[^a-z0-9.-]+/i', '-', $host);
    $hostSlug = is_string($hostSlug) === true ? trim($hostSlug, '-') : '';
    $hostUnderscore = str_replace(['.', '-'], '_', $hostSlug);

    $firstLabel = '';
    if ($host !== '') {
        $parts = explode('.', $host);
        $firstLabel = trim($parts[0]);
    }

    $dirSlug = '';
    {
        $dirBaseName = basename(TEAMPASS_ROOT);
        $dirSlugTmp = preg_replace('/[^a-z0-9_-]+/i', '-', $dirBaseName);
        $dirSlug = is_string($dirSlugTmp) === true ? trim($dirSlugTmp, '-') : '';
    }

    return array(
        'host' => $host,
        'host_slug' => $hostSlug,
        'host_underscore' => $hostUnderscore,
        'first_label' => $firstLabel,
        'dir_slug' => $dirSlug,
    );
}

function tpHealthScoreLogCandidate(string $role, string $path, array $SETTINGS, string $serverFamily): int
{
    $score = 0;
    $pathLower = strtolower(trim($path));
    $basename = basename($pathLower);
    $hints = tpHealthGetHostHints($SETTINGS);

    if ($role === 'teampass') {
        if (str_contains($pathLower, 'teampass') === true) {
            $score += 200;
        }
        if (
            preg_match('/(^|[^a-z0-9])teampass(?:[_\.-]?error|error)(?:\.[a-z0-9_-]+)?\.log$/i', $basename) === 1
            || in_array($basename, array('teampass_error.log', 'teampass-error.log'), true) === true
        ) {
            $score += 260;
        }
        foreach (array('host', 'host_slug', 'host_underscore', 'first_label', 'dir_slug') as $key) {
            $needle = strtolower((string) ($hints[$key] ?? ''));
            if ($needle !== '' && str_contains($pathLower, $needle) === true) {
                $score += 45;
            }
        }
        if (in_array($basename, array('error.log', 'error_log'), true) === true) {
            $score -= 180;
        }
    } elseif ($role === 'server') {
        if (in_array($basename, array('error.log', 'error_log'), true) === true) {
            $score += 180;
        }
        if (str_contains($pathLower, 'teampass') === true) {
            $score -= 120;
        }
    } elseif ($role === 'server_access') {
        if (in_array($basename, array('access.log', 'access_log'), true) === true) {
            $score += 80;
        }
        if (str_contains($pathLower, 'teampass') === true) {
            $score += 120;
        }
        foreach (array('host', 'host_slug', 'host_underscore', 'first_label', 'dir_slug') as $key) {
            $needle = strtolower((string) ($hints[$key] ?? ''));
            if ($needle !== '' && str_contains($pathLower, $needle) === true) {
                $score += 60;
            }
        }
    } elseif ($role === 'php_fpm') {
        $phpVersion = strtolower(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
        if (str_contains($basename, 'php' . $phpVersion . '-fpm') === true) {
            $score += 200;
        }
        if (str_contains($basename, 'php-fpm') === true || str_contains($basename, 'fpm') === true) {
            $score += 80;
        }
        foreach (array('first_label', 'dir_slug') as $key) {
            $needle = strtolower((string) ($hints[$key] ?? ''));
            if ($needle !== '' && str_contains($pathLower, $needle) === true) {
                $score += 30;
            }
        }
    }

    if ($serverFamily === 'apache' && str_contains($pathLower, '/apache2/') === true) {
        $score += 10;
    }
    if ($serverFamily === 'nginx' && str_contains($pathLower, '/nginx/') === true) {
        $score += 10;
    }

    return $score;
}

function tpHealthSortLogCandidates(array $paths, string $role, array $SETTINGS, string $serverFamily): array
{
    $scored = array();
    foreach (tpHealthUniqueNonEmptyStrings($paths) as $path) {
        $scored[] = array(
            'path' => $path,
            'score' => tpHealthScoreLogCandidate($role, $path, $SETTINGS, $serverFamily),
        );
    }

    usort(
        $scored,
        static function (array $left, array $right): int {
            if ((int) $left['score'] === (int) $right['score']) {
                return strcmp((string) $left['path'], (string) $right['path']);
            }
            return (int) $right['score'] <=> (int) $left['score'];
        }
    );

    $sorted = array();
    foreach ($scored as $entry) {
        $sorted[] = (string) $entry['path'];
    }

    return $sorted;
}



function tpHealthReadSmallConfigFile(string $path): string
{
    if ($path === '' || file_exists($path) === false || is_file($path) === false || is_readable($path) === false) {
        return '';
    }

    $content = file_get_contents($path);

    return is_string($content) === true ? $content : '';
}

function tpHealthGetApacheConfigPaths(): array
{
    $paths = array();
    foreach (array(
        '/etc/apache2/apache2.conf',
        '/etc/apache2/sites-enabled/*.conf',
        '/etc/apache2/sites-available/*.conf',
        '/etc/httpd/conf/httpd.conf',
        '/etc/httpd/conf.d/*.conf',
        '/usr/local/apache2/conf/httpd.conf',
    ) as $pattern) {
        foreach (glob($pattern) ?: array() as $path) {
            if ($path !== '' && is_file($path) === true && is_readable($path) === true) {
                $paths[$path] = $path;
            }
        }
    }

    return array_values($paths);
}

function tpHealthGetNginxConfigPaths(): array
{
    $paths = array();
    foreach (array(
        '/etc/nginx/nginx.conf',
        '/etc/nginx/sites-enabled/*',
        '/etc/nginx/sites-available/*',
        '/etc/nginx/conf.d/*.conf',
        '/usr/local/openresty/nginx/conf/nginx.conf',
        '/usr/local/openresty/nginx/conf/conf.d/*.conf',
    ) as $pattern) {
        foreach (glob($pattern) ?: array() as $path) {
            if ($path !== '' && is_file($path) === true && is_readable($path) === true) {
                $paths[$path] = $path;
            }
        }
    }

    return array_values($paths);
}

function tpHealthGetConfigMatchScore(string $content, array $SETTINGS): int
{
    $content = strtolower($content);
    $hints = tpHealthGetHostHints($SETTINGS);
    $score = 0;

    $host = strtolower((string) ($hints['host'] ?? ''));
    $hostSlug = strtolower((string) ($hints['host_slug'] ?? ''));
    $hostUnderscore = strtolower((string) ($hints['host_underscore'] ?? ''));
    $dirSlug = strtolower((string) ($hints['dir_slug'] ?? ''));
    $cpassmanDir = strtolower(trim(TEAMPASS_ROOT));

    foreach (array($host, $hostSlug, $hostUnderscore) as $needle) {
        if ($needle !== '' && str_contains($content, $needle) === true) {
            $score += 5;
        }
    }

    if ($dirSlug !== '' && str_contains($content, $dirSlug) === true) {
        $score += 3;
    }
    if ($cpassmanDir !== '' && str_contains($content, $cpassmanDir) === true) {
        $score += 6;
    }

    return $score;
}

function tpHealthExtractApacheErrorLogsFromConfig(string $configPath): array
{
    $content = tpHealthReadSmallConfigFile($configPath);
    if ($content === '') {
        return array();
    }

    return tpHealthExtractApacheLogPathsFromContent($content, 'ErrorLog', $configPath);
}

function tpHealthExtractNginxErrorLogsFromConfig(string $configPath): array
{
    $content = tpHealthReadSmallConfigFile($configPath);
    if ($content === '') {
        return array();
    }

    return tpHealthExtractNginxLogPathsFromContent($content, 'error_log', $configPath);
}

/**
 * Extract the access logs declared by an Apache configuration file.
 *
 * @param string $configPath Absolute path of the Apache configuration file.
 * @return list<string>
 */
function tpHealthExtractApacheAccessLogsFromConfig(string $configPath): array
{
    $content = tpHealthReadSmallConfigFile($configPath);
    if ($content === '') {
        return array();
    }

    return tpHealthExtractApacheLogPathsFromContent($content, 'CustomLog', $configPath);
}

/**
 * Extract the access logs declared by an nginx configuration file.
 *
 * @param string $configPath Absolute path of the nginx configuration file.
 * @return list<string>
 */
function tpHealthExtractNginxAccessLogsFromConfig(string $configPath): array
{
    $content = tpHealthReadSmallConfigFile($configPath);
    if ($content === '') {
        return array();
    }

    return tpHealthExtractNginxLogPathsFromContent($content, 'access_log', $configPath);
}

/**
 * Find the logs this instance declares, ordered by configuration match score.
 *
 * @param array<string, mixed> $SETTINGS
 * @param string               $serverFamily 'apache' or 'nginx'.
 * @param string               $logType      'access' or 'error'.
 * @return list<string>
 */
function tpHealthFindInstanceLogsFromConfig(array $SETTINGS, string $serverFamily, string $logType): array
{
    $configPaths = $serverFamily === 'nginx' ? tpHealthGetNginxConfigPaths() : tpHealthGetApacheConfigPaths();
    $entries = array();

    foreach ($configPaths as $configPath) {
        $content = tpHealthReadSmallConfigFile($configPath);
        if ($content === '') {
            continue;
        }

        $score = tpHealthGetConfigMatchScore($content, $SETTINGS);
        if ($score <= 0) {
            continue;
        }

        if ($logType === 'access') {
            $paths = $serverFamily === 'nginx'
                ? tpHealthExtractNginxAccessLogsFromConfig($configPath)
                : tpHealthExtractApacheAccessLogsFromConfig($configPath);
        } else {
            $paths = $serverFamily === 'nginx'
                ? tpHealthExtractNginxErrorLogsFromConfig($configPath)
                : tpHealthExtractApacheErrorLogsFromConfig($configPath);
        }

        if (empty($paths) === false) {
            $entries[] = array(
                'score' => $score,
                'paths' => $paths,
            );
        }
    }

    usort(
        $entries,
        static function (array $left, array $right): int {
            return $right['score'] <=> $left['score'];
        }
    );

    $paths = array();
    foreach ($entries as $entry) {
        foreach ($entry['paths'] as $path) {
            $paths[] = $path;
        }
    }

    return tpHealthUniqueNonEmptyStrings($paths);
}

function tpHealthFindDedicatedErrorLogsFromConfig(array $SETTINGS, string $serverFamily): array
{
    return tpHealthFindInstanceLogsFromConfig($SETTINGS, $serverFamily, 'error');
}

/**
 * Find the web server access logs declared by this instance's configuration.
 *
 * @param array<string, mixed> $SETTINGS
 * @return list<string>
 */
function tpHealthFindServerAccessLogsFromConfig(array $SETTINGS, string $serverFamily): array
{
    return tpHealthFindInstanceLogsFromConfig($SETTINGS, $serverFamily, 'access');
}

function tpHealthFindServerErrorLogsFromConfig(string $serverFamily): array
{
    $configPaths = $serverFamily === 'nginx'
        ? array('/etc/nginx/nginx.conf', '/usr/local/openresty/nginx/conf/nginx.conf')
        : array('/etc/apache2/apache2.conf', '/etc/httpd/conf/httpd.conf', '/usr/local/apache2/conf/httpd.conf');

    $paths = array();
    foreach ($configPaths as $configPath) {
        if (is_file($configPath) === false || is_readable($configPath) === false) {
            continue;
        }

        $paths = array_merge(
            $paths,
            $serverFamily === 'nginx'
                ? tpHealthExtractNginxErrorLogsFromConfig($configPath)
                : tpHealthExtractApacheErrorLogsFromConfig($configPath)
        );
    }

    return tpHealthUniqueNonEmptyStrings($paths);
}

function tpHealthBuildRuntimeLogsContext(array $SETTINGS): array
{
    $serverSoftware = tpHealthGetServerSoftware();

    return array(
        'mode' => tpHealthNormalizeLogsMode((string) ($SETTINGS['health_logs_mode'] ?? 'auto')),
        'server_software' => $serverSoftware,
        'server_family' => tpHealthDetectWebServerFamily($serverSoftware),
        'health_webserver_log_path' => tpHealthSanitizeManualLogPath((string) ($SETTINGS['health_webserver_log_path'] ?? '')),
        'health_webserver_access_log_path' => tpHealthSanitizeManualLogPath((string) ($SETTINGS['health_webserver_access_log_path'] ?? '')),
        'health_teampass_log_path' => tpHealthSanitizeManualLogPath((string) ($SETTINGS['health_teampass_log_path'] ?? '')),
        'health_php_fpm_log_path' => tpHealthSanitizeManualLogPath((string) ($SETTINGS['health_php_fpm_log_path'] ?? '')),
        'php_fpm_enabled' => tpHealthPhpFpmIsEnabled(),
        'websocket_enabled' => (string) ($SETTINGS['websocket_enabled'] ?? '0') === '1',
        'websocket_log_path' => tpHealthGetWebSocketLogPath(),
        'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        'runtime_user' => tpHealthGetRuntimeProcessUser(),
    );
}

/**
 * Tell whether a path is absolute on a Windows filesystem (drive letter or UNC share).
 *
 * tpHealthIsAbsolutePath() only recognises POSIX paths and stays the reference for the
 * "sudo" remediation commands, which must never be proposed on Windows.
 */
function tpHealthIsWindowsAbsolutePath(string $path): bool
{
    return $path !== ''
        && (preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1 || str_starts_with($path, '\\\\') === true);
}

/**
 * Collapse "." and ".." segments so the path displayed to the administrator is readable.
 *
 * The log file may not exist yet, so the parent directory is normalized when the file
 * itself cannot be resolved. The raw path is returned when nothing can be resolved.
 */
function tpHealthNormalizeLogPath(string $path): string
{
    if ($path === '') {
        return '';
    }

    $realPath = @realpath($path);
    if (is_string($realPath) === true) {
        return $realPath;
    }

    $realDirectory = @realpath(dirname($path));
    if (is_string($realDirectory) === true) {
        return rtrim($realDirectory, '/\\') . DIRECTORY_SEPARATOR . basename($path);
    }

    return $path;
}

/**
 * Return the log path used by the WebSocket daemon configuration.
 */
function tpHealthGetWebSocketLogPath(): string
{
    static $resolvedPath = null;

    if (is_string($resolvedPath) === true) {
        return $resolvedPath;
    }

    $appPath = defined('TEAMPASS_APP') === true ? TEAMPASS_APP : dirname(__DIR__);
    $rootPath = defined('TEAMPASS_ROOT') === true ? TEAMPASS_ROOT : dirname($appPath);
    $defaultPath = $appPath . '/websocket/logs/websocket.log';
    $configPath = $appPath . '/websocket/config/websocket.php';
    $resolvedPath = tpHealthNormalizeLogPath($defaultPath);

    if (is_file($configPath) === false || is_readable($configPath) === false) {
        return $resolvedPath;
    }

    try {
        $config = include $configPath;
    } catch (\Throwable) {
        return $resolvedPath;
    }

    if (is_array($config) === false) {
        return $resolvedPath;
    }

    $configuredPath = trim((string) ($config['log_file'] ?? ''));
    if ($configuredPath === '') {
        return $resolvedPath;
    }

    // The shipped configuration uses __DIR__ . '/../logs/websocket.log', so the value is
    // absolute but still carries a ".." segment: normalize it before showing it.
    if (
        tpHealthIsAbsolutePath($configuredPath) === true
        || tpHealthIsWindowsAbsolutePath($configuredPath) === true
    ) {
        $resolvedPath = tpHealthNormalizeLogPath($configuredPath);
        return $resolvedPath;
    }

    $resolvedPath = tpHealthNormalizeLogPath(
        rtrim($rootPath, '/\\') . '/' . ltrim(str_replace('\\', '/', $configuredPath), '/')
    );

    return $resolvedPath;
}



function tpHealthBuildServerLogCandidates(array $SETTINGS, string $serverFamily): array
{
    $apacheCandidates = array(
        '/var/log/apache2/error.log',
        '/var/log/httpd/error_log',
        '/usr/local/apache/logs/error_log',
    );

    $nginxCandidates = array(
        '/var/log/nginx/error.log',
        '/usr/local/openresty/nginx/logs/error.log',
    );

    if ($serverFamily === 'apache') {
        return tpHealthSortLogCandidates(
            array_merge(tpHealthFindServerErrorLogsFromConfig('apache'), $apacheCandidates),
            'server',
            $SETTINGS,
            $serverFamily
        );
    }

    if ($serverFamily === 'nginx') {
        return tpHealthSortLogCandidates(
            array_merge(tpHealthFindServerErrorLogsFromConfig('nginx'), $nginxCandidates),
            'server',
            $SETTINGS,
            $serverFamily
        );
    }

    return tpHealthSortLogCandidates(
        array_merge(tpHealthFindServerErrorLogsFromConfig('apache'), tpHealthFindServerErrorLogsFromConfig('nginx'), $apacheCandidates, $nginxCandidates),
        'server',
        $SETTINGS,
        $serverFamily
    );
}

/**
 * Build the ordered access-log candidates, instance-declared paths first.
 *
 * Conventional server-wide paths are appended as a last resort; a result built
 * from one of them is flagged by tpHealthFlagInstanceScopedLog().
 *
 * @param array<string, mixed> $SETTINGS
 * @return list<string>
 */
function tpHealthBuildServerAccessLogCandidates(array $SETTINGS, string $serverFamily): array
{
    $hints = tpHealthGetHostHints($SETTINGS);
    $host = (string) ($hints['host'] ?? '');
    $hostSlug = (string) ($hints['host_slug'] ?? '');

    $apacheCandidates = array(
        '/var/log/apache2/teampass_access.log',
        '/var/log/apache2/teampass-access.log',
        '/var/log/apache2/access.log',
        '/var/log/httpd/teampass_access.log',
        '/var/log/httpd/access_log',
        '/usr/local/apache/logs/access_log',
    );
    $nginxCandidates = array(
        '/var/log/nginx/teampass.access.log',
        '/var/log/nginx/teampass_access.log',
        '/var/log/nginx/teampass-access.log',
        '/var/log/nginx/access.log',
        '/usr/local/openresty/nginx/logs/access.log',
    );

    foreach (tpHealthUniqueNonEmptyStrings(array($host, $hostSlug)) as $hostHint) {
        $apacheCandidates[] = '/var/log/apache2/' . $hostHint . '-access.log';
        $apacheCandidates[] = '/var/log/apache2/' . $hostHint . '_access.log';
        $nginxCandidates[] = '/var/log/nginx/' . $hostHint . '.access.log';
        $nginxCandidates[] = '/var/log/nginx/' . $hostHint . '-access.log';
    }

    if ($serverFamily === 'apache') {
        return tpHealthUniqueNonEmptyStrings(array_merge(
            tpHealthFindServerAccessLogsFromConfig($SETTINGS, 'apache'),
            tpHealthSortLogCandidates($apacheCandidates, 'server_access', $SETTINGS, $serverFamily)
        ));
    }
    if ($serverFamily === 'nginx') {
        return tpHealthUniqueNonEmptyStrings(array_merge(
            tpHealthFindServerAccessLogsFromConfig($SETTINGS, 'nginx'),
            tpHealthSortLogCandidates($nginxCandidates, 'server_access', $SETTINGS, $serverFamily)
        ));
    }

    return tpHealthUniqueNonEmptyStrings(array_merge(
        tpHealthFindServerAccessLogsFromConfig($SETTINGS, 'apache'),
        tpHealthFindServerAccessLogsFromConfig($SETTINGS, 'nginx'),
        tpHealthSortLogCandidates(
            array_merge(
                $apacheCandidates,
                $nginxCandidates
            ),
            'server_access',
            $SETTINGS,
            $serverFamily
        )
    ));
}

/**
 * List the access logs explicitly declared by this instance's own vhost.
 *
 * Used to tell an instance-scoped access log apart from the server-wide file
 * every site on the machine writes to.
 *
 * @param array<string, mixed> $SETTINGS
 * @return list<string>
 */
function tpHealthGetInstanceAccessLogPaths(array $SETTINGS, string $serverFamily): array
{
    if ($serverFamily === 'apache' || $serverFamily === 'nginx') {
        return tpHealthFindServerAccessLogsFromConfig($SETTINGS, $serverFamily);
    }

    return tpHealthUniqueNonEmptyStrings(array_merge(
        tpHealthFindServerAccessLogsFromConfig($SETTINGS, 'apache'),
        tpHealthFindServerAccessLogsFromConfig($SETTINGS, 'nginx')
    ));
}

/**
 * Stamp a resolved log result with the scope and the provenance of the selected file.
 *
 * Two independent axes are reported, because a path can be declared by the vhost
 * and still be shared with every other site on the machine:
 *
 * - `instance_scoped` (scope): `true` when the file carries only this instance's
 *   traffic, `false` for a known server-wide file such as
 *   /var/log/apache2/access.log, `null` when the scope cannot be proven from a
 *   readable vhost declaration (heuristic or administrator-supplied path).
 * - `selection_source` (provenance): `vhost_config` when the path comes from a
 *   readable declaration of this instance, `server_fallback` for a conventional
 *   server-wide path, `heuristic` otherwise. The `manual` value is stamped by
 *   tpHealthResolveLogResult() before this function is reached.
 *
 * A vhost that explicitly declares the server-wide log therefore reports
 * `vhost_config` with `instance_scoped = false`: the administrator still has to
 * be told the excerpt mixes in the traffic of every other site.
 *
 * @param array<string, mixed> $result        Result returned by tpHealthInspectLogPath().
 * @param string               $role          Runtime log role being resolved.
 * @param list<string>         $instancePaths Paths declared by this instance's vhost.
 * @return array<string, mixed>
 */
function tpHealthFlagInstanceScopedLog(array $result, string $role, array $instancePaths): array
{
    if ($role !== 'server_access') {
        return $result;
    }

    $selectedPath = tpHealthNormalizeLogPath((string) ($result['log_path'] ?? ''));
    $normalizedInstancePaths = array_map('tpHealthNormalizeLogPath', $instancePaths);
    $serverWidePaths = array_map(
        'tpHealthNormalizeLogPath',
        array(
            '/var/log/apache2/access.log',
            '/var/log/httpd/access_log',
            '/usr/local/apache/logs/access_log',
            '/var/log/nginx/access.log',
            '/usr/local/openresty/nginx/logs/access.log',
        )
    );

    $isDeclared = in_array($selectedPath, $normalizedInstancePaths, true);
    $isServerWide = in_array($selectedPath, $serverWidePaths, true);

    if ($isServerWide === true) {
        // Checked before the declaration: a shared file stays shared even when
        // the vhost names it explicitly.
        $result['instance_scoped'] = false;
    } elseif ($isDeclared === true) {
        $result['instance_scoped'] = true;
    } else {
        // A hostname- or product-based heuristic may well point to a dedicated
        // file, but without a readable declaration its scope cannot be proven.
        $result['instance_scoped'] = null;
    }

    if ($isDeclared === true) {
        $result['selection_source'] = 'vhost_config';
    } elseif ($isServerWide === true) {
        $result['selection_source'] = 'server_fallback';
    } else {
        $result['selection_source'] = 'heuristic';
    }

    return $result;
}

function tpHealthBuildTeampassLogCandidates(array $SETTINGS, string $serverFamily): array
{
    $hints = tpHealthGetHostHints($SETTINGS);
    $host = (string) ($hints['host'] ?? '');
    $hostSlug = (string) ($hints['host_slug'] ?? '');
    $hostUnderscore = (string) ($hints['host_underscore'] ?? '');
    $dirSlug = (string) ($hints['dir_slug'] ?? '');

    $apacheCandidates = array(
        '/var/log/apache2/teampass_error.log',
        '/var/log/apache2/teampass-error.log',
    );

    $nginxCandidates = array(
        '/var/log/nginx/teampass.error.log',
        '/var/log/nginx/teampass_error.log',
    );

    if ($host !== '') {
        $apacheCandidates[] = '/var/log/apache2/' . $host . '_error.log';
        $apacheCandidates[] = '/var/log/apache2/' . $host . '-error.log';
        $apacheCandidates[] = '/var/log/httpd/' . $host . '_error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $host . '.error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $host . '-error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $host . '_error.log';
    }

    if ($hostSlug !== '' && $hostSlug !== $host) {
        $apacheCandidates[] = '/var/log/apache2/' . $hostSlug . '_error.log';
        $apacheCandidates[] = '/var/log/apache2/' . $hostSlug . '-error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $hostSlug . '.error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $hostSlug . '-error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $hostSlug . '_error.log';
    }

    if ($hostUnderscore !== '') {
        $apacheCandidates[] = '/var/log/apache2/' . $hostUnderscore . '_error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $hostUnderscore . '.error.log';
    }

    if ($dirSlug !== '') {
        $apacheCandidates[] = '/var/log/apache2/' . $dirSlug . '_error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $dirSlug . '.error.log';
        $nginxCandidates[] = '/var/log/nginx/' . $dirSlug . '_error.log';
    }

    if ($serverFamily === 'apache') {
        return tpHealthSortLogCandidates(
            array_merge(tpHealthFindDedicatedErrorLogsFromConfig($SETTINGS, 'apache'), $apacheCandidates),
            'teampass',
            $SETTINGS,
            $serverFamily
        );
    }

    if ($serverFamily === 'nginx') {
        return tpHealthSortLogCandidates(
            array_merge(tpHealthFindDedicatedErrorLogsFromConfig($SETTINGS, 'nginx'), $nginxCandidates),
            'teampass',
            $SETTINGS,
            $serverFamily
        );
    }

    return tpHealthSortLogCandidates(
        array_merge(tpHealthFindDedicatedErrorLogsFromConfig($SETTINGS, 'apache'), tpHealthFindDedicatedErrorLogsFromConfig($SETTINGS, 'nginx'), $apacheCandidates, $nginxCandidates),
        'teampass',
        $SETTINGS,
        $serverFamily
    );
}


function tpHealthBuildPhpFpmLogCandidates(array $SETTINGS): array
{
    $hints = tpHealthGetHostHints($SETTINGS);
    $firstLabel = (string) ($hints['first_label'] ?? '');
    $dirSlug = (string) ($hints['dir_slug'] ?? '');
    $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

    $candidates = array(
        '/var/log/php' . $phpVersion . '-fpm.log',
        '/var/log/php-fpm.log',
        '/var/log/php-fpm/error.log',
        '/var/log/php-fpm/www-error.log',
        '/var/log/php-fpm/www.log',
    );

    if ($firstLabel !== '') {
        $candidates[] = '/var/log/fpm-php.' . $firstLabel . '-www.log';
        $candidates[] = '/var/log/php-fpm/' . $firstLabel . '.log';
        $candidates[] = '/var/log/php-fpm/' . $firstLabel . '-error.log';
    }

    if ($dirSlug !== '') {
        $candidates[] = '/var/log/fpm-php.' . $dirSlug . '-www.log';
        $candidates[] = '/var/log/php-fpm/' . $dirSlug . '.log';
    }

    return tpHealthSortLogCandidates($candidates, 'php_fpm', $SETTINGS, 'php_fpm');
}

function tpHealthInferPhpFpmServiceNames(string $logPath): array
{
    $services = array();

    if (tpHealthPhpFpmIsEnabled() === true) {
        $services[] = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-fpm';
    }

    if ($logPath !== '') {
        $basename = basename($logPath);
        if (preg_match('/^(php[0-9]+\.[0-9]+-fpm)/i', $basename, $matches) === 1) {
            $services[] = strtolower((string) $matches[1]);
        }
    }

    return tpHealthUniqueNonEmptyStrings($services);
}


function tpHealthBuildReadAccessCommands(string $logPath): array
{
    if ($logPath === '' || tpHealthIsAbsolutePath($logPath) === false) {
        return array();
    }

    $runtimeUser = preg_replace('/[^a-zA-Z0-9._-]+/', '', tpHealthGetRuntimeProcessUser());
    $runtimeUser = is_string($runtimeUser) === true ? trim($runtimeUser) : '';
    if ($runtimeUser === '') {
        return array();
    }

    $commands = array();
    $safeLogPath = escapeshellarg($logPath);
    $safeRuntimeUser = escapeshellarg($runtimeUser);
    $logDir = dirname($logPath);
    $normalizedDir = str_replace('\\', '/', $logDir);
    $normalizedPath = str_replace('\\', '/', $logPath);
    $isPhpFpmLog = preg_match('/(?:^|[\/])(php[0-9]+\.[0-9]+-fpm|php-fpm|fpm-php)[^\/]*\.log$/i', $normalizedPath) === 1;
    $isApacheOrNginxLog = str_starts_with($normalizedDir, '/var/log/apache2') === true
        || str_starts_with($normalizedDir, '/var/log/nginx') === true
        || str_starts_with($normalizedDir, '/var/log/httpd') === true;

    if ($isPhpFpmLog === true) {
        $commands[] = 'sudo chgrp ' . $safeRuntimeUser . ' ' . $safeLogPath;
        $commands[] = 'sudo chmod 640 ' . $safeLogPath;

        $services = tpHealthInferPhpFpmServiceNames($logPath);
        if (count($services) === 0) {
            $commands[] = 'sudo systemctl restart php-fpm.service || true';
        } else {
            foreach ($services as $serviceName) {
                $commands[] = 'sudo systemctl restart ' . escapeshellarg($serviceName . '.service') . ' || true';
            }
        }

        return tpHealthUniqueNonEmptyStrings($commands);
    }

    if ($isApacheOrNginxLog === true) {
        $commands[] = 'sudo usermod -a -G adm ' . $safeRuntimeUser;
        if (str_starts_with($normalizedDir, '/var/log/nginx') === true) {
            $commands[] = 'sudo systemctl restart nginx.service || true';
        } else {
            $commands[] = 'sudo systemctl restart apache2.service || sudo systemctl restart httpd.service || true';
        }

        if (tpHealthPhpFpmIsEnabled() === true) {
            $services = tpHealthInferPhpFpmServiceNames('');
            if (count($services) === 0) {
                $commands[] = 'sudo systemctl restart php-fpm.service || true';
            } else {
                foreach ($services as $serviceName) {
                    $commands[] = 'sudo systemctl restart ' . escapeshellarg($serviceName . '.service') . ' || true';
                }
            }
        }

        return tpHealthUniqueNonEmptyStrings($commands);
    }

    $commands[] = 'sudo chgrp ' . $safeRuntimeUser . ' ' . $safeLogPath;
    $commands[] = 'sudo chmod 640 ' . $safeLogPath;

    if (tpHealthPhpFpmIsEnabled() === true) {
        $services = tpHealthInferPhpFpmServiceNames('');
        if (count($services) === 0) {
            $commands[] = 'sudo systemctl restart php-fpm.service || true';
        } else {
            foreach ($services as $serviceName) {
                $commands[] = 'sudo systemctl restart ' . escapeshellarg($serviceName . '.service') . ' || true';
            }
        }
    }

    return tpHealthUniqueNonEmptyStrings($commands);
}

/**
 * Build diagnostic and permission commands for the WebSocket log.
 *
 * @return array<int, string>
 */
function tpHealthBuildWebSocketFixCommands(string $logPath, string $access = ''): array
{
    $commands = array();
    $runtimeUser = preg_replace('/[^a-zA-Z0-9._-]+/', '', tpHealthGetRuntimeProcessUser());
    $runtimeUser = is_string($runtimeUser) === true ? trim($runtimeUser) : '';

    if (
        $runtimeUser !== ''
        && $logPath !== ''
        && tpHealthIsAbsolutePath($logPath) === true
        && in_array($access, array('not_found', 'not_readable', 'directory_not_writable', 'file_not_writable'), true) === true
    ) {
        $logDir = dirname($logPath);
        $safeLogDir = escapeshellarg($logDir);
        $safeOwner = escapeshellarg($runtimeUser . ':' . $runtimeUser);
        $safeRuntimeUser = escapeshellarg($runtimeUser);

        // The daemon writes the log while PHP only reads it. The shipped systemd unit runs
        // as www-data like PHP, but a custom unit may not: applying the ownership commands
        // blindly would then lock the daemon out of its own log file.
        $commands[] = '# These commands assume the WebSocket daemon also runs as "' . $runtimeUser
            . '" (check User= in teampass-websocket.service).';
        $commands[] = '# If it runs as another user, give both accounts a shared group instead:'
            . ' sudo chgrp -R <shared_group> ' . $safeLogDir . ' && sudo chmod 2770 ' . $safeLogDir;
        $commands[] = 'sudo install -d -o ' . $safeRuntimeUser . ' -g ' . $safeRuntimeUser . ' -m 0750 ' . $safeLogDir;
        $commands[] = 'sudo chown -R ' . $safeOwner . ' ' . $safeLogDir;
        $commands[] = 'sudo find ' . $safeLogDir . ' -type d -exec chmod 0750 {} \\;';
        $commands[] = 'sudo find ' . $safeLogDir . ' -type f -exec chmod 0640 {} \\;';
    }

    $commands[] = 'sudo systemctl restart teampass-websocket.service || true';
    $commands[] = 'systemctl status teampass-websocket.service --no-pager -n 20 || true';
    $commands[] = 'journalctl -u teampass-websocket.service --no-pager -n 50 || true';

    return tpHealthUniqueNonEmptyStrings($commands);
}



function tpHealthGetFixCommands(string $role, string $serverFamily, string $logPath, string $access = ''): array
{
    if ($role === 'websocket') {
        return tpHealthBuildWebSocketFixCommands($logPath, $access);
    }

    if ($role === 'php_fpm' && tpHealthPhpFpmIsEnabled() === false) {
        return array();
    }

    if ($access === 'not_readable') {
        return tpHealthBuildReadAccessCommands($logPath);
    }

    $safeLogPath = $logPath !== '' ? escapeshellarg($logPath) : "''";

    if ($role === 'php_fpm') {
        $commands = array();
        $services = tpHealthInferPhpFpmServiceNames($logPath);
        $commands[] = 'find /var/log -maxdepth 2 -type f \( -name "php*-fpm*.log" -o -name "fpm-php*.log" \) 2>/dev/null || true';
        $commands[] = 'systemctl list-units --type=service --all | grep -Ei "php[0-9]+\.[0-9]+-fpm|php-fpm|fpm" || true';

        foreach ($services as $serviceName) {
            $commands[] = 'systemctl status ' . escapeshellarg($serviceName . '.service') . ' --no-pager -n 20 || true';
            $commands[] = 'journalctl -u ' . escapeshellarg($serviceName . '.service') . ' --no-pager -n 50 || true';
        }

        return tpHealthUniqueNonEmptyStrings($commands);
    }

    if ($role === 'teampass') {
        if ($serverFamily === 'nginx') {
            return tpHealthUniqueNonEmptyStrings(array(
                'grep -R -n -E "server_name|root|error_log" /etc/nginx/sites-enabled /etc/nginx/sites-available /etc/nginx/conf.d /usr/local/openresty/nginx/conf 2>/dev/null || true',
                'systemctl status nginx.service --no-pager -n 20 || true',
                'journalctl -u nginx.service --no-pager -n 50 || true',
            ));
        }

        return tpHealthUniqueNonEmptyStrings(array(
            'grep -R -n -E "ServerName|ServerAlias|DocumentRoot|ErrorLog" /etc/apache2/sites-enabled /etc/apache2/sites-available /etc/httpd/conf.d /etc/httpd/conf 2>/dev/null || true',
            'systemctl status apache2.service --no-pager -n 20 || systemctl status httpd.service --no-pager -n 20 || true',
            'journalctl -u apache2.service -u httpd.service --no-pager -n 50 || true',
        ));
    }

    if ($role === 'server_access') {
        if ($serverFamily === 'nginx') {
            return tpHealthUniqueNonEmptyStrings(array(
                'grep -R -n -E "server_name|root|access_log" /etc/nginx/sites-enabled /etc/nginx/sites-available /etc/nginx/conf.d /usr/local/openresty/nginx/conf 2>/dev/null || true',
                'systemctl status nginx.service --no-pager -n 20 || true',
                'journalctl -u nginx.service --no-pager -n 50 || true',
            ));
        }

        return tpHealthUniqueNonEmptyStrings(array(
            'grep -R -n -E "ServerName|ServerAlias|DocumentRoot|CustomLog" /etc/apache2/sites-enabled /etc/apache2/sites-available /etc/httpd/conf.d /etc/httpd/conf 2>/dev/null || true',
            'systemctl status apache2.service --no-pager -n 20 || systemctl status httpd.service --no-pager -n 20 || true',
            'journalctl -u apache2.service -u httpd.service --no-pager -n 50 || true',
        ));
    }

    if ($serverFamily === 'nginx') {
        return tpHealthUniqueNonEmptyStrings(array(
            'grep -R -n -E "error_log" /etc/nginx/nginx.conf /etc/nginx/conf.d /usr/local/openresty/nginx/conf 2>/dev/null || true',
            'systemctl status nginx.service --no-pager -n 20 || true',
            'journalctl -u nginx.service --no-pager -n 50 || true',
        ));
    }

    if ($serverFamily === 'apache') {
        return tpHealthUniqueNonEmptyStrings(array(
            'grep -R -n -E "ErrorLog" /etc/apache2/apache2.conf /etc/httpd/conf/httpd.conf /usr/local/apache2/conf/httpd.conf 2>/dev/null || true',
            'systemctl status apache2.service --no-pager -n 20 || systemctl status httpd.service --no-pager -n 20 || true',
            'journalctl -u apache2.service -u httpd.service --no-pager -n 50 || true',
        ));
    }

    return tpHealthUniqueNonEmptyStrings(array(
        'journalctl --no-pager -n 50 | grep -Ei "nginx|apache|httpd|php.*fpm|fpm" || true',
    ));
}


function tpHealthInspectLogPath(string $logPath, int $lines, array $meta): array
{
    $fileSize = null;
    if ($logPath !== '' && file_exists($logPath) === true) {
        $size = @filesize($logPath);
        $fileSize = $size !== false ? (int) $size : null;
    }

    $base = array(
        'role' => (string) ($meta['role'] ?? ''),
        'mode' => (string) ($meta['mode'] ?? 'auto'),
        'server_family' => (string) ($meta['server_family'] ?? 'unknown'),
        'server_software' => (string) ($meta['server_software'] ?? ''),
        'log_path' => $logPath,
        'lines' => $lines,
        'content' => '',
        'content_length' => 0,
        'file_size' => $fileSize,
        'source_files' => array(),
    );

    if ($logPath === '') {
        return array_merge(
            $base,
            array(
                'access' => 'not_configured',
                'fix_commands' => tpHealthGetFixCommands((string) ($meta['role'] ?? ''), (string) ($meta['server_family'] ?? 'unknown'), $logPath, 'not_configured'),
            )
        );
    }

    $logDir = dirname($logPath);
    if (file_exists($logDir) === true && is_dir($logDir) === true && is_executable($logDir) === false) {
        return array_merge(
            $base,
            array(
                'access' => 'not_readable',
                'fix_commands' => tpHealthGetFixCommands((string) ($meta['role'] ?? ''), (string) ($meta['server_family'] ?? 'unknown'), $logPath, 'not_readable'),
            )
        );
    }

    if (file_exists($logPath) === true && is_readable($logPath) === false) {
        return array_merge(
            $base,
            array(
                'access' => 'not_readable',
                'fix_commands' => tpHealthGetFixCommands((string) ($meta['role'] ?? ''), (string) ($meta['server_family'] ?? 'unknown'), $logPath, 'not_readable'),
            )
        );
    }

    $logicalLog = tpHealthReadLogicalLog($logPath, $lines, 1024 * 1024 * 2);
    // Never display a link secret carried in a query string (Secure Send / OTV,
    // attachment and backup download URLs). Applied to every role: an error log
    // can quote a full request URI just as an access log does.
    $content = tpHealthRedactLogContent($logicalLog['content']);
    $contentLength = strlen($content);
    $readStatus = $logicalLog['status'];

    if ($readStatus === 'not_found') {
        return array_merge(
            $base,
            array(
                'access' => 'not_found',
                'read_status' => $readStatus,
                'fix_commands' => tpHealthGetFixCommands((string) ($meta['role'] ?? ''), (string) ($meta['server_family'] ?? 'unknown'), $logPath, 'not_found'),
            )
        );
    }

    if ($contentLength === 0 && in_array($readStatus, array('not_readable', 'read_error'), true) === true) {
        return array_merge(
            $base,
            array(
                'access' => 'not_readable',
                'read_status' => $readStatus,
                'fix_commands' => tpHealthGetFixCommands((string) ($meta['role'] ?? ''), (string) ($meta['server_family'] ?? 'unknown'), $logPath, 'not_readable'),
            )
        );
    }

    // The reader hit its safety budget before it could isolate a single complete
    // line. Reporting 'empty' here would claim the log holds nothing, which is
    // the opposite of the truth on a busy or heavily compressed journal.
    if ($contentLength === 0 && in_array($readStatus, array('limit_reached', 'gzip_unavailable'), true) === true) {
        return array_merge(
            $base,
            array(
                'access' => 'truncated',
                'read_status' => $readStatus,
                'source_files' => $logicalLog['source_files'],
                'bytes_read' => $logicalLog['bytes_read'],
                'fix_commands' => array(),
            )
        );
    }

    return array_merge(
        $base,
        array(
            'access' => $contentLength > 0 ? 'ok' : 'empty',
            'fix_commands' => array(),
            'content' => $content,
            'content_length' => $contentLength,
            'source_files' => $logicalLog['source_files'],
            'read_status' => $readStatus,
            'bytes_read' => $logicalLog['bytes_read'],
            // Lines were returned but the budget stopped the read before the
            // requested count was reached: the excerpt is incomplete.
            'partial' => $readStatus === 'limit_reached',
        )
    );
}

/**
 * Resolve the WebSocket log and verify read and write access for the runtime user.
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<string, mixed>
 */
function tpHealthResolveWebSocketLogResult(array $SETTINGS, int $lines): array
{
    $context = tpHealthBuildRuntimeLogsContext($SETTINGS);
    $logPath = (string) ($context['websocket_log_path'] ?? '');
    $enabled = ($context['websocket_enabled'] ?? false) === true;
    $meta = array(
        'role' => 'websocket',
        'mode' => 'config',
        'server_family' => (string) ($context['server_family'] ?? 'unknown'),
        'server_software' => (string) ($context['server_software'] ?? ''),
    );

    if ($enabled === false) {
        return array_merge(
            $meta,
            array(
                'enabled' => false,
                'log_path' => $logPath,
                'lines' => $lines,
                'access' => 'not_used',
                'write_access' => 'not_used',
                'fix_commands' => array(),
                'write_fix_commands' => array(),
                'content' => '',
                'content_length' => 0,
                'file_size' => null,
                'source_files' => array(),
            )
        );
    }

    $result = tpHealthInspectLogPath($logPath, $lines, $meta);
    $result['enabled'] = true;
    $result['write_access'] = 'ok';
    $result['write_fix_commands'] = array();

    $logDir = dirname($logPath);
    if (is_dir($logDir) === false || is_writable($logDir) === false) {
        $result['write_access'] = 'directory_not_writable';
    } elseif (file_exists($logPath) === true && is_writable($logPath) === false) {
        $result['write_access'] = 'file_not_writable';
    }

    if ($result['write_access'] !== 'ok') {
        $result['write_fix_commands'] = tpHealthBuildWebSocketFixCommands($logPath, (string) $result['write_access']);
    }

    return $result;
}


/**
 * Resolve one runtime log role to a readable file plus its excerpt.
 *
 * Manual paths are **independent overrides**: in manual mode an empty field for
 * a given role deliberately falls through to auto-detection for that role only.
 *
 * @param string               $role     One of 'server', 'server_access', 'teampass', 'php_fpm'.
 * @param array<string, mixed> $SETTINGS Application settings.
 * @param int                  $lines    Number of trailing lines requested.
 * @return array<string, mixed> Payload carrying at least:
 *                              - `role`, `mode`, `server_family`, `server_software`
 *                              - `log_path`, `lines`, `content`, `content_length`, `source_files`
 *                              - `access`: 'ok' | 'empty' | 'truncated' | 'not_readable'
 *                                | 'not_found' | 'not_used' | 'not_configured' | 'invalid_path'
 *                              - `fix_commands`, and `candidates` when auto-detection ran
 *                              For the 'server_access' role only, two extra keys describe the
 *                              selected file (see tpHealthFlagInstanceScopedLog()):
 *                              - `instance_scoped`: bool|null
 *                              - `selection_source`: 'vhost_config' | 'server_fallback'
 *                                | 'heuristic' | 'manual'
 */
function tpHealthResolveLogResult(string $role, array $SETTINGS, int $lines): array
{
    $context = tpHealthBuildRuntimeLogsContext($SETTINGS);
    $mode = (string) ($context['mode'] ?? 'auto');
    $serverFamily = (string) ($context['server_family'] ?? 'unknown');
    $serverSoftware = (string) ($context['server_software'] ?? '');

    $manualSettingByRole = array(
        'server' => 'health_webserver_log_path',
        'server_access' => 'health_webserver_access_log_path',
        'teampass' => 'health_teampass_log_path',
        'php_fpm' => 'health_php_fpm_log_path',
    );
    $manualSetting = (string) ($manualSettingByRole[$role] ?? '');
    $manualPath = $manualSetting !== ''
        ? tpHealthSanitizeManualLogPath((string) ($SETTINGS[$manualSetting] ?? ''))
        : '';

    $meta = array(
        'role' => $role,
        'mode' => $mode,
        'server_family' => $serverFamily,
        'server_software' => $serverSoftware,
    );

    if (
        $role === 'php_fpm'
        && ($mode !== 'manual' || $manualPath === '')
        && tpHealthPhpFpmIsEnabled() === false
    ) {
        return array_merge(
            $meta,
            array(
                'log_path' => '',
                'lines' => $lines,
                'access' => 'not_used',
                'fix_commands' => array(),
                'content' => '',
                'content_length' => 0,
                'source_files' => array(),
            )
        );
    }

    // Manual paths are independent overrides. In manual mode, an empty field
    // deliberately falls through to auto-detection for that specific role.
    if ($mode === 'manual' && $manualPath !== '') {
        if (tpHealthIsAbsolutePath($manualPath) === false) {
            return array_merge(
                $meta,
                array(
                    'log_path' => $manualPath,
                    'lines' => $lines,
                    'access' => 'invalid_path',
                    'fix_commands' => array(),
                    'content' => '',
                    'content_length' => 0,
                    'source_files' => array(),
                )
            );
        }

        $manualResult = tpHealthInspectLogPath($manualPath, $lines, $meta);
        $manualResult['selection_source'] = 'manual';
        if ($role === 'server_access') {
            // The administrator explicitly selected this file. Its actual scope
            // cannot be inferred safely from an arbitrary custom path.
            $manualResult['instance_scoped'] = null;
        }

        return $manualResult;
    }

    $instancePaths = array();
    if ($role === 'server') {
        $candidates = tpHealthBuildServerLogCandidates($SETTINGS, $serverFamily);
    } elseif ($role === 'server_access') {
        $candidates = tpHealthBuildServerAccessLogCandidates($SETTINGS, $serverFamily);
        $instancePaths = tpHealthGetInstanceAccessLogPaths($SETTINGS, $serverFamily);
    } elseif ($role === 'teampass') {
        $candidates = tpHealthBuildTeampassLogCandidates($SETTINGS, $serverFamily);
    } else {
        $candidates = tpHealthBuildPhpFpmLogCandidates($SETTINGS);
    }

    if (empty($candidates) === true) {
        return array_merge(
            $meta,
            array(
                'log_path' => '',
                'lines' => $lines,
                'access' => $role === 'php_fpm' ? 'not_used' : 'not_found',
                'fix_commands' => array(),
                'content' => '',
                'content_length' => 0,
                'source_files' => array(),
            )
        );
    }

    $firstTruncated = null;
    $firstEmpty = null;
    $firstUnreadable = null;
    $preferDeclaredAccessLog = $role === 'server_access' && empty($instancePaths) === false;
    foreach ($candidates as $candidate) {
        $isDeclaredAccessLog = in_array($candidate, $instancePaths, true);
        if ($preferDeclaredAccessLog === true && $isDeclaredAccessLog === false) {
            // A vhost declaration is authoritative. Do not hide a missing or
            // unreadable dedicated log behind a readable server-wide fallback.
            break;
        }

        $candidateResult = tpHealthInspectLogPath($candidate, $lines, $meta);

        if ($candidateResult['access'] === 'ok') {
            $candidateResult['candidates'] = $candidates;
            return tpHealthFlagInstanceScopedLog($candidateResult, $role, $instancePaths);
        }

        // A truncated read proves the file holds data, so it is a better answer
        // than an empty candidate further down the list.
        if ($candidateResult['access'] === 'truncated' && $firstTruncated === null) {
            $firstTruncated = $candidateResult;
            continue;
        }

        if ($candidateResult['access'] === 'empty' && $firstEmpty === null) {
            $firstEmpty = $candidateResult;
            continue;
        }

        if ($candidateResult['access'] === 'not_readable' && $firstUnreadable === null) {
            $firstUnreadable = $candidateResult;
        }
    }

    if ($firstTruncated !== null) {
        $firstTruncated['candidates'] = $candidates;
        return tpHealthFlagInstanceScopedLog($firstTruncated, $role, $instancePaths);
    }

    if ($firstEmpty !== null) {
        $firstEmpty['candidates'] = $candidates;
        return tpHealthFlagInstanceScopedLog($firstEmpty, $role, $instancePaths);
    }

    if ($firstUnreadable !== null) {
        $firstUnreadable['candidates'] = $candidates;
        return tpHealthFlagInstanceScopedLog($firstUnreadable, $role, $instancePaths);
    }

    $notFoundResult = array_merge(
        $meta,
        array(
            'log_path' => (string) ($candidates[0] ?? ''),
            'lines' => $lines,
            'access' => 'not_found',
            'candidates' => $candidates,
            'fix_commands' => tpHealthGetFixCommands($role, $serverFamily, (string) ($candidates[0] ?? ''), 'not_found'),
            'content' => '',
            'content_length' => 0,
            'source_files' => array(),
        )
    );

    return tpHealthFlagInstanceScopedLog($notFoundResult, $role, $instancePaths);
}


/**
 * Build the full runtime logs payload returned by the "health_check_runtime_logs" action.
 *
 * @param array<string, mixed> $SETTINGS
 * @return array<string, mixed>
 */
function tpHealthReadRuntimeLogs(array $SETTINGS, int $lines): array
{
    $context = tpHealthBuildRuntimeLogsContext($SETTINGS);

    return array(
        'context' => $context,
        'server' => tpHealthResolveLogResult('server', $SETTINGS, $lines),
        'server_access' => tpHealthResolveLogResult('server_access', $SETTINGS, $lines),
        'teampass' => tpHealthResolveLogResult('teampass', $SETTINGS, $lines),
        'php_fpm' => tpHealthResolveLogResult('php_fpm', $SETTINGS, $lines),
        'websocket' => tpHealthResolveWebSocketLogResult($SETTINGS, $lines),
    );
}
