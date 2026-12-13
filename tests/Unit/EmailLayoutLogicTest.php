<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;
use TeampassClasses\EmailService\EmailService;

require_once __DIR__ . '/../../app/sources/email_layout_logic.php';
require_once __DIR__ . '/../../app/sources/emails_templates_logic.php';

/**
 * Layout shared by every email TeamPass sends.
 */
class EmailLayoutLogicTest extends TestCase
{
    /**
     * A body AntiXSS dislikes (e.g. "file(s)") reaches the recipient as escaped source code.
     */
    public function testShippedEnglishAndFrenchBodiesSurviveDeliverySanitization(): void
    {
        $root = dirname(__DIR__, 2) . '/app';
        $catalog = require $root . '/config/emails_templates.php';
        $samples = emailsTemplatesSampleValues([]);
        $service = new EmailService();

        foreach (['english', 'french'] as $languageName) {
            $strings = require $root . '/includes/language/' . $languageName . '.php';
            foreach ($catalog as $template) {
                $body = strtr($strings[$template['body_key']], $samples);
                self::assertSame($body, $service->sanitizeEmailBody($body), $languageName . ': ' . $template['body_key']);
            }
        }
    }

    public function testTitleDropsTheProductPrefixOnly(): void
    {
        self::assertSame('Login credentials', emailLayoutTitle('TEAMPASS - Login credentials'));
        self::assertSame('Your new password', emailLayoutTitle('[Teampass] Your new password'));
        self::assertSame('TeamPass account ready', emailLayoutTitle('TeamPass account ready'));
    }

    public function testContentIsWrappedWithTitleAndFooter(): void
    {
        $html = emailLayoutRender('<p>Body</p>', 'A &amp; <b>', 'Do not reply.', 'https://tp.example.com/');

        self::assertStringContainsString('<p>Body</p>', $html);
        self::assertStringContainsString('>A &amp; &lt;b&gt;</h1>', $html);
        self::assertStringContainsString('Do not reply.<br>', $html);
        self::assertStringContainsString('>tp.example.com</a>', $html);
    }

    public function testNonHttpInstanceUrlAndEmptyValuesAreOmitted(): void
    {
        $html = emailLayoutRender('<p>Body</p>', '', '', 'javascript:alert(1)');

        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('<h1', $html);
        self::assertStringNotContainsString('class="tp-footer"', $html);
    }
}
