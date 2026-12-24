<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License v3.0.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/ui_v2_logic.php';
require_once __DIR__ . '/../../app/sources/secure_send_email.php';
require_once __DIR__ . '/../../app/sources/secure_send_input.php';
require_once __DIR__ . '/../../app/sources/secure_send_attachments.php';

/**
 * Passwords page of the new interface: who gets it, how it is wired, and what it is built from.
 */
final class NewItemsPageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const SETTLED = ['special' => 'none', 'is_ready_for_usage' => '1', 'personal_items_migrated' => '1'];

    private static function source(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }

    private static function pageSources(): string
    {
        return implode("\n", array_map('file_get_contents', array_merge(
            glob(self::ROOT . '/frontend/src/items/*') ?: [],
            glob(self::ROOT . '/frontend/src/shared/*') ?: [],
            glob(self::ROOT . '/frontend/src/editor/*') ?: []
        )));
    }

    public function testThePageIsOffByDefaultAndIndependentOfTheLoginPage(): void
    {
        $dist = self::ROOT . '/public/dist';
        self::assertTrue(uiV2PageIsEnabled('items', ['ui_v2_items' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('items', ['ui_v2_login' => '1'], false, false, $dist));
        self::assertFalse(uiV2PageIsEnabled('items', ['ui_v2_items' => '1'], false, true, $dist));

        self::assertStringContainsString("array('admin', 'ui_v2_items', '0'),", self::source('public/install/install-steps/run.step5.php'));
        self::assertMatchesRegularExpression(
            "/INSERT IGNORE INTO `\" \. \\\$pre \. \"misc`[^;]+'ui_v2_items', '0'\)/",
            self::source('public/install/upgrade_run_3.2.5.php')
        );
        self::assertStringContainsString("id='ui_v2_items'", self::source('app/pages/options.php'));
    }

    public function testAnAccountWithSomethingLeftToDoKeepsTheClassicPage(): void
    {
        self::assertTrue(uiV2AccountIsSettled(self::SETTLED, true, false, 'full'));
        self::assertTrue(uiV2AccountIsSettled(['special' => null] + self::SETTLED, true, false, ''));

        self::assertFalse(uiV2AccountIsSettled([], true, false, 'full'));
        self::assertFalse(uiV2AccountIsSettled(self::SETTLED, false, false, 'full'));
        self::assertFalse(uiV2AccountIsSettled(self::SETTLED, true, true, 'full'));
        self::assertFalse(uiV2AccountIsSettled(self::SETTLED, true, false, 'sequential'));
        foreach ([['special' => 'generate-keys'], ['is_ready_for_usage' => 0], ['personal_items_migrated' => 0]] as $change) {
            self::assertFalse(uiV2AccountIsSettled($change + self::SETTLED, true, false, 'full'));
        }
    }

    public function testTheTitlesOfTheFieldsLoseTheirJavaScriptEscapes(): void
    {
        $field = ['id' => '12', 'title' => addslashes("Clé d'accès"), 'type' => 'textarea', 'masked' => '1', 'is_mandatory' => '1', 'regex' => '^\\d+$'];
        self::assertSame(
            [12 => [
                'title' => "Clé d'accès", 'category' => 'Le "serveur"', 'categoryId' => 3, 'order' => 0,
                'type' => 'textarea', 'masked' => true, 'mandatory' => true, 'regex' => '^\\d+$',
            ]],
            uiV2ItemFields([
                ['id' => '3', 'title' => addslashes('Le "serveur"'), 'fields' => [$field]],
                ['id' => '4', 'title' => 'Empty', 'fields' => []],
            ])
        );
        self::assertSame([], uiV2ItemFields(null));
    }

    public function testTheAttachmentsFollowTheSettingsOfTheClassicForm(): void
    {
        self::assertSame(['fileTypes' => [], 'imageLimits' => null], uiV2AttachmentRules([]));
        self::assertSame(
            ['fileTypes' => ['pdf', 'txt', 'png'], 'imageLimits' => ['width' => 800, 'height' => 600, 'quality' => 90]],
            uiV2AttachmentRules([
                'upload_docext' => 'PDF, txt', 'upload_imagesext' => 'png,pdf', 'upload_all_extensions_file' => '0',
                'upload_imageresize_options' => '1', 'upload_imageresize_width' => '800', 'upload_imageresize_height' => '600',
            ])
        );
        self::assertNull(uiV2AttachmentRules(['upload_docext' => 'pdf', 'upload_all_extensions_file' => '1'])['fileTypes']);
    }

    /**
     * Sent as an empty list, the role restrictions are removed; an item without a password needs no key.
     */
    public function testTheServerAcceptsWhatTheFormMaySend(): void
    {
        $handler = self::source('app/sources/items.queries.php');
        self::assertStringContainsString("(count(\$post_restricted_to_roles) > 0 || (int) \$SETTINGS['restricted_to'] === 1)", $handler);
        self::assertStringContainsString("intval(\$dataItem['perso']) !== 1 && (string) \$dataItem['pw'] !== ''", $handler);
        self::assertStringContainsString("if (\$userKey === null && \$sourceHasPassword === true)", $handler);
        self::assertStringContainsString("\$pwIsEmptyNormal = (string) \$dataItem['pw'] === '';", $handler);
    }

    public function testASecureSendFollowsTheLimitsOfTheServer(): void
    {
        $default = uiV2SecureSendSettings([]);
        self::assertSame(
            ['secureSend' => false, 'sendDays' => 7, 'sendViews' => 5, 'sendPassphrase' => false, 'sendFiles' => false, 'sendMaxFiles' => SECURE_SEND_MAX_ATTACHMENTS, 'sendNotes' => false, 'sendNoteFile' => 0, 'sendEmail' => false],
            $default
        );
        foreach ([[], ['otv_expiration_period' => '0', 'secure_send_max_views' => '0'], ['otv_expiration_period' => '30', 'secure_send_max_views' => '9']] as $settings) {
            $shown = uiV2SecureSendSettings($settings);
            $limits = secureSendLimits($settings, ['days' => 9999, 'views' => 9999], 0);
            self::assertSame([$limits['days'], $limits['views']], [$shown['sendDays'], $shown['sendViews']]);
        }
        // The notes have their own setting, and only take a file when the attachments are allowed
        self::assertFalse(uiV2SecureSendSettings(['secure_send_allow_notes' => '1'])['sendNotes']);
        $notes = uiV2SecureSendSettings(['otv_is_enabled' => '1', 'secure_send_allow_notes' => '1', 'secure_send_allow_attachments' => '1']);
        self::assertTrue($notes['sendNotes']);
        self::assertSame(secureSendUploadLimit([]), $notes['sendNoteFile']);
        // Allowed by the administrator, but no sending address
        self::assertFalse(uiV2SecureSendSettings(['secure_send_allow_email' => '1'])['sendEmail']);
    }

    public function testTheFolderActionsFollowTheRulesOfTheServer(): void
    {
        $none = ['managesFolders' => false, 'usesRoot' => false, 'createsAtRoot' => false];
        self::assertSame($none, uiV2FolderRights(0, 0, 0, 0, 0));
        self::assertSame(['managesFolders' => true] + $none, uiV2FolderRights(0, 1, 0, 0, 0));
        self::assertSame(['managesFolders' => true] + $none, uiV2FolderRights(0, 0, 0, 1, 0));
        self::assertSame(['managesFolders' => true, 'usesRoot' => true] + $none, uiV2FolderRights(1, 0, 0, 0, 0));
        self::assertSame(['managesFolders' => true, 'usesRoot' => true, 'createsAtRoot' => true], uiV2FolderRights(0, 0, 1, 0, 0));
        // A read-only account manages no shared folder, whatever its other rights
        self::assertSame($none, uiV2FolderRights(1, 1, 1, 1, 1));
        // The page never guesses where a folder is: a wrong parent would move it
        self::assertStringContainsString("'parentId' => (int) (\$data_this_folder['parent_id'] ?? 0),", self::source('app/sources/items.queries.php'));
    }

    public function testTheLiveUpdatesReachTheDaemonLikeTheClassicPages(): void
    {
        self::assertSame('/ws', uiV2SocketAddress([]));
        self::assertSame('/ws', uiV2SocketAddress(['websocket_host' => 'localhost', 'websocket_port' => '9000']));
        self::assertSame('ws://push.test:9000', uiV2SocketAddress(['websocket_host' => 'push.test', 'websocket_port' => '9000']));
        // The same list of local addresses, and the same client
        self::assertStringContainsString("in_array(\$wsHost, ['127.0.0.1', 'localhost', '::1'], true)", self::source('public/index.php'));
        self::assertStringContainsString("'assets/js/teampass-websocket.js'", self::source('app/core/items_v2.php'));
    }

    /**
     * Refreshing the rights writes the last activity of the user: inside the read-only
     * transaction, the database refused it and the opened item was never read again.
     */
    public function testTheVersionOfAnItemIsReadAfterTheRightsAreRefreshed(): void
    {
        $handler = self::source('app/sources/items.queries.php');
        $case = substr($handler, (int) strpos($handler, "case 'refreshItemAttachments':"), 1500);
        $refresh = strpos($case, 'refreshUserFolderPermissionScope($SETTINGS);');
        self::assertIsInt($refresh);
        self::assertGreaterThan($refresh, strpos($case, 'READ ONLY'));
    }

    /**
     * A card written on one page must open on the other: one script encrypts for both.
     */
    public function testThePaymentCardsUseTheEncryptionAndTheConditionsOfTheClassicPage(): void
    {
        $page = self::source('app/core/items_v2.php');
        self::assertStringContainsString("(int) (\$SETTINGS['enable_payment_cards'] ?? 0) === 1", $page);
        self::assertStringContainsString("paymentCardsContext((int) \$session->get('user-id'), (string) \$session->get('key'))", $page);
        self::assertStringContainsString("'assets/js/webauthn-login.js', 'assets/js/payment-cards.js'", $page);
        self::assertStringContainsString('window.tpPaymentCards = { attach, ...tools };', self::source('public/assets/js/payment-cards.js'));
        self::assertDoesNotMatchRegularExpression('/subtle\.(?:encrypt|decrypt)/', self::pageSources());
    }

    public function testTheSenderKnowsWhichNameIsShown(): void
    {
        self::assertSame('secure_send_public_identity_disabled', uiV2SecureSendIdentity(false, 'Ann', ''));
        self::assertSame('secure_send_public_identity_disabled_entity', uiV2SecureSendIdentity(false, 'Ann', 'ACME'));
        self::assertSame('secure_send_public_identity_notice', uiV2SecureSendIdentity(true, 'Ann', ''));
        self::assertSame('secure_send_public_identity_notice_entity', uiV2SecureSendIdentity(true, 'Ann', 'ACME'));
        self::assertSame('secure_send_public_identity_missing', uiV2SecureSendIdentity(true, '', ''));
        self::assertSame('secure_send_public_identity_entity_only', uiV2SecureSendIdentity(true, '', 'ACME'));
    }

    public function testTheMenuFollowsTheSettingsAndTheRoles(): void
    {
        self::assertSame(
            [['search' => 'find', 'utilities.renewal' => 'renewal']],
            uiV2ItemsMenu([], [''], false, false, true)
        );

        $settings = [
            'enable_favourites' => '1', 'enable_kb' => '1', 'enable_suggestion' => '1', 'allow_import' => '1',
            'allow_print' => '1', 'roles_allowed_to_print_select' => '["2","5"]', 'lapr_enabled' => '1',
        ];
        $user = array_merge(...uiV2ItemsMenu($settings, ['1', '3'], false, false, false));
        self::assertArrayHasKey('import', $user);
        foreach (['export', 'suggestion', 'lapr_accounts', 'users', 'utilities.logs'] as $page) {
            self::assertArrayNotHasKey($page, $user);
        }
        $manager = array_merge(...uiV2ItemsMenu($settings, ['5'], true, true, true));
        foreach (['export', 'suggestion', 'lapr_accounts', 'users', 'utilities.logs'] as $page) {
            self::assertArrayHasKey($page, $manager);
        }
        // Without a role list, an empty role must not match an empty setting
        self::assertArrayNotHasKey('export', array_merge(...uiV2ItemsMenu(['allow_print' => '1'], [''], false, false, false)));
    }

    /**
     * The page is served before any output of index.php, never to an administrator, and runs the
     * access checks of the classic page.
     */
    public function testIndexDecidesAndThePageChecksTheAccess(): void
    {
        $index = self::source('public/index.php');
        $hook = (int) strpos($index, "include TEAMPASS_APP . '/core/items_v2.php';");
        self::assertGreaterThan(0, $hook);
        self::assertLessThan(strpos($index, '<!DOCTYPE'), $hook);
        self::assertStringContainsString("if (\$get['page'] === 'items' && empty(\$session->get('user-id')) === false && (int) \$session_user_admin !== 1)", $index);

        $page = self::source('app/core/items_v2.php');
        self::assertStringContainsString("checkSession() === false || \$itemsV2Access->userAccessPage('items') === false", $page);
        foreach (['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT'] as $flag) {
            self::assertStringContainsString($flag, $page);
        }
    }

    public function testEveryTextOfThePageIsPassedToItAndTranslated(): void
    {
        preg_match_all('/\b(?:texts|t)\.([a-z][a-z0-9_]+)\b/', self::pageSources(), $used);
        $used = array_unique($used[1]);
        self::assertGreaterThan(60, count($used));
        preg_match('/foreach \(\[(.+?)\] as \$itemsV2Key\)/s', self::source('app/core/items_v2.php'), $list);
        preg_match_all("/'([a-z0-9_]+)'/", $list[1], $passed);
        self::assertSame([], array_values(array_diff($used, $passed[1])), 'used by the page but not passed to it');
        self::assertSame([], array_values(array_diff($passed[1], $used)), 'passed to the page but not used');

        $english = include self::ROOT . '/app/includes/language/english.php';
        $french = include self::ROOT . '/app/includes/language/french.php';
        foreach (array_merge($passed[1], ['settings_ui_v2_items', 'settings_ui_v2_items_tip', 'vault_new_page']) as $key) {
            self::assertNotSame('', trim((string) ($english[$key] ?? '')), $key . ' (english)');
            self::assertNotSame('', trim((string) ($french[$key] ?? '')), $key . ' (french)');
            preg_match_all('/#[a-z]+#/', (string) $english[$key], $tokens);
            preg_match_all('/#[a-z]+#/', (string) $french[$key], $translated);
            self::assertSame($tokens[0], $translated[0], $key);
        }
    }

    /**
     * Nothing is asked outside of the instance, and only sanitized nodes enter the page.
     */
    public function testTheBuildIsSelfContainedAndNoMarkupIsInjected(): void
    {
        $sources = self::pageSources();
        $script = self::source('public/dist/items.js');
        preg_match_all('/\bi-lucide-([a-z0-9-]+)/', $sources, $icons);
        self::assertGreaterThan(40, count(array_unique($icons[1])));
        foreach (array_unique($icons[1]) as $icon) {
            self::assertTrue(str_contains($script, '"' . $icon . '":{"width"'), $icon . ' is not in the build');
        }
        self::assertSame(0, preg_match('/\bimport\s*\(\s*["\'`]|\bfrom\s*["\'`]\.\//', $script), 'items.js loads a chunk');
        self::assertDoesNotMatchRegularExpression('/url\(\s*["\']?(?:https?:)?\/\/|@import/i', self::source('public/dist/items.css'));
        self::assertDoesNotMatchRegularExpression('/v-html|innerHTML|insertAdjacentHTML/', $sources);
        self::assertStringContainsString('purifier.sanitize(', $sources);
    }
}
