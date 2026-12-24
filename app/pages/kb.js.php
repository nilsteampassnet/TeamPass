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
 * @file      kb.js.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/../sources/main.functions.php';

loadClasses();
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

if ($session->get('key') === null) {
    die('Hacking attempt...');
}

$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars((string) $request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);

echo $checkUserAccess->caseHandler();
if (
    $checkUserAccess->checkSession() === false
    || $checkUserAccess->userAccessPage('kb') === false
    || !isset($SETTINGS['enable_kb'])
    || (int) $SETTINGS['enable_kb'] !== 1
    || (int) $session->get('user-admin') === 1
) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}
?>

<script type="text/javascript">
    const kbSessionKey = <?php echo json_encode((string) $session->get('key')); ?>;
    const kbTranslations = {
        edition_lock_lost: <?php echo json_encode($lang->get('edition_lock_lost'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
        server_answer_error: <?php echo json_encode($lang->get('server_answer_error')); ?>,
        kb_saved: <?php echo json_encode($lang->get('kb_saved')); ?>,
        kb_deleted: <?php echo json_encode($lang->get('kb_deleted')); ?>,
        kb_delete_confirm: <?php echo json_encode($lang->get('kb_delete_confirm')); ?>,
        kb_no_entries: <?php echo json_encode($lang->get('kb_no_entries')); ?>,
        kb_uncategorized: <?php echo json_encode($lang->get('kb_uncategorized'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        kb_category_article_count: <?php echo json_encode($lang->get('kb_category_article_count'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        kb_category_article_count_one: <?php echo json_encode($lang->get('kb_category_article_count_one'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        kb_direct_link_not_found: <?php echo json_encode($lang->get('kb_direct_link_not_found')); ?>,
        kb_add_entry: <?php echo json_encode($lang->get('kb_add_entry')); ?>,
        kb_edit_entry: <?php echo json_encode($lang->get('kb_edit_entry')); ?>,
        kb_page_subtitle: <?php echo json_encode($lang->get('kb_page_subtitle')); ?>,
        kb_created_by: <?php echo json_encode($lang->get('kb_created_by')); ?>,
        kb_created_on: <?php echo json_encode($lang->get('kb_created_on'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        kb_modified_on: <?php echo json_encode($lang->get('kb_modified_on'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        kb_empty_description: <?php echo json_encode($lang->get('kb_empty_description')); ?>,
        kb_allow_comments: <?php echo json_encode($lang->get('kb_allow_comments')); ?>,
        kb_comments: <?php echo json_encode($lang->get('kb_comments')); ?>,
        kb_no_comments: <?php echo json_encode($lang->get('kb_no_comments')); ?>,
        kb_comments_closed: <?php echo json_encode($lang->get('kb_comments_closed')); ?>,
        kb_comments_disabled: <?php echo json_encode($lang->get('kb_comments_disabled')); ?>,
        kb_add_comment: <?php echo json_encode($lang->get('kb_add_comment')); ?>,
        kb_comment_placeholder: <?php echo json_encode($lang->get('kb_comment_placeholder')); ?>,
        kb_comment_help: <?php echo json_encode($lang->get('kb_comment_help')); ?>,
        kb_comment_added: <?php echo json_encode($lang->get('kb_comment_added')); ?>,
        kb_comment_deleted: <?php echo json_encode($lang->get('kb_comment_deleted')); ?>,
        kb_comment_required: <?php echo json_encode($lang->get('kb_comment_required')); ?>,
        kb_comment_too_long: <?php echo json_encode($lang->get('kb_comment_too_long')); ?>,
        kb_comment_delete_confirm: <?php echo json_encode($lang->get('kb_comment_delete_confirm')); ?>,
        kb_attachment_deleted: <?php echo json_encode($lang->get('kb_attachment_deleted')); ?>,
        kb_attachment_uploaded: <?php echo json_encode($lang->get('kb_attachment_uploaded')); ?>,
        kb_delete_attachment_confirm: <?php echo json_encode($lang->get('kb_delete_attachment_confirm')); ?>,
        kb_save_before_attachments: <?php echo json_encode($lang->get('kb_save_before_attachments')); ?>,
        kb_pending_attachments_after_save: <?php echo json_encode($lang->get('kb_pending_attachments_after_save')); ?>,
        kb_no_attachments: <?php echo json_encode($lang->get('kb_no_attachments')); ?>,
        kb_currently_being_updated: <?php echo json_encode($lang->get('kb_currently_being_updated')); ?>,
        remaining_lock_time: <?php echo json_encode($lang->get('remaining_lock_time')); ?>,
        seconds: <?php echo json_encode($lang->get('seconds')); ?>,
        close: <?php echo json_encode($lang->get('close')); ?>,
        cancel: <?php echo json_encode($lang->get('cancel')); ?>,
        edit: <?php echo json_encode($lang->get('edit')); ?>,
        delete: <?php echo json_encode($lang->get('delete')); ?>,
        open: <?php echo json_encode($lang->get('open')); ?>,
        all_fields_are_required: <?php echo json_encode($lang->get('all_fields_are_required')); ?>,
        search_items_placeholder: <?php echo json_encode($lang->get('kb_search_items_placeholder')); ?>,
        no_data_to_display: <?php echo json_encode($lang->get('no_data_to_display')); ?>,
        select_files: <?php echo json_encode($lang->get('select_files')); ?>,
        start_upload: <?php echo json_encode($lang->get('start_upload')); ?>,
        attached_files: <?php echo json_encode($lang->get('attached_files')); ?>,
        exceeds_maximum_length_of: <?php echo json_encode($lang->get('exceeds_maximum_length_of')); ?>,
        kb_markdown_paste_applied: <?php echo json_encode($lang->get('kb_markdown_paste_applied')); ?>,
        kb_markdown_paste_keep_raw: <?php echo json_encode($lang->get('kb_markdown_paste_keep_raw')); ?>,
        kb_markdown_view_tooltip: <?php echo json_encode($lang->get('kb_markdown_view_tooltip')); ?>,
        kb_markdown_view_lossy: <?php echo json_encode($lang->get('kb_markdown_view_lossy')); ?>,
        kb_markdown_lossy_underline: <?php echo json_encode($lang->get('kb_markdown_lossy_underline')); ?>,
        kb_markdown_lossy_merged_cells: <?php echo json_encode($lang->get('kb_markdown_lossy_merged_cells')); ?>,
        kb_markdown_lossy_image_size: <?php echo json_encode($lang->get('kb_markdown_lossy_image_size')); ?>,
        kb_markdown_lossy_table_header: <?php echo json_encode($lang->get('kb_markdown_lossy_table_header')); ?>,
        kb_markdown_lossy_alignment: <?php echo json_encode($lang->get('kb_markdown_lossy_alignment')); ?>
    };

    const kbEditorOptions = {
        maxDescriptionBytes: 4 * 1024 * 1024,
        imageMaxWidth: <?php echo isset($SETTINGS['upload_imageresize_options']) === true && (int) $SETTINGS['upload_imageresize_options'] === 1 ? max(1, (int) ($SETTINGS['upload_imageresize_width'] ?? 1200)) : 1200; ?>,
        imageMaxHeight: <?php echo isset($SETTINGS['upload_imageresize_options']) === true && (int) $SETTINGS['upload_imageresize_options'] === 1 ? max(1, (int) ($SETTINGS['upload_imageresize_height'] ?? 900)) : 900; ?>,
        imageQuality: <?php echo isset($SETTINGS['upload_imageresize_options']) === true && (int) $SETTINGS['upload_imageresize_options'] === 1 ? max(1, min(100, (int) ($SETTINGS['upload_imageresize_quality'] ?? 82))) / 100 : 0.82; ?>
    };

    const kbMarkdown = createKbMarkdown({
        markdownit: window.markdownit,
        TurndownService: window.TurndownService,
        turndownPluginGfm: window.turndownPluginGfm,
        parseHtml: function(html) {
            // DOMParser documents are inert: no script runs and no image loads.
            return new DOMParser().parseFromString(html, 'text/html');
        }
    });
    // Open Markdown view: {context, originalHtml, initialMarkdown, images, $notice, $source}.
    let kbMarkdownView = null;
    // Ctrl/Cmd+Shift+V on the last keydown: the user asked for a plain paste.
    let kbPlainPasteRequested = false;
    let kbPasteCounter = 0;
    // Paste that "Keep plain text" can still revert, and its toast.
    let kbArmedPasteId = '';
    let kbPasteToast = null;

    const kbDirectId = parseInt($('#kb-direct-id').val(), 10) || 0;
    let kbTable = null;
    const kbCategoryBrowser = createKbCategoryBrowser(kbDecodeHtmlEntities);
    let kbListRequestId = 0;
    let kbLoadedDirectId = false;
    let kbEditionLockInterval = null;
    let kbActiveEditionLockId = 0;
    let kbActiveEditionLeaseId = 0;
    let kbEditionLockLostId = 0;
    let kbEditionVersion = null;
    let kbEditorRequest = 0;
    let cachedKbEditionId = 0;
    let kbRestoreViewerAfterEditionId = 0;

    function kbEncodePayload(payload) {
        return prepareExchangedData(JSON.stringify(payload), 'encode', kbSessionKey, 'kb.queries.php', 'encode', false);
    }

    function kbDecodeResponse(response, actionName) {
        return prepareExchangedData(response, 'decode', kbSessionKey, 'kb.queries.php', actionName, false);
    }

    function kbToastError(message) {
        toastr.remove();
        toastr.error(message || kbTranslations.server_answer_error, '', {
            timeOut: 5000,
            progressBar: true
        });
    }

    function kbToastSuccess(message) {
        toastr.remove();
        toastr.success(message, '', {
            timeOut: 1800,
            progressBar: true
        });
    }

    function kbByteLength(value) {
        return new Blob([(value || '').toString()]).size;
    }

    function kbSanitizeHtml(html) {
        const sanitized = DOMPurify.sanitize(html || '', {
            ALLOWED_TAGS: [
                'a', 'br', 'p', 'div', 'ul', 'ol', 'li', 'blockquote',
                'strong', 'b', 'em', 'i', 'u', 's', 'strike',
                'h2', 'h3', 'h4', 'pre', 'code', 'hr',
                'table', 'thead', 'tbody', 'tr', 'th', 'td',
                'img'
            ],
            ALLOWED_ATTR: ['href', 'target', 'rel', 'src', 'alt', 'width', 'height', 'colspan', 'rowspan', 'align'],
            // Not URLs: without this, ALLOWED_URI_REGEXP is also applied to their values and drops them.
            ADD_URI_SAFE_ATTR: ['width', 'height', 'colspan', 'rowspan', 'align'],
            ADD_DATA_URI_TAGS: ['img'],
            ALLOW_DATA_ATTR: false,
            ALLOWED_URI_REGEXP: /^(?:(?:(?:f|ht)tps?|mailto):|\/|\.\/|\.\.\/|#|\?|data:image\/(?:png|jpe?g|gif|webp);base64,)/i
        });
        const $container = $('<div>').html(sanitized);

        $container.find('a[href]').each(function() {
            const href = ($(this).attr('href') || '').trim();
            if (/^\s*(javascript|data|vbscript):/i.test(href) === true) {
                $(this).replaceWith($(this).text());
                return;
            }
            $(this).attr('target', '_blank').attr('rel', 'noopener noreferrer').addClass('tp-kb-link');
        });
        $container.find('img').each(function() {
            const src = ($(this).attr('src') || '').trim();
            if (/^(data:image\/(?:png|jpe?g|gif|webp);base64,|https?:\/\/)/i.test(src) !== true) {
                $(this).remove();
                return;
            }
            $(this).attr('loading', 'lazy');
        });

        return $container.html();
    }

    function kbEscapeHtml(value) {
        return $('<div>').text(value || '').html();
    }

    function kbBuildSafeLink(label, href) {
        const rawHref = (href || '').toString().trim();
        if (rawHref === '') {
            return kbEscapeHtml(label || '');
        }

        let safeHref = rawHref;
        if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/i.test(rawHref) === true) {
            safeHref = 'mailto:' + rawHref;
        } else if (/^www\./i.test(rawHref) === true) {
            safeHref = 'https://' + rawHref;
        }

        if (/^(https?:\/\/|mailto:)/i.test(safeHref) !== true) {
            return kbEscapeHtml(label || rawHref);
        }

        return '<a class="tp-kb-link" href="' + kbEscapeHtml(safeHref) + '" target="_blank" rel="noopener noreferrer">' +
            kbEscapeHtml(label || rawHref) +
            '</a>';
    }

    function kbLinkifyPlainText(text) {
        const value = (text || '').toString();
        const pattern = /(\[([^\]\n]{1,200})\]\(((?:https?:\/\/|www\.)[^\s)<>]+|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})\)|((?:https?:\/\/|www\.)[^\s<]+|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}))/ig;
        let rendered = '';
        let lastIndex = 0;
        let match = null;

        while ((match = pattern.exec(value)) !== null) {
            const markdownLabel = match[2] || '';
            const markdownHref = match[3] || '';
            let href = markdownHref !== '' ? markdownHref : (match[4] || '');
            let label = markdownLabel !== '' ? markdownLabel : href;
            let trailing = '';

            if (markdownHref === '') {
                const trimmedHref = href.replace(/[.,;:!?\)\]\}>"']+$/g, '');
                trailing = href.substring(trimmedHref.length);
                href = trimmedHref;
                label = href;
            }

            rendered += kbEscapeHtml(value.substring(lastIndex, match.index));
            rendered += kbBuildSafeLink(label, href);
            rendered += kbEscapeHtml(trailing);
            lastIndex = match.index + match[0].length;
        }

        rendered += kbEscapeHtml(value.substring(lastIndex));
        return rendered;
    }

    function kbDecodeHtmlEntities(text) {
        const textarea = document.createElement('textarea');
        textarea.innerHTML = (text || '').toString();
        return textarea.value;
    }

    function kbRichContentLooksLikeHtml(text) {
        return /<(?:a|br|p|div|ul|ol|li|blockquote|strong|b|em|i|u|s|strike|h[1-6]|pre|code|hr|table|thead|tbody|tr|th|td|img)\b/i.test((text || '').toString());
    }

    function kbEscapedRichContentLooksLikeHtml(text) {
        return /&lt;\/?(?:a|br|p|div|ul|ol|li|blockquote|strong|b|em|i|u|s|strike|h[1-6]|pre|code|hr|table|thead|tbody|tr|th|td|img)\b/i.test((text || '').toString());
    }

    function kbDecodeEscapedRichContent(html) {
        const value = (html || '').toString();
        if (kbEscapedRichContentLooksLikeHtml(value) === false) {
            return value;
        }

        // Legacy rows were escaped wholesale: at most <p>/<br> wrappers are real. Any other real
        // element means genuine rich HTML whose escaped text is literal (a code sample, a typed tag).
        if (kbRichContentLooksLikeHtml(value.replace(/<\/?(?:p|br)\b[^>]*>/ig, '')) === true) {
            return value;
        }

        const hasEscapedBlock = /&lt;\/?(?:br|p|div|ul|ol|li|blockquote|h[1-6]|pre|hr|table|thead|tbody|tr|th|td|img)\b/i.test(value);
        let candidate = value;

        if (hasEscapedBlock === true) {
            candidate = candidate
                .replace(/<\/p>\s*<p\b[^>]*>/ig, '\n')
                .replace(/<br\s*\/?>/ig, '\n')
                .replace(/<\/?p\b[^>]*>/ig, '');
        }

        const decoded = kbDecodeHtmlEntities(candidate);
        return kbRichContentLooksLikeHtml(decoded) === true ? decoded : value;
    }

    function kbNormalizeLegacyPlainText(text) {
        return kbDecodeHtmlEntities(text)
            .replace(/<a\s+[^>]*href=(['"])(.*?)\1[^>]*>(.*?)<\/a>/ig, function(match, quote, href, label) {
                const safeHref = kbDecodeHtmlEntities(href || '').trim();
                const safeLabel = kbDecodeHtmlEntities(label || '').replace(/<[^>]*>/g, '').trim();

                if (safeHref === '') {
                    return safeLabel;
                }

                return (safeLabel !== '' && safeLabel !== safeHref ? safeLabel + ' ' : '') + '(' + safeHref + ')';
            })
            .replace(/<br\s*\/?>/ig, '\n')
            .replace(/<\/p>\s*<p[^>]*>/ig, '\n\n')
            .replace(/<\/?p[^>]*>/ig, '\n');
    }

    function kbFormatPlainText(text) {
        const value = kbNormalizeLegacyPlainText(text).replace(/\r\n/g, '\n').replace(/\r/g, '\n').trim();
        if (value === '') {
            return '';
        }

        return value
            .split(/\n{2,}/)
            .map(function(block) {
                const lines = block.split('\n').map(function(line) {
                    return kbLinkifyPlainText(line);
                });
                return '<p>' + lines.join('<br>') + '</p>';
            })
            .join('\n');
    }

    function kbRenderRichContent(html, plainText) {
        const serverHtml = kbDecodeEscapedRichContent((html || '').toString());
        if (kbRichContentLooksLikeHtml(serverHtml) === true) {
            return kbSanitizeHtml(serverHtml);
        }

        const fallbackContent = kbDecodeEscapedRichContent((plainText || serverHtml || '').toString());
        if (kbRichContentLooksLikeHtml(fallbackContent) === true) {
            return kbSanitizeHtml(fallbackContent);
        }

        return kbSanitizeHtml(kbFormatPlainText(fallbackContent));
    }

    function kbDescriptionEditorInitialized() {
        return $('#kb-description').next('.note-editor').length > 0;
    }

    function kbNormalizeEditorContent(html) {
        const sanitized = kbSanitizeHtml(kbMarkdown.clampHtmlHeadings(kbDecodeEscapedRichContent((html || '').toString().trim())));
        const $container = $('<div>').html(sanitized);
        const hasText = $.trim($container.text()) !== '';
        const hasImage = $container.find('img[src]').length > 0;
        const hasTable = $container.find('table').length > 0;
        const hasRule = $container.find('hr').length > 0;

        if (hasText === false && hasImage === false && hasTable === false && hasRule === false) {
            return '';
        }

        return sanitized;
    }

    function kbGetEditorContent() {
        if (kbMarkdownView !== null) {
            return kbMarkdownViewHtml();
        }
        if (kbDescriptionEditorInitialized() === true) {
            return kbNormalizeEditorContent($('#kb-description').summernote('code'));
        }

        return kbNormalizeEditorContent($('#kb-description').val() || '');
    }

    function kbSetEditorContent(html) {
        kbCloseMarkdownView(false);
        kbClosePasteOffer();
        if (kbDescriptionEditorInitialized() === true) {
            $('#kb-description').summernote('code', html || '');
            return;
        }

        $('#kb-description').val(html || '');
    }

    function kbDestroyDescriptionEditor() {
        kbCloseMarkdownView(false);
        kbClosePasteOffer();
        if (kbDescriptionEditorInitialized() === true) {
            $('#kb-description').summernote('destroy');
        }
    }

    function kbResizeImageDataUrl(dataUrl, imageName, callback) {
        const image = new Image();
        image.onload = function() {
            let width = image.width;
            let height = image.height;
            const scale = Math.min(1, kbEditorOptions.imageMaxWidth / width, kbEditorOptions.imageMaxHeight / height);

            width = Math.max(1, Math.round(width * scale));
            height = Math.max(1, Math.round(height * scale));

            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const context = canvas.getContext('2d');
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, width, height);
            context.drawImage(image, 0, 0, width, height);

            callback(canvas.toDataURL('image/jpeg', kbEditorOptions.imageQuality), imageName || '');
        };
        image.onerror = function() {
            kbToastError(kbTranslations.server_answer_error);
        };
        image.src = dataUrl;
    }

    function kbInsertEditorImage(file) {
        if (!file || /^image\/(?:png|jpe?g|gif|webp)$/i.test(file.type || '') !== true) {
            return;
        }

        const reader = new FileReader();
        reader.onload = function(event) {
            kbResizeImageDataUrl(event.target.result, file.name || '', function(dataUrl, imageName) {
                $('#kb-description').summernote('insertImage', dataUrl, function($image) {
                    $image.attr('alt', imageName);
                });
            });
        };
        reader.onerror = function() {
            kbToastError(kbTranslations.server_answer_error);
        };
        reader.readAsDataURL(file);
    }

    function kbInsertEditorImages(files) {
        Array.from(files || []).forEach(function(file) {
            kbInsertEditorImage(file);
        });
    }

    function kbEditable() {
        return $('#kb-description').next('.note-editor').find('.note-editable');
    }

    function kbClipboardHtmlIsFormatted(html) {
        const doc = new DOMParser().parseFromString(html || '', 'text/html');
        return doc.body.querySelector('strong, b, em, i, u, s, h1, h2, h3, h4, h5, h6, ul, ol, table, a[href], blockquote, img, pre') !== null;
    }

    function kbMarkPastedBlocks(html, pasteId) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        Array.from(doc.body.childNodes).forEach(function(node) {
            let block = node;
            if (node.nodeType === Node.TEXT_NODE) {
                if (node.textContent.trim() === '') {
                    node.remove();
                    return;
                }
                block = doc.createElement('p');
                node.replaceWith(block);
                block.appendChild(node);
            }
            if (block.nodeType === Node.ELEMENT_NODE) {
                block.setAttribute('data-tp-kb-paste', pasteId);
            }
        });
        return doc.body.innerHTML;
    }

    function kbHandleEditorPaste(event) {
        const plainRequested = kbPlainPasteRequested;
        kbPlainPasteRequested = false;
        const clipboard = event.originalEvent ? event.originalEvent.clipboardData : null;
        if (!clipboard || plainRequested === true) {
            return;
        }

        const types = Array.from(clipboard.types || []);
        // Images go through Summernote's clipboard module, formatted content through the native paste.
        if (types.indexOf('Files') !== -1
            || (types.indexOf('text/html') !== -1 && kbClipboardHtmlIsFormatted(clipboard.getData('text/html')) === true)) {
            return;
        }

        const text = clipboard.getData('text/plain');
        if (kbMarkdown.looksLikeMarkdown(text) !== true) {
            return;
        }
        const html = kbSanitizeHtml(kbMarkdown.renderMarkdown(text));
        if (html.trim() === '') {
            return;
        }

        event.preventDefault();
        kbPasteCounter += 1;
        const pasteId = String(kbPasteCounter);
        const $description = $('#kb-description');
        // Record the pre-paste state so Ctrl+Z can return to it: typing is not recorded.
        $description.summernote('editor.afterCommand', true);
        const selection = window.getSelection();
        if (selection !== null && selection.isCollapsed === false) {
            // Summernote's pasteHTML inserts at the caret and keeps the selection; a paste replaces it.
            document.execCommand('delete', false);
            $description.summernote('editor.setLastRange');
        }
        $description.summernote('pasteHTML', kbMarkPastedBlocks(html, pasteId));
        kbOfferKeepPlainText(pasteId, text);
    }

    function kbOfferKeepPlainText(pasteId, text) {
        kbArmedPasteId = pasteId;
        toastr.remove();
        kbPasteToast = toastr.info(
            '<div>' + kbEscapeHtml(kbTranslations.kb_markdown_paste_applied) + '</div>' +
            '<button type="button" class="btn btn-sm btn-light mt-2 tp-kb-keep-plain-text">' +
            kbEscapeHtml(kbTranslations.kb_markdown_paste_keep_raw) + '</button>',
            '',
            {
                timeOut: 10000,
                extendedTimeOut: 4000,
                closeButton: true,
                tapToDismiss: false,
                // toastr.remove() does not reset its duplicate tracker: a second paste would get no toast.
                preventDuplicates: false,
                onHidden: function() {
                    kbDisarmPaste(pasteId);
                }
            }
        );
        kbPasteToast.find('.tp-kb-keep-plain-text').on('click', function() {
            kbKeepPastedTextPlain(pasteId, text);
        });
    }

    function kbClosePasteOffer() {
        if (kbArmedPasteId !== '') {
            kbDisarmPaste(kbArmedPasteId);
        }
        if (kbPasteToast !== null) {
            // Forced: toastr keeps a toast holding the focus, such as its clicked button.
            toastr.clear(kbPasteToast, {force: true});
            kbPasteToast = null;
        }
    }

    function kbDisarmPaste(pasteId) {
        kbEditable().find('[data-tp-kb-paste="' + pasteId + '"]').removeAttr('data-tp-kb-paste');
        if (kbArmedPasteId === pasteId) {
            kbArmedPasteId = '';
        }
    }

    function kbKeepPastedTextPlain(pasteId, text) {
        const $blocks = kbEditable().find('[data-tp-kb-paste="' + pasteId + '"]');
        const stillArmed = kbArmedPasteId === pasteId;
        kbClosePasteOffer();
        if (stillArmed === false || $blocks.length === 0) {
            return;
        }
        $blocks.first().before(kbMarkdown.plainTextToHtml(text));
        $blocks.remove();
        $('#kb-description').summernote('editor.afterCommand');
    }

    function kbHandleEditorKeydown(event) {
        const key = (event.key || '').toString();
        kbPlainPasteRequested = (event.ctrlKey === true || event.metaKey === true) && event.shiftKey === true && key.toLowerCase() === 'v';
        // Any edit after the paste makes "Keep plain text" unsafe: it would drop that edit.
        if (kbArmedPasteId !== '' && /^(Shift|Control|Alt|Meta|CapsLock|Escape|Arrow\w+|Home|End|PageUp|PageDown)$/.test(key) === false) {
            kbClosePasteOffer();
        }
    }

    function kbMarkdownButton(context) {
        return $.summernote.ui.button({
            className: 'btn-kb-markdown note-codeview-keep',
            contents: '<i class="tp-kb-markdown-icon fa-markdown"></i>',
            tooltip: kbTranslations.kb_markdown_view_tooltip,
            click: function() {
                if (kbMarkdownView === null) {
                    kbOpenMarkdownView(context);
                } else {
                    kbCloseMarkdownView(true);
                }
            }
        }).render();
    }

    function kbOpenMarkdownView(context) {
        kbClosePasteOffer();
        if (context.invoke('codeview.isActivated') === true) {
            context.invoke('codeview.deactivate');
        }

        const layout = context.layoutInfo;
        const originalHtml = kbNormalizeEditorContent(context.invoke('code'));
        const converted = kbMarkdown.htmlToMarkdown(originalHtml);
        const $notice = $('<div class="tp-kb-markdown-notice small text-muted"></div>');
        const $source = $('<textarea class="form-control tp-kb-markdown-source" spellcheck="false"></textarea>');

        if (converted.lossy.length > 0) {
            $notice.text(kbTranslations.kb_markdown_view_lossy.replace('#elements#', converted.lossy.map(function(kind) {
                return kbTranslations['kb_markdown_lossy_' + kind] || kind;
            }).join(', ')));
        } else {
            $notice.addClass('hidden');
        }
        $source.val(converted.markdown)
            .css('height', Math.max(layout.editingArea.outerHeight(), 200) + 'px')
            .on('dragover drop', function(event) {
                // A dropped file would make the browser navigate away from the form.
                const transfer = event.originalEvent ? event.originalEvent.dataTransfer : null;
                if (transfer && Array.from(transfer.types || []).indexOf('Files') !== -1) {
                    event.preventDefault();
                }
            });

        layout.editingArea.addClass('hidden').after($notice, $source);
        layout.statusbar.addClass('hidden');
        context.invoke('toolbar.deactivate');
        $.summernote.ui.toggleBtn(layout.toolbar.find('.btn-codeview'), false);
        $.summernote.ui.toggleBtnActive(layout.toolbar.find('.btn-kb-markdown'), true);

        kbMarkdownView = {
            context: context,
            originalHtml: originalHtml,
            initialMarkdown: converted.markdown,
            images: converted.images,
            $notice: $notice,
            $source: $source
        };
        $source.trigger('focus');
    }

    function kbMarkdownViewHtml() {
        const markdown = kbMarkdownView.$source.val();
        // Untouched: give back the exact original, so the view loses nothing.
        if (markdown === kbMarkdownView.initialMarkdown) {
            return kbMarkdownView.originalHtml;
        }
        return kbNormalizeEditorContent(kbMarkdown.renderMarkdown(kbMarkdown.restoreImages(markdown, kbMarkdownView.images)));
    }

    function kbCloseMarkdownView(applyChanges) {
        if (kbMarkdownView === null) {
            return;
        }
        const view = kbMarkdownView;
        const html = applyChanges === true ? kbMarkdownViewHtml() : null;
        const layout = view.context.layoutInfo;
        kbMarkdownView = null;

        view.$notice.remove();
        view.$source.remove();
        layout.editingArea.removeClass('hidden');
        layout.statusbar.removeClass('hidden');
        // true: also re-enable </>, which shares the note-codeview-keep class with this button.
        view.context.invoke('toolbar.activate', true);
        $.summernote.ui.toggleBtnActive(layout.toolbar.find('.btn-kb-markdown'), false);

        if (html !== null) {
            $('#kb-description').summernote('code', html);
            $('#kb-description').summernote('editor.afterCommand', true);
        }
    }

    function kbEditorKeyMap() {
        // h1, h5 and h6 are outside the KB allowlists: map their shortcuts to the nearest allowed level.
        // Summernote merges options shallowly, so the whole map is passed.
        return $.extend(true, {}, $.summernote.options.keyMap, {
            pc: {'CTRL+NUM1': 'formatH2', 'CTRL+NUM5': 'formatH4', 'CTRL+NUM6': 'formatH4'},
            mac: {'CMD+NUM1': 'formatH2', 'CMD+NUM5': 'formatH4', 'CMD+NUM6': 'formatH4'}
        });
    }

    function kbInitDescriptionEditor(html) {
        kbDestroyDescriptionEditor();
        const $description = $('#kb-description');

        $description.val('');
        $description.summernote({
            height: 360,
            toolbar: [
                ['style', ['style']],
                ['font', ['bold', 'italic', 'underline', 'strikethrough', 'clear']],
                ['para', ['ul', 'ol', 'paragraph']],
                ['insert', ['link', 'picture', 'hr', 'table']],
                ['view', ['codeview', 'kbMarkdown']]
            ],
            buttons: {
                kbMarkdown: kbMarkdownButton
            },
            keyMap: kbEditorKeyMap(),
            styleTags: ['p', 'blockquote', 'pre', 'h2', 'h3', 'h4'],
            codeviewFilter: true,
            codeviewIframeFilter: true,
            callbacks: {
                onImageUpload: function(files) {
                    kbInsertEditorImages(files);
                },
                onPaste: kbHandleEditorPaste,
                onKeydown: kbHandleEditorKeydown,
                onBeforeCommand: kbClosePasteOffer
            }
        });
        kbSetEditorContent(html || '');
        $('#kb-editor-card .btn-light').addClass('btn-secondary').removeClass('btn-light');
    }

    function kbFormatBytes(bytes) {
        const size = parseInt(bytes || 0, 10);
        if (!Number.isFinite(size) || size <= 0) {
            return '';
        }

        const units = ['B', 'KB', 'MB', 'GB'];
        let value = size;
        let unitIndex = 0;
        while (value >= 1024 && unitIndex < units.length - 1) {
            value /= 1024;
            unitIndex += 1;
        }

        return value.toFixed(value >= 10 || unitIndex === 0 ? 0 : 1) + ' ' + units[unitIndex];
    }

    function kbGetSelectedFiles() {
        const input = $('#kb-attachments-input')[0];
        if (!input || !input.files) {
            return [];
        }

        return Array.from(input.files);
    }

    function kbHasPendingAttachments() {
        return kbGetSelectedFiles().length > 0;
    }

    function kbRefreshAttachmentsHelp() {
        const kbId = parseInt($('#kb-id').val(), 10) || 0;
        const helpText = kbHasPendingAttachments() === true && kbId === 0
            ? kbTranslations.kb_pending_attachments_after_save
            : kbTranslations.kb_save_before_attachments;

        $('#kb-attachments-help').text(helpText);
    }

    function kbResetForm() {
        kbEditionVersion = null;
        $('#kb-id').val('0');
        $('#kb-label').val('');
        $('#kb-category').val('');
        kbSetEditorContent('');
        $('#kb-anyone-can-modify').prop('checked', false);
        $('#kb-allow-comments').prop('checked', false);
        $('#kb-associated-items').empty().trigger('change');
        $('#kb-editor-title').text(kbTranslations.kb_add_entry);
        $('#kb-editor-attachments-list').html('<div class="text-muted">' + DOMPurify.sanitize(kbTranslations.kb_no_attachments) + '</div>');
        $('#kb-attachments-input').val('');
        $('.custom-file-label[for="kb-attachments-input"]').text(kbTranslations.select_files);
        kbRefreshAttachmentsHelp();
    }

    function kbBuildLockMessage(delay, baseMessage) {
        let message = baseMessage || kbTranslations.kb_currently_being_updated || kbTranslations.server_answer_error;
        const remainingDelay = parseInt(delay, 10);

        if (Number.isFinite(remainingDelay) === true && remainingDelay > 0) {
            message += '<br>' + kbTranslations.remaining_lock_time + ' : ' + remainingDelay + ' ' + kbTranslations.seconds;
        }

        return message;
    }

    function kbToastEditionLocked(data) {
        const lockData = data || {};
        kbToastError(kbBuildLockMessage(lockData.edition_locked_delay, lockData.message));
    }

    function kbStopEditionLockHeartbeat() {
        if (kbEditionLockInterval !== null) {
            clearInterval(kbEditionLockInterval);
            kbEditionLockInterval = null;
        }
    }

    function kbClearLocalEditionLock(kbId) {
        kbId = parseInt(kbId, 10) || 0;
        if (!kbId) {
            return;
        }

        if (window.tpLockedKbs) {
            delete window.tpLockedKbs[kbId];
        }
        if (typeof window.tpWsRemoveKbEditionLock === 'function') {
            window.tpWsRemoveKbEditionLock(kbId);
        }
        if (typeof window.tpWsRemoveKbEditionLockDetail === 'function') {
            window.tpWsRemoveKbEditionLockDetail(kbId);
        }
    }

    function kbRenewEditionLock(kbId, timer) {
        kbId = parseInt(kbId, 10) || 0;
        if (!kbId) {
            return;
        }

        $.post(
            'sources/kb.queries.php',
            {
                type: 'handle_kb_edition_lock',
                data: kbEncodePayload({kb_id: kbId, action: 'renew_lock', edition_lease_id: kbActiveEditionLeaseId}),
                key: kbSessionKey
            },
            function(response) {
                if (kbEditionLockInterval !== timer) return;
                const data = kbDecodeResponse(response, 'handle_kb_edition_lock');
                if (data?.edition_lock_lost === true) kbMarkEditionLockLost(kbId);
            }
        );
    }

    function kbStartEditionLockHeartbeat(kbId, leaseId) {
        kbId = parseInt(kbId, 10) || 0;
        kbStopEditionLockHeartbeat();
        if (!kbId) {
            kbActiveEditionLockId = 0;
            kbActiveEditionLeaseId = 0;
            return;
        }

        kbActiveEditionLockId = kbId;
        kbActiveEditionLeaseId = Number(leaseId) || 0;
        kbEditionLockLostId = 0;
        const timer = setInterval(function() {
            kbRenewEditionLock(kbId, timer);
        }, 10000);
        kbEditionLockInterval = timer;
    }

    function kbMarkEditionLockLost(kbId) {
        if (kbEditionLockLostId === kbId) return;
        kbEditionLockLostId = kbId;
        kbStopEditionLockHeartbeat();
        kbActiveEditionLockId = 0;
        kbActiveEditionLeaseId = 0;
        kbToastError(kbTranslations.edition_lock_lost);
    }

    function kbSendEditionLockRelease(kbId, leaseId, keepalive) {
        const request = {
            type: 'handle_kb_edition_lock',
            data: kbEncodePayload({kb_id: kbId, action: 'release_lock', edition_lease_id: leaseId}),
            key: kbSessionKey
        };
        if (!keepalive) {
            $.post('sources/kb.queries.php', request);
            return;
        }
        const headers = {};
        if (typeof CSRFP !== 'undefined') {
            headers[CSRFP.CSRFP_TOKEN] = CSRFP._getAuthKey();
        }
        fetch('sources/kb.queries.php', {method: 'POST', headers: headers, body: new URLSearchParams(request), keepalive: true})
            .catch(function() {});
    }

    function kbReleaseEditionLock(kbId, keepalive = false) {
        kbId = parseInt(kbId, 10) || 0;
        if (!kbId || kbId !== kbActiveEditionLockId) {
            return;
        }
        const leaseId = kbActiveEditionLeaseId;
        kbStopEditionLockHeartbeat();
        kbActiveEditionLockId = 0;
        kbActiveEditionLeaseId = 0;
        kbSendEditionLockRelease(kbId, leaseId, keepalive);
        kbClearLocalEditionLock(kbId);
    }

    function kbStopConsultationPresence(kbId) {
        if (typeof window.tpWsStopKbView === 'function') {
            window.tpWsStopKbView(kbId);
        }
    }

    function kbHideEditor(releaseLock) {
        kbEditorRequest++;
        const shouldReleaseLock = releaseLock !== false;
        const currentKbId = parseInt($('#kb-id').val(), 10) || kbActiveEditionLockId || 0;

        if (shouldReleaseLock === true) {
            kbReleaseEditionLock(currentKbId);
        } else {
            kbStopEditionLockHeartbeat();
            if (kbActiveEditionLockId === currentKbId) {
                kbActiveEditionLockId = 0;
                kbActiveEditionLeaseId = 0;
            }
            kbClearLocalEditionLock(currentKbId);
        }

        kbDestroyDescriptionEditor();
        kbResetForm();
        $('#kb-editor-card').addClass('hidden');
    }

    function kbHideViewer() {
        const currentKbId = parseInt($('#kb-viewer-card').data('id'), 10) || 0;
        if (currentKbId > 0) {
            kbStopConsultationPresence(currentKbId);
            if (typeof window.tpWsRemoveKbEditionLockDetail === 'function') {
                window.tpWsRemoveKbEditionLockDetail(currentKbId);
            }
            if (typeof window.tpWsRemoveKbViewDetail === 'function') {
                window.tpWsRemoveKbViewDetail(currentKbId);
            }
        }

        $('#kb-viewer-card').addClass('hidden');
        $('#kb-viewer-card').data('id', 0);
        $('#button-kb-edit-from-view').addClass('hidden').data('id', 0);
        $('#button-kb-delete-from-view').addClass('hidden').data('id', 0);
        $('#kb-viewer-title').text('');
        $('#kb-viewer-category').text('');
        $('#kb-viewer-author').text('');
        $('#kb-viewer-created').empty().addClass('hidden');
        $('#kb-viewer-updated').empty().addClass('hidden');
        $('#kb-viewer-comments-badge').addClass('hidden').text('');
        $('#kb-viewer-description').html('');
        $('#kb-viewer-comments-count').text('0');
        $('#kb-viewer-comments-list').html('');
        $('#kb-viewer-comments-zone').addClass('hidden');
        $('#kb-viewer-comments-disabled').addClass('hidden');
        $('#kb-viewer-comment-form').addClass('hidden');
        $('#kb-comment-text').val('');
    }

    function kbRestoreViewerAfterEdition() {
        const kbId = kbRestoreViewerAfterEditionId;
        kbRestoreViewerAfterEditionId = 0;

        if (kbId > 0) {
            kbOpenViewer(kbId);
        }
    }

    function kbCancelEditor() {
        const kbIdToRestore = kbRestoreViewerAfterEditionId;
        kbRestoreViewerAfterEditionId = 0;

        kbHideEditor();

        if (kbIdToRestore > 0) {
            kbOpenViewer(kbIdToRestore);
        }
    }

    function kbAttachmentDownloadUrl(attachmentId) {
        return 'sources/kb.queries.php?type=download_attachment&attachment_id=' + encodeURIComponent(attachmentId) + '&key=' + encodeURIComponent(kbSessionKey);
    }

    function kbRenderAssociatedItems(items) {
        const $zone = $('#kb-viewer-items-zone');
        const $container = $('#kb-viewer-items');
        $container.html('');

        if (!Array.isArray(items) || items.length === 0) {
            $zone.addClass('hidden');
            return;
        }

        items.forEach(function(item) {
            const safeLink = DOMPurify.sanitize(item.link || '#', {USE_PROFILES: {html: false}});
            $container.append($('<a>', {
                class: 'badge badge-primary tp-kb-associated-item',
                href: safeLink
            }).text(kbDecodeHtmlEntities(item.label)));
        });

        $zone.removeClass('hidden');
    }

    function kbRenderViewerAttachments(attachments) {
        const $zone = $('#kb-viewer-attachments-zone');
        const $container = $('#kb-viewer-attachments');
        $container.html('');

        if (!Array.isArray(attachments) || attachments.length === 0) {
            $zone.addClass('hidden');
            return;
        }

        attachments.forEach(function(attachment) {
            const safeName = DOMPurify.sanitize(attachment.name || '', {USE_PROFILES: {html: false}});
            const safeSize = DOMPurify.sanitize(kbFormatBytes(attachment.size), {USE_PROFILES: {html: false}});
            const safeUrl = DOMPurify.sanitize(kbAttachmentDownloadUrl(attachment.id), {USE_PROFILES: {html: false}});
            $container.append('<a class="badge badge-secondary tp-kb-attachment-item" href="' + safeUrl + '"><i class="fa-solid fa-paperclip mr-1"></i>' + safeName + (safeSize !== '' ? ' (' + safeSize + ')' : '') + '</a>');
        });

        $zone.removeClass('hidden');
    }

    function kbRenderEditorAttachments(attachments) {
        const kbId = parseInt($('#kb-id').val(), 10) || 0;
        const $container = $('#kb-editor-attachments-list');
        $container.html('');

        if (!kbId) {
            $container.html('<div class="text-muted">' + DOMPurify.sanitize(kbHasPendingAttachments() === true ? kbTranslations.kb_pending_attachments_after_save : kbTranslations.kb_save_before_attachments) + '</div>');
            kbRefreshAttachmentsHelp();
            return;
        }

        if (!Array.isArray(attachments) || attachments.length === 0) {
            $container.html('<div class="text-muted">' + DOMPurify.sanitize(kbTranslations.kb_no_attachments) + '</div>');
            kbRefreshAttachmentsHelp();
            return;
        }

        const $list = $('<div class="list-group tp-kb-attachment-list"></div>');
        attachments.forEach(function(attachment) {
            const safeName = DOMPurify.sanitize(attachment.name || '', {USE_PROFILES: {html: false}});
            const safeSize = DOMPurify.sanitize(kbFormatBytes(attachment.size), {USE_PROFILES: {html: false}});
            const safeUrl = DOMPurify.sanitize(kbAttachmentDownloadUrl(attachment.id), {USE_PROFILES: {html: false}});
            const $item = $(
                '<div class="list-group-item d-flex justify-content-between align-items-center">' +
                    '<div><a href="' + safeUrl + '"><i class="fa-solid fa-paperclip mr-1"></i>' + safeName + '</a>' + (safeSize !== '' ? '<small class="text-muted ml-2">' + safeSize + '</small>' : '') + '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger kb-action-delete-attachment" data-id="' + attachment.id + '" data-kb-id="' + kbId + '"><i class="fa-solid fa-trash"></i></button>' +
                '</div>'
            );
            $list.append($item);
        });

        $container.append($list);
        kbRefreshAttachmentsHelp();
    }

    function kbRenderComments(entry) {
        const comments = Array.isArray(entry.comments) ? entry.comments : [];
        const allowComments = parseInt(entry.allow_comments || 0, 10) === 1;
        const canComment = entry.can_comment === true;
        const commentsCount = parseInt(entry.comments_count || comments.length || 0, 10) || 0;
        const $zone = $('#kb-viewer-comments-zone');
        const $list = $('#kb-viewer-comments-list');
        const $disabled = $('#kb-viewer-comments-disabled');
        const $form = $('#kb-viewer-comment-form');
        const $badge = $('#kb-viewer-comments-badge');

        $('#kb-viewer-comments-count').text(String(commentsCount));

        if (commentsCount > 0 || allowComments === true) {
            $badge.text(String(commentsCount) + ' ' + kbTranslations.kb_comments.toLowerCase()).removeClass('hidden');
        } else {
            $badge.addClass('hidden').text('');
        }

        if (comments.length === 0 && allowComments === false) {
            $zone.addClass('hidden');
            $list.html('');
            $disabled.addClass('hidden');
            $form.addClass('hidden');
            return;
        }

        $zone.removeClass('hidden');
        $list.html('');

        if (comments.length === 0) {
            $list.html('<div class="text-muted small">' + DOMPurify.sanitize(kbTranslations.kb_no_comments) + '</div>');
        } else {
            comments.forEach(function(comment) {
                const safeAuthor = DOMPurify.sanitize(comment.author || '', {USE_PROFILES: {html: false}});
                const safeDate = DOMPurify.sanitize(comment.created_at_label || '', {USE_PROFILES: {html: false}});
                const safeBody = kbRenderRichContent(comment.content_html || '', comment.content || '');
                const deleteButton = comment.can_delete === true
                    ? '<button type="button" class="btn btn-sm btn-outline-danger kb-action-delete-comment" data-id="' + comment.id + '" data-kb-id="' + entry.id + '" title="' + kbTranslations.delete + '"><i class="fa-solid fa-trash"></i></button>'
                    : '';

                $list.append(
                    '<div class="tp-kb-comment">' +
                        '<div class="tp-kb-comment-header">' +
                            '<div class="tp-kb-comment-meta">' +
                                '<span class="tp-kb-comment-author">' + safeAuthor + '</span>' +
                                (safeDate !== '' ? '<small class="text-muted tp-kb-comment-date">- ' + safeDate + '</small>' : '') +
                            '</div>' +
                            deleteButton +
                        '</div>' +
                        '<div class="tp-kb-comment-body tp-kb-content">' + safeBody + '</div>' +
                    '</div>'
                );
            });
        }

        if (allowComments === true && canComment === true) {
            $form.removeClass('hidden');
            $disabled.addClass('hidden');
        } else {
            $form.addClass('hidden');
            if (comments.length > 0) {
                $disabled.removeClass('hidden');
            } else {
                $disabled.addClass('hidden');
            }
        }
    }

    /** Render a known article date without interpreting a formatted label as HTML. */
    function kbArticleDateHtml(entry, kind, compact) {
        const timestamp = entry[kind + '_at'];
        const label = entry[kind + (compact ? '_date_label' : '_at_label')];
        if (!Number.isSafeInteger(timestamp) || timestamp <= 0 || !label) {
            return '';
        }
        const template = kind === 'updated' ? kbTranslations.kb_modified_on : kbTranslations.kb_created_on;
        const fullText = template.replace('%s', entry[kind + '_at_label'] || label);
        return '<time datetime="' + kbEscapeHtml(entry[kind + '_at_iso']) + '" title="' + kbEscapeHtml(fullText) +
            '" aria-label="' + kbEscapeHtml(fullText) + '">' +
            kbEscapeHtml(template.replace('%s', label)) + '</time>';
    }

    function kbRenderViewer(entry) {
        const commentsCount = parseInt(entry.comments_count || 0, 10) || 0;
        const entryId = parseInt(entry.id || 0, 10) || 0;
        $('#kb-viewer-title').text(kbDecodeHtmlEntities(entry.label));
        $('#kb-viewer-category').text(kbDecodeHtmlEntities(entry.category));
        $('#kb-viewer-author').text(kbTranslations.kb_created_by + ' ' + (entry.author || ''));
        const createdDate = kbArticleDateHtml(entry, 'created', false);
        $('#kb-viewer-created').html(createdDate).toggleClass('hidden', createdDate === '');
        const updatedDate = kbArticleDateHtml(entry, 'updated', false);
        $('#kb-viewer-updated').html(updatedDate).toggleClass('hidden', updatedDate === '');
        $('#kb-viewer-description').html(entry.description_html || entry.description ? kbRenderRichContent(entry.description_html || '', entry.description || '') : DOMPurify.sanitize(kbTranslations.kb_empty_description));
        kbRenderAssociatedItems(entry.associated_items || []);
        kbRenderViewerAttachments(entry.attachments || []);
        kbRenderComments(entry);
        $('#kb-viewer-card').data('id', entryId);
        if (commentsCount > 0 || parseInt(entry.allow_comments || 0, 10) === 1) {
            $('#kb-viewer-comments-badge').text(String(commentsCount) + ' ' + kbTranslations.kb_comments.toLowerCase()).removeClass('hidden');
        } else {
            $('#kb-viewer-comments-badge').addClass('hidden').text('');
        }

        if (entry.can_edit === true) {
            $('#button-kb-edit-from-view').removeClass('hidden').data('id', entry.id);
        } else {
            $('#button-kb-edit-from-view').addClass('hidden').data('id', 0);
        }

        if (entry.can_delete === true) {
            $('#button-kb-delete-from-view').removeClass('hidden').data('id', entry.id);
        } else {
            $('#button-kb-delete-from-view').addClass('hidden').data('id', 0);
        }

        $('#kb-viewer-card').removeClass('hidden');

        if (entryId > 0 && window.tpLockedKbs && window.tpLockedKbs[entryId] && typeof window.tpWsShowKbEditionLockDetail === 'function') {
            window.tpWsShowKbEditionLockDetail(entryId, window.tpLockedKbs[entryId]);
        }
        if (entryId > 0 && window.tpViewingKbs && window.tpViewingKbs[entryId] && typeof window.tpWsSetKbViewers === 'function') {
            window.tpWsSetKbViewers(entryId, window.tpViewingKbs[entryId]);
        }
    }

    function kbOpenViewer(id) {
        if (!id || id < 1) {
            return;
        }

        kbRestoreViewerAfterEditionId = 0;

        const previousKbId = parseInt($('#kb-viewer-card').data('id'), 10) || 0;
        if (previousKbId > 0 && previousKbId !== parseInt(id, 10)) {
            kbStopConsultationPresence(previousKbId);
        }

        $.post(
            'sources/kb.queries.php',
            {
                type: 'get_kb',
                data: kbEncodePayload({id: id, log_view: 1}),
                key: kbSessionKey
            },
            function(response) {
                const data = kbDecodeResponse(response, 'get_kb');
                if (data.error === true) {
                    kbToastError(data.message || kbTranslations.kb_direct_link_not_found);
                    return;
                }

                kbHideEditor();
                const entry = data.entry || {};
                kbRenderViewer(entry);
                if (typeof window.tpWsStartKbView === 'function') {
                    window.tpWsStartKbView(parseInt(entry.id || id, 10) || 0);
                }
                kbLoadedDirectId = true;
            }
        ).fail(function() {
            kbToastError(kbTranslations.server_answer_error);
        });
    }

    function kbFillEditor(entry) {
        kbResetForm();
        kbEditionVersion = entry.edition_version || null;
        $('#kb-id').val(String(entry.id || 0));
        $('#kb-label').val(kbDecodeHtmlEntities(entry.label));
        $('#kb-category').val(kbDecodeHtmlEntities(entry.category));
        kbInitDescriptionEditor(entry.description_html || kbFormatPlainText(entry.description || ''));
        $('#kb-anyone-can-modify').prop('checked', parseInt(entry.anyone_can_modify || 0, 10) === 1);
        $('#kb-allow-comments').prop('checked', parseInt(entry.allow_comments || 0, 10) === 1);
        $('#kb-editor-title').text((entry.id || 0) > 0 ? kbTranslations.kb_edit_entry : kbTranslations.kb_add_entry);

        if (Array.isArray(entry.associated_items)) {
            entry.associated_items.forEach(function(item) {
                const option = new Option(kbDecodeHtmlEntities(item.label), item.id, true, true);
                $('#kb-associated-items').append(option);
            });
        }
        $('#kb-associated-items').trigger('change');
        kbRenderEditorAttachments(entry.attachments || []);
    }

    function kbOpenEditor(id) {
        id = parseInt(id, 10) || 0;
        const editorRequest = ++kbEditorRequest;
        if (kbActiveEditionLockId > 0 && kbActiveEditionLockId !== id) {
            kbReleaseEditionLock(kbActiveEditionLockId);
        }

        const currentViewerId = parseInt($('#kb-viewer-card').data('id'), 10) || 0;
        const viewerIsVisible = $('#kb-viewer-card').hasClass('hidden') === false;
        kbRestoreViewerAfterEditionId = viewerIsVisible === true && currentViewerId === id ? currentViewerId : 0;

        kbHideViewer();

        if (!id || id < 1) {
            kbResetForm();
            kbInitDescriptionEditor('');
            $('#kb-editor-card').removeClass('hidden');
            return;
        }

        $.post(
            'sources/kb.queries.php',
            {
                type: 'get_kb',
                data: kbEncodePayload({
                    id: id, log_view: 0, lock_for_edit: 1,
                    edition_lease_id: id === kbActiveEditionLockId ? kbActiveEditionLeaseId : 0
                }),
                key: kbSessionKey
            },
            function(response) {
                const data = kbDecodeResponse(response, 'get_kb');
                const leaseId = Number(data.entry?.edition_lease_id) || 0;
                if (editorRequest !== kbEditorRequest) {
                    if (leaseId > 0 && leaseId !== kbActiveEditionLeaseId) {
                        kbSendEditionLockRelease(id, leaseId, true);
                    }
                    return;
                }
                if (data.error === true) {
                    kbToastError(data.message);
                    kbRestoreViewerAfterEdition();
                    return;
                }

                if (data.edition_locked === true) {
                    window.tpBlockedEditKbId = id;
                    kbToastEditionLocked(data);
                    kbRestoreViewerAfterEdition();
                    return;
                }

                kbFillEditor(data.entry || {});
                kbStartEditionLockHeartbeat(id, leaseId);
                kbClearLocalEditionLock(id);
                $('#kb-editor-card').removeClass('hidden');
            }
        ).fail(function() {
            if (editorRequest !== kbEditorRequest) return;
            kbToastError(kbTranslations.server_answer_error);
            kbRestoreViewerAfterEdition();
        });
    }

    function kbDeleteEntry(id) {
        if (!id || id < 1) {
            return;
        }

        launchConfirmDialog(
            '<i class="fa-solid fa-trash mr-2"></i>' + htmlEncode(kbTranslations.delete),
            htmlEncode(kbTranslations.kb_delete_confirm),
            function() {
                $.post(
                    'sources/kb.queries.php',
                    {
                        type: 'delete_kb',
                        data: kbEncodePayload({id: id}),
                        key: kbSessionKey
                    },
                    function(response) {
                        const data = kbDecodeResponse(response, 'delete_kb');
                        if (data.error === true) {
                            if (data.edition_locked === true) {
                                window.tpBlockedEditKbId = id;
                                kbToastEditionLocked(data);
                            } else {
                                kbToastError(data.message);
                            }
                            return;
                        }

                        kbHideViewer();
                        kbHideEditor(false);
                        loadKbList();
                        kbToastSuccess(kbTranslations.kb_deleted);
                    }
                ).fail(function() {
                    kbToastError(kbTranslations.server_answer_error);
                });
            },
            kbTranslations.delete,
            kbTranslations.cancel
        );
    }

    function kbUploadAttachments(kbId, onSuccess) {
        if (!kbId || kbId < 1) {
            kbToastError(kbTranslations.kb_save_before_attachments);
            return;
        }

        const files = kbGetSelectedFiles();
        if (!files.length) {
            kbToastError(kbTranslations.no_data_to_display);
            return;
        }

        const formData = new FormData();
        formData.append('type', 'upload_attachment');
        formData.append('kb_id', kbId);
        formData.append('edition_lease_id', kbActiveEditionLeaseId);
        formData.append('key', kbSessionKey);
        files.forEach(function(file) {
            formData.append('attachments[]', file, file.name);
        });

        $.ajax({
            url: 'sources/kb.queries.php',
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                const data = kbDecodeResponse(response, 'upload_attachment');
                if (data.error === true) {
                    if (data.edition_locked === true) {
                        window.tpBlockedEditKbId = kbId;
                        kbToastEditionLocked(data);
                    } else {
                        kbToastError(data.message);
                    }
                    return;
                }

                $('#kb-attachments-input').val('');
                $('.custom-file-label[for="kb-attachments-input"]').text(kbTranslations.select_files);
                kbRefreshAttachmentsHelp();

                if (data.entry && Array.isArray(data.entry.attachments)) {
                    kbRenderEditorAttachments(data.entry.attachments);
                } else {
                    kbRenderEditorAttachments([]);
                }

                if (typeof onSuccess === 'function') {
                    onSuccess(data);
                    return;
                }

                kbToastSuccess(kbTranslations.kb_attachment_uploaded);
            },
            error: function() {
                kbToastError(kbTranslations.server_answer_error);
            }
        });
    }

    function kbSaveEntry() {
        const kbId = parseInt($('#kb-id').val(), 10) || 0;
        if (kbId > 0 && kbEditionLockLostId === kbId) {
            kbToastError(kbTranslations.edition_lock_lost);
            return false;
        }
        const label = ($('#kb-label').val() || '').toString().trim();
        const category = ($('#kb-category').val() || '').toString().trim();
        const description = kbGetEditorContent();

        if (label === '' || category === '' || description === '') {
            kbToastError(kbTranslations.all_fields_are_required);
            return false;
        }
        if (kbByteLength(description) > kbEditorOptions.maxDescriptionBytes) {
            kbToastError(kbTranslations.exceeds_maximum_length_of + ' ' + kbFormatBytes(kbEditorOptions.maxDescriptionBytes));
            return false;
        }

        const associatedItems = ($('#kb-associated-items').val() || []).map(function(itemId) {
            return parseInt(itemId, 10);
        }).filter(function(itemId) {
            return Number.isInteger(itemId) && itemId > 0;
        });

        const payload = {
            id: kbId,
            edition_version: kbEditionVersion,
            edition_lease_id: kbActiveEditionLeaseId,
            label: DOMPurify.sanitize(label, {USE_PROFILES: {html: false}}),
            category: DOMPurify.sanitize(category, {USE_PROFILES: {html: false}}),
            description: description,
            anyone_can_modify: $('#kb-anyone-can-modify').is(':checked') ? 1 : 0,
            allow_comments: $('#kb-allow-comments').is(':checked') ? 1 : 0,
            associated_items: associatedItems,
            keep_lock_after_save: kbHasPendingAttachments() === true ? 1 : 0
        };

        const submittedEditionTimer = kbEditionLockInterval;
        $.post(
            'sources/kb.queries.php',
            {
                type: 'save_kb',
                data: kbEncodePayload(payload),
                key: kbSessionKey
            },
            function(response) {
                const data = kbDecodeResponse(response, 'save_kb');
                if (data.error === true) {
                    if (data.edition_lock_lost === true && submittedEditionTimer === kbEditionLockInterval &&
                        payload.id === (parseInt($('#kb-id').val(), 10) || 0)) {
                        kbMarkEditionLockLost(payload.id);
                    } else if (data.edition_locked === true) {
                        window.tpBlockedEditKbId = payload.id;
                        kbToastEditionLocked(data);
                    } else {
                        kbToastError(data.message);
                    }
                    return;
                }

                const entryId = parseInt((data.entry && data.entry.id) ? data.entry.id : (data.id || 0), 10) || 0;
                const finalizeSave = function(message, releaseLock) {
                    kbRestoreViewerAfterEditionId = 0;
                    if (releaseLock === true) {
                        kbReleaseEditionLock(entryId);
                    }
                    kbHideEditor(false);
                    loadKbList();
                    if (entryId > 0) {
                        kbOpenViewer(entryId);
                    }
                    kbToastSuccess(message || kbTranslations.kb_saved);
                };

                if (entryId > 0 && kbHasPendingAttachments() === true) {
                    $('#kb-id').val(entryId);
                    kbEditionVersion = data.entry?.edition_version || null;
                    kbStartEditionLockHeartbeat(entryId, data.entry?.edition_lease_id);
                    kbUploadAttachments(entryId, function() {
                        finalizeSave(kbTranslations.kb_attachment_uploaded, true);
                    });
                    return;
                }

                finalizeSave(kbTranslations.kb_saved, false);
            }
        ).fail(function() {
            kbToastError(kbTranslations.server_answer_error);
        });

        return false;
    }

    function kbBuildActions(entry) {
        let html = '<button type="button" class="btn btn-sm btn-default kb-action-view" data-id="' + entry.id + '" title="' + kbEscapeHtml(kbTranslations.open) + '"><i class="fa-solid fa-eye"></i></button>';

        if (entry.can_edit === true) {
            html += '<button type="button" class="btn btn-sm btn-default kb-action-edit" data-id="' + entry.id + '" title="' + kbEscapeHtml(kbTranslations.edit) + '"><i class="fa-solid fa-pen"></i></button>';
        }

        if (entry.can_delete === true) {
            html += '<button type="button" class="btn btn-sm btn-default kb-action-delete" data-id="' + entry.id + '" title="' + kbEscapeHtml(kbTranslations.delete) + '"><i class="fa-solid fa-trash"></i></button>';
        }

        return '<div class="tp-kb-actions-wrap">' + html + '</div>';
    }

    /** Restore collaboration indicators after paging, search, navigation, or live refresh. */
    function kbRestoreListIndicators() {
        newBadges.refresh();
        if (window.tpLockedKbs && typeof window.tpWsShowKbEditionLock === 'function') {
            Object.keys(window.tpLockedKbs).forEach(function(kbId) {
                window.tpWsShowKbEditionLock(parseInt(kbId, 10), window.tpLockedKbs[kbId]);
            });
        }
        if (window.tpViewingKbs && typeof window.tpWsSetKbViewers === 'function') {
            Object.keys(window.tpViewingKbs).forEach(function(kbId) {
                window.tpWsSetKbViewers(parseInt(kbId, 10), window.tpViewingKbs[kbId]);
            });
        }
    }

    /** Keep the displayed title/excerpt searchable and title sorting independent of date metadata. */
    function kbBuildListEntry(entry) {
        const label = kbDecodeHtmlEntities(entry.label);
        const excerpt = entry.description_excerpt || '';
        const commentsCount = parseInt(entry.comments_count || 0, 10) || 0;
        const itemsCount = parseInt(entry.items_count || 0, 10) || 0;
        const metaBadges = [];
        const searchCounts = [];
        if (commentsCount > 0 || parseInt(entry.allow_comments || 0, 10) === 1) {
            metaBadges.push('<span class="badge badge-light border"><i class="fa-solid fa-comments mr-1"></i>' + commentsCount + '</span>');
            searchCounts.push(commentsCount);
        }
        if (itemsCount > 0) {
            metaBadges.push('<span class="badge badge-light border"><i class="fa-solid fa-link mr-1"></i>' + itemsCount + '</span>');
            searchCounts.push(itemsCount);
        }
        const date = kbArticleDateHtml(entry, 'updated', true) || kbArticleDateHtml(entry, 'created', true);
        if (date !== '') {
            metaBadges.push('<span class="tp-kb-list-entry-date">' + date + '</span>');
        }
        return {
            display: '<div class="tp-kb-list-entry" data-kb-id="' + entry.id + '">' +
                '<a href="#" class="kb-action-view tp-kb-list-entry-title" data-id="' + entry.id + '">' + kbEscapeHtml(label) + '</a>' +
                newBadges.html(entry.new_badge_expires_at) +
                (excerpt !== '' ? '<div class="small tp-kb-list-entry-excerpt">' + kbEscapeHtml(excerpt) + '</div>' : '') +
                (metaBadges.length > 0 ? '<div class="tp-kb-list-entry-meta">' + metaBadges.join('') + '</div>' : '') +
                '</div>',
            sort: label,
            // DataTables decodes HTML entities in its search cache. Escape once so literal
            // angle brackets survive that decode and entity fragments never become keywords.
            filter: kbEscapeHtml([label, excerpt].concat(searchCounts).join(' '))
        };
    }

    /** Use the same decoded category for display, sorting and DataTables search. */
    function kbBuildListCategory(entry) {
        const label = kbDecodeHtmlEntities(entry.category) || kbTranslations.kb_uncategorized;
        const escaped = kbEscapeHtml(label);
        return {
            display: '<span class="badge badge-info">' + escaped + '</span>',
            sort: label,
            filter: escaped
        };
    }

    /** Render category navigation and reuse the existing table for the selected articles. */
    function kbRenderBrowser(resetTable) {
        const state = kbCategoryBrowser.getState();
        const overview = state.view === 'categories' && state.selected === null;
        const $grid = $('#kb-categories-grid').empty();
        const categories = kbCategoryBrowser.getCategories();

        categories.forEach(function(category) {
            const label = category.label || kbTranslations.kb_uncategorized;
            const countText = (category.count === 1 ? kbTranslations.kb_category_article_count_one : kbTranslations.kb_category_article_count).replace('%d', category.count);
            const $button = $('<button type="button" class="btn btn-default text-left w-100 h-100 kb-category-card"></button>')
                .attr('data-category-id', category.id)
                .append($('<i class="fa-solid fa-folder-open text-info mr-2" aria-hidden="true"></i>'))
                .append($('<span class="kb-category-name"></span>').text(label))
                .append($('<span class="d-block small text-muted mt-2"></span>').text(countText));
            $grid.append($('<div class="col-12 col-sm-6 col-lg-4 col-xl-3 mb-3"></div>').append($button));
        });

        $('#kb-categories-empty').toggleClass('hidden', categories.length > 0);
        $('#kb-categories-zone').toggleClass('hidden', !overview);
        $('#kb-selected-category-zone').toggleClass('hidden', state.selected === null);
        $('#kb-selected-category-title').text(state.selected ? (state.selected.label || kbTranslations.kb_uncategorized) : '');
        $('#kb-table-zone').toggleClass('hidden', overview);
        $('#button-kb-list-view').toggleClass('btn-primary', state.view === 'list').toggleClass('btn-outline-primary', state.view !== 'list').attr('aria-pressed', state.view === 'list' ? 'true' : 'false');
        $('#button-kb-categories-view').toggleClass('btn-primary', state.view === 'categories').toggleClass('btn-outline-primary', state.view !== 'categories').attr('aria-pressed', state.view === 'categories' ? 'true' : 'false');

        const page = kbTable.page();
        kbTable.clear();
        kbCategoryBrowser.getEntries().forEach(function(entry) {
            const safeAuthor = kbEscapeHtml(entry.author);
            const itemsCount = parseInt(entry.items_count || 0, 10) || 0;

            kbTable.row.add([
                kbBuildListEntry(entry),
                kbBuildListCategory(entry),
                safeAuthor,
                itemsCount,
                kbBuildActions(entry)
            ]);
        });

        if (resetTable === true) {
            kbTable.search('');
        }
        kbTable.draw(resetTable === true);
        // A live deletion may remove the last page. Keep the nearest remaining page visible.
        if (resetTable !== true) {
            const lastPage = Math.max(0, kbTable.page.info().pages - 1);
            kbTable.page(Math.min(page, lastPage)).draw('page');
        }
        if (!overview) {
            kbTable.columns.adjust();
            if (kbTable.responsive) kbTable.responsive.recalc();
        }
    }

    function loadKbList() {
        const requestId = ++kbListRequestId;
        $.post(
            'sources/kb.queries.php',
            {
                type: 'list_kbs',
                data: kbEncodePayload({}),
                key: kbSessionKey
            },
            function(response) {
                if (requestId !== kbListRequestId) return;
                const data = kbDecodeResponse(response, 'list_kbs');
                if (data.error === true) {
                    kbToastError(data.message);
                    return;
                }

                kbCategoryBrowser.refresh(data.entries);
                kbRenderBrowser(false);

                if (kbDirectId > 0 && kbLoadedDirectId === false) {
                    kbOpenViewer(kbDirectId);
                }
            }
        ).fail(function() {
            if (requestId === kbListRequestId) kbToastError(kbTranslations.server_answer_error);
        });
    }

    $(document).ready(function() {
        kbTable = $('#table-kb-list').on('responsive-display.dt', newBadges.refresh).DataTable({
            paging: true,
            pageLength: 25,
            searching: true,
            info: true,
            responsive: true,
            autoWidth: false,
            order: [[0, 'asc']],
            drawCallback: kbRestoreListIndicators,
            language: {
                url: '<?php echo $SETTINGS['cpassman_url']; ?>/includes/language/datatables.<?php echo $session->get('user-language'); ?>.txt'
            },
            columnDefs: [
                {targets: 0, className: 'kb-col-label', type: 'string', render: {_: 'display', sort: 'sort', filter: 'filter', type: 'sort'}},
                {targets: 1, className: 'kb-col-category', width: '160px', type: 'string', render: {_: 'display', sort: 'sort', filter: 'filter', type: 'sort'}},
                {targets: 2, className: 'kb-col-author', width: '140px'},
                {targets: 3, orderable: false, searchable: false, className: 'kb-col-items text-center text-nowrap', width: '80px'},
                {targets: 4, orderable: false, searchable: false, className: 'kb-col-actions text-center text-nowrap', width: '130px'}
            ]
        });

        $(window).on('resize.kbTable', function () {
            kbTable.columns.adjust()
        });

        $('#kb-associated-items').select2({
            width: '100%',
            multiple: true,
            ajax: {
                transport: function(params, success, failure) {
                    $.post(
                        'sources/kb.queries.php',
                        {
                            type: 'search_items',
                            data: kbEncodePayload({term: params.data.term || ''}),
                            key: kbSessionKey
                        },
                        function(response) {
                            const data = kbDecodeResponse(response, 'search_items');
                            success({results: (data.results || []).map(function(item) {
                                return Object.assign({}, item, {text: kbDecodeHtmlEntities(item.text)});
                            })});
                        }
                    ).fail(failure);
                },
                delay: 250,
                processResults: function(data) {
                    return data;
                }
            },
            placeholder: kbTranslations.search_items_placeholder,
            minimumInputLength: 0
        });

        $('#kb-category').autocomplete({
            minLength: 0,
            source: function(request, response) {
                $.post(
                    'sources/kb.queries.php',
                    {
                        type: 'search_categories',
                        data: kbEncodePayload({term: request.term || ''}),
                        key: kbSessionKey
                    },
                    function(result) {
                        const data = kbDecodeResponse(result, 'search_categories');
                        response((data.categories || []).map(kbDecodeHtmlEntities));
                    }
                ).fail(function() {
                    response([]);
                });
            }
        }).focus(function() {
            if ($(this).val() === '') {
                $(this).autocomplete('search', '');
            }
        });

        $('#kb-attachments-input').on('change', function() {
            const files = this.files || [];
            if (!files.length) {
                $('.custom-file-label[for="kb-attachments-input"]').text(kbTranslations.select_files);
                kbRefreshAttachmentsHelp();
                return;
            }

            if (files.length === 1) {
                $('.custom-file-label[for="kb-attachments-input"]').text(files[0].name);
            } else {
                $('.custom-file-label[for="kb-attachments-input"]').text(files.length + ' ' + kbTranslations.attached_files);
            }

            kbRefreshAttachmentsHelp();
        });

        kbRefreshAttachmentsHelp();
        loadKbList();
        if (typeof window.tpWsSubscribeToKb === 'function') {
            window.tpWsSubscribeToKb();
        }

        $('#button-kb-list-view, #button-kb-categories-view, #button-kb-all-categories').on('click', function() {
            kbCategoryBrowser.setView(this.id === 'button-kb-list-view' ? 'list' : 'categories');
            kbRenderBrowser(true);
            if (this.id === 'button-kb-all-categories') $('#button-kb-categories-view').trigger('focus');
        });

        $(document).on('click', '.kb-category-card', function() {
            if (kbCategoryBrowser.select($(this).attr('data-category-id'))) {
                kbRenderBrowser(true);
                // The activated button is replaced by the render. Move focus after the
                // browser finishes its native keyboard activation on that removed node.
                window.requestAnimationFrame(function() {
                    document.getElementById('kb-selected-category-title').focus();
                });
            }
        });

        $('#button-kb-new').on('click', function() {
            kbOpenEditor(0);
        });

        $('#button-kb-cancel').on('click', function() {
            kbCancelEditor();
        });

        $('#button-kb-close-view').on('click', function() {
            kbHideViewer();
        });

        $('#button-kb-edit-from-view').on('click', function() {
            kbOpenEditor(parseInt($(this).data('id'), 10) || 0);
        });

        $('#button-kb-delete-from-view').on('click', function() {
            kbDeleteEntry(parseInt($(this).data('id'), 10) || 0);
        });

        $('#button-kb-upload-attachments').on('click', function() {
            const kbId = parseInt($('#kb-id').val(), 10) || 0;
            if (kbId > 0) {
                kbUploadAttachments(kbId);
                return;
            }

            kbSaveEntry();
        });

        $('#button-kb-save').on('click', function() {
            kbSaveEntry();
        });

        $('#button-kb-comment-save').on('click', function() {
            kbAddComment();
        });

        $(document).on('click', '.kb-action-view', function(event) {
            event.preventDefault();
            kbOpenViewer(parseInt($(this).data('id'), 10) || 0);
        });

        $(document).on('click', '.kb-action-edit', function(event) {
            event.preventDefault();
            kbOpenEditor(parseInt($(this).data('id'), 10) || 0);
        });

        $(document).on('click', '.kb-action-delete', function(event) {
            event.preventDefault();
            kbDeleteEntry(parseInt($(this).data('id'), 10) || 0);
        });

        $(document).on('click', '.kb-action-delete-attachment', function(event) {
            event.preventDefault();
            kbDeleteAttachment(($(this).data('id') || '').toString(), parseInt($(this).data('kb-id'), 10) || 0);
        });

        $(document).on('click', '.kb-action-delete-comment', function(event) {
            event.preventDefault();
            kbDeleteComment(parseInt($(this).data('id'), 10) || 0, parseInt($(this).data('kb-id'), 10) || 0);
        });

        $(document).on('teampass:kb:refresh', function() {
            loadKbList();
        });

        $(document).on('teampass:kb:updated', function(event, data) {
            const kbId = parseInt((data && (data.kb_id || data.id)) || 0, 10) || 0;
            const viewerKbId = parseInt($('#kb-viewer-card').data('id'), 10) || 0;
            const editorKbId = parseInt($('#kb-id').val(), 10) || 0;

            if (kbId > 0 && viewerKbId === kbId && editorKbId !== kbId) {
                kbOpenViewer(kbId);
            }
        });

        $(document).on('teampass:kb:deleted', function(event, data) {
            const kbId = parseInt((data && (data.kb_id || data.id)) || 0, 10) || 0;
            if (!kbId) {
                return;
            }

            if ((parseInt($('#kb-viewer-card').data('id'), 10) || 0) === kbId) {
                kbHideViewer();
            }
            if ((parseInt($('#kb-id').val(), 10) || 0) === kbId) {
                kbHideEditor(false);
            }
        });

        window.addEventListener('pagehide', function(event) {
            kbEditorRequest++;
            cachedKbEditionId = event.persisted ? kbActiveEditionLockId : 0;
            kbReleaseEditionLock(kbActiveEditionLockId, true);
            if (!event.persisted) kbStopConsultationPresence();
        });
        window.addEventListener('pageshow', function(event) {
            if (event.persisted && cachedKbEditionId) {
                kbMarkEditionLockLost(cachedKbEditionId);
                cachedKbEditionId = 0;
            }
        });
    });

    function kbDeleteAttachment(attachmentId, kbId) {
        if (!attachmentId || !kbId) {
            return;
        }

        launchConfirmDialog(
            '<i class="fa-solid fa-trash mr-2"></i>' + htmlEncode(kbTranslations.delete),
            htmlEncode(kbTranslations.kb_delete_attachment_confirm),
            function() {
                $.post(
                    'sources/kb.queries.php',
                    {
                        type: 'delete_attachment',
                        data: kbEncodePayload({attachment_id: attachmentId, kb_id: kbId, edition_lease_id: kbActiveEditionLeaseId}),
                        key: kbSessionKey
                    },
                    function(response) {
                        const data = kbDecodeResponse(response, 'delete_attachment');
                        if (data.error === true) {
                            if (data.edition_locked === true) {
                                window.tpBlockedEditKbId = kbId;
                                kbToastEditionLocked(data);
                            } else {
                                kbToastError(data.message);
                            }
                            return;
                        }

                        kbRenderEditorAttachments((data.entry && data.entry.attachments) ? data.entry.attachments : []);
                        kbToastSuccess(kbTranslations.kb_attachment_deleted);
                    }
                ).fail(function() {
                    kbToastError(kbTranslations.server_answer_error);
                });
            },
            kbTranslations.delete,
            kbTranslations.cancel
        );
    }

    function kbAddComment() {
        const kbId = parseInt($('#kb-viewer-card').data('id'), 10) || 0;
        const comment = ($('#kb-comment-text').val() || '').toString().trim();

        if (!kbId) {
            return;
        }
        if (comment === '') {
            kbToastError(kbTranslations.kb_comment_required);
            return;
        }
        if (comment.length > 3000) {
            kbToastError(kbTranslations.kb_comment_too_long);
            return;
        }

        $.post(
            'sources/kb.queries.php',
            {
                type: 'add_comment',
                data: kbEncodePayload({
                    kb_id: kbId,
                    comment: comment
                }),
                key: kbSessionKey
            },
            function(response) {
                const data = kbDecodeResponse(response, 'add_comment');
                if (data.error === true) {
                    kbToastError(data.message);
                    return;
                }

                $('#kb-comment-text').val('');
                kbRenderViewer(data.entry || {});
                kbToastSuccess(kbTranslations.kb_comment_added);
            }
        ).fail(function() {
            kbToastError(kbTranslations.server_answer_error);
        });
    }

    function kbDeleteComment(commentId, kbId) {
        if (!commentId || !kbId) {
            return;
        }

        launchConfirmDialog(
            '<i class="fa-solid fa-trash mr-2"></i>' + htmlEncode(kbTranslations.delete),
            htmlEncode(kbTranslations.kb_comment_delete_confirm),
            function() {
                $.post(
                    'sources/kb.queries.php',
                    {
                        type: 'delete_comment',
                        data: kbEncodePayload({comment_id: commentId, kb_id: kbId}),
                        key: kbSessionKey
                    },
                    function(response) {
                        const data = kbDecodeResponse(response, 'delete_comment');
                        if (data.error === true) {
                            kbToastError(data.message);
                            return;
                        }

                        kbRenderViewer(data.entry || {});
                        kbToastSuccess(kbTranslations.kb_comment_deleted);
                    }
                ).fail(function() {
                    kbToastError(kbTranslations.server_answer_error);
                });
            },
            kbTranslations.delete,
            kbTranslations.cancel
        );
    }
</script>
