<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/../../app/sources/role_access_logic.php';

use PHPUnit\Framework\TestCase;

/** Combination of the folder access types of a user holding several roles (discussion #5467). */
class RoleAccessLogicTest extends TestCase
{
    private const TYPES = ['W', 'ND', 'NE', 'NDNE', 'R'];

    /** Expected result of every pair, columns in the order of self::TYPES. */
    private const MATRIX = [
        'restrictive' => [
            'W'    => ['W', 'ND', 'NE', 'NDNE', 'R'],
            'ND'   => ['ND', 'ND', 'NDNE', 'NDNE', 'R'],
            'NE'   => ['NE', 'NDNE', 'NE', 'NDNE', 'R'],
            'NDNE' => ['NDNE', 'NDNE', 'NDNE', 'NDNE', 'R'],
            'R'    => ['R', 'R', 'R', 'R', 'R'],
        ],
        'permissive' => [
            'W'    => ['W', 'W', 'W', 'W', 'W'],
            'ND'   => ['W', 'ND', 'NDNE', 'ND', 'ND'],
            'NE'   => ['W', 'NDNE', 'NE', 'NE', 'NE'],
            'NDNE' => ['W', 'ND', 'NE', 'NDNE', 'NDNE'],
            'R'    => ['W', 'ND', 'NE', 'NDNE', 'R'],
        ],
    ];

    /** Every sequence of up to $length values, repetitions included. */
    private static function sequences(array $values, int $length): array
    {
        $all = $last = [[]];
        for ($size = 1; $size <= $length; ++$size) {
            $next = [];
            foreach ($last as $sequence) {
                foreach ($values as $value) {
                    $next[] = array_merge($sequence, [$value]);
                }
            }
            $all = array_merge($all, $next);
            $last = $next;
        }

        return $all;
    }

    /** The documented tables, for every pair of roles. */
    public function testPairMatrices(): void
    {
        foreach (self::MATRIX as $mode => $rows) {
            foreach ($rows as $first => $expected) {
                foreach (self::TYPES as $column => $second) {
                    self::assertSame(
                        $expected[$column],
                        roleAccessResolveTypes([$first, $second], $mode),
                        "$mode: $first + $second"
                    );
                }
            }
        }
    }

    /** The default mode must give what evaluateFolderAccesLevel() gave up to 3.2.4. */
    public function testRestrictiveModeMatchesTheFormerResolver(): void
    {
        $former = static function (string $new_val, string $existing_val): string {
            $levels = ['W' => 10, 'ND' => 20, 'NE' => 20, 'NDNE' => 30, 'R' => 40];
            if (($new_val === 'ND' && $existing_val === 'NE') || ($new_val === 'NE' && $existing_val === 'ND')) {
                return 'NDNE';
            }
            $current_points = empty($existing_val) ? 0 : ($levels[$existing_val] ?? 0);
            $new_points = empty($new_val) ? 0 : ($levels[$new_val] ?? 0);

            return $current_points >= $new_points ? $existing_val : $new_val;
        };
        foreach (self::sequences(array_merge(self::TYPES, ['', 'unknown']), 4) as $sequence) {
            $expected = '';
            foreach ($sequence as $type) {
                $expected = $former($type, $expected);
            }
            self::assertSame($expected, roleAccessResolveTypes($sequence, 'restrictive'), implode(',', $sequence));
        }
    }

    /** Neither the order of the roles nor two roles sharing a type may change the result. */
    public function testResultDependsOnTheSetOfTypesOnly(): void
    {
        foreach (['restrictive', 'permissive'] as $mode) {
            $bySet = [];
            foreach (self::sequences(self::TYPES, 4) as $sequence) {
                $set = array_unique($sequence);
                sort($set);
                $key = implode(',', $set);
                $result = roleAccessResolveTypes($sequence, $mode);
                self::assertSame($bySet[$key] ??= $result, $result, $mode . ': ' . implode(',', $sequence));
            }
        }
    }

    /** "No delete" and "No edit" restrict different rights: together they never add up to W. */
    public function testNoDeleteAndNoEditAlwaysAddUp(): void
    {
        foreach (['restrictive', 'permissive'] as $mode) {
            self::assertSame('NDNE', roleAccessResolveTypes(['ND', 'NE'], $mode));
            self::assertSame('NDNE', roleAccessResolveTypes(['NE', 'ND', 'ND'], $mode));
            self::assertSame('NDNE', roleAccessResolveTypes(['ND', 'NE', 'NDNE'], $mode));
        }
        self::assertSame('NDNE', roleAccessResolveTypes(['ND', 'NE', 'W'], 'restrictive'));
        self::assertSame('W', roleAccessResolveTypes(['ND', 'NE', 'W'], 'permissive'));
        self::assertSame('R', roleAccessResolveTypes(['ND', 'NE', 'R'], 'restrictive'));
        self::assertSame('NDNE', roleAccessResolveTypes(['ND', 'NE', 'R'], 'permissive'));
    }

    /** A type nobody knows neither grants nor restricts. */
    public function testUnknownTypesAreIgnored(): void
    {
        foreach (['restrictive', 'permissive'] as $mode) {
            self::assertSame('', roleAccessResolveTypes([], $mode));
            self::assertSame('', roleAccessResolveTypes(['', null, 'w', 'X'], $mode));
            self::assertSame('R', roleAccessResolveTypes(['X', 'R', ''], $mode));
        }
    }

    /** Only the exact value opts in: anything else keeps the restrictive rule. */
    public function testModeFailsClosed(): void
    {
        self::assertSame('permissive', roleAccessNormalizeMode('permissive'));
        foreach ([null, '', 'restrictive', 'Permissive', 'permissive ', 'foo', 1, true, ['permissive']] as $value) {
            self::assertSame('restrictive', roleAccessNormalizeMode($value));
        }
        self::assertSame('R', roleAccessResolveTypes(['W', 'R'], 'unexpected'));
    }

    /** Only R hides "New item": NE and NDNE forbid editing, not creating. */
    public function testListScores(): void
    {
        $scores = ['W' => 30, 'ND' => 20, 'NE' => 15, 'NDNE' => 15, 'R' => 10, '' => 0, 'X' => 0];
        foreach ($scores as $type => $score) {
            self::assertSame($score, roleAccessListScore((string) $type));
            self::assertSame($type === 'NDNE' ? 20 : $score, roleAccessListScore((string) $type, true));
        }
    }

    /** Same levels as do_items_list_in_folder; the usual one, 30, is left out. */
    public function testFolderLevelsLeaveOutTheUsualOne(): void
    {
        $types = [1 => 'W', 2 => 'ND', 3 => 'NDNE', 4 => 'R', 5 => ''];
        $folders = [1, 2, 3, 4, 5, 6];
        self::assertSame([2 => 20, 3 => 15, 4 => 10, 6 => 50], roleAccessFolderLevels($folders, $types, true, false));
        self::assertSame([2 => 20, 3 => 20, 4 => 10, 6 => 50], roleAccessFolderLevels($folders, $types, true, true));
        self::assertSame([6 => 20], roleAccessFolderLevels([6], [], false, false));
    }

    /** The levels follow the roles: they are never kept with the cached tree. */
    public function testTheTreeSendsTheLevelsOutOfItsCache(): void
    {
        $tree = (string) file_get_contents(__DIR__ . '/../../app/sources/tree.php');
        self::assertSame(2, substr_count($tree, "] + \$folderAccess);"));
        self::assertStringContainsString("query->get('with_access', 0) === 1", $tree);
    }
}
