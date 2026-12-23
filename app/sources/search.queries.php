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
 * @file      search.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 *
 * Faceted search backend for the Search page.
 *
 * No query is performed per rendered row: every permission rule is expressed
 * in SQL. Entity-bearing metadata is matched in a bounded-memory stream before
 * its count and page boundaries, so stored encodings cannot consume a page.
 *
 * Requests are POSTed so search terms never land in web server access logs
 * or Referer headers.
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;

// Load functions
require_once 'main.functions.php';
require_once 'find.functions.php';
require_once 'search.functions.php';
require_once __DIR__ . '/new_badge_logic.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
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
    $checkUserAccess->userAccessPage('search') === false ||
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
header('Content-type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
error_reporting(E_ERROR);

// --------------------------------- //

// Session key guard, same as the other AJAX handlers (dashboard.queries.php).
$post_key = (string) $request->request->filter('key', '', FILTER_SANITIZE_SPECIAL_CHARS);
if ($post_key !== $session->get('key')) {
    echo json_encode([
        'draw' => (int) $request->request->filter('draw', 0, FILTER_SANITIZE_NUMBER_INT),
        'recordsTotal' => 0,
        'recordsFiltered' => 0,
        'data' => [],
        'folders' => [],
        'folders_truncated' => false,
    ]);
    exit;
}

$userId = (int) $session->get('user-id');
$userLogin = (string) $session->get('user-login');
$ownPersonalFolderIds = array_map('intval', (array) $session->get('user-personal_folders'));
$userRoleIds = array_values(array_filter(array_map(
    'intval',
    is_array($session->get('user-roles_array')) === true ? $session->get('user-roles_array') : []
)));

// Feature gates. A facet whose feature is off must not merely be hidden in the
// UI: it is stripped server-side so a crafted payload cannot reach its SQL.
$featureClassification = (int) ($SETTINGS['data_classification_enabled'] ?? 0) === 1;
$featureHealth = (int) ($SETTINGS['security_dashboard_enabled'] ?? 0) === 1;
$featureRotation = (int) ($SETTINGS['leaver_risk_enabled'] ?? 0) === 1
    || (int) ($SETTINGS['rotation_tracking_enabled'] ?? 0) === 1;
$featureCustomFields = (int) ($SETTINGS['item_extra_fields'] ?? 0) === 1;
$featureFavourites = (int) ($SETTINGS['enable_favourites'] ?? 0) === 1;

/**
 * Resolve the custom fields whose values this user may search.
 *
 * Only unencrypted fields are reachable at all, and role_visibility is
 * enforced exactly as the item card does (core.php "LOAD CATEGORIES"):
 * a match on a hidden field would be an oracle on its value (issue #5176).
 * Note the asymmetric separators: user roles are ';'-joined, role_visibility
 * is ','-joined.
 *
 * @param string $userRoles Session `user-roles` value.
 *
 * @return array<int, array{id: int, title: string}>
 */
function searchVisibleCustomFields(string $userRoles): array
{
    $visible = [];
    $rows = DB::query(
        'SELECT id, title, role_visibility
        FROM ' . prefixTable('categories') . '
        WHERE encrypted_data = %i',
        0
    );
    $roles = explode(';', $userRoles);
    foreach ($rows as $row) {
        if ((string) $row['role_visibility'] === 'all'
            || count(array_intersect($roles, explode(',', (string) $row['role_visibility']))) > 0
        ) {
            $visible[] = ['id' => (int) $row['id'], 'title' => (string) $row['title']];
        }
    }

    return $visible;
}

/**
 * Add decoded, authorization-safe ancestor paths to a bounded folder row set.
 *
 * Ancestors are returned as individual rows and assembled in PHP. This avoids
 * MySQL's group_concat_max_len truncation while keeping both the folders and
 * every title in their paths bound to the caller's authorized scope.
 *
 * @param array<int, array<string, mixed>> $folderRows Folder rows containing id, title and nlevel.
 * @param array<int|string>                $folderScope Authorized folder ids.
 * @param int                              $userId      Current user id.
 * @param string                           $userLogin   Current user login.
 *
 * @return array<int, array{id: int, title: string, path: string}>
 */
function searchHydrateFolderRows(
    array $folderRows,
    array $folderScope,
    int $userId,
    string $userLogin
): array {
    $scope = searchResolveFolderScope($folderScope);
    $scopeSet = array_flip($scope);
    $folderIds = searchResolveFolderScope(array_column($folderRows, 'id'));
    if (count($scope) === 0 || count($folderIds) === 0) {
        return [];
    }

    /** @var array<int, array<int, string>> $pathParts */
    $pathParts = [];
    $ancestorRows = DB::query(
        'SELECT folder.id AS folder_id, ancestor.title, ancestor.nlevel
        FROM ' . prefixTable('nested_tree') . ' AS folder
        INNER JOIN ' . prefixTable('nested_tree') . ' AS ancestor
            ON ancestor.id > 0
            AND ancestor.id IN %li_folder_scope
            AND ancestor.id != folder.id
            AND ancestor.nleft <= folder.nleft
            AND ancestor.nright >= folder.nright
        WHERE folder.id IN %li_folder_ids
            AND folder.id IN %li_folder_scope
        ORDER BY folder.id ASC, ancestor.nleft ASC',
        [
            'folder_scope' => $scope,
            'folder_ids' => $folderIds,
        ]
    );
    foreach ($ancestorRows as $ancestorRow) {
        $folderId = (int) $ancestorRow['folder_id'];
        $pathParts[$folderId][] = searchFolderDisplayTitle(
            (string) $ancestorRow['title'],
            (int) $ancestorRow['nlevel'],
            $userId,
            $userLogin
        );
    }

    $hydrated = [];
    foreach ($folderRows as $folderRow) {
        $folderId = (int) ($folderRow['id'] ?? 0);
        if ($folderId <= 0 || isset($scopeSet[$folderId]) === false) {
            continue;
        }
        $hydrated[] = [
            'id' => $folderId,
            'title' => searchFolderDisplayTitle(
                (string) ($folderRow['title'] ?? ''),
                (int) ($folderRow['nlevel'] ?? 0),
                $userId,
                $userLogin
            ),
            'path' => implode(' / ', $pathParts[$folderId] ?? []),
        ];
    }

    return $hydrated;
}

// Resolve the folder scope once: accessible folders, minus foreign personal
// folders, optionally narrowed to a requested subtree (intersection only).
$rawFilters = [];
$filtersPayload = $request->request->get('filters');
if (is_string($filtersPayload) === true && $filtersPayload !== '') {
    $decoded = json_decode($filtersPayload, true);
    if (is_array($decoded) === true) {
        $rawFilters = $decoded;
    }
}
$filters = searchNormalizeFilters($rawFilters);

// Strip facets whose feature is disabled.
if ($featureClassification === false) {
    $filters['classification'] = [];
}
if ($featureHealth === false) {
    $filters['health'] = [];
    $filters['health_scan'] = [];
}
if ($featureRotation === false) {
    $filters['rotation_status'] = [];
}
// Without any field to search in, the value would bound nothing
if ($featureCustomFields === false
    || ($filters['custom_field_value'] !== '' && searchVisibleCustomFields((string) $session->get('user-roles')) === [])
) {
    $filters['custom_field_value'] = '';
    $filters['custom_field_id'] = [];
}
if ($featureFavourites === false) {
    $filters['favourites'] = false;
}

$requestedSubtree = null;
if (count($filters['folder']) > 0) {
    $requestedSubtree = array_map(
        'intval',
        DB::queryFirstColumn(
            'SELECT descendant.id
            FROM ' . prefixTable('nested_tree') . ' AS selected
            INNER JOIN ' . prefixTable('nested_tree') . ' AS descendant
                ON descendant.nleft >= selected.nleft
                AND descendant.nright <= selected.nright
            WHERE selected.id = %i',
            $filters['folder'][0]
        )
    );
}

$forbiddenPersonalFolders = array_merge(
    (array) $session->get('user-forbiden_personal_folders'),
    getForeignPersonalFolderIds($userId)
);
$folderScope = searchResolveFolderScope(
    (array) $session->get('user-accessible_folders'),
    $forbiddenPersonalFolders,
    $requestedSubtree
);

$draw = (int) $request->request->filter('draw', 0, FILTER_SANITIZE_NUMBER_INT);
$emptyOutput = [
    'draw' => $draw,
    'recordsTotal' => 0,
    'recordsFiltered' => 0,
    'data' => [],
    'folders' => [],
    'folders_truncated' => false,
];

// --------------------------------- //
// Paginated folder options feeding the remote Select2 facet. Both the page of
// folders and every ancestor used in its labels remain ACL-bound.
if ($request->request->get('type') === 'folder_options') {
    /** @var array{results: array<int, array{id: int, text: string}>, pagination: array{more: bool}} $output */
    $output = [
        'results' => [],
        'pagination' => ['more' => false],
    ];

    if (count($folderScope) > 0) {
        $selectedFolderId = (int) $request->request->filter(
            'selected_id',
            0,
            FILTER_SANITIZE_NUMBER_INT
        );
        $where = ['folder.id IN %li_folder_scope'];
        $params = ['folder_scope' => $folderScope];

        if ($selectedFolderId > 0) {
            $where[] = 'folder.id = %i_selected_folder_id';
            $params['selected_folder_id'] = $selectedFolderId;
            $folderOptionRows = DB::query(
                'SELECT folder.id, folder.title, folder.nlevel FROM ' . prefixTable('nested_tree') . ' AS folder
                WHERE ' . implode(' AND ', $where) . ' LIMIT 1',
                $params
            );
        } else {
            $term = $request->request->get('term', '');
            $term = is_string($term) === true ? mb_substr(trim($term), 0, 100) : '';
            $page = min(
                10000,
                max(1, (int) $request->request->filter('page', 1, FILTER_SANITIZE_NUMBER_INT))
            );
            $terms = $term === '' ? [] : [$term];
            $candidate = storedTextSearchCandidates(['folder.title'], $terms, 'folder_option');
            $where[] = '(' . $candidate['sql'] . ' OR (folder.nlevel = 1 AND folder.title = %s_folder_owner))';
            $params += $candidate['params'] + ['folder_owner' => (string) $userId];
            $selectSql = 'SELECT folder.id, folder.title, folder.nlevel FROM ' . prefixTable('nested_tree') . ' AS folder
                WHERE ' . implode(' AND ', $where) . ' ORDER BY folder.nleft ASC, folder.id ASC';
            if ($terms === []) {
                // No decoded filtering is needed for an empty hierarchy search.
                $initialRows = DB::query($selectSql . ' LIMIT %i_folder_option_limit OFFSET %i_folder_option_offset',
                    $params + ['folder_option_limit' => SEARCH_FOLDER_OPTIONS_PAGE_SIZE + 1,
                        'folder_option_offset' => ($page - 1) * SEARCH_FOLDER_OPTIONS_PAGE_SIZE]);
                $folderPage = ['rows' => array_slice($initialRows, 0, SEARCH_FOLDER_OPTIONS_PAGE_SIZE),
                    'more' => count($initialRows) > SEARCH_FOLDER_OPTIONS_PAGE_SIZE];
            } else {
                $folderPage = storedTextSearchPage(DB::queryWalk($selectSql, $params),
                    $terms, ['title'], ($page - 1) * SEARCH_FOLDER_OPTIONS_PAGE_SIZE, SEARCH_FOLDER_OPTIONS_PAGE_SIZE,
                    null, ['title' => static fn (string $title, array $row): string => searchFolderDisplayTitle($title, (int) $row['nlevel'], $userId, $userLogin)]);
            }
            $folderOptionRows = $folderPage['rows'];
            $output['pagination']['more'] = $folderPage['more'];
        }

        foreach (searchHydrateFolderRows($folderOptionRows, $folderScope, $userId, $userLogin) as $folder) {
            $output['results'][] = [
                'id' => $folder['id'],
                'text' => $folder['path'] === ''
                    ? $folder['title']
                    : $folder['path'] . ' / ' . $folder['title'],
            ];
        }
    }

    echo json_encode($output);
    exit;
}

// Remaining filter options. Folder choices are deliberately absent here:
// returning the complete tree made every page load unbounded.
if ($request->request->get('type') === 'filter_options') {
    /**
     * @var array{
     *     folder: array{id: int, text: string}|null,
     *     tags: array<int, string>,
     *     custom_fields: array<int, array{id: int, title: string}>
     * } $options
     */
    $options = [
        'folder' => null,
        'tags' => [],
        'custom_fields' => [],
    ];

    if (count($folderScope) > 0) {
        $selectedFolderId = (int) $request->request->filter(
            'selected_folder',
            0,
            FILTER_SANITIZE_NUMBER_INT
        );
        if ($selectedFolderId > 0) {
            $selectedFolderRows = DB::query(
                'SELECT folder.id, folder.title, folder.nlevel
                FROM ' . prefixTable('nested_tree') . ' AS folder
                WHERE folder.id = %i_selected_folder_id AND folder.id IN %li_folder_scope
                LIMIT 1',
                [
                    'selected_folder_id' => $selectedFolderId,
                    'folder_scope' => $folderScope,
                ]
            );
            $selectedFolders = searchHydrateFolderRows(
                $selectedFolderRows,
                $folderScope,
                $userId,
                $userLogin
            );
            if (count($selectedFolders) === 1) {
                $selectedFolder = $selectedFolders[0];
                $options['folder'] = [
                    'id' => $selectedFolder['id'],
                    'text' => $selectedFolder['path'] === ''
                        ? $selectedFolder['title']
                        : $selectedFolder['path'] . ' / ' . $selectedFolder['title'],
                ];
            }
        }

        $tagRows = DB::query(
            'SELECT DISTINCT t.tag
            FROM ' . prefixTable('tags') . ' AS t
            INNER JOIN ' . prefixTable('cache') . ' AS c ON (c.id = t.item_id)
            WHERE c.id_tree IN %li AND t.tag != %s
            ORDER BY t.tag ASC
            LIMIT 300',
            $folderScope,
            ''
        );
        foreach ($tagRows as $tagRow) {
            $options['tags'][] = (string) $tagRow['tag'];
        }
    }

    if ($featureCustomFields === true) {
        $options['custom_fields'] = searchVisibleCustomFields((string) $session->get('user-roles'));
    }

    echo json_encode($options);
    exit;
}

// --------------------------------- //
// Search.

// Nothing visible at all, or a term too short with no facet to bound the scan.
if (count($folderScope) === 0
    || (count($filters['terms']) === 0 && searchHasActiveFacet($filters) === false)
) {
    echo json_encode($emptyOutput);
    exit;
}

// Folder matches are a separate result type. Item-only facets do not apply
// to them; the requested subtree and personal/shared scope do. The query is
// matched before the display limit, so encoded false candidates cannot hide a
// later valid result. Only the best bounded set is retained for hydration.
$folderResults = [];
$folderResultsTruncated = false;
if (count($filters['terms']) > 0 && in_array('folder', (array) $filters['fields'], true)) {
    $folderResultScope = $folderScope;
    if ($filters['scope_perso'] !== '') {
        $folderResultScope = searchApplyPersonalFolderScope(
            $folderScope,
            $ownPersonalFolderIds,
            (string) $filters['scope_perso']
        );
    }

    $folderBuilt = searchBuildFolderWhere((array) $filters['terms'], $folderResultScope, $userId);
    if (count($folderBuilt['params']) > 0) {
        $folderTitle = static fn (string $title, array $row): string => searchFolderDisplayTitle($title, (int) $row['nlevel'], $userId, $userLogin);
        $folderPage = storedTextSearchPage(DB::queryWalk(
            'SELECT folder.id, folder.title, folder.nlevel
            FROM ' . prefixTable('nested_tree') . ' AS folder
            WHERE ' . $folderBuilt['sql'] . '
            ORDER BY folder.id ASC',
            $folderBuilt['params']
        ), (array) $filters['terms'], ['title'], 0, SEARCH_FOLDER_RESULTS_LIMIT,
            'storedTextSearchCompareRows',
            ['title' => $folderTitle],
            static fn (array $row): array => storedTextSearchSortRow($row, 'title', $folderTitle)
        );
        $folderResultsTruncated = $folderPage['more'];
        $folderResults = searchHydrateFolderRows(
            $folderPage['rows'],
            $folderResultScope,
            $userId,
            $userLogin
        );
    }
}

$visibleFieldIds = [];
if ($featureCustomFields === true && $filters['custom_field_value'] !== '') {
    foreach (searchVisibleCustomFields((string) $session->get('user-roles')) as $field) {
        $visibleFieldIds[] = $field['id'];
    }
}

$healthSql = securityPasswordHealthSql('i');
$effectivePeriodSql = renewalApplicablePeriodSql($SETTINGS);
$built = searchBuildWhere(
    $filters,
    [
        'user_id' => $userId,
        'role_ids' => $userRoleIds,
        'folder_scope' => $folderScope,
        'now' => time(),
        'day_seconds' => TP_ONE_DAY_SECONDS,
        'overshared_threshold' => (int) ($SETTINGS['security_dashboard_overshared_threshold'] ?? 10),
        'visible_field_ids' => $visibleFieldIds,
        'weak_sql' => $healthSql['weak'],
        'renewal_period_sql' => $effectivePeriodSql,
        'renewal_eligible_sql' => renewalEligibleItemSql($SETTINGS),
        'tables' => [
            'restriction_to_roles' => prefixTable('restriction_to_roles'),
            'files' => prefixTable('files'),
            'tags' => prefixTable('tags'),
            'users_favorites' => prefixTable('users_favorites'),
            'users_latest_items' => prefixTable('users_latest_items'),
            'item_health' => prefixTable('item_health'),
            'rotation_flags' => prefixTable('rotation_flags'),
            'sharekeys_items' => prefixTable('sharekeys_items'),
            'categories_items' => prefixTable('categories_items'),
        ],
    ]
);

// The classification join is needed both to filter and to render the badge.
$classificationJoin = '';
$classificationSelect = '';
if ($featureClassification === true) {
    $classificationJoin = ' LEFT JOIN ' . prefixTable('data_classification') . ' AS dc ON (dc.item_id = c.id)';
    $classificationSelect = ', COALESCE(dc.level, 0) AS classification_level';
}

$joins = ' FROM ' . prefixTable('cache') . ' AS c'
    . ' INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = c.id)'
    . ' INNER JOIN ' . prefixTable('nested_tree') . ' AS n ON (n.id = i.id_tree)'
    . $classificationJoin;
$whereClause = ' WHERE ' . $built['sql'];
$fromClause = $joins . $whereClause;

// cache.id and all joined object IDs are unique. Grouping their non-aggregated
// metadata is unnecessary and is rejected by MariaDB's ONLY_FULL_GROUP_BY mode.

$sortColumns = searchSortColumnMap();
$orderParam = $request->request->all()['order'] ?? null;
$sOrder = searchBuildOrderClause(
    $sortColumns,
    is_array($orderParam) ? ($orderParam[0]['column'] ?? null) : null,
    is_array($orderParam) ? ($orderParam[0]['dir'] ?? null) : null,
    'ORDER BY c.label ASC'
);

// Bound the page size: this endpoint has no rate limiter in front of it.
$start = max(0, (int) $request->request->filter('start', 0, FILTER_SANITIZE_NUMBER_INT));
$length = (int) $request->request->filter('length', 25, FILTER_SANITIZE_NUMBER_INT);
$length = ($length <= 0 || $length > 100) ? 100 : $length;

$selectSql = 'SELECT c.id, c.label, c.login, c.description, c.tags, c.url, c.folder, i.created_at, i.fa_icon,
        c.id_tree, c.perso, c.author, c.restricted_to, ' . $effectivePeriodSql . ' AS renewal_period,
        ' . renewalBaseDateSql('c.timestamp') . ' AS timestamp'
    . $classificationSelect;

$attachmentName = (string) $filters['attachment_name'];
if ($filters['terms'] === [] && $attachmentName === '') {
    // Facet-only searches retain their bounded SQL count and page query.
    $countRow = DB::queryFirstRow('SELECT COUNT(DISTINCT c.id) AS nb' . $fromClause, $built['params']);
    $iTotal = (int) ($countRow['nb'] ?? 0);
    $rows = DB::query($selectSql . $fromClause . ' ' . $sOrder . ' LIMIT ' . $start . ', ' . $length, $built['params']);
} else {
    preg_match('/^ORDER BY c\.(label|login|description|tags|url|folder) (ASC|DESC)$/', $sOrder, $sortMatch);
    $sortField = $sortMatch[1] ?? 'label';
    $sortDirection = ($sortMatch[2] ?? 'ASC') === 'DESC' ? -1 : 1;
    $textFields = $filters['terms'] === []
        ? []
        : array_values(array_intersect((array) $filters['fields'], array_keys(searchTextFieldMap())));
    $candidateColumns = array_unique(array_merge($textFields, [$sortField]));
    $candidateSelect = 'SELECT c.id, ' . implode(', ', array_map(static fn (string $field): string => 'c.' . $field, $candidateColumns));
    if ($attachmentName !== '') {
        // Join only confirmed attachments of candidate items, applying the extension
        // facet to the same file. Group by item in the stream before counting pages.
        $attachmentJoin = ' INNER JOIN ' . prefixTable('files') . ' AS candidate_file'
            . ' ON candidate_file.id_item = c.id AND candidate_file.confirmed = 1'
            . ($filters['attachment_extensions'] === [] ? '' : ' AND LOWER(candidate_file.extension) IN %ls_attachmentext');
        $cursor = DB::queryWalk(
            $candidateSelect . ', candidate_file.name AS attachment_name, candidate_file.extension AS attachment_extension'
            . $joins . $attachmentJoin . $whereClause
            . ($filters['terms'] === [] ? ' ' . $sOrder . ', c.id ASC' : ' ORDER BY c.id'),
            $built['params']
        );
        $candidates = searchAttachmentNameRows(storedTextSearchRows($cursor), $attachmentName);
    } else {
        $candidates = DB::queryWalk($candidateSelect . $fromClause, $built['params']);
    }
    $page = storedTextSearchPage(
        $candidates,
        (array) $filters['terms'], $textFields, $start, $length,
        $filters['terms'] === [] ? null : static fn (array $left, array $right): int => $sortDirection * strcmp($left['sort_key'], $right['sort_key'])
            ?: $left['id'] <=> $right['id'],
        [],
        static fn (array $row): array => ['id' => (int) $row['id'], 'sort_key' => storedTextSearchFold($sortField === 'description'
            ? findBuildDescriptionPreview((string) ($row[$sortField] ?? ''), 200)
            : storedTextSearchDecode((string) ($row[$sortField] ?? '')))]
    );
    $iTotal = $page['total'];
    $rows = [];
    if ($page['rows'] !== []) {
        $ids = array_column($page['rows'], 'id');
        $pageRows = DB::query($selectSql . $fromClause . ' AND c.id IN %li_page_ids', $built['params'] + ['page_ids' => $ids]);
        $byId = array_column($pageRows, null, 'id');
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $rows[] = $byId[$id];
            }
        }
    }
}

