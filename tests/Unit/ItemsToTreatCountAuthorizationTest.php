<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace ItemsToTreatCountRuntime;

use PHPUnit\Framework\TestCase;

/** Record the user the handler counts the sharekeys of. */
final class Counter
{
    /** @var list<int> */
    public static array $countedUserIds = [];
}

/** Stand in for the counting function: record its target instead of querying. */
function getNumberOfItemsToTreat(int $userId, array $SETTINGS): string
{
    Counter::$countedUserIds[] = $userId;

    return 'counted';
}

/**
 * GHSA-g5pv-mpf4-9855: get_number_of_items_to_treat counted the sharekeys of the user
 * posted as "user_id", so any signed-in user could read that count for every account.
 * The count is now always the caller's.
 */
final class ItemsToTreatCountAuthorizationTest extends TestCase
{
    private const CALLER_ID = 7;
    private const OTHER_USER_ID = 9;

    protected function setUp(): void
    {
        Counter::$countedUserIds = [];
    }

    /**
     * Run the get_number_of_items_to_treat case of the shipped systemHandler() as the caller.
     * Like the other authorization sentinels, it evaluates the shipped source, never external input.
     *
     * @param array<string, mixed> $dataReceived
     */
    private function runCase(array $dataReceived): mixed
    {
        $source = str_replace(
            "\r\n",
            "\n",
            (string) file_get_contents(__DIR__ . '/../../app/sources/main.queries.php')
        );
        $start = strpos($source, "case 'get_number_of_items_to_treat':");
        self::assertNotFalse($start, 'The get_number_of_items_to_treat case must exist.');
        $end = strpos($source, "case 'sending_statistics':", $start);
        self::assertNotFalse($end, 'The case must precede sending_statistics.');

        $session = new class {
            /** Read a simulated session value. */
            public function get(string $key): mixed
            {
                return ['user-id' => 7, 'key' => 'fixture-key'][$key] ?? null;
            }
        };
        $post_type = 'get_number_of_items_to_treat';
        $SETTINGS = [];

        return eval('namespace ItemsToTreatCountRuntime; switch ($post_type) {' . substr($source, $start, $end - $start) . '}');
    }

    /** Another user's id in the payload is ignored: the caller's sharekeys are counted. */
    public function testPostedUserIdIsIgnored(): void
    {
        self::assertSame('counted', $this->runCase(['user_id' => self::OTHER_USER_ID]));
        self::assertSame([self::CALLER_ID], Counter::$countedUserIds);
    }

    /** The user management form, which posts the caller's own id, keeps its count. */
    public function testCallerStillGetsOwnCount(): void
    {
        self::assertSame('counted', $this->runCase(['user_id' => self::CALLER_ID]));
        self::assertSame([self::CALLER_ID], Counter::$countedUserIds);
    }

    /** A payload without any id still counts the caller. */
    public function testMissingUserIdCountsTheCaller(): void
    {
        self::assertSame('counted', $this->runCase([]));
        self::assertSame([self::CALLER_ID], Counter::$countedUserIds);
    }
}
