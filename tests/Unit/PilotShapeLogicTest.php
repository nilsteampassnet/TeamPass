<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/pilot_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_pages_logic.php';
require_once __DIR__ . '/../../app/sources/pilot_shape_logic.php';

/**
 * Pages of the control centre that make TeamPass look like the organisation: fields, files, images.
 */
final class PilotShapeLogicTest extends TestCase
{
    private const FIELD = ['name' => ' Contract & "co" ', 'kind' => 'text', 'must' => true, 'hidden' => false, 'roles' => [], 'pattern' => '^[A-Z]{2}$'];

    private static function say(string $key, array $marks = []): string
    {
        return $key . implode(',', $marks);
    }

    public function testAFieldIsStoredAsTheItemsReadIt(): void
    {
        self::assertSame(
            ['title' => 'Contract &amp; &quot;co&quot;', 'type' => 'text', 'is_mandatory' => 1, 'masked' => 0, 'role_visibility' => 'all', 'regex' => '^[A-Z]{2}$'],
            pilotFieldAsked(self::FIELD, [4, 7])
        );
        self::assertSame('7,4', pilotFieldAsked(['roles' => [7, '4', 7]] + self::FIELD, [4, 7])['role_visibility'] ?? null);
        self::assertSame([7, 4], pilotFieldRoles('7,4'));
        self::assertSame([], pilotFieldRoles('all'));
    }

    public function testAFieldNobodySeesDoesNotOpenToEverybody(): void
    {
        self::assertSame('', pilotFieldAsked(['nobody' => true] + self::FIELD, [4])['role_visibility'] ?? null);
        self::assertSame('4', pilotFieldAsked(['nobody' => true, 'roles' => [4]] + self::FIELD, [4])['role_visibility'] ?? null);
    }

