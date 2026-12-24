<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/api_access_logic.php';

/**
 * API rights granted to new accounts and changed in bulk.
 */
class ApiAccessLogicTest extends TestCase
{
    public function testNewAccountsAreClosedByDefault(): void
    {
        self::assertSame(
            ['enabled' => 0, 'allowed_to_read' => 1, 'allowed_to_create' => 0, 'allowed_to_update' => 0, 'extension_pin_required' => 0],
            apiNewUserAccess([])
        );
    }

    public function testWriteRightsNeedTheAccessItself(): void
    {
        $access = apiNewUserAccess(['api_new_users_can_create' => '1', 'api_new_users_can_update' => '1']);

        self::assertSame(0, $access['allowed_to_create']);
        self::assertSame(0, $access['allowed_to_update']);
    }

    public function testOptInGrantsTheChosenRights(): void
    {
        self::assertSame(
            ['enabled' => 1, 'allowed_to_read' => 1, 'allowed_to_create' => 1, 'allowed_to_update' => 0, 'extension_pin_required' => 0],
            apiNewUserAccess(['api_enabled_for_new_users' => '1', 'api_new_users_can_create' => '1'])
        );
    }

    public function testOptInNeverOpensAnAdministratorAccount(): void
    {
        $access = apiNewUserAccess(
            ['api_enabled_for_new_users' => '1', 'api_new_users_can_create' => '1', 'api_new_users_can_update' => '1'],
            true
        );

        self::assertSame(0, $access['enabled']);
        self::assertSame(0, $access['allowed_to_create']);
        self::assertSame(0, $access['allowed_to_update']);
    }

    public function testRequiredPinAppliesEvenWhileTheAccessIsClosed(): void
    {
        $access = apiNewUserAccess(['api_new_users_pin_required' => '1']);

        self::assertSame(0, $access['enabled']);
        self::assertSame(1, $access['extension_pin_required']);
    }

    public function testBulkChangeRefusesOtherColumnsAndValues(): void
    {
        self::assertSame(['field' => 'enabled', 'value' => 1], apiBulkAccessChange('enabled', '1'));
        self::assertSame(
            ['field' => 'extension_pin_required', 'value' => 0],
            apiBulkAccessChange('extension_pin_required', 0)
        );
        self::assertNull(apiBulkAccessChange('allowed_to_delete', 1));
        self::assertNull(apiBulkAccessChange('value', 1));
        self::assertNull(apiBulkAccessChange('enabled', 2));
        self::assertNull(apiBulkAccessChange('enabled', true));
    }

    public function testOnlyAccountCreationUsesTheDefaults(): void
    {
        $root = dirname(__DIR__, 2) . '/app/sources/';
        $uses = static function (string $file) use ($root): int {
            return substr_count((string) file_get_contents($root . $file), 'apiNewUserAccess($SETTINGS');
        };

        self::assertSame(1, $uses('identify.php'));
        self::assertSame(2, $uses('users.queries.php'));
        // Rebuilding a missing key of an existing account grants nothing.
        self::assertSame(0, $uses('main.functions.php'));
        self::assertSame(0, $uses('admin.queries.php'));
    }
}
