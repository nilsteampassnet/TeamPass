<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use TeampassClasses\Language\Language;

require_once __DIR__ . '/logs_filter_logic.php';
require_once __DIR__ . '/log_display_logic.php';
require_once __DIR__ . '/stored_text_search.php';

/**
 * Format audit metadata without looking up the vault. The account and card may no longer exist.
 *
 * @return Generator<int, array<string, mixed>>
 */
function paymentCardLogRows(iterable $records, Language $lang, string $dateFormat): Generator
{
    $labels = [];
    $outcomes = logsPaymentCardFacetLabels($lang)['card_outcomes'];
    foreach (logsPaymentCardEvents() as $key => $outcome) {
        $labels[$key] = [
            'label' => normalizeLogDisplayValue($lang->getShipped($key)),
            'outcome' => normalizeLogDisplayValue($outcomes[$outcome]),
        ];
    }

    foreach ($records as $record) {
        $key = (string) $record['label'];
        $name = trim(($record['name'] ?? '') . ' ' . ($record['lastname'] ?? ''));
        $user = ($record['login'] ?? '') === ''
            ? 'Removed user (' . $record['qui'] . ')'
            : ($name === '' ? '' : $name . ' ') . '[' . $record['login'] . ']';
        yield [
            'id' => (int) $record['id'],
            'date' => date($dateFormat, (int) $record['date']),
            'label' => $labels[$key]['label'] ?? normalizeLogDisplayValue($key),
            'outcome' => $labels[$key]['outcome'] ?? '',
            'user' => normalizeLogDisplayValue($user),
            'card_id' => normalizeLogDisplayValue($record['field_1'] ?? ''),
        ];
    }
}

/**
 * Match displayed text and retain only the requested page. An empty sort key preserves SQL order.
 *
 * @return array{rows: array, total: int, more: bool}
 */
function paymentCardLogPage(
    iterable $records,
    Language $lang,
    string $dateFormat,
    string $term,
    string $sortKey,
    string $direction,
    int $offset,
    int $limit
): array {
    $sign = $direction === 'DESC' ? -1 : 1;
    return storedTextSearchPage(
        paymentCardLogRows($records, $lang, $dateFormat),
        $term === '' ? [] : [$term],
        logsVisibleColumns('payment_cards', []),
        $offset,
        $limit,
        $sortKey === '' ? null : static fn (array $a, array $b): int => $sign * storedTextSearchCompareRows($a, $b),
        [],
        $sortKey === '' ? null : static fn (array $row): array => storedTextSearchSortRow($row, $sortKey)
    );
}