    /**
     * @param array<string, mixed> $wrong
     */
    #[DataProvider('wrongFields')]
    public function testAFieldThatIsNotOfferedIsRefused(array $wrong): void
    {
        self::assertNull(pilotFieldAsked($wrong + self::FIELD, [4, 7]));
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function wrongFields(): array
    {
        return [
            'no name' => [['name' => '  ']],
            'long name' => [['name' => str_repeat('é', 256)]],
            'unknown kind' => [['kind' => 'script']],
            'unknown role' => [['roles' => [4, 9]]],
            'roles that are not a list' => [['roles' => '4']],
            'not a switch' => [['must' => '1']],
            'long pattern' => [['pattern' => str_repeat('a', 256)]],
        ];
    }

    public function testAnOrderHoldsTheSameFields(): void
    {
        self::assertTrue(pilotIsSameSet([3, 1, 2], [1, 2, 3]));
        self::assertFalse(pilotIsSameSet([1, 1, 2], [1, 2, 3]));
        self::assertFalse(pilotIsSameSet([1, 2], [1, 2, 3]));
    }

    public function testExtensionsAreWrittenAsTheUploadReadsThem(): void
    {
        self::assertSame('pdf,docx,txt', pilotExtensions(' .PDF, docx;txt pdf'));
        self::assertSame('', pilotExtensions(' , '));
        self::assertNull(pilotExtensions('pdf,../php'));
        self::assertNull(pilotExtensions('pdf,ph*'));
    }

    public function testOnlyAnImageIsDecoded(): void
    {
        $dot = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        self::assertSame('', pilotImageRefusal($dot));
        // The same one, that says it is 5000 pixels wide
        self::assertSame('pilot_image_too_big', pilotImageRefusal(substr_replace($dot, pack('N', 5000), 16, 4)));
        self::assertSame('pilot_image_too_big', pilotImageRefusal(''));
        self::assertSame('pilot_image_too_big', pilotImageRefusal($dot . str_repeat('a', PILOT_IMAGE_BYTES)));
        self::assertSame('pilot_image_unknown', pilotImageRefusal('<svg xmlns="http://www.w3.org/2000/svg"/>'));
        self::assertSame('pilot_image_unknown', pilotImageRefusal('<?php echo 1;'));
    }

    public function testNoRoleExportsWhenNoneIsChosen(): void
    {
        $rules = array_column(pilotRules('sharing', ['allow_print' => '1', 'roles_allowed_to_print_select' => '["4","7"]'], self::say(...)), null, 'id');
        self::assertSame(['value' => '4,7', 'choices' => [], 'roles' => true, 'nobody' => true], $rules['export']['knobs']['printers']);
        self::assertSame(
            ['roles_allowed_to_print_select' => ''],
            pilotRuleSettings('sharing', array_values($rules), ['export' => ['on' => true, 'knobs' => ['printers' => '']]])
        );
    }

    public function testADateIsShownAsItIsWritten(): void
    {
        $settings = ['date_format' => 'Y-m-d', 'timezone' => 'Asia/Kathmandu', '@zones' => ['UTC' => 'UTC', 'Asia/Kathmandu' => 'Kathmandu'], '@languages' => ['english' => 'English']];
        $rules = array_column(pilotRules('identity', $settings, self::say(...)), null, 'id');
        self::assertContains(['id' => 'Y-m-d', 'name' => date('Y') . '-12-31'], $rules['dates']['knobs']['date']['choices']);
        self::assertSame('Y-m-d', $rules['dates']['knobs']['date']['value']);
        self::assertSame('Asia/Kathmandu', $rules['speak']['knobs']['zone']['value']);
        self::assertNull(pilotRuleSettings('identity', array_values($rules), ['speak' => ['on' => null, 'knobs' => ['zone' => 'Mars/Base']]]));
    }

    public function testEverySettingIsFoundInTheListOfAllOfThem(): void
    {
        $rules = array_map(static fn (string $page): array => pilotRules($page, [], self::say(...)), array_combine(array_keys(PILOT_RULES), array_keys(PILOT_RULES)));
        $fields = [];
        foreach (array_diff(array_keys(PILOT_FIELDS), ['settings']) as $page) {
            foreach (array_keys(PILOT_FIELDS[$page]) as $part) {
                $fields[$page] = array_merge($fields[$page] ?? [], ...array_values(pilotFields($page, (string) $part, [], self::say(...))));
            }
        }
        $held = pilotHeldSettings($rules, $fields, [], static fn (string $setting): string => $setting, self::say(...));
        $here = array_merge(...array_map('array_keys', array_values(PILOT_FIELDS['settings']['all'])));
        $elsewhere = array_merge(...array_column($held, 'settings'));
        self::assertSame([], array_values(array_intersect($here, $elsewhere)), 'changed in two places');

        // The ids of the classic page, its own names for the accounts asleep put aside
        preg_match_all("/<(?:input|select)[^>]*form-control[^>]* id='([a-z][a-zA-Z0-9_]+)'|class='toggle toggle-modern' id='([a-zA-Z0-9_]+)'/", (string) file_get_contents(__DIR__ . '/../../app/pages/options.php'), $classic);
        $classic = array_diff(array_filter(array_merge($classic[1], $classic[2])), ['network_blacklist_enabled_toggle', 'network_whitelist_enabled_toggle']);
        self::assertGreaterThan(80, count($classic));
        self::assertSame([], array_values(array_diff($classic, $here, $elsewhere)), 'found on the classic page only');
    }

    public function testAHeldSettingReadsAsItsRule(): void
    {
        $settings = ['allow_print' => '1', 'roles_allowed_to_print_select' => '["4","9"]'];
        $say = static fn (string $key, array $marks = []): string => $key === 'pilot_rule_export' ? 'By #printers#' : $key;
        $read = static fn (array $settings): array => array_column(pilotHeldSettings(['sharing' => pilotRules('sharing', $settings, $say)], [], [4 => 'Finance'], 'strtoupper', $say), null, 'id')['export'];
        self::assertSame(
            ['page' => 'sharing', 'id' => 'export', 'text' => 'By Finance, #9', 'value' => 'pilot_settings_on', 'names' => ['ALLOW_PRINT', 'ROLES_ALLOWED_TO_PRINT_SELECT'], 'settings' => ['allow_print', 'roles_allowed_to_print_select']],
            $read($settings)
        );
        self::assertSame('By pilot_seen_by_none', $read([])['text']);
    }

    public function testASecretIsNeverRead(): void
    {
        $secret = ['id' => 'a', 'kind' => 'secret', 'label' => 'A', 'value' => '', 'kept' => true, 'choices' => []];
        self::assertSame('pilot_settings_kept', pilotHeldSettings([], ['emails' => [$secret]], [], 'strval', self::say(...))[0]['value']);
    }

    public function testZeroIsANumberWhereItMeansSomething(): void
    {
        self::assertSame(['delay_item_edition' => '0'], pilotFieldsAsked('settings', ['delay_item_edition' => '0'])['settings'] ?? null);
        self::assertNull(pilotFieldsAsked('settings', ['pwd_maximum_length' => '0']));
        self::assertNull(pilotFieldsAsked('settings', ['transparent_key_recovery_pbkdf2_iterations' => '1000']));
    }

    public function testWhatIsNotStoredShowsWhatIsFollowed(): void
    {
        $values = static fn (array $settings): array => array_column(pilotFields('tasks', 'engine', $settings, self::say(...))['engine'], 'value', 'id');
        self::assertSame(['cli_php_binary_path' => '', 'maximum_number_of_items_to_treat' => '1000', 'tasks_max_drain_time' => '55', 'enable_fastcgi_finish_request' => '1'], $values([]));
        self::assertSame('0', $values(['enable_fastcgi_finish_request' => '0'])['enable_fastcgi_finish_request']);
        self::assertNull(pilotFieldsAsked('tasks', ['tasks_max_drain_time' => '5']));
        self::assertStringContainsString("define('NUMBER_ITEMS_IN_BATCH', 1000);", (string) file_get_contents(__DIR__ . '/../../app/config/include.php'));
    }

    public function testARoleIsChosenAmongThoseThatExist(): void
    {
        $managed = static fn (array $settings): array => array_column(pilotFields('directories', 'ldap', $settings, self::say(...))['role'], null, 'id')['ldap_new_user_is_administrated_by'];
        $field = $managed(['@roles' => [4 => 'Finance'], 'ldap_new_user_is_administrated_by' => '4']);
        self::assertSame(['choice', '4', [['id' => '0', 'name' => 'pilot_by_admins'], ['id' => '4', 'name' => 'Finance']]], [$field['kind'], $field['value'], $field['choices']]);
        self::assertSame('0', $managed(['@roles' => [4 => 'Finance'], 'ldap_new_user_is_administrated_by' => '9'])['value'], 'the role was deleted');

        $asked = static fn (string $role): ?array => pilotFieldsAsked('directories', ['ldap_new_user_is_administrated_by' => $role], [4])['settings'] ?? null;
        self::assertSame(['ldap_new_user_is_administrated_by' => '4'], $asked('4'));
        self::assertSame(['ldap_new_user_is_administrated_by' => '0'], $asked('0'));
        foreach (['9', '04', '', 'Finance'] as $role) {
            self::assertNull($asked($role), $role);
        }
        self::assertSame('Finance', pilotReadableValue('ldap_new_user_is_administrated_by', '4', [4 => 'Finance'], self::say(...)));
        self::assertSame('pilot_no_role', pilotReadableValue('oauth_selfregistered_user_belongs_to_role', '0', [], self::say(...)));
    }

    public function testASizeKeepsItsUnit(): void
    {
        self::assertSame('100', pilotFields('sharing', 'files', ['upload_maxfilesize' => '100mb'], self::say(...))['files'][0]['value']);
        self::assertSame(['upload_maxfilesize' => '20mb'], pilotFieldsAsked('sharing', ['upload_maxfilesize' => '20'])['settings'] ?? null);
        self::assertNull(pilotFieldsAsked('sharing', ['upload_imageresize_quality' => '101']));
    }
}
