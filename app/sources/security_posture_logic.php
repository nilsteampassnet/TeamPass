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
 * ---
 * Pure decision logic for the Security Posture authorization boundary and password health.
 *
 * These functions have NO DB / session / filesystem dependency, so the whole truth table can be
 * unit-tested in isolation. They are included by both:
 *   - app/sources/main.functions.php                  (production adapters, see below)
 *   - tests/Unit/SecurityPostureLogicTest.php         (unit tests)
 *
 * The adapters in main.functions.php only read the database and hand the resulting sets to these
 * functions; every access *decision* lives here.
 *
 * @file      security_posture_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

declare(strict_types=1);

require_once __DIR__ . '/item_restriction_logic.php';

if (function_exists('securityPostureResolveAuthorizedFolders') === false) {
    /**
     * Resolve the folders a user may read, from the raw grant/denial sets.
     *
     * Mirrors identUserGetPFList() so Security Posture never shows more (nor less) than the item
     * browser:
     *   - a shared folder is readable when granted directly (users_groups) or by a readable role;
     *   - an explicit denial (users_groups_forbidden) beats every shared grant;
     *   - no personal folder is ever reachable through a shared grant, whatever the grant says;
     *   - the user's own personal tree is always readable and is NOT subject to the denial list,
     *     exactly like identUserGetPFList() which only diffs the denials against $allowedFolders.
     *
     * Administrators are deliberately absent from this contract: identAdmin() grants them folder
     * *browsing*, but show_details_item returns show_details = 0 for any non-personal item
     * (items.queries.php), so an administrator never reads item content. Handing them the posture
     * list would disclose labels and folder paths they cannot open — the very leak this boundary
     * exists to close. An administrator therefore resolves to their own personal tree only, and
     * their organisation-wide view stays the admin-only compliance report, which is global by
     * design and not scoped per user.
     *
     * @param int[] $directGrantFolders Folder ids granted through users_groups.
     * @param int[] $roleGrantFolders   Folder ids granted by a readable role (W/ND/NE/NDNE/R).
     * @param int[] $deniedFolders      Folder ids explicitly denied through users_groups_forbidden.
     * @param int[] $ownPersonalFolders The user's own personal tree (root + descendants).
     * @param int[] $allPersonalFolders Every personal folder of the instance, all owners included.
     *
     * @return int[] Readable folder ids, unique and sorted ascending.
     */
    function securityPostureResolveAuthorizedFolders(
        array $directGrantFolders,
        array $roleGrantFolders,
        array $deniedFolders,
        array $ownPersonalFolders,
        array $allPersonalFolders
    ): array {
        $toIntSet = static function (array $values): array {
            return array_values(array_unique(array_map('intval', $values)));
        };

        $denied = $toIntSet($deniedFolders);
        $allPersonal = $toIntSet($allPersonalFolders);
        $ownPersonal = $toIntSet($ownPersonalFolders);

        // Shared grants: direct or role based, minus denials, minus every personal folder.
        $shared = array_merge($toIntSet($directGrantFolders), $toIntSet($roleGrantFolders));
        $shared = array_diff($shared, $denied, $allPersonal);

        $authorized = array_values(array_unique(array_merge($shared, $ownPersonal)));
        sort($authorized, SORT_NUMERIC);

        return $authorized;
    }

    /**
     * Resolve the folders in which a user may edit items, from the raw grant sets.
     *
     * Mirrors the edit decision of getCurrentAccessRights() (items.queries.php), which update_item
     * enforces on every save, so a "Fix" shortcut never points at an item whose editor would
     * refuse the change:
     *   - administrators and read-only accounts edit nothing (update_item rejects every save of a
     *     read-only account, personal folders included);
     *   - only a folder of the read scope counts (securityPostureResolveAuthorizedFolders());
     *   - the user's own personal tree is editable;
     *   - a direct grant (users_groups) is editable whatever the roles say, as in identUser();
     *   - otherwise the role access, resolved by the configured multi-role rule, must be W or ND. NE, NDNE and
     *     R forbid editing existing items (getRoleBasedAccess()).
     *
     * @param int[]              $authorizedFolders  Read scope from securityPostureResolveAuthorizedFolders().
     * @param int[]              $directGrantFolders Folder ids granted through users_groups.
     * @param array<int, string> $roleAccessByFolder Folder id => access type resolved across every role of the user.
     * @param int[]              $ownPersonalFolders The user's own personal tree (root + descendants).
     * @param bool               $isAdmin            Whether the user is an administrator.
     * @param bool               $isReadOnlyAccount  Whether the account is flagged read-only.
     *
     * @return int[] Editable folder ids, unique and sorted ascending.
     */
    function securityPostureResolveEditableFolders(
        array $authorizedFolders,
        array $directGrantFolders,
        array $roleAccessByFolder,
        array $ownPersonalFolders,
        bool $isAdmin,
        bool $isReadOnlyAccount
    ): array {
        if ($isAdmin === true || $isReadOnlyAccount === true) {
            return [];
        }

        $ownPersonal = array_map('intval', $ownPersonalFolders);
        $directGrants = array_map('intval', $directGrantFolders);

        $editable = [];
        foreach (array_unique(array_map('intval', $authorizedFolders)) as $folderId) {
            if (in_array($folderId, $ownPersonal, true) === true
                || in_array($folderId, $directGrants, true) === true
                || in_array((string) ($roleAccessByFolder[$folderId] ?? ''), ['W', 'ND'], true) === true
            ) {
                $editable[] = $folderId;
            }
        }
        sort($editable, SORT_NUMERIC);

        return $editable;
    }

    /**
     * Decide whether the roles of a user allow the Security Posture "Fix" shortcuts.
     *
     * The shortcuts are allowed as soon as one role allows them. A user without any role keeps the
     * default (allowed): there is no role to switch them off on.
     *
     * @param array $roleFlags roles_title.allow_security_posture_fix of every role the user holds.
     *
     * @return bool
     */
    function securityPostureFixAllowedByRoles(array $roleFlags): bool
    {
        if (count($roleFlags) === 0) {
            return true;
        }
        foreach ($roleFlags as $flag) {
            if ((int) $flag === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split a semicolon-separated id list into positive integers.
     *
     * Thin alias over itemRestrictionParseIdList() (item_restriction_logic.php), kept for the
     * existing Security Posture callers.
     *
     * @param string|null $list Raw column value (e.g. items.restricted_to).
     *
     * @return int[] Ids found in the list, empty when there is none.
     */
    function securityPostureParseIdList(?string $list): array
    {
        return itemRestrictionParseIdList($list);
    }

    /**
     * Decide whether a user satisfies an item's own restrictions.
     *
     * Thin alias over itemRestrictionAllows() (item_restriction_logic.php), which is the single
     * canonical implementation shared by the web, the API and Security Posture. Keeping one copy
     * is the point: the web and the API had drifted apart on exactly this rule
     * (GHSA-gxc6-rgv6-wx99).
     *
     * The manager_edit derogation (items.queries.php) is intentionally not reproduced there:
     * Security Posture reports the credentials a user holds in their own right, not the ones they
     * can reach through a management override.
     *
     * @param string|null $restrictedTo          Semicolon-separated user ids from items.restricted_to.
     * @param int[]       $itemRestrictedRoleIds Role ids from restriction_to_roles for this item.
     * @param int         $userId                User whose access is evaluated.
     * @param int[]       $userRoleIds           Role ids held by that user.
     *
     * @return bool True when the item's restrictions let this user through.
     */
    function securityPostureItemRestrictionAllows(
        ?string $restrictedTo,
        array $itemRestrictedRoleIds,
        int $userId,
        array $userRoleIds
    ): bool {
        return itemRestrictionAllows($restrictedTo, $itemRestrictedRoleIds, $userId, $userRoleIds);
    }

    /**
     * Classify password health from the metadata recorded with an item.
     *
     * Four mutually exclusive states:
     *   - empty      : the item carries no password at all (a known state, never a warning);
     *   - unassessed : metadata is missing, non numeric or legacy (complexity_level = -1, or a
     *                  ciphertext stored with pw_len = 0). Reported honestly instead of being
     *                  guessed as weak, and never counted against the security score;
     *   - weak       : assessed metadata below the complexity threshold or shorter than the
     *                  configured minimum length;
     *   - healthy    : assessed and above both thresholds.
     *
     * @param int|string|null $complexityLevel         Stored zxcvbn-derived complexity level.
     * @param int|null        $passwordLength          Stored (or live) password length.
     * @param bool            $hasStoredPassword       Whether the item holds password ciphertext. False for
     *                                                 a passkey item's encrypted empty password.
     * @param int             $weakComplexityThreshold Complexity below which a password is weak.
     * @param int             $minPasswordLength       Length below which a password is weak.
     *
     * @return string One of: empty, unassessed, weak, healthy.
     */
    function securityPasswordHealthClassify(
        int|string|null $complexityLevel,
        ?int $passwordLength,
        bool $hasStoredPassword,
        int $weakComplexityThreshold,
        int $minPasswordLength
    ): string {
        // A genuinely empty password is a known state: no metadata is required to tell that it is
        // neither weak nor unassessed. Checked first so missing metadata cannot mask it.
        if ($hasStoredPassword === false && ($passwordLength === null || $passwordLength === 0)) {
            return 'empty';
        }

        if (
            $complexityLevel === null
            || $complexityLevel === ''
            || is_numeric($complexityLevel) === false
            || (int) $complexityLevel < 0
            || $passwordLength === null
            || $passwordLength <= 0
        ) {
            return 'unassessed';
        }

        if (
            (int) $complexityLevel < $weakComplexityThreshold
            || $passwordLength < $minPasswordLength
        ) {
            return 'weak';
        }

        return 'healthy';
    }

    /**
     * What each kind of problem costs in a security score. A leaked password hurts most.
     *
     * @return array{breached: int, reused: int, weak: int, overdue: int}
     */
    function securityPostureScoreWeights(): array
    {
        return ['breached' => 10, 'reused' => 4, 'weak' => 3, 'overdue' => 2];
    }

    /**
     * Security score of a set of credentials: the personal score and the one of a folder.
     *
     * @param array<string, mixed> $counts Number of credentials for each key of securityPostureScoreWeights().
     * @param int                  $total  Number of credentials. Nothing is at risk without any.
     *
     * @return int From 0 to 100.
     */
    function securityPostureScore(array $counts, int $total): int
    {
        if ($total <= 0) {
            return 100;
        }
        $weights = securityPostureScoreWeights();
        $penalty = 0;
        foreach ($weights as $key => $weight) {
            $penalty += $weight * (int) ($counts[$key] ?? 0);
        }

        return max(0, 100 - (int) min(100, (int) round(100 * $penalty / ($total * max($weights)))));
    }
}
