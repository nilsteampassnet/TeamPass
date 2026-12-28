<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';

/**
 * Accounts for those who manage people without being administrators: when the page is served, what guards it, and
 * the texts it uses.
 */
final class NewPeoplePageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    /** Sources of the page and of what it takes from the control centre, without the set-up of the extension nor the reports. */
    private static function sources(): string
    {
        $files = [];
        $next = [(string) realpath(self::ROOT . '/frontend/src/people/main.js')];
        while (($file = array_pop($next)) !== null) {
            if (isset($files[$file]) || in_array(basename($file), ['extension.js', 'proof.js'], true)) {
                continue;
            }
            $files[$file] = (string) file_get_contents($file);
            preg_match_all("/(?:from|import) '(\.[^']+\.(?:vue|js))'/", $files[$file], $found);
            foreach ($found[1] as $path) {
                $next[] = (string) realpath(dirname($file) . '/' . $path);
            }
        }

        return implode("\n", $files);
    }

    public function testThePageIsServedToThoseWhoManagePeople(): void
    {
        self::assertTrue(uiV2PageIsEnabled('people', true, self::ROOT . '/public/dist'));
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "'/core/people_v2.php'");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);

        foreach (['app/core/people_v2.php', 'app/sources/crew.queries.php'] as $file) {
            $guard = self::source($file);
            foreach (["userAccessPage('users') === false", 'checkSession() === false', "(int) \$session->get('user-admin') === 1", "(int) \$session->get('user-manager') !== 1"] as $check) {
                self::assertStringContainsString($check, $guard, $file);
            }
        }
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, self::source('app/core/people_v2.php'));
        }
    }

    public function testTheHandlerChecksBeforeItActs(): void
    {
        $handler = self::source('app/sources/crew.queries.php');
        $switch = (int) strpos($handler, 'switch (');
        foreach (["hash_equals((string) \$session->get('key')", "get('user-read_only')", 'pilotIsInstalled()'] as $check) {
            self::assertLessThan($switch, (int) strpos($handler, $check), $check);
        }
        self::assertLessThan(strpos($handler, 'pilotChangeAccounts('), strpos($handler, 'callerMayManageUser($account) === false'));
        // Neither the settings nor what the journal undoes are within reach
        foreach (['pilotUndo', 'pilotApply', 'pilotPage('] as $kept) {
            self::assertStringNotContainsString($kept, $handler);
        }
        self::assertStringContainsString("require_once TEAMPASS_ROOT . '/app/sources/crew.queries.php'", str_replace('"', "'", self::source('public/sources/crew.queries.php')));
    }

    public function testEveryTextOfThePageIsPassedToIt(): void
    {
        preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', self::sources(), $used);
        self::assertGreaterThan(150, count(array_unique($used[1])));
        preg_match('/foreach \(\[(.+?)\] as \$peopleV2Key\)/s', self::source('app/core/people_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        // The keys the page completes with an id
        $stems = [
            'kind' => ['admin', 'hr', 'manager', 'user', 'reader'], 'tab' => ['access', 'signin', 'activity', 'leave'],
            'did' => ['roles', 'factor_on', 'factor_off', 'unlock', 'trash', 'off', 'open', 'api_on', 'api_off'],
            'list' => ['all', 'locked', 'asleep', 'factor', 'norole', 'working', 'off'], 'sign' => ['locked', 'working', 'norole', 'factor', 'off', 'trash'],
            'end' => ['off', 'trash', 'keep', 'off_help', 'trash_help', 'keep_help'], 'right' => ['none', 'r', 'ndne', 'ne', 'nd', 'w'],
            'origin' => ['local', 'ldap', 'oauth2', 'local_help', 'ldap_help', 'oauth2_help'], 'card' => ['root_yes', 'root_no', 'own_yes', 'own_no'],
            'there' => ['off', 'expired', 'gone'], 'logs' => ['seen', 'changed', 'entry', 'refused', 'admin', 'error', 'sent', 'card', 'article'], 'trash_sort' => ['recent', 'old', 'name'],
        ];
        $keys = $used[1];
        foreach ($stems as $stem => $ids) {
            array_push($keys, ...array_map(static fn (string $id): string => 'pilot_' . $stem . '_' . $id, $ids));
        }
        // And the ones completed by count()
        preg_match_all("/count\(t, '(pilot_[a-z_]+)'/", self::sources(), $counted);
        foreach ($counted[1] as $key) {
            array_push($keys, $key . '_one', $key . '_many');
        }
        self::assertSame([], array_values(array_diff(array_unique($keys), $passed[1])), 'used by the page but not passed to it');

        // The control centre shows the same components
        preg_match('/foreach \(\[(.+?)\] as \$adminV2Key\)/s', self::source('app/core/admin_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $admin);
        self::assertSame([], array_values(array_diff(array_unique($keys), $admin[1])), 'not passed to the control centre');

        foreach (['english', 'french'] as $language) {
            $texts = include self::ROOT . '/app/includes/language/' . $language . '.php';
            self::assertSame([], array_values(array_filter($passed[1], static fn (string $key): bool => trim((string) ($texts[$key] ?? '')) === '')), $language);
        }
    }

    public function testTheReviewsAreTheOnesOfTheirReader(): void
    {
        self::assertStringContainsString("in_array(\$get['page'], ['users', 'roles', 'folders', 'reviews', 'utilities.deletion', 'utilities.database', 'utilities.logs'], true)", self::source('public/index.php'));
        self::assertStringContainsString('pilotCrewReviews($SETTINGS, $lang)', self::source('app/sources/crew.queries.php'));
        $proof = self::source('app/sources/pilot_proof.functions.php');
        // The reviews and their figures are narrowed by the server, not by the page
        self::assertSame(2, substr_count($proof, 'started_by = %i'));
        foreach (['reviewsReviewerFolderScope(', 'reviewsReviewerWriteScope(', "get('user-read_only') === 1 ? [] : \$folders"] as $limit) {
            self::assertStringContainsString($limit, $proof);
        }
        // What a manager may answer is decided again when the answer comes
        self::assertStringContainsString('reviewsCanActOnFolder((int) $item[\'folder_id\'], $isAdminReviewer, $reviewerWriteScope)', self::source('app/sources/reviews.queries.php'));
    }

    /** The roles and the folders come from the server, as they are now, for what is read and for what is written. */
    public function testTheRightsAreTheOnesTheirReaderMayGive(): void
    {
        $handler = self::source('app/sources/crew.queries.php');
        self::assertStringContainsString("'rights' => pilotCrewRights(\$SETTINGS),", $handler);
        self::assertStringContainsString("pilotChangeRights(\$data['cells'] ?? null, \$userId, \$userLogin, \$SETTINGS, ['roles' => callerGrantableRoleIds(), 'folders' => \$writable])", $handler);
        self::assertStringContainsString("\$writable = array_diff(callerGrantableFolderIds(), rolesScopeNormalizeIds((array) \$session->get('user-read_only_folders')));", $handler);
        $refresh = (int) strpos($handler, 'refreshUserFolderPermissionScope($SETTINGS) === false');
        self::assertGreaterThan(0, $refresh);
        self::assertLessThan(strpos($handler, "(int) \$session->get('user-read_only') === 1 && in_array(\$type"), $refresh);
        self::assertStringNotContainsString("'pilot_rights'", (string) preg_replace('/^.*(refreshUser|\'pilot_free_item\', |case ).*$/m', '', $handler), 'a read-only account paints nothing');

        $people = self::source('app/sources/pilot_people.functions.php');
        $rights = substr($people, (int) strpos($people, 'function pilotCrewRights('), 2600);
        foreach (['callerGrantableFolderIds()', 'callerGrantableRoleIds()', 'pilotCrewIds()', "'rules' => [],", "'team' => true,"] as $limit) {
            self::assertStringContainsString($limit, $rights);
        }
        // Asked by a manager, these two make the whole request refused or mean nothing
        self::assertStringContainsString('...(team ? {} : { deletionProtection:', self::source('frontend/src/admin/FolderSheet.vue'));
        self::assertStringContainsString('...(team ? {} : { canCreateRootFolder:', self::source('frontend/src/admin/RoleSheet.vue'));
    }

    /** Through one of their roles, or an account they manage, somebody would give themselves more. */
    public function testNobodyGivesMoreThanTheirOwnRight(): void
    {
        $pages = self::source('app/sources/pilot_pages.functions.php');
        $change = substr($pages, (int) strpos($pages, 'function pilotChangeRights('), 1800);
        $check = (int) strpos($change, "\$own !== null && pilotRightsExceed(\$rights['after'], 'callerFolderIdsBelowRight')");
        self::assertGreaterThan(0, $check);
        self::assertLessThan(strpos($change, 'pilotWriteList('), $check);

        // Closing a folder to somebody gives nothing: it is not limited in the same way
        $people = self::source('app/sources/pilot_people.functions.php');
        self::assertStringContainsString("reconcileUserFolderSet(\$before['denied'], (array) \$card['denied'], true)", $people);
        self::assertStringContainsString("reconcileUserFolderSet(\$kept, \$folders, \$name === 'denied')", $people);
        self::assertSame(2, substr_count($people, 'pilotWithOwnRights(pilotFoldersSeen('), 'the page knows what its reader may give');
    }

    public function testTheTrashIsTheOneOfItsReader(): void
    {
        $page = self::source('app/core/people_v2.php');
        self::assertStringContainsString("'utilities.deletion' => 'trash'", $page);
        self::assertStringContainsString('userAccessPage($peopleV2Page) === false', $page);
        self::assertStringContainsString("'trash' => pilotCrewTrash(),", self::source('app/sources/crew.queries.php'));
        $proof = self::source('app/sources/pilot_proof.functions.php');
        $trash = substr($proof, (int) strpos($proof, 'function pilotCrewTrash()'), 500);
        foreach (["'rules' => [],", "'articles' => false,", "(int) SessionManager::getSession()->get('user-read_only') === 1"] as $limit) {
            self::assertStringContainsString($limit, $trash);
        }
    }

    public function testTheConnectionsAreTheOnesOfTheTeamAndOfTheFolders(): void
    {
        $handler = self::source('app/sources/crew.queries.php');
        self::assertStringContainsString("'now' => pilotCrewNow(\$SETTINGS, \$lang),", $handler);
        // The target is checked before anything is closed or freed
        self::assertMatchesRegularExpression('/callerMayManageUser\(\$id\) === false\) \{\s+\$refuse\([^)]+\);\s+\}\s+\$refusal = pilotDisconnect\(/', $handler);
        self::assertMatchesRegularExpression('/pilotCrewItems\(\[\$id\], \$SETTINGS\) === \[\]\) \{\s+\$refuse\([^)]+\);\s+\}\s+\$refusal = pilotFreeItem\(/', $handler);

        $people = self::source('app/sources/pilot_people.functions.php');
        $clause = substr($people, (int) strpos($people, 'function pilotCrewItemsClause('), 1200);
        foreach (['callerGrantableFolderIds()', "add('1 = 0')", 'itemRestrictionSqlPredicate('] as $limit) {
            self::assertStringContainsString($limit, $clause);
        }
    }

    /** What the new page does not show, the classic one does not give either. */
    public function testTheClassicConnectionsHaveTheSameLimits(): void
    {
        $logs = self::source('app/sources/logs.datatables.php');
        $items = (int) strpos($logs, "=== 'items_in_edition'");
        $people = (int) strpos($logs, "=== 'users_logged_in'");
        self::assertStringContainsString('$sWhere = pilotCrewItemsClause($SETTINGS);', substr($logs, $items, $people - $items));
        self::assertStringContainsString("add('u.id IN %li', array_merge(pilotCrewIds()", substr($logs, $people, 2600));
        $users = self::source('app/sources/users.queries.php');
        $case = (int) strpos($users, "case 'disconnect_user':");
        self::assertStringContainsString("(int) \$session->get('user-read_only') !== 1 && callerMayManageUser(\$post_user_id) === true", substr($users, $case, 900));
    }

    /** What somebody reads in the logs is decided by the server, and nothing is erased from their page. */
    public function testTheLogsAreTheOnesOfTheirReader(): void
    {
        $handler = self::source('app/sources/crew.queries.php');
        self::assertStringContainsString("['own' => pilotCrewLogScope(\$SETTINGS)] + pilotLogAsked(\$data, time())", $handler);
        self::assertStringNotContainsString('pilot_log_clean', $handler);
        self::assertStringNotContainsString('pilotLogClean', $handler);

        $proof = self::source('app/sources/pilot_proof.functions.php');
        $scope = substr($proof, (int) strpos($proof, 'function pilotCrewLogScope('), 2600);
        foreach (['pilotCrewIds()', 'pilotCrewItemsClause($SETTINGS)', 'callerGrantableRoleIds()', 'callerGrantableFolderIds()'] as $limit) {
            self::assertStringContainsString($limit, $scope);
        }
        $query = substr($proof, (int) strpos($proof, 'function pilotLogQuery('), 3000);
        self::assertStringContainsString("\$where->add(\$asked['own'][\$source]);", $query);

        $page = self::source('frontend/src/admin/Logs.vue');
        foreach (['<Rules v-if="isOwner"', '<Box v-if="isOwner"', 'v-if="isOwner && kind !== \'sent\'" id="clean-log"'] as $kept) {
            self::assertStringContainsString($kept, $page);
        }
    }

    /** As on the former page: where the item stands, and whether it came through the API. */
    public function testALineTellsTheFolderAndTheApi(): void
    {
        $proof = self::source('app/sources/pilot_proof.functions.php');
        $lines = substr($proof, (int) strpos($proof, 'function pilotLogLines('), 5500);
        foreach (['t.title AS folder', "'%tp_src=api%'", "(int) \$row['personal_folder'] === 1 ?", "logsSystemRowIsApi((string) \$row['type'], \$label, \$detail) ? 'API' : ''"] as $part) {
            self::assertStringContainsString($part, $lines);
        }
        // What was changed can be in the details: they stay out
        self::assertStringNotContainsString('l.raison,', $lines);
    }

    public function testTheClassicLogsHaveTheSameLimits(): void
    {
        $logs = self::source('app/sources/logs.datatables.php');
        $guard = (int) strpos($logs, "['logs', 'user_options', 'folder_options'], true) && (int) \$session->get('user-admin') !== 1");
        self::assertGreaterThan(0, $guard);
        self::assertLessThan(strpos($logs, "\$params['action'] === 'logs')"), $guard);
        foreach (['items' => 'buildItemLogFilter(', 'cards' => 'buildPaymentCardLogFilter(', 'system' => 'buildSystemLogFilter('] as $log => $filter) {
            self::assertStringContainsString("\$sWhere->add(\$logsOwn['" . $log . "']);", substr($logs, (int) strpos($logs, '$sWhere = ' . $filter), 200), $log);
        }
    }

    /** The session keeps the column as the database gives it, "1": compared to a number, it let the account through. */
    public function testAReadOnlyAccountNeitherRestoresNorErases(): void
    {
        $handler = self::source('app/sources/utilities.queries.php');
        self::assertDoesNotMatchRegularExpression("/(?<!\\(int\\) )\\\$session->get\\('user-read_only'\\)/", $handler);
        foreach (['restore_selected_objects', 'delete_selected_objects', 'purge_logs'] as $case) {
            $start = (int) strpos($handler, "case '" . $case . "':");
            self::assertGreaterThan(0, $start);
            self::assertStringContainsString("(int) \$session->get('user-read_only') === 1", substr($handler, $start, 900), $case);
        }
        self::assertStringContainsString('!isReader', self::source('frontend/src/admin/Trash.vue'));
    }

    public function testTheBuildIsSelfContained(): void
    {
        $script = self::source('public/dist/people.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', self::sources(), $icons);
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'people.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/people.css'));
    }
}
