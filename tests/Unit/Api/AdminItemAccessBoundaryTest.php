<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Administrators never reach item content through the REST API.
 *
 * An administrator's API folder list holds every shared folder (identAdmin() parity), and the
 * sharekey fan-out gives them a key on every shared item. Neither is an authorization: the web
 * refuses administrators item content, and so must every API item path. Before the fix an
 * administrator with an enabled API row read passwords and TOTP secrets, and updated or deleted
 * shared items.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminItemAccessBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        // Minimal stand-ins (fixed test code, no input) so the model loads without a database.
        if (function_exists('prefixTable') === false) {
            eval('function prefixTable(string $name): string { return "fixture_" . $name; }');
        }
        if (class_exists('DB', false) === false) {
            // Folder 7 exists and lies in no foreign personal tree.
            eval('class DB { public static function queryFirstField(string $sql, ...$parameters) {'
                . ' return ((int) ($parameters[0] ?? 0) === 7) ? 1 : 0; } }');
        }
        require_once __DIR__ . '/../../../app/api/Model/FolderAccessModel.php';
    }

    /**
     * @return array{id:int,is_admin:int,folders_list:array<int>,restricted_items_list:array<int>}
     */
    private function userData(int $isAdmin): array
    {
        return ['id' => 10, 'is_admin' => $isAdmin, 'folders_list' => [7], 'restricted_items_list' => [55]];
    }

    private function source(string $relativePath): string
    {
        $source = file_get_contents(__DIR__ . '/../../../' . $relativePath);
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }

    private function functionBody(string $source, string $signature, string $end): string
    {
        $start = strpos($source, $signature);
        self::assertIsInt($start, 'Not found: ' . $signature);
        $body = substr($source, $start);
        $stop = strpos($body, $end);
        self::assertIsInt($stop, 'End not found: ' . $signature);

        return substr($body, 0, $stop);
    }

    public function testFolderVisibilityNeverAuthorizesAnAdministrator(): void
    {
        $model = new FolderAccessModel();

        // Neither the folder list nor the restricted-items fallback opens an item to them.
        self::assertFalse($model->canAccessItemInFolder($this->userData(1), 7, 55));
        self::assertFalse($model->canAccessItemInFolder($this->userData(1), 8, 55));
    }

    public function testAUserWithTheFolderKeepsAccess(): void
    {
        self::assertTrue((new FolderAccessModel())->canAccessItemInFolder($this->userData(0), 7, 55));
    }

    public function testEveryItemRouteRefusesAdministrators(): void
    {
        $body = $this->functionBody(
            $this->source('app/api/inc/bootstrap.php'),
            'function itemAction(',
            "\n}\n"
        );

        $refusal = strpos($body, "\$userData['is_admin']");
        self::assertIsInt($refusal, 'itemAction() must refuse administrators');
        // Before the controller is even loaded, attachments and every other action alike.
        self::assertLessThan(strpos($body, 'new ItemController()'), $refusal);
        self::assertLessThan(strpos($body, 'checkUSerCRUDRights('), $refusal);
    }

    public function testTheReadChokePointStopsBeforeAnySharekey(): void
    {
        $body = $this->functionBody(
            $this->source('app/api/Model/ItemModel.php'),
            'public function getItems(',
            "\n    }\n"
        );

        self::assertStringContainsString('SELECT public_key, admin FROM', $body);
        self::assertMatchesRegularExpression("/\\(int\\) \\(\\\$userKeyRow\\['admin'\\] \\?\\? 0\\) === 1\\) \\{\\s*return \\[\\];/", $body);
        self::assertLessThan(
            strpos($body, 'decryptUserObjectKeyWithMigration('),
            strpos($body, "\$userKeyRow['admin']")
        );
    }

    public function testTheApiUsersToggleNeverOpensAnAdministratorRow(): void
    {
        $body = $this->functionBody(
            $this->source('app/sources/admin.queries.php'),
            "case 'save_user_change':",
            "\n    case '"
        );

        self::assertStringContainsString('u.admin = %i', $body);
        self::assertStringNotContainsString('DB::update(', $body);
    }
}