// --------------------------------- //
// Mass-operation rights, resolved in ONE query for the whole page instead of
// one query per role per row.
$massOperationEnabled = (int) ($SETTINGS['enable_massive_move_delete'] ?? 0) === 1;
$folderAccessType = [];
if ($massOperationEnabled === true) {
    // Same multi-role rule as getRoleBasedAccess()
    $folderAccessType = resolveFolderAccessTypesByFolder(
        array_column($rows, 'id_tree'),
        $userRoleIds,
        (array) $session->get('user-allowed_folders_by_definition')
    );
}

$classificationLabels = [1 => 'public', 2 => 'internal', 3 => 'confidential', 4 => 'restricted'];
$classificationColours = [1 => 'success', 2 => 'info', 3 => 'warning', 4 => 'danger'];

$canManageFavourites = searchCanManageFavourites($featureFavourites, (int) $session->get('user-admin'));
// Read the current user's bookmarks once, independently of the session cache.
$favouriteIds = $canManageFavourites ? array_fill_keys(array_map('intval', getUserFavorites($userId)), true) : [];

$data = [];
// The new interface asks for data instead of the cells of the classic table
$wantsRows = $request->request->get('format') === 'rows';
$showNewBadge = (int) ($SETTINGS['show_new_badge'] ?? 0) === 1;
$now = time();
foreach ($rows as $record) {
    $itemId = (int) $record['id'];
    $folderId = (int) $record['id_tree'];

    $expired = 0;
    $renewalDue = renewalDueAt((int) $record['renewal_period'], (int) $record['timestamp']);
    if ($renewalDue !== null && $renewalDue <= time()) {
        $expired = 1;
    }

    $canMassOperate = ($folderAccessType[$folderId] ?? '') === 'W';

    if ($wantsRows === true) {
        $data[] = searchRowData(
            $record,
            $canMassOperate,
            $expired === 1,
            $canManageFavourites ? isset($favouriteIds[$itemId]) : null,
            $showNewBadge ? newBadgeExpiresAt($record['created_at'], $now) : null
        );
        continue;
    }

    // Column 0 — selection only. The row actions live in the last column, where
    // the eye ends its scan; the row itself opens the detail modal.
    $controls = $canMassOperate === true
        ? '<input type="checkbox" value="0" class="mass_op_cb" data-id="' . $itemId . '">'
        : '';

    // Last column — quick actions, revealed on hover/focus. Real buttons, so
    // they are reachable with the keyboard. Everything the detail modal needs
    // travels with them rather than being re-queried.
    $actions = '<div class="search-row-actions"'
        . ' data-id="' . $itemId . '"'
        . ' data-perso="' . (int) $record['perso'] . '"'
        . ' data-tree-id="' . $folderId . '"'
        . ' data-expired="' . $expired . '"'
        . ' data-restricted-to="' . htmlspecialchars((string) $record['restricted_to'], ENT_QUOTES, 'UTF-8') . '"'
        . ' data-rights="' . ($canMassOperate ? 0 : 10) . '">';
    if ((string) $record['login'] !== '') {
        $actions .= '<button type="button" class="search-row-action infotip" data-action="login" title="'
            . htmlspecialchars($lang->get('favorites_copy_login'), ENT_QUOTES, 'UTF-8')
            . '"><i class="fa-regular fa-clone" aria-hidden="true"></i></button>';
    }
    $actions .= '<button type="button" class="search-row-action infotip" data-action="password" title="'
        . htmlspecialchars($lang->get('favorites_copy_password'), ENT_QUOTES, 'UTF-8')
        . '"><i class="fa-solid fa-key" aria-hidden="true"></i></button>';
    if ($canManageFavourites) {
        $isFavourite = isset($favouriteIds[$itemId]);
        $actions .= searchFavouriteActionHtml($isFavourite, $lang->get($isFavourite ? 'unfavorite' : 'favorite'));
    }
    $actions .= '<button type="button" class="search-row-action infotip" data-action="open" title="'
        . htmlspecialchars($lang->get('favorites_open_item'), ENT_QUOTES, 'UTF-8')
        . '"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></button>'
        . '</div>';

    // Column 1 — label, with the classification badge when the feature is on.
    // The label is a real button: clicking anywhere on the row opens the detail
    // modal, and this is what makes the same thing reachable with the keyboard.
    $label = '<button type="button" class="search-label-btn" id="item_label-' . $itemId . '">'
        . searchEscapeStoredText((string) $record['label']) . '</button>';
    if ($showNewBadge) {
        $badgeExpiry = newBadgeExpiresAt($record['created_at'], $now);
        if ($badgeExpiry !== null) {
            $label .= '<span data-new-badge-expires-at="' . $badgeExpiry . '"></span>';
        }
    }
    if ($featureClassification === true && (int) ($record['classification_level'] ?? 0) > 0) {
        $level = (int) $record['classification_level'];
        $label .= ' <span class="badge badge-' . ($classificationColours[$level] ?? 'secondary') . ' ml-1">'
            . htmlspecialchars($lang->get('classification_level_' . ($classificationLabels[$level] ?? '')), ENT_QUOTES, 'UTF-8')
            . '</span>';
    }

    $url = '';
    if ((string) $record['url'] !== '0' && (string) $record['url'] !== '') {
        $url = htmlspecialchars((string) filter_var($record['url'], FILTER_SANITIZE_URL), ENT_QUOTES, 'UTF-8');
    }

    $data[] = [
        $controls,
        $label,
        searchEscapeStoredText((string) $record['login']),
        htmlspecialchars(
            findBuildDescriptionPreview((string) $record['description'], 50),
            ENT_QUOTES,
            'UTF-8'
        ),
        searchEscapeStoredText(stripslashes((string) $record['tags'])),
        $url,
        htmlspecialchars(searchDecodeFolderTitle((string) $record['folder']), ENT_QUOTES, 'UTF-8'),
        $actions,
    ];
}

echo json_encode([
    'draw' => $draw,
    'recordsTotal' => $iTotal,
    'recordsFiltered' => $iTotal,
    'data' => $data,
    'folders' => $folderResults,
    'folders_truncated' => $folderResultsTruncated,
]);
