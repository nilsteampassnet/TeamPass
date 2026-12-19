<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// Load the real dispatch predicates without a database or global state from other tests.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ApiCapabilitiesTest extends TestCase
{
    private const USER = [
        'is_admin' => 0, 'is_read_only' => 0, 'roles' => '3;4',
        'allowed_to_create' => 1, 'allowed_to_read' => 1, 'allowed_to_update' => 1, 'allowed_to_delete' => 1,
    ];

    protected function setUp(): void
    {
        define('TEAMPASS_FUNCTIONS_ONLY', true);
        require_once __DIR__ . '/../../../app/config/include.php';
        require_once __DIR__ . '/../../../app/api/inc/bootstrap.php';
        require_once __DIR__ . '/../../../app/api/Model/ApiCapabilitiesModel.php';
    }

    /** Exercise every independent combination, including update without read. */
    public function testGlobalGrants(): void
    {
        $settings = ['webauthn_provider_enabled' => 1, 'websocket_enabled' => 1, 'item_extra_fields' => 1,
            'restricted_to' => 1, 'restricted_to_roles' => 1, 'offline_vault_enabled' => 1];
        for ($bits = 0; $bits < 16; ++$bits) {
            $user = self::USER;
            foreach (['create', 'read', 'update', 'delete'] as $bit => $operation) {
                $user['allowed_to_' . $operation] = ($bits >> $bit) & 1;
            }
            $body = ApiCapabilitiesModel::resolve($settings, $user, true);
            $p = $body['permissions'];
            foreach (['create', 'read', 'update', 'delete'] as $operation) {
                self::assertSame((bool) $user['allowed_to_' . $operation], $p['items'][$operation]);
                self::assertSame($p['items'][$operation], $p['folders'][$operation]);
            }
            $read = (bool) ($bits & 2);
            $update = (bool) ($bits & 4);
            self::assertSame($read, $p['items']['summaries']);
            self::assertSame($read, $p['totp']['generate']);
            self::assertSame($read, $p['passkeys']['assert']);
            self::assertSame($read, $p['websocket']['item_events']);
            self::assertSame($read, $p['synchronization']['changes']);
            self::assertSame($read, $p['offline_vault']['allowed']);
            self::assertSame($update, $p['passkeys']['delete']);
            self::assertSame($update, $p['attachments']['upload']);
            self::assertSame($update, $p['custom_fields']['update']);
            self::assertSame($update, $body['limits']['attachment_max_bytes'] !== null);
            self::assertSame((bool) ($bits & 5), $p['restrictions']['roles']);
            self::assertSame($update, $p['item_leases']['acquire']);
        }
    }

    /** A role filter can refuse offline storage without disabling online synchronization. */
    public function testIndependentPolicies(): void
    {
        $settings = ['api' => 1, 'device_pairing_enabled' => 1, 'device_pairing_schema' => 2,
            'offline_vault_enabled' => 1, 'offline_vault_roles' => '[5]', 'offline_sync_window_days' => 0,
            'restricted_to_roles' => 1, 'secure_send_allow_notes' => 1, 'otv_is_enabled' => 1];
        $body = ApiCapabilitiesModel::resolve($settings, self::USER, false);
        self::assertNotContains(true, $body['permissions']['item_leases']);
        self::assertTrue($body['supported']['passkeys']);
        self::assertFalse($body['enabled']['passkeys']);
        self::assertFalse($body['enabled']['device_pairing']);
        self::assertFalse($body['enabled']['role_restrictions']);
        self::assertTrue($body['enabled']['offline_vault']);
        self::assertFalse($body['permissions']['offline_vault']['allowed']);
        self::assertTrue($body['permissions']['synchronization']['changes']);
        self::assertSame(0, $body['limits']['sync_window_days']);
        self::assertFalse($body['permissions']['secure_send']['create_note']);
        self::assertTrue($body['permissions']['secure_send']['revoke']);

        $settings['secure_send_api_enabled'] = 1;
        $settings['offline_vault_roles'] = '[4]';
        $settings['device_pairing_schema'] = 3;
        $admin = ApiCapabilitiesModel::resolve($settings, ['is_admin' => 1] + self::USER, true);
        self::assertNotContains(true, $admin['permissions']['item_leases']);
        self::assertTrue($admin['enabled']['device_pairing']);
        self::assertNotContains(true, $admin['permissions']['items']);
        self::assertFalse($admin['permissions']['secure_send']['create_item']);
        self::assertTrue($admin['permissions']['secure_send']['create_note']);
        self::assertFalse($admin['permissions']['offline_vault']['allowed']);
        $reader = ApiCapabilitiesModel::resolve($settings, ['is_read_only' => 1] + self::USER, true);
        self::assertTrue($reader['permissions']['offline_vault']['allowed']);
        self::assertSame($admin['supported'], $reader['supported']);
        self::assertSame($admin['enabled'], $reader['enabled']);
    }

    /** Check the runtime allow-list and types against the published schema, recursively. */
    public function testPublicContract(): void
    {
        $spec = json_decode(file_get_contents(__DIR__ . '/../../../app/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $operation = $spec['paths']['/misc/capabilities']['get'];
        self::assertSame([['bearerAuth' => []]], $operation['security'] ?? $spec['security']);
        self::assertSame('#/components/schemas/ApiCapabilities', $operation['responses']['200']['content']['application/json']['schema']['$ref']);
        $body = ApiCapabilitiesModel::resolve(['browser_extension_key' => 'private-test-value', 'api_jwt_secret' => 'private-test-value'],
            ['email' => 'private-test-value', 'jti' => 'private-test-value'] + self::USER, false);
        self::assertStringNotContainsString('private-test-value', json_encode($body, JSON_THROW_ON_ERROR));
        self::assertSame($spec['info']['version'], $body['api_version']);
        foreach ([
            'item_summaries' => '/item/summaries', 'folder_permissions' => '/folder/writableFolders',
            'incremental_sync' => '/item/changes', 'attachments' => '/item/attachment',
            'totp' => '/item/getOtp', 'passkeys' => '/webauthn/list', 'secure_send' => '/secureSend/policy',
            'offline_vault' => '/offlineVault/policy', 'device_pairing' => '/devicePairing/capabilities',
        ] as $feature => $path) {
            self::assertSame(isset($spec['paths'][$path]['get']), $body['supported'][$feature], $path);
        }
        $this->checkSchema($spec['components']['schemas']['ApiCapabilities'], $body);
    }

    private function checkSchema(array $schema, array $body): void
    {
        self::assertEqualsCanonicalizing($schema['required'], array_keys($body));
        foreach ($body as $key => $value) {
            $property = $schema['properties'][$key];
            if (is_array($value)) {
                self::assertSame('object', $property['type']);
                $this->checkSchema($property, $value);
            } else {
                self::assertContains($value === null ? 'null' : gettype($value), (array) $property['type'], $key);
                if (isset($property['const'])) {
                    self::assertSame($property['const'], $value);
                }
            }
        }
    }
}
