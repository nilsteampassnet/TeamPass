<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The right to create root folders opens no existing folder.
 *
 * canUseFolder() used to accept any shared folder for such an account when an item was created
 * or a folder moved through the API, while the web refused both.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RootFolderRightBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        // Minimal stand-ins (fixed test code, no input) so the model loads without a database.
        eval(<<<'PHP'
            function prefixTable(string $name): string { return 'fixture_' . $name; }
            class DB {
                public static function queryFirstField(string $sql, ...$p) {
                    // Personal root check: folder 40 belongs to somebody else.
                    if (str_contains($sql, 'other_personal')) { return $p[0] === 40 ? 0 : 1; }
                    throw new LogicException('Unexpected query: ' . $sql);
                }
            }
            PHP);
        require_once __DIR__ . '/../../../app/api/Model/FolderAccessModel.php';
    }

    /** @return array<string, array{int, bool}> */
    public static function folders(): array
    {
        return [
            'accessible folder' => [10, true],
            'shared folder without access' => [90, false],
            'personal folder of another user' => [40, false],
            'root' => [0, false],
        ];
    }

    #[DataProvider('folders')]
    public function testRootFolderRightDoesNotChangeTheAnswer(int $folderId, bool $allowed): void
    {
        foreach ([0, 1] as $right) {
            self::assertSame($allowed, (new FolderAccessModel())->canUseFolder(
                ['id' => 41, 'folders_list' => '10,40', 'user_can_create_root_folder' => $right],
                $folderId
            ), 'user_can_create_root_folder=' . $right);
        }
    }

    /** No caller may ask for an exemption again. */
    public function testNoCallerPassesAnExemption(): void
    {
        self::assertSame(2, (new ReflectionMethod(FolderAccessModel::class, 'canUseFolder'))->getNumberOfParameters());
        foreach (['Controller/Api/ItemController.php', 'Model/FolderModel.php', 'Model/ItemModel.php'] as $file) {
            $source = (string) file_get_contents(__DIR__ . '/../../../app/api/' . $file);
            self::assertGreaterThan(0, preg_match_all('/->canUseFolder\((.*)\) === false/', $source, $calls), $file);
            foreach ($calls[1] as $arguments) {
                self::assertStringNotContainsString('true', $arguments, $file);
            }
        }
    }
}
