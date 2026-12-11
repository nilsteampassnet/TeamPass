<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

namespace TeamPass\Tests\UploadAttachmentsSessionKey;

use PHPUnit\Framework\TestCase;

/**
 * GHSA-qqcv-qjgf-j483: the attachment upload token is client input and must never
 * name a session attribute, or a user could set user-admin in their own session.
 */
final class UploadAttachmentsSessionKeyTest extends TestCase
{
    private function source(): string
    {
        $source = file_get_contents(__DIR__ . '/../../app/sources/upload.attachments.php');
        $this->assertIsString($source);

        return $source;
    }

    public function testUploadTokenNeverNamesASessionAttribute(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/\$session->(?:get|set|remove|has)\(\s*\$post_user_token\b/',
            $this->source()
        );
    }

    public function testSessionCounterKeyIsPrefixedAndHashed(): void
    {
        $this->assertStringContainsString(
            "\$sessionTokenKey = 'upload-attachment_counter-' . hash('sha256', (string) \$post_user_token);",
            $this->source()
        );
    }

    public function testOnlyItemAttachmentTokenRowsAreHonoured(): void
    {
        $source = $this->source();
        $this->assertSame(
            0,
            preg_match("/token = %s'/", $source),
            'Every tokens query must also bind reason = item_attachments'
        );
        $this->assertSame(4, substr_count($source, 'AND token = %s AND reason = %s'));
    }
}
