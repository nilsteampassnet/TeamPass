<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The bulk actions on items must leave alone an item that someone else is modifying, as
 * delete_item and move_item do.
 */
final class BulkItemEditionLockTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function bulkActions(): array
    {
        return [
            'move' => ['mass_move_items', 'DB::update('],
            'delete' => ['mass_delete_items', 'DB::update('],
            'delete from the list' => ['items_delete', 'DB::update('],
        ];
    }

    /**
     * @dataProvider bulkActions
     */
    public function testTheLockIsCheckedForEachItemBeforeTheFirstWrite(string $action, string $write): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/items.queries.php');
        $start = (int) strpos($source, "case '" . $action . "':");
        self::assertGreaterThan(0, $start);
        $loop = (int) strpos($source, 'foreach', $start);
        $guard = (int) strpos($source, 'guardItemForBulkChange(', $start);
        self::assertGreaterThan($loop, $guard);
        self::assertLessThan((int) strpos($source, $write, $start), $guard);
        self::assertMatchesRegularExpression(
            '/^guardItemForBulkChange\(\(int\) \$\w+, \$session\);\s+if \(\$editionGuard === null\) \{[^}]+continue;/',
            substr($source, $guard, 400)
        );
    }

    /**
     * An item used by a server account cannot be deleted, whatever the way.
     */
    public function testEveryDeletionChecksTheServerAccounts(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/items.queries.php');
        foreach (['delete_item' => 'laprItemsDeletionBlocker(', 'items_delete' => 'laprItemsDeletionBlocker(', 'mass_delete_items' => 'laprGetItemRelations('] as $action => $check) {
            $start = (int) strpos($source, "case '" . $action . "':");
            $body = substr($source, $start, (int) strpos($source, "'at_delete'", $start) - $start);
            self::assertStringContainsString($check, $body, $action);
        }
    }
}
