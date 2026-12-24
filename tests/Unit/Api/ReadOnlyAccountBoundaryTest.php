<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The read-only flag of an account applies to every API write in a shared folder.
 *
 * getFolderAccessLevelForUser() is the single resolver behind the item, folder and passkey
 * writes. It used to look at direct grants and roles only, so an account flagged read-only
 * kept the write access of its roles through the API while the web refused it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReadOnlyAccountBoundaryTest extends TestCase
{
    private const SHARED = 10;
    private const OWN_PERSONAL = 30;
    private const FOREIGN_PERSONAL = 40;
    private const READ_ONLY_USER = 45;
    private const REGULAR_USER = 41;

    protected function setUp(): void
    {
        // Minimal stand-ins (fixed test code, no input) so the model loads without a database.
        eval(<<<'PHP'
            function prefixTable(string $name): string { return 'fixture_' . $name; }
            function getFolderIdentityWithPersonalFlag(int $id): ?array {
                return ['id' => $id, 'title' => '', 'personal_folder' => $id === 10 ? 0 : 1];
            }
            function resolveFolderAccessTypes(array $types): string { return $types[0]; }
            class DB {
                public static bool $directGrant = false;
                public static function queryFirstField(string $sql, ...$p) {
                    if (str_contains($sql, 'SELECT read_only')) { return $p[0] === 45 ? '1' : '0'; }
                    if (str_contains($sql, 'fixture_users_groups')) { return self::$directGrant ? 1 : 0; }
                    // Personal root check: folder 40 belongs to somebody else.
                    if (str_contains($sql, 'other_personal')) { return $p[0] === 40 ? 0 : 1; }
                    throw new LogicException('Unexpected query: ' . $sql);
                }
                public static function query(string $sql, ...$p): array {
                    return str_contains($sql, 'fixture_users_roles') ? [['role_id' => 1]] : [['type' => 'W']];
                }
            }
            PHP);
        require_once __DIR__ . '/../../../app/api/Model/FolderAccessModel.php';
    }

    /** @return array<string, array{int, int, bool, bool}> */
    public static function accounts(): array
    {
        return [
            'write role on a shared folder' => [self::READ_ONLY_USER, self::SHARED, false, false],
            'direct grant on a shared folder' => [self::READ_ONLY_USER, self::SHARED, true, false],
            'own personal folder' => [self::READ_ONLY_USER, self::OWN_PERSONAL, false, true],
            'personal folder of another user' => [self::READ_ONLY_USER, self::FOREIGN_PERSONAL, false, false],
            'regular account' => [self::REGULAR_USER, self::SHARED, false, true],
        ];
    }

    #[DataProvider('accounts')]
    public function testAccessLevel(int $userId, int $folderId, bool $directGrant, bool $writable): void
    {
        DB::$directGrant = $directGrant;
        $model = new FolderAccessModel();

        self::assertSame(
            ['type' => $writable ? 'W' : 'R', 'create' => $writable, 'edit' => $writable, 'delete' => $writable],
            $model->getFolderAccessLevelForUser($folderId, $userId)
        );
        self::assertSame(!$writable, $model->isFolderReadOnlyForUser($folderId, $userId));
        self::assertSame($writable, $model->canEditInFolder($folderId, $userId));
        self::assertSame($writable, $model->canDeleteInFolder($folderId, $userId));
    }
}
