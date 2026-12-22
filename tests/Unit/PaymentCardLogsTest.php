<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/../../app/vendor/sergeytsalkov/meekrodb/db.class.php';
require_once __DIR__ . '/../../app/sources/payment_card_logs.php';

final class PaymentCardLogsTest extends TestCase
{
    /** Each operation can be combined with either outcome, independently of other sources. */
    public function testCardFacetsSelectExactEvents(): void
    {
        self::assertContains('payment_cards', logsAllowedSources());
        self::assertNotContains('payment_cards', logsAllowedSystemTypes());
        self::assertSame([], logsSystemTypeDbValues(['payment_cards']));
        self::assertSame(['date', 'label', 'outcome', 'user', 'card_id'], logsVisibleColumns('payment_cards', []));
        self::assertCount(10, logsPaymentCardEvents());
        foreach (['english', 'french'] as $language) {
            $lang = new Language($language, __DIR__ . '/../../app/includes/language');
            foreach (logsPaymentCardEvents() as $key => $outcome) {
                self::assertNotSame($key, $lang->getShipped($key));
            }
            foreach (logsPaymentCardFacetLabels($lang) as $labels) {
                foreach ($labels as $value => $label) {
                    self::assertNotSame('logs_card_' . $value, $label);
                }
            }
        }
        $filters = logsNormalizeFilters(['source' => 'payment_cards', 'card_actions' => ['read', 'update']]);
        self::assertFalse($filters['invalid_card_filter']);
        self::assertSame(['payment_card_read_accepted', 'payment_card_read_refused',
            'payment_card_update_accepted', 'payment_card_update_refused'], array_keys(logsPaymentCardEvents($filters)));
        self::assertCount(5, logsPaymentCardEvents(['card_outcomes' => ['accepted']]));
    }

    /** A stale tab or invalid filter must never expand a deletion to all events in the period. */
    public function testPurgeRefusesStaleAndUnrepresentableSelections(): void
    {
        $dates = ['date_from' => '2026-12-01', 'date_to' => '2026-12-20'];
        $source = ['source' => 'payment_cards'];
        foreach ([
            ['source' => 'system', 'types' => ['payment_cards']],
            ['source' => 'system', 'types' => ['admin', 'payment_cards']],
            ['source' => 'system', 'card_actions' => ['unlock']],
            ['card_actions' => ['invalid']], ['card_outcomes' => ['accepted', 'invalid']],
            ['card_actions' => 'read'], ['types' => ['admin']], ['channel' => 'api'],
            ['card_actions' => null], ['term' => ['coffre']], ['user_id' => 0], ['future_filter' => ['value']],
            ['term' => 'coffre'], ['user_id' => 'invalid'], ['date_from' => ''], ['date_to' => ''],
        ] as $invalid) {
            self::assertNull(buildLogsPurgeFilter(logsNormalizeFilters($invalid + $source + $dates)));
        }
    }

    /** Search the displayed values before counting or slicing, including legacy encoded names. */
    public function testLocalizedSearchSortAndPagination(): void
    {
        $lang = new Language('french', __DIR__ . '/../../app/includes/language');
        $base = ['date' => 1700000000, 'qui' => '42', 'field_1' => '', 'login' => 'demo'];
        $rows = [
            ['id' => 1, 'label' => 'payment_card_unlock_accepted', 'name' => 'R&amp;D',
                'lastname' => 'O&#039;Brien &quot;&lt;team&gt;&quot;'] + $base,
            ['id' => 2, 'label' => 'payment_card_read_accepted', 'field_1' => 'abcdef', 'login' => null] + $base,
            ['id' => 3, 'label' => 'payment_card_delete_refused', 'name' => 'Alice'] + $base,
            ['id' => 4, 'label' => 'future <event>', 'name' => 'Zed'] + $base,
        ];
        $page = static fn (string $term, string $sort = '', int $offset = 0): array =>
            paymentCardLogPage($rows, $lang, 'd/m/Y H:i:s', $term, $sort, 'ASC', $offset, 1);
        foreach (['coffre', 'deverrouille', 'R&D', "O'Brien", '"<team>"'] as $term) {
            self::assertSame(1, $page($term)['rows'][0]['id'], $term);
        }
        foreach (['amp', 'quot', '039', 'no-match'] as $term) {
            self::assertSame(0, $page($term)['total'], $term);
        }
        self::assertSame('Removed user (42)', $page('titulaire')['rows'][0]['user']);
        self::assertSame(2, $page('removed user (42)')['rows'][0]['id']);
        self::assertSame(2, $page('abcdef')['rows'][0]['id']);
        self::assertSame(3, $page('refusée')['rows'][0]['id']);
        self::assertSame(2, $page('acceptée')['total']);
        self::assertSame(2, $page('acceptée', 'label', 1)['rows'][0]['id']);
        self::assertSame(3, $page('', 'user')['rows'][0]['id']);
        self::assertSame(2, $page('', 'user', 2)['rows'][0]['id']);
        self::assertSame('future &lt;event&gt;', $page('future')['rows'][0]['label']);
        self::assertSame('', $page('future')['rows'][0]['outcome']);
    }
}
