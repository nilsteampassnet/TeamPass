<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

/**
 * Parse the raw query so duplicate options or array syntax cannot silently
 * change which projection the caller receives.
 *
 * @return array{folders: bool, previous: ?string}
 */
function accessScopeQuery(string $raw): array
{
    $options = [];
    foreach (explode('&', $raw) as $pair) {
        if ($pair === '') {
            continue;
        }
        $parts = explode('=', $pair, 2);
        $name = urldecode($parts[0]);
        $value = urldecode($parts[1] ?? '');
        if (isset($options[$name]) || !match ($name) {
            'include' => $value === 'folders',
            'previous' => preg_match('/\A[a-f0-9]{64}\z/', $value) === 1,
            default => false,
        }) {
            throw new InvalidArgumentException('Expected optional include=folders and previous state tag.');
        }
        $options[$name] = $value;
    }

    return ['folders' => isset($options['include']), 'previous' => $options['previous'] ?? null];
}

/** Separate domains and accounts. Only the server can generate a tag for a candidate set. */
function accessScopeTag(string $key, string $domain, array $values): string
{
    return hash_hmac('sha256', json_encode([$domain, $values], JSON_THROW_ON_ERROR), $key);
}

/** Resolve folder-level access only. Every operation still checks the account and object. */
function accessScopeFolders(array $rows, array $personal, array $levels, string $login): array
{
    $visible = array_fill_keys(array_column($rows, 'id'), true);
    $owned = array_fill_keys($personal, true);
    $folders = [];
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $parent = (int) $row['parent_id'];
        $isPersonal = isset($owned[$id]);
        // Never expose an inaccessible ancestor, an absolute depth or NestedTree bounds.
        $folders[] = [
            'id' => $id,
            'parent_id' => isset($visible[$parent]) ? $parent : null,
            'label' => $isPersonal && $parent === 0 ? $login : storedTextSearchDecode((string) $row['title']),
            'is_personal' => $isPersonal,
            'is_personal_root' => $isPersonal && $parent === 0,
            'access_type' => !empty($levels[$id]) ? $levels[$id] : ($isPersonal ? 'W' : 'R'),
            'deletion_protected' => (int) $row['deletion_protected'] === 1,
        ];
    }
    return $folders;
}

/**
 * Advance the proposed membership only on actual adds and removals. The
 * catalogue commits this position when the client acknowledges its successor.
 * The nonce keeps item references local to one catalogue, even on one account.
 *
 * @return array References to remove from the local catalogue.
 * @phpstan-return list<array{ref: string}>
 */
function accessScopeReferences(
    array &$next,
    array &$changed,
    array $rows,
    array $drops,
    string $key
): array {
    $nonce = $next['nonce'];
    $added = [];
    foreach ($rows as $offset => $row) {
        $id = (int) $row['id'];
        $changed[$offset]['ref'] = accessScopeTag($key, 'item', [$nonce, $id]);
        if (!isset($row['prior'])) {
            $added[] = $id;
        }
    }
    $removed = array_map(static fn (int $id): array => [
        'ref' => accessScopeTag($key, 'item', [$nonce, $id]),
    ], $drops);
    if ($added !== [] || $drops !== []) {
        $next['membership'] = accessScopeTag($key, 'membership', [$next['membership'], $added, $drops]);
    }
    return $removed;
}

/** Compare the fully reconciled membership and grants with the last acknowledged cycle. */
function accessScopeCompletion(array &$next, array $snapshot, string $key): array
{
    $tag = accessScopeTag($key, 'access', [$snapshot['state_tag'], $next['membership']]);
    $snapshot['access_scope'] = $tag;
    $snapshot['scope_changed'] = !isset($next['access_scope']) || !hash_equals($next['access_scope'], $tag);
    $next['access_scope'] = $tag;
    return $snapshot;
}
