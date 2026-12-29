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
 * People of the page of the accounts, without the database: what an account is, what may be written on it,
 * and what somebody who is not an administrator may do (pilot_people.functions.php).
 *
 * @file      pilot_people_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/pilot_pages_logic.php';

/** Kinds of account, with the columns of `users` that make each one. */
const PILOT_KINDS = [
    'admin' => ['admin' => 1, 'can_manage_all_users' => 0, 'gestionnaire' => 0, 'read_only' => 0],
    'hr' => ['admin' => 0, 'can_manage_all_users' => 1, 'gestionnaire' => 0, 'read_only' => 0],
    'manager' => ['admin' => 0, 'can_manage_all_users' => 0, 'gestionnaire' => 1, 'read_only' => 0],
    'user' => ['admin' => 0, 'can_manage_all_users' => 0, 'gestionnaire' => 0, 'read_only' => 0],
    'reader' => ['admin' => 0, 'can_manage_all_users' => 0, 'gestionnaire' => 0, 'read_only' => 1],
];
/** Columns of `users` a card holds. The folders opened or closed to one person are kept beside them. */
const PILOT_CARD_COLUMNS = [
    'login', 'name', 'lastname', 'email', 'admin', 'can_manage_all_users', 'gestionnaire', 'read_only',
    'isAdministratedByRole', 'can_create_root_folder', 'personal_folder',
];
/** Who somebody is: written for one account at a time. */
const PILOT_IDENTITY = ['login', 'name', 'lastname', 'email'];
/** Accounts whose card is written together, at most: they fit in one line of the journal. */
const PILOT_CARDS_AT_ONCE = 200;
/** What somebody who manages people without being an administrator may do with the accounts. */
const PILOT_CREW_ACTS = ['factor', 'unlock', 'trash'];

/**
 * Kind of an account.
 *
 * @param array<string, mixed> $row Line of `users`
 *
 * @return string Key of PILOT_KINDS. An account that is several of them is the widest one
 */
function pilotKindOf(array $row): string
{
    return match (true) {
        (int) ($row['admin'] ?? 0) === 1 => 'admin',
        (int) ($row['can_manage_all_users'] ?? 0) === 1 => 'hr',
        (int) ($row['gestionnaire'] ?? 0) === 1 => 'manager',
        (int) ($row['read_only'] ?? 0) === 1 => 'reader',
        default => 'user',
    };
}

/**
 * Columns to write from what the page asks.
 *
 * @param mixed $asked   Card from the browser: first, last, login, mail, kind, by, root, own
 * @param bool  $isAdmin The caller is an administrator: nobody else gives a wider kind, nor the right on the root
 *
 * @return array{columns: array<string, string|int>, refusal: string} `refusal`: language key, '' when it can be written
 */
