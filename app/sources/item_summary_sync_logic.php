<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/item_revisions_logic.php';

/**
 * Route explicitly selected synchronization before legacy parsing can discard duplicate
 * parameters or let a JSON body replace the query. A legacy server requires "since".
 *
 * @return array{cursor: ?string, limit: int, scoped?: true}|null Null selects the historical feed.
 */
function itemSummarySyncQuery(string $raw): ?array
{
    $params = [];
    $invalid = false;
    $unknown = false;
    $cursors = [];
    foreach (explode('&', $raw) as $pair) {
        if ($pair === '') {
            continue;
        }
        $parts = explode('=', $pair, 2);
        $name = urldecode($parts[0]);
        $field = explode('[', $name, 2)[0];
        if (!in_array($field, ['mode', 'cursor', 'limit', 'since', 'generation', 'folders', 'label', 'offset'], true)) {
            $unknown = true;
            continue;
        }
        if ($field !== $name || !isset($parts[1]) || isset($params[$field])) {
            $invalid = true;
        }
        $params[$field] = urldecode($parts[1] ?? '');
        if ($field === 'cursor') {
            $cursors[] = $params[$field];
        }
    }
    if (!isset($params['mode'])) {
        // A duplicate must never hide a scope cursor from the legacy route.
        foreach ($cursors as $candidate) {
            if (str_starts_with($candidate, 'ac1_')) {
                throw new InvalidArgumentException('A scope cursor requires mode=scope.');
            }
        }
        return null;
    }
    $scoped = $params['mode'] === 'scope';
    if ($invalid || ($scoped ? $unknown : $params['mode'] !== 'summary')
        || array_diff(array_keys($params), ['mode', 'cursor', 'limit'])) {
        throw new InvalidArgumentException('Use mode=summary or mode=scope with optional cursor and limit only.');
    }
    $cursor = $params['cursor'] ?? null;
    $pattern = $scoped ? '/\Aac1_[a-f0-9]{64}\z/' : '/\Asc1_[a-f0-9]{64}\z/';
    if ($cursor !== null && preg_match($pattern, $cursor) !== 1) {
        throw new InvalidArgumentException('Invalid catalogue cursor.');
    }
    $limit = $params['limit'] ?? (string) ITEM_REVISION_DEFAULT_LIMIT;
    if ((string) (int) $limit !== $limit || (int) $limit < 1 || (int) $limit > ITEM_REVISION_MAX_LIMIT) {
        throw new InvalidArgumentException('Invalid catalogue page size.');
    }
    return ['cursor' => $cursor, 'limit' => (int) $limit] + ($scoped ? ['scoped' => true] : []);
}

/**
 * An established catalogue may have started on an empty journal. Its membership
 * comparison still covers an untracked change or a gap before the first retained row.
 */
function itemSummarySyncExpired(int $since, array $bounds, string $generation, array $catalogue, ?int $cutoff): bool
{
    return $catalogue['generation'] !== $generation
        || ($cutoff !== null && (int) $catalogue['touched_at'] < $cutoff)
        || ($since > 0 && itemRevisionNeedsFullSync($since, $bounds['min'], $bounds['max']));
}
