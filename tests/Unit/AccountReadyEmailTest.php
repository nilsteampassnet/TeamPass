<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\AccountReadyEmail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeampassClasses\EmailService\EmailService;
use function TeamPass\Tests\SourceStructure\functionSource;

require_once __DIR__ . '/../Fixtures/php_source_structure.php';

const TP_USER_ID = 99;

final class DB
{
    public static string $language;

    public static function queryFirstRow(string $query, int $userId): array
    {
        return [
            'email' => 'recipient@example.test',
            'login' => 'fixture-user',
            'name' => "R&D O'Brien",
            'special' => 'generate-keys',
            'user_language' => self::$language,
        ];
    }

    public static function update(string $table, array $values, string $condition, int ...$ids): void
    {
    }
}

final class Language
{
    public static ?string $customBody;
    private array $shipped;

    public function __construct(string $language)
    {
        $this->shipped = require __DIR__ . '/../../app/includes/language/' . $language . '.php';
    }

    public function getShipped(string $key): string
    {
        return $this->shipped[$key];
    }

    public function get(string $key): string
    {
        return self::$customBody ?? $this->getShipped($key);
    }

    public function isCustomized(string $key): bool
    {
        return self::$customBody !== null;
    }
}

function prefixTable(string $table): string
{
    return $table;
}

function logEvents(array $settings, string $type, string $event, int $userId, string ...$details): void
{
}

function getEmailTemplateSubject(string $templateId, Language $language): string
{
    return $templateId;
}

function prepareSendingEmail(string $subject, string $body, string $recipient, string $name, string $credential): bool
{
    AccountReadyEmailTest::$queued = [
        'template' => $subject,
        'body' => (new EmailService())->sanitizeEmailBody($body),
        'credential' => $credential,
    ];
    return true;
}

final class AccountReadyEmailTest extends TestCase
{
    public static array $queued;

    public static function addresses(): array
    {
        $override = 'https://mail.example.test/team?lang=fr&from=email';
        $instance = 'https://instance.example.test/vault';
        return [
            'configured address and escaped HTML' => ['french', $override, $instance, null, 'https://mail.example.test/team?lang=fr&amp;from=email'],
            'instance address when override is blank' => ['english', '  ', $instance, null, $instance],
            'instance address when override is unsuitable' => ['english', 'mailto:user@example.test', $instance, null, $instance],
            'instance address when override includes credentials' => ['english', 'https://fixture:fixture@mail.example.test', $instance, null, $instance],
            'older shipped translation' => ['german', '', $instance, null, $instance],
            'custom link position' => ['english', $override, $instance, '<a href="#tp_link#">Custom sign-in</a>', 'https://mail.example.test/team?lang=fr&amp;from=email'],
            'custom body without a link' => ['english', '', $instance, 'Custom text #login#', null],
            'no usable address' => ['english', '', '', null, null],
        ];
    }

    #[DataProvider('addresses')]
    public function testAccountReadyEmailResolvesTheLoginLink(
        string $language,
        string $override,
        string $instance,
        ?string $customBody,
        ?string $expectedHref
    ): void {
        if (!class_exists(__NAMESPACE__ . '\\Worker', false)) {
            $root = dirname(__DIR__, 2);
            $handler = (string) file_get_contents($root . '/app/scripts/traits/UserHandlerTrait.php');
            $main = (string) file_get_contents($root . '/app/sources/main.functions.php');
            eval('namespace ' . __NAMESPACE__ . ';
                use voku\helper\AntiXSS;
                use TeampassClasses\EmailService\EmailService;
                use TeampassClasses\EmailService\EmailSettings;'
                . functionSource($main, 'sendMailToUser')
                . 'class Worker {
                    private int $taskId = 100;
                    public function __construct(private array $settings) {}
                    public ' . functionSource($handler, 'generateNewUserStep99') . '
                }');
        }

        DB::$language = $language;
        Language::$customBody = $customBody;
        self::$queued = [];
        $previousSettings = $GLOBALS['SETTINGS'] ?? null;
        $settings = ['email_server_url' => $override, 'cpassman_url' => $instance];
        $GLOBALS['SETTINGS'] = $settings;
        try {
            (new Worker($settings))->generateNewUserStep99([
                'new_user_id' => 42,
                'owner_id' => TP_USER_ID,
                'send_email' => 1,
                'email_body' => 'email_body_user_config_2',
                'new_user_pwd' => 'fixture-credential',
            ]);
        } finally {
            if ($previousSettings === null) {
                unset($GLOBALS['SETTINGS']);
            } else {
                $GLOBALS['SETTINGS'] = $previousSettings;
            }
        }

        self::assertSame('user_account_ready', self::$queued['template']);
        self::assertSame('', self::$queued['credential']);
        self::assertStringNotContainsString('#tp_link#', self::$queued['body']);
        if ($expectedHref === null) {
            self::assertStringNotContainsString('href=', self::$queued['body']);
        } else {
            self::assertStringContainsString('href="' . $expectedHref . '"', self::$queued['body']);
            self::assertSame(1, substr_count(self::$queued['body'], 'href='));
        }
    }
}
