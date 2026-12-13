<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

/**
 * Prevent the recycle bin from parsing server fields as HTML (GHSA-r298-6mxv-j9hc).
 * The JavaScript regression suite verifies that labels, paths, dates and authors
 * reach text nodes and that checkbox labels use a plain attribute value.
 */
class RecycleBinRendererEscapingTest extends TestCase
{
    /** Ensure the renderer stays on the text-only DOM path. */
    public function testRendererDoesNotParseHtml(): void
    {
        $path = __DIR__ . '/../../app/pages/utilities.deletion.js.php';
        self::assertFileExists($path, 'utilities.deletion.js.php not found');
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertDoesNotMatchRegularExpression(
            '/\.\s*(?:(?:innerHTML|outerHTML)\s*\+?=|(?:html|insertAdjacentHTML)\s*\()/',
            $content,
            'Recycle bin rows must render server values through text-only DOM methods'
        );
    }
}