function pilotCardAsked(mixed $asked, bool $isAdmin): array
{
    $refuse = static fn (string $key): array => ['columns' => [], 'refusal' => $key];
    $asked = is_array($asked) ? $asked : [];
    $columns = [];
    foreach (['first' => 'name', 'last' => 'lastname', 'login' => 'login', 'mail' => 'email'] as $name => $column) {
        if (isset($asked[$name]) === false) {
            continue;
        }
        if (is_string($asked[$name]) === false || mb_strlen($asked[$name]) > 200) {
            return $refuse('error_not_allowed_to');
        }
        $text = trim($asked[$name]);
        // Stored as users.queries.php does: the login is compared with the same filter at each sign-in
        $columns[$column] = match ($name) {
            'login' => (string) filter_var($text, FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'mail' => (string) filter_var($text, FILTER_SANITIZE_EMAIL),
            default => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
        };
    }
    if (($columns['login'] ?? 'x') === '') {
        return $refuse('error_empty_data');
    }
    if (($columns['email'] ?? 'x') === '') {
        return $refuse('error_no_email');
    }
    if (isset($asked['kind'])) {
        $kind = is_string($asked['kind']) ? $asked['kind'] : '';
        if (isset(PILOT_KINDS[$kind]) === false || ($isAdmin === false && in_array($kind, ['user', 'reader'], true) === false)) {
            return $refuse('error_not_allowed_to');
        }
        $columns += PILOT_KINDS[$kind];
    }
    if (isset($asked['by'])) {
        $columns['isAdministratedByRole'] = max(0, (int) $asked['by']);
    }
    if (isset($asked['root'])) {
        if ($isAdmin === false) {
            return $refuse('error_not_allowed_to');
        }
        $columns['can_create_root_folder'] = (int) ($asked['root'] === true);
    }
    if (isset($asked['own'])) {
        $columns['personal_folder'] = (int) ($asked['own'] === true);
    }

    return ['columns' => $columns, 'refusal' => ''];
}

/**
 * Only what differs between two states of the same accounts.
 *
 * @param array<int|string, array<string, mixed>> $before Cards as they are
 * @param array<int|string, array<string, mixed>> $after  Cards asked, or a part of each
 *
 * @return array{before: array<int|string, array<string, mixed>>, after: array<int|string, array<string, mixed>>}
 */
function pilotCardsChanged(array $before, array $after): array
{
    $changed = ['before' => [], 'after' => []];
    foreach ($after as $id => $card) {
        foreach ($card as $name => $value) {
            if (($before[$id][$name] ?? null) !== $value) {
                $changed['before'][$id][$name] = $before[$id][$name] ?? null;
                $changed['after'][$id][$name] = $value;
            }
        }
    }

    return $changed;
}

/**
 * Cards reduced to the values of others: what a change wrote is compared with what is there now.
 *
 * @param array<int|string, array<string, mixed>> $cards Whole cards
 * @param array<int|string, array<string, mixed>> $like  Accounts and values to keep
 *
 * @return array<int|string, array<string, mixed>>
 */
function pilotCardsLike(array $cards, array $like): array
{
    $kept = [];
    foreach ($like as $id => $card) {
        if (isset($cards[$id])) {
            $kept[$id] = array_intersect_key($cards[$id], $card);
        }
    }

    return $kept;
}

/**
 * People somebody who is not an administrator manages. Same rule as callerMayManageUser().
 *
 * @param array<int, array<string, mixed>> $people    With `kind`, `by` and `state`
 * @param bool                             $isManager The caller only manages the people of its own roles
 * @param array<int, int>                  $roles     Roles of the caller
 *
 * @return array<int, array<string, mixed>>
 */
function pilotCrewOf(array $people, bool $isManager, array $roles): array
{
    return array_values(array_filter($people, static fn (array $person): bool => $person['state'] !== 'trash'
        && in_array($person['kind'], ['user', 'reader'], true)
        && ($isManager === false || ($person['by'] > 0 && in_array($person['by'], $roles, true)))));
}

/**
 * Folders somebody sees, hung on the nearest one they see: a folder they cannot open leaves no hole in the tree.
 *
 * @param array<int, array<string, mixed>> $folders All the shared folders, in the order of the tree
 * @param array<int, int>                  $seen    The ones they see
 *
 * @return array<int, array<string, mixed>>
 */
function pilotFoldersSeen(array $folders, array $seen): array
{
    $seen = array_flip($seen);
    // Folder => the nearest one seen: itself, or one that holds it
    $nearest = $depth = $kept = [];
    foreach ($folders as $folder) {
        $above = $nearest[$folder['parent']] ?? 0;
        $nearest[$folder['id']] = $above;
        if (isset($seen[$folder['id']])) {
            $nearest[$folder['id']] = $folder['id'];
            $depth[$folder['id']] = $above === 0 ? 0 : $depth[$above] + 1;
            $kept[] = ['parent' => $above, 'depth' => $depth[$folder['id']]] + $folder;
        }
    }

    return $kept;
}

/**
 * @param string $do   What is asked to pilotChangeAccounts()
 * @param bool   $isHr The caller manages everybody: closing an account is kept to them, as on the former page
 *
 * @return bool
 */
function pilotCrewMay(string $do, bool $isHr): bool
{
    return in_array($do, PILOT_CREW_ACTS, true) || ($isHr && in_array($do, ['off', 'open'], true));
}
