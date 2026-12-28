<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_people_logic.php';

/**
 * Page of the accounts: what may be written on somebody, and by whom.
 */
final class PilotPeopleLogicTest extends TestCase
{
    public function testEveryKindIsReadBackAsItIsWritten(): void
    {
        foreach (PILOT_KINDS as $kind => $columns) {
            self::assertSame($kind, pilotKindOf($columns));
            self::assertSame([], array_diff(array_keys($columns), PILOT_CARD_COLUMNS));
        }
        self::assertSame('admin', pilotKindOf(['admin' => '1', 'gestionnaire' => '1']));
        self::assertSame('manager', pilotKindOf(['gestionnaire' => '1', 'read_only' => '1']));
    }

    public function testOnlyWhatIsAskedIsWritten(): void
    {
        self::assertSame(['columns' => [], 'refusal' => ''], pilotCardAsked(null, true));
        self::assertSame(
            ['name' => '&lt;b&gt;Zoé', 'login' => 'zoe', 'email' => 'zoe@example.org', 'can_create_root_folder' => 1, 'personal_folder' => 0],
            pilotCardAsked(['first' => ' <b>Zoé', 'login' => 'zoe ', 'mail' => 'zoe@example.org', 'root' => true, 'own' => 'yes', 'pw' => 'x', 'admin' => 1], true)['columns']
        );
        self::assertSame(PILOT_KINDS['hr'], pilotCardAsked(['kind' => 'hr'], true)['columns']);
        self::assertSame(['isAdministratedByRole' => 0], pilotCardAsked(['by' => -4], true)['columns']);
        foreach ([['login' => ' '], ['mail' => ''], ['kind' => 'root'], ['kind' => ['admin']], ['first' => ['x']], ['last' => str_repeat('a', 201)]] as $wrong) {
            self::assertNotSame('', pilotCardAsked($wrong, true)['refusal'], (string) json_encode($wrong));
        }
    }

    public function testNobodyElseGivesAWiderKindNorTheRoot(): void
    {
        foreach (['admin', 'hr', 'manager'] as $kind) {
            self::assertSame('error_not_allowed_to', pilotCardAsked(['kind' => $kind], false)['refusal']);
        }
        self::assertSame('', pilotCardAsked(['kind' => 'reader'], false)['refusal']);
        foreach ([true, false] as $root) {
            self::assertSame('error_not_allowed_to', pilotCardAsked(['root' => $root], false)['refusal']);
        }
    }

    public function testTheJournalKeepsOnlyWhatDiffers(): void
    {
        $before = [4 => ['login' => 'a', 'personal_folder' => 1], 5 => ['login' => 'b', 'personal_folder' => 0]];
        $changed = pilotCardsChanged($before, [4 => ['personal_folder' => 0], 5 => ['personal_folder' => 0]]);
        self::assertSame(['before' => [4 => ['personal_folder' => 1]], 'after' => [4 => ['personal_folder' => 0]]], $changed);
        // An account deleted since is missing, and the comparison fails
        self::assertSame([4 => ['personal_folder' => 1]], pilotCardsLike($before, [4 => ['personal_folder' => 0], 9 => ['login' => 'c']]));
    }

    public function testAManagerSeesOnlyTheirPeople(): void
    {
        $person = static fn (int $id, string $kind, int $by, string $state = 'open'): array => ['id' => $id, 'kind' => $kind, 'by' => $by, 'state' => $state];
        $people = [$person(1, 'admin', 3), $person(2, 'user', 3), $person(3, 'reader', 4), $person(4, 'user', 0), $person(5, 'manager', 3), $person(6, 'user', 3, 'trash'), $person(7, 'user', 3, 'off')];
        self::assertSame([2, 7], array_column(pilotCrewOf($people, true, [3]), 'id'));
        self::assertSame([], pilotCrewOf($people, true, [0]));
        self::assertSame([2, 3, 4, 7], array_column(pilotCrewOf($people, false, []), 'id'));
    }

    public function testClosingAnAccountIsKeptToThoseWhoManageEverybody(): void
    {
        self::assertTrue(pilotCrewMay('unlock', false));
        self::assertFalse(pilotCrewMay('off', false));
        self::assertTrue(pilotCrewMay('off', true));
        foreach (['api', 'roles', 'lapr', ''] as $act) {
            self::assertFalse(pilotCrewMay($act, true), $act);
        }
    }

    public function testAFolderNobodyShowsLeavesNoHoleInTheTree(): void
    {
        $folder = static fn (int $id, int $parent, int $depth): array => ['id' => $id, 'parent' => $parent, 'depth' => $depth, 'place' => $parent];
        // 1 > 2 > 3, then 4 > 5
        $all = [$folder(1, 0, 0), $folder(2, 1, 1), $folder(3, 2, 2), $folder(4, 0, 0), $folder(5, 4, 1)];
        $seen = static fn (array $ids): array => array_map(static fn (array $one): array => [$one['id'], $one['parent'], $one['depth'], $one['place']], pilotFoldersSeen($all, $ids));
        self::assertSame([[1, 0, 0, 0], [3, 1, 1, 2]], $seen([1, 3]));
        // Without it, 5 would look like a subfolder of 1, and be painted with it
        self::assertSame([[1, 0, 0, 0], [5, 0, 0, 4]], $seen([1, 5]));
        self::assertSame([], $seen([]));
        self::assertCount(5, $seen([1, 2, 3, 4, 5]));
    }
}
