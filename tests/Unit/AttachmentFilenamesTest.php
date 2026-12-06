<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * ---
 * @file      AttachmentFilenamesTest.php
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/secure_send_attachments.php';

final class AttachmentFilenamesTest extends TestCase
{
    public function testCurrentNamesPreserveUtf8AndLiteralEntities(): void
    {
        foreach (['Procédure 🙿.PDF', "R&D — O'Brien \"A\" <B>.pdf", '日本語 😀', 'Rapport &eacute;.pdf', 'QUJD.pdf'] as $name) {
            $storedName = attachmentEncodeFilename($name);
            self::assertStringNotContainsString(':', $storedName, 'The upload history uses colon separators.');
            self::assertSame($name, attachmentDecodeFilename($storedName));
        }
    }

    public function testLegacyNamesDecodeExactlyOnce(): void
    {
        $stem = "Proc&eacute;dure R&amp;D O&#039;Brien &quot;A&quot; &lt;B&gt; &amp;eacute;";
        $encoded = base64_encode($stem);
        $expected = "Procédure R&D O'Brien \"A\" <B> &eacute;.pdf";
        self::assertSame($expected, attachmentDecodeFilename('b64:' . $encoded . '.pdf', 'pdf'));
        self::assertSame($expected, attachmentDecodeFilename($encoded . '.pdf'));
        self::assertSame($expected, attachmentDecodeFilename('b64:' . $encoded . '_2.pdf'));
        self::assertSame($expected, attachmentDecodeFilename('b64:' . $encoded, 'pdf'));
        self::assertSame('Procedure 2026.pdf', attachmentDecodeFilename('Procedure 2026.pdf', 'pdf'));
        self::assertSame('x 🙿.pdf', attachmentDecodeFilename('b64:' . base64_encode('x 🙿') . '.pdf'));
    }

    public function testDownloadHeadersUseAnAsciiFallbackAndKeepTheFullUtf8Name(): void
    {
        $name = "Procédure R&D \"O'Brien\" 100%.pdf";
        $header = attachmentContentDisposition('C:\\upload\\' . $name . "\r\n");

        self::assertStringStartsWith('attachment; filename=document.pdf;', $header);
        self::assertStringContainsString("filename*=utf-8''" . rawurlencode($name), $header);
        self::assertStringNotContainsString("\r", $header);
        self::assertStringNotContainsString("\n", $header);
        self::assertSame('attachment; filename=manual.pdf', attachmentContentDisposition('manual.pdf'));
    }

    public function testPreviouslyIssuedSecureSendGrantsDecodeOnlyLegacyItemNames(): void
    {
        $stored = ['name' => 'Rapport &eacute;.pdf', 'source_id' => 42];

        self::assertSame('Rapport é.pdf', secureSendAttachmentDisplayName($stored));
        self::assertSame('Rapport &eacute;.pdf', secureSendAttachmentDisplayName($stored + ['name_is_plain' => true]));
        self::assertSame('Rapport &eacute;.pdf', secureSendAttachmentDisplayName(array_replace($stored, ['source_id' => 0])));
    }
}
