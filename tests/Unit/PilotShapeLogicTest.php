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

    public function testASizeKeepsItsUnit(): void
    {
        self::assertSame('100', pilotFields('sharing', 'files', ['upload_maxfilesize' => '100mb'], self::say(...))['files'][0]['value']);
        self::assertSame(['upload_maxfilesize' => '20mb'], pilotFieldsAsked('sharing', ['upload_maxfilesize' => '20'])['settings'] ?? null);
        self::assertNull(pilotFieldsAsked('sharing', ['upload_imageresize_quality' => '101']));
    }
}
