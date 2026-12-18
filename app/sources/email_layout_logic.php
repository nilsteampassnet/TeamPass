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
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * @file      email_layout_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * The single layout shared by every email TeamPass sends, kept free of any database or
 * session access so it can be unit-tested. emailBody() in main.functions.php resolves the
 * context (language, instance URL) and delegates here.
 */

if (function_exists('emailLayoutTitle') === false) {
    /**
     * Turns a subject into the title shown at the top of the message.
     *
     * The product prefix some subjects carry is dropped: the header already names TeamPass.
     *
     * @param string $subject Subject of the message, possibly entity-encoded
     *
     * @return string Plain text, not escaped
     */
    function emailLayoutTitle(string $subject): string
    {
        $subject = html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/^\s*(\[teampass\]|teampass\s*[-:–—])\s*/iu', '', $subject));
    }
}

if (function_exists('emailLayoutRender') === false) {
    /**
     * Wraps the content of an email in the common layout.
     *
     * @param string $content     HTML content, already sanitized by the caller
     * @param string $subject     Subject, used as the title of the message
     * @param string $footer      Automatic-message notice, plain text
     * @param string $instanceUrl URL of the TeamPass instance, ignored unless http(s)
     *
     * @return string Complete HTML document
     */
    function emailLayoutRender(string $content, string $subject = '', string $footer = '', string $instanceUrl = ''): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $title = emailLayoutTitle($subject);
        $titleHtml = $title === '' ? '' : '<h1 class="tp-title" style="margin:0 0 20px;font-size:23px;line-height:1.3;color:#2f5597;">'
            . $escape($title) . '</h1>';

        $footerHtml = $footer === '' ? '' : $escape(html_entity_decode($footer, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('~^https?://~i', $instanceUrl) === 1) {
            $label = rtrim((string) preg_replace('~^https?://~i', '', $instanceUrl), '/');
            $footerHtml .= ($footerHtml === '' ? '' : '<br>')
                . '<a href="' . $escape($instanceUrl) . '" style="color:#1a5fb4;">' . $escape($label) . '</a>';
        }
        if ($footerHtml !== '') {
            $footerHtml = '<tr><td class="tp-footer" style="padding:18px 28px;border-top:1px solid #d3d9e4;font-size:12px;line-height:1.6;color:#5f6672;">'
                . $footerHtml . '</td></tr>';
        }

        // Inline styles carry the light rendering; the style block only refines the content of
        // the body strings and adapts the card to a dark mail client.
        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark">'
            . '<title>' . $escape($title === '' ? 'TeamPass' : $title) . '</title>'
            . '<style type="text/css">'
            . 'p{margin:0 0 14px;}ul{margin:0 0 14px;padding-left:20px;}a{color:#1a5fb4;}td{vertical-align:top;}.tp-content table{margin:0 0 14px;border-collapse:collapse;}'
            . '@media (prefers-color-scheme: dark){'
            . '.tp-page{background-color:#2b2b28 !important;}'
            . '.tp-card{background-color:#222421 !important;border-color:#c9d3e6 !important;color:#c3c8d0 !important;}'
            . '.tp-header,.tp-footer{border-color:#5b6f96 !important;}'
            . '.tp-header,.tp-title{color:#8aa9dc !important;}'
            . '.tp-footer{color:#c3c8d0 !important;}'
            . '.tp-card a{color:#8cc8f5 !important;}'
            . '}</style></head>'
            . '<body class="tp-page" style="margin:0;padding:0;background-color:#ffffff;">'
            . '<table role="presentation" class="tp-page" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff">'
            . '<tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" class="tp-card" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" '
            . 'style="width:100%;max-width:600px;border:1px solid #d3d9e4;border-radius:10px;border-collapse:separate;'
            . 'text-align:left;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:#3d4450;">'
            . '<tr><td class="tp-header" style="padding:18px 28px;border-bottom:1px solid #d3d9e4;font-weight:bold;color:#2f5597;">TeamPass</td></tr>'
            . '<tr><td class="tp-content" style="padding:28px 28px 24px;word-break:break-word;">'
            . $titleHtml
            . $content
            . '</td></tr>'
            . $footerHtml
            . '</table></td></tr></table></body></html>';
    }
}
