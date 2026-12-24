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
 * @file      kb.queries.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use voku\helper\AntiXSS;
use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;

require_once 'main.functions.php';
require_once __DIR__ . '/logs_filter_logic.php';
require_once __DIR__ . '/kb_dates.php';
require_once __DIR__ . '/new_badge_logic.php';
require_once __DIR__ . '/search.functions.php';

loadClasses('DB');
DB::$encoding = 'utf8mb4';
DB::query('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();
$antiXss = new AntiXSS();

$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars((string) $request->request->get('type', $request->query->get('type', '')), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key', 'SESSION'), null),
    ]
);

echo $checkUserAccess->caseHandler();
if (
    $checkUserAccess->checkSession() === false
    || !isset($SETTINGS['enable_kb'])
    || (int) $SETTINGS['enable_kb'] !== 1
) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$requestType = htmlspecialchars((string) $request->request->get('type', $request->query->get('type', '')), ENT_QUOTES, 'UTF-8');
$adminMaintenanceTypes = ['load_deleted_kbs', 'restore_deleted_kbs', 'purge_deleted_kbs', 'datatables_logs', 'purge_logs'];
if (in_array($requestType, $adminMaintenanceTypes, true) === true) {
    // Only the page level right is checked here: utilities.deletion and utilities.logs are also
    // granted to managers. The administrator only restriction on these maintenance actions is
    // enforced by kbIsAdmin() in each case, which answers with a clean error instead of running
    // error.php (which destroys the session and shows a misleading "session expired" message).
    $requiredPage = in_array($requestType, ['datatables_logs', 'purge_logs'], true) ? 'utilities.logs' : 'utilities.deletion';
    if ($checkUserAccess->userAccessPage($requiredPage) === false) {
        $session->set('system-error_code', ERR_NOT_ALLOWED);
        include TEAMPASS_ROOT . '/public/error.php';
        exit;
    }
} elseif ((int) $session->get('user-admin') === 1 || $checkUserAccess->userAccessPage('kb') === false) {
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

const KB_DESCRIPTION_MAX_BYTES = 4194304;

function kbAccessibleFolders(SessionInterface $session): array
{
    $folders = $session->get('user-accessible_folders');
    if (!is_array($folders)) {
        return [];
    }

    return array_values(array_unique(array_map('intval', $folders)));
}

function kbIsAdmin(SessionInterface $session): bool
{
    return (int) $session->get('user-admin') === 1;
}

function kbBuildAuthorLabel(?string $login): string
{
    return trim((string) $login);
}

function kbCanEdit(array $kb, SessionInterface $session): bool
{
    return (int) ($kb['author_id'] ?? 0) === (int) $session->get('user-id')
        || (int) ($kb['anyone_can_modify'] ?? 0) === 1;
}

function kbCanDelete(array $kb, SessionInterface $session): bool
{
    return (int) ($kb['author_id'] ?? 0) === (int) $session->get('user-id');
}

function kbGenerateToken(): string
{
    try {
        return bin2hex(random_bytes(8));
    } catch (Throwable $exception) {
        return str_replace('.', '', uniqid('kb', true));
    }
}

function kbBuildUniqueMiscIntitule(string $prefix, int $kbId = 0): string
{
    return $prefix . '_' . $kbId . '_' . str_replace('.', '', (string) microtime(true)) . '_' . kbGenerateToken();
}

function kbInsertMiscRow(string $type, string $intitulePrefix, array $payload, int $createdAt, int $kbId = 0): void
{
    $attempt = 0;
    do {
        try {
            DB::insert(
                prefixTable('misc'),
                [
                    'type' => $type,
                    'intitule' => kbBuildUniqueMiscIntitule($intitulePrefix, $kbId),
                    'valeur' => kbMiscEncode($payload),
                    'created_at' => $createdAt,
                ]
            );
            return;
        } catch (Throwable $exception) {
            $attempt++;
            if ($attempt >= 5 || strpos($exception->getMessage(), 'uk_type_intitule') === false) {
                throw $exception;
            }
            usleep(1000);
        }
    } while (true);
}

function kbMiscEncode(array $payload): string
{
    return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
}

function kbMiscDecode(string $payload): array
{
    $decoded = json_decode($payload, true);

    return is_array($decoded) ? $decoded : [];
}

function kbAttachmentBaseDirectory(array $SETTINGS): string
{
    $basePath = trim((string) ($SETTINGS['path_to_files_folder'] ?? ''));
    if ($basePath === '') {
        $basePath = trim((string) ($SETTINGS['path_to_upload_folder'] ?? ''));
    }
    if ($basePath === '') {
        $basePath = defined('TEAMPASS_STORAGE') ? TEAMPASS_STORAGE . '/files' : __DIR__ . '/../../storage/files';
    }

    $dir = rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'kb_attachments';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    return $dir;
}

function kbAttachmentSanitizeFilename(string $filename): string
{
    $filename = basename($filename);
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?? 'file';
    return $filename === '' ? 'file' : $filename;
}

/**
 * Returns a safe MIME type for use in Content-Type headers.
 * Detects the real MIME type from the stored file via mime_content_type()
 * and neutralises any type that could trigger in-browser execution (HTML, JS, SVG…).
 */
function kbSanitizeMimeType(string $storedFilePath): string
{
    $dangerous = [
        'text/html', 'text/javascript', 'application/javascript',
        'application/x-javascript', 'application/xhtml+xml', 'image/svg+xml',
    ];

    $mimeType = is_file($storedFilePath) ? (string) mime_content_type($storedFilePath) : '';
    if ($mimeType === '') {
        return 'application/octet-stream';
    }

    foreach ($dangerous as $pattern) {
        if (stripos($mimeType, $pattern) !== false) {
            return 'application/octet-stream';
        }
    }

    return $mimeType;
}


function kbNormalizeExtensionsList(string $extensions): array
{
    $normalized = [];
    foreach (explode(',', strtolower($extensions)) as $extension) {
        $extension = trim($extension);
        $extension = ltrim($extension, '.');
        if ($extension !== '') {
            $normalized[$extension] = $extension;
        }
    }

    return array_values($normalized);
}

function kbGetAllowedAttachmentExtensions(array $SETTINGS): array
{
    $extensions = [];
    foreach (['upload_docext', 'upload_imagesext', 'upload_pkgext', 'upload_otherext'] as $settingKey) {
        if (isset($SETTINGS[$settingKey]) === true) {
            foreach (kbNormalizeExtensionsList((string) $SETTINGS[$settingKey]) as $extension) {
                $extensions[$extension] = $extension;
            }
        }
    }

    return array_values($extensions);
}

function kbAttachmentExtensionIsAllowed(string $filename, array $SETTINGS): bool
{
    if ((int) ($SETTINGS['upload_all_extensions_file'] ?? 0) === 1) {
        return true;
    }

    $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
    if ($extension === '') {
        return false;
    }

    return in_array($extension, kbGetAllowedAttachmentExtensions($SETTINGS), true);
}

function kbBuildAllowedAttachmentExtensionsLabel(array $SETTINGS): string
{
    $extensions = kbGetAllowedAttachmentExtensions($SETTINGS);
    if (empty($extensions) === true) {
        return '';
    }

    return implode(', ', array_map(static function (string $extension): string {
        return '.' . $extension;
    }, $extensions));
}

function kbAttachmentAcceptAttribute(array $SETTINGS): string
{
    if ((int) ($SETTINGS['upload_all_extensions_file'] ?? 0) === 1) {
        return '';
    }

    $extensions = kbGetAllowedAttachmentExtensions($SETTINGS);
    if (empty($extensions) === true) {
        return '';
    }

    return implode(',', array_map(static function (string $extension): string {
        return '.' . $extension;
    }, $extensions));
}

function kbAttachmentIntitule(int $kbId, string $attachmentId): string
{
    return 'kb_' . $kbId . '_' . $attachmentId;
}

function kbLoadAllAttachmentRows(): array
{
    return DB::query(
        'SELECT increment_id, intitule, valeur, created_at
        FROM ' . prefixTable('misc') . '
        WHERE type = %s
        ORDER BY created_at DESC, increment_id DESC',
        'kb_attachment'
    );
}

function kbLoadAttachmentRowsForKbId(int $kbId): array
{
    $rows = kbLoadAllAttachmentRows();
    $filtered = [];
    foreach ($rows as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        if ((int) ($payload['kb_id'] ?? 0) === $kbId) {
            $filtered[] = $row;
        }
    }

    return $filtered;
}

function kbFindAttachmentRowById(string $attachmentId): ?array
{
    foreach (kbLoadAllAttachmentRows() as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        if ((string) ($payload['attachment_id'] ?? '') === $attachmentId) {
            $row['payload'] = $payload;
            return $row;
        }
    }

    return null;
}

function kbSerializeAttachments(int $kbId): array
{
    $attachments = [];
    foreach (kbLoadAttachmentRowsForKbId($kbId) as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        $attachments[] = [
            'id' => (string) ($payload['attachment_id'] ?? ''),
            'name' => (string) ($payload['original_name'] ?? ''),
            'size' => (int) ($payload['size'] ?? 0),
            'uploaded_at' => (int) ($payload['uploaded_at'] ?? ($row['created_at'] ?? 0)),
        ];
    }

    return $attachments;
}

function kbDeleteAttachmentFileAndRow(array $row, array $SETTINGS): void
{
    $payload = isset($row['payload']) && is_array($row['payload']) ? $row['payload'] : kbMiscDecode((string) ($row['valeur'] ?? ''));
    $directory = kbAttachmentBaseDirectory($SETTINGS);
    $storedName = (string) ($payload['stored_name'] ?? '');
    if ($directory !== '' && $storedName !== '') {
        $filePath = $directory . DIRECTORY_SEPARATOR . $storedName;
        if (is_file($filePath)) {
            unlink($filePath);
        }
    }

    DB::delete(prefixTable('misc'), 'increment_id = %i', (int) $row['increment_id']);
}

function kbPurgeAttachmentsForKbIds(array $kbIds, array $SETTINGS): void
{
    if (empty($kbIds)) {
        return;
    }

    foreach (kbLoadAllAttachmentRows() as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        if (in_array((int) ($payload['kb_id'] ?? 0), $kbIds, true)) {
            kbDeleteAttachmentFileAndRow($row + ['payload' => $payload], $SETTINGS);
        }
    }
}

function kbReassignAttachmentsToKbId(int $oldKbId, int $newKbId): void
{
    if ($oldKbId === $newKbId) {
        return;
    }

    foreach (kbLoadAllAttachmentRows() as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        if ((int) ($payload['kb_id'] ?? 0) !== $oldKbId) {
            continue;
        }

        $payload['kb_id'] = $newKbId;
        $attachmentId = (string) ($payload['attachment_id'] ?? kbGenerateToken());
        DB::update(
            prefixTable('misc'),
            [
                'intitule' => kbAttachmentIntitule($newKbId, $attachmentId),
                'valeur' => kbMiscEncode($payload),
                'updated_at' => time(),
            ],
            'increment_id = %i',
            (int) $row['increment_id']
        );
    }
}

/**
 * SQL predicate for the items' own user and role restrictions, as in the item picker.
 * Folder access alone must not disclose the label of a restricted item.
 *
 * @param SessionInterface $session Current session
 *
 * @return string Parenthesized predicate on the items alias "i"
 */
function kbItemRestrictionSql(SessionInterface $session): string
{
    return searchItemRestrictionSql(
        (int) $session->get('user-id'),
        (array) $session->get('user-roles_array'),
        'i',
        prefixTable('restriction_to_roles')
    );
}

function kbFilterAllowedItemIds(array $itemIds, SessionInterface $session): array
{
    $filteredIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn (int $id): bool => $id > 0)));
    if (empty($filteredIds)) {
        return [];
    }

    $folders = kbAccessibleFolders($session);
    if (empty($folders)) {
        return [];
    }

    $rows = DB::query(
        'SELECT i.id
        FROM ' . prefixTable('items') . ' AS i
        WHERE i.inactif = %i
            AND i.id IN %li
            AND i.id_tree IN %li
            AND ' . kbItemRestrictionSql($session),
        0,
        $filteredIds,
        $folders
    );

    return array_values(array_map(static fn (array $row): int => (int) $row['id'], $rows));
}

function kbLoadAssociatedItemIds(int $kbId): array
{
    if ($kbId <= 0) {
        return [];
    }

    $rows = DB::query(
        'SELECT item_id
        FROM ' . prefixTable('kb_items') . '
        WHERE kb_id = %i',
        $kbId
    );

    return array_values(array_unique(array_filter(
        array_map(static fn (array $row): int => (int) ($row['item_id'] ?? 0), $rows),
        static fn (int $itemId): bool => $itemId > 0
    )));
}

function kbBuildPersistedAssociatedItemIds(int $kbId, array $requestedItemIds, SessionInterface $session): array
{
    $visibleRequestedItemIds = kbFilterAllowedItemIds($requestedItemIds, $session);
    if ($kbId <= 0) {
        return $visibleRequestedItemIds;
    }

    $existingItemIds = kbLoadAssociatedItemIds($kbId);
    if (empty($existingItemIds)) {
        return $visibleRequestedItemIds;
    }

    // Preserve associations the editor cannot currently see to avoid dropping links
    // after a role change or reduced folder access.
    $visibleExistingItemIds = kbFilterAllowedItemIds($existingItemIds, $session);
    $hiddenExistingItemIds = array_values(array_diff($existingItemIds, $visibleExistingItemIds));

    return array_values(array_unique(array_merge($visibleRequestedItemIds, $hiddenExistingItemIds)));
}

function kbNormalizeTextLineEndings(string $text): string
{
    return str_replace(["\r\n", "\r"], "\n", $text);
}

function kbSanitizeTextInput(string $text): string
{
    $text = kbNormalizeTextLineEndings($text);
    $text = str_replace("\0", '', $text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;

    return trim($text);
}

function kbFormatBytesForMessage(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB'];
    $value = max(0, $bytes);
    $unitIndex = 0;

    while ($value >= 1024 && $unitIndex < count($units) - 1) {
        $value /= 1024;
        $unitIndex++;
    }

    return rtrim(rtrim(number_format((float) $value, $unitIndex === 0 ? 0 : 1, '.', ''), '0'), '.') . ' ' . $units[$unitIndex];
}

function kbRichTextLooksLikeHtml(string $text): bool
{
    return preg_match('/<(?:a|br|p|div|ul|ol|li|blockquote|strong|b|em|i|u|s|strike|h[1-6]|pre|code|hr|table|thead|tbody|tr|th|td|img)\b/iu', $text) === 1;
}

function kbEscapedRichTextLooksLikeHtml(string $text): bool
{
    return preg_match('/&lt;\/?(?:a|br|p|div|ul|ol|li|blockquote|strong|b|em|i|u|s|strike|h[1-6]|pre|code|hr|table|thead|tbody|tr|th|td|img)\b/iu', $text) === 1;
}

function kbDecodeEscapedRichHtml(string $html): string
{
    if (kbEscapedRichTextLooksLikeHtml($html) === false) {
        return $html;
    }

    // Legacy rows were escaped wholesale: at most <p>/<br> wrappers are real. Any other real
    // element means genuine rich HTML whose escaped text is literal (a code sample, a typed tag).
    if (kbRichTextLooksLikeHtml(preg_replace('/<\/?(?:p|br)\b[^>]*>/iu', '', $html) ?? $html) === true) {
        return $html;
    }

    $hasEscapedBlock = preg_match('/&lt;\/?(?:br|p|div|ul|ol|li|blockquote|h[1-6]|pre|hr|table|thead|tbody|tr|th|td|img)\b/iu', $html) === 1;
    $candidate = $html;

    if ($hasEscapedBlock === true) {
        $candidate = preg_replace('/<\/p>\s*<p\b[^>]*>/iu', "\n", $candidate) ?? $candidate;
        $candidate = preg_replace('/<br\s*\/?>/iu', "\n", $candidate) ?? $candidate;
        $candidate = preg_replace('/<\/?p\b[^>]*>/iu', '', $candidate) ?? $candidate;
    }

    $decodedHtml = html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return kbRichTextLooksLikeHtml($decodedHtml) === true ? $decodedHtml : $html;
}

function kbRichHtmlHasContent(string $html): bool
{
    $plainText = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

    return $plainText !== ''
        || preg_match('/<img\b[^>]*\bsrc\s*=/iu', $html) === 1
        || preg_match('/<(?:table|hr)\b/iu', $html) === 1;
}

/**
 * Sanitize rich KB HTML using HTMLPurifier with a strict tag/attribute allowlist.
 *
 * Replaces the former hand-rolled DOMDocument sanitizer. The allowlist matches the
 * tags and attributes previously permitted; unsafe schemes (javascript:, vbscript:,
 * non-image data:) and dangerous tags (script, style, iframe, svg, ...) are removed.
 * Links are forced to rel="noopener noreferrer" target="_blank". The client-side
 * DOMPurify pass re-sanitizes the same content on render (defense-in-depth).
 *
 * @param string $html Raw rich-text HTML.
 * @return string Sanitized HTML, or '' when no displayable content remains.
 */
function kbSanitizeRichHtml(string $html): string
{
    $html = kbSanitizeTextInput($html);
    if ($html === '') {
        return '';
    }
    $html = kbDecodeEscapedRichHtml($html);

    if (class_exists('HTMLPurifier') === false) {
        // Defensive fallback if the library is unavailable.
        return kbBuildRichTextHtml(strip_tags($html));
    }

    $config = HTMLPurifier_Config::createDefault();
    $config->set('Core.Encoding', 'UTF-8');
    // Tag/attribute allowlist mirrors the former kbRichHtmlAllowedTags()/kbRichHtmlCleanAttributes().
    $config->set(
        'HTML.Allowed',
        'a[href|title],br,p[align],div[align],ul,ol,li,blockquote,'
        . 'strong,b,em,i,u,s,h2[align],h3[align],h4[align],pre,code,hr,'
        . 'table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],'
        . 'img[src|alt|width|height|title]'
    );
    // Reject javascript:/vbscript:; the data: scheme only resolves to base64 images.
    $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'data' => true]);
    $config->set('Attr.AllowedFrameTargets', ['_blank']);
    // Force target="_blank" rel="noopener noreferrer" on links.
    $config->set('HTML.TargetBlank', true);
    // Clamp image dimensions (was 1..2000 in the former sanitizer).
    $config->set('HTML.MaxImgLength', 2000);
    // No writable cache directory required (read-only vendor / Docker).
    $config->set('Cache.DefinitionImpl', null);

    $sanitizedHtml = trim((new HTMLPurifier($config))->purify($html));

    return kbRichHtmlHasContent($sanitizedHtml) === true ? $sanitizedHtml : '';
}

function kbSanitizeArticleContent(string $content): string
{
    $content = kbSanitizeTextInput($content);
    if ($content === '') {
        return '';
    }
    $content = kbDecodeEscapedRichHtml($content);
    if (kbRichTextLooksLikeHtml($content) === true) {
        return kbSanitizeRichHtml($content);
    }

    return $content;
}

function kbNormalizeLegacyRichTextMarkers(string $text): string
{
    $decodedText = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($decodedText !== $text && preg_match('/<(?:a\s|br\s*\/?>|\/?p\b)/iu', $decodedText) === 1) {
        $text = $decodedText;
    }

    $text = preg_replace_callback(
        '/<a\s+[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/isu',
        static function (array $matches): string {
            $href = trim(html_entity_decode(strip_tags((string) $matches[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $label = trim(html_entity_decode(strip_tags((string) $matches[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($href === '') {
                return $label;
            }

            return ($label !== '' && $label !== $href ? $label . ' ' : '') . '(' . $href . ')';
        },
        $text
    ) ?? $text;
    $text = preg_replace('/<br\s*\/?>/iu', "\n", $text) ?? $text;
    $text = preg_replace('/<\/p>\s*<p[^>]*>/iu', "\n\n", $text) ?? $text;
    $text = preg_replace('/<\/?p[^>]*>/iu', "\n", $text) ?? $text;

    return $text;
}

function kbBuildDescriptionExcerpt(string $description, int $maxLength = 180): string
{
    $description = kbDecodeEscapedRichHtml(kbNormalizeTextLineEndings($description));
    $excerpt = trim((string) preg_replace(
        '/\s+/u',
        ' ',
        html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8')
    ));
    if ($excerpt === '') {
        return '';
    }

    if (mb_strlen($excerpt) <= $maxLength) {
        return $excerpt;
    }

    return rtrim(mb_substr($excerpt, 0, max(1, $maxLength - 1))) . '…';
}

function kbRenderInlineText(string $text): string
{
    $pattern = '/(\[([^\]\n]{1,200})\]\(((?:https?:\/\/|www\.)[^\s)<>]+|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})\)|((?:https?:\/\/|www\.)[^\s<]+|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}))/iu';
    $result = '';
    $offset = 0;

    if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) !== false) {
        foreach ($matches[0] as $index => $matchData) {
            $match = (string) $matchData[0];
            $position = (int) $matchData[1];
            $markdownLabel = (string) ($matches[2][$index][0] ?? '');
            $markdownCandidate = (string) ($matches[3][$index][0] ?? '');
            $directCandidate = (string) ($matches[4][$index][0] ?? '');
            $candidate = $markdownCandidate !== '' ? $markdownCandidate : $directCandidate;
            $label = $markdownLabel !== '' ? $markdownLabel : $candidate;
            $trailing = '';

            if ($markdownCandidate === '') {
                $trimmedCandidate = rtrim($candidate, ".,;:!?)]}>\"'");
                $trailing = substr($candidate, strlen($trimmedCandidate));
                $candidate = $trimmedCandidate;
                $label = $candidate;
            }

            if ($position > $offset) {
                $result .= htmlspecialchars(substr($text, $offset, $position - $offset), ENT_QUOTES, 'UTF-8');
            }

            $href = '';
            if (filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                $href = 'mailto:' . $candidate;
            } else {
                $url = preg_match('/^www\./iu', $candidate) === 1 ? 'https://' . $candidate : $candidate;
                if (filter_var($url, FILTER_VALIDATE_URL) !== false) {
                    $href = $url;
                }
            }

            if ($href !== '') {
                $result .= '<a class="tp-kb-link" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">' .
                    htmlspecialchars($label, ENT_QUOTES, 'UTF-8') .
                    '</a>';
            } else {
                $result .= htmlspecialchars($match, ENT_QUOTES, 'UTF-8');
            }

            if ($trailing !== '') {
                $result .= htmlspecialchars($trailing, ENT_QUOTES, 'UTF-8');
            }

            $offset = $position + strlen($match);
        }
    }

    if ($offset < strlen($text)) {
        $result .= htmlspecialchars(substr($text, $offset), ENT_QUOTES, 'UTF-8');
    }

    return $result === '' ? htmlspecialchars($text, ENT_QUOTES, 'UTF-8') : $result;
}

function kbBuildRichTextHtml(string $text): string
{
    $text = trim(kbNormalizeLegacyRichTextMarkers(kbNormalizeTextLineEndings($text)));
    if ($text === '') {
        return '';
    }

    $blocks = preg_split("/\n{2,}/", $text) ?: [];
    $htmlBlocks = [];
    foreach ($blocks as $block) {
        $block = trim($block, "\n");
        if ($block === '') {
            continue;
        }

        $lines = array_values(array_filter(
            array_map(static fn (string $line): string => rtrim($line), explode("\n", $block)),
            static fn (string $line): bool => trim($line) !== ''
        ));
        if (empty($lines)) {
            continue;
        }

        $unorderedItems = [];
        $orderedItems = [];
        $quoteLines = [];
        $isUnordered = true;
        $isOrdered = true;
        $isQuote = true;

        foreach ($lines as $line) {
            if (preg_match('/^\s*[-*•]\s+(.+)$/u', $line, $matches) === 1) {
                $unorderedItems[] = $matches[1];
            } else {
                $isUnordered = false;
            }

            if (preg_match('/^\s*\d+[.)]\s+(.+)$/u', $line, $matches) === 1) {
                $orderedItems[] = $matches[1];
            } else {
                $isOrdered = false;
            }

            if (preg_match('/^\s*>\s?(.*)$/u', $line, $matches) === 1) {
                $quoteLines[] = $matches[1];
            } else {
                $isQuote = false;
            }
        }

        // $lines is never empty here, so a flag still true means every line matched.
        if ($isUnordered === true) {
            $itemsHtml = array_map(static fn (string $item): string => '<li>' . kbRenderInlineText(trim($item)) . '</li>', $unorderedItems);
            $htmlBlocks[] = '<ul>' . implode('', $itemsHtml) . '</ul>';
            continue;
        }

        if ($isOrdered === true) {
            $itemsHtml = array_map(static fn (string $item): string => '<li>' . kbRenderInlineText(trim($item)) . '</li>', $orderedItems);
            $htmlBlocks[] = '<ol>' . implode('', $itemsHtml) . '</ol>';
            continue;
        }

        if ($isQuote === true) {
            $htmlBlocks[] = '<blockquote>' . implode('<br>', array_map(static fn (string $line): string => kbRenderInlineText(trim($line)), $quoteLines)) . '</blockquote>';
            continue;
        }

        $htmlBlocks[] = '<p>' . implode('<br>', array_map(static fn (string $line): string => kbRenderInlineText($line), $lines)) . '</p>';
    }

    return implode("\n", $htmlBlocks);
}

function kbGetDescriptionHtml(string $description): string
{
    $description = kbDecodeEscapedRichHtml($description);
    if (kbRichTextLooksLikeHtml($description) === true) {
        return kbSanitizeRichHtml($description);
    }

    return kbBuildRichTextHtml($description);
}

function kbGetCommentHtml(string $comment): string
{
    return kbBuildRichTextHtml($comment);
}

function kbCanComment(array $kb, SessionInterface $session): bool
{
    return kbIsAdmin($session) === false
        && (int) ($session->get('user-id') ?? 0) > 0
        && (int) ($kb['allow_comments'] ?? 0) === 1;
}

function kbCanDeleteComment(array $comment, array $kb, SessionInterface $session): bool
{
    $userId = (int) ($session->get('user-id') ?? 0);
    if ($userId <= 0) {
        return false;
    }

    return (int) ($comment['author_id'] ?? 0) === $userId
        || (int) ($kb['author_id'] ?? 0) === $userId;
}

function kbBuildCommentAuthorLabel(array $comment): string
{
    $name = trim((string) ($comment['author_name'] ?? ''));
    $lastname = trim((string) ($comment['author_lastname'] ?? ''));
    $login = trim((string) ($comment['author_login'] ?? ''));

    $fullName = trim($name . ' ' . $lastname);

    return $fullName !== '' ? $fullName : ($name !== '' ? $name : $login);
}

function kbCountComments(int $kbId): int
{
    return (int) DB::queryFirstField(
        'SELECT COUNT(*)
        FROM ' . prefixTable('kb_comments') . '
        WHERE kb_id = %i',
        $kbId
    );
}

function kbLoadComments(int $kbId, array $kb, SessionInterface $session): array
{
    global $SETTINGS;

    $rows = DB::query(
        'SELECT c.id,
            c.kb_id,
            c.content,
            c.author_id,
            c.created_at,
            c.updated_at,
            u.login AS author_login,
            u.name AS author_name,
            u.lastname AS author_lastname
        FROM ' . prefixTable('kb_comments') . ' AS c
        LEFT JOIN ' . prefixTable('users') . ' AS u ON (u.id = c.author_id)
        WHERE c.kb_id = %i
        ORDER BY c.created_at ASC, c.id ASC',
        $kbId
    );

    $comments = [];
    foreach ($rows as $row) {
        $comments[] = [
            'id' => (int) ($row['id'] ?? 0),
            'kb_id' => (int) ($row['kb_id'] ?? 0),
            'content' => (string) ($row['content'] ?? ''),
            'content_html' => kbGetCommentHtml((string) ($row['content'] ?? '')),
            'author' => kbBuildCommentAuthorLabel($row),
            'author_id' => (int) ($row['author_id'] ?? 0),
            'created_at' => (int) ($row['created_at'] ?? 0),
            'created_at_label' => !empty($row['created_at']) ? kbFormatTimestamp((int) $row['created_at'], $SETTINGS) : '',
            'can_delete' => kbCanDeleteComment($row, $kb, $session),
        ];
    }

    return $comments;
}

function kbPurgeCommentsForKbIds(array $kbIds): void
{
    if (empty($kbIds)) {
        return;
    }

    DB::delete(prefixTable('kb_comments'), 'kb_id IN %li', $kbIds);
}

function kbReassignCommentsToKbId(int $oldKbId, int $newKbId): void
{
    if ($oldKbId === $newKbId) {
        return;
    }

    DB::update(
        prefixTable('kb_comments'),
        ['kb_id' => $newKbId],
        'kb_id = %i',
        $oldKbId
    );
}

function kbLoadRow(int $kbId): ?array
{
    $row = DB::queryFirstRow(
        'SELECT k.id,
            c.id AS category_id,
            k.label,
            k.description,
            k.author_id,
            k.anyone_can_modify,
            k.allow_comments,
            k.created_at,
            k.updated_at,
            c.category AS category,
            u.login AS author_login
        FROM ' . prefixTable('kb') . ' AS k
        LEFT JOIN ' . prefixTable('kb_categories') . ' AS c ON (c.id = k.category_id)
        LEFT JOIN ' . prefixTable('users') . ' AS u ON (u.id = k.author_id)
        WHERE k.id = %i
            AND k.deleted_at IS NULL',
        $kbId
    );

    return $row === null ? null : $row;
}

function kbLoadAssociatedItems(int $kbId, SessionInterface $session, string $baseUrl): array
{
    $rows = DB::query(
        'SELECT i.id, i.label, i.id_tree
        FROM ' . prefixTable('kb_items') . ' AS ki
        INNER JOIN ' . prefixTable('items') . ' AS i ON (i.id = ki.item_id)
        WHERE ki.kb_id = %i
            AND i.inactif = %i
            AND ' . kbItemRestrictionSql($session) . '
        ORDER BY i.label ASC',
        $kbId,
        0
    );

    $accessibleFolders = kbAccessibleFolders($session);
    $items = [];

    foreach ($rows as $row) {
        $treeId = (int) ($row['id_tree'] ?? 0);
        if (kbIsAdmin($session) === false && !in_array($treeId, $accessibleFolders, true)) {
            continue;
        }

        $items[] = [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'tree_id' => $treeId,
            'link' => rtrim($baseUrl, '/') . '/index.php?page=items&group=' . $treeId . '&id=' . (int) $row['id'],
        ];
    }

    return $items;
}

function kbBuildEntryPayload(array $kb, SessionInterface $session, string $baseUrl, bool $includeComments = true): array
{
    global $SETTINGS;

    $associatedItems = kbLoadAssociatedItems((int) $kb['id'], $session, $baseUrl);
    $comments = $includeComments === true ? kbLoadComments((int) $kb['id'], $kb, $session) : [];
    $commentsCount = $includeComments === true ? count($comments) : kbCountComments((int) $kb['id']);

    return [
        'id' => (int) $kb['id'],
        'label' => (string) ($kb['label'] ?? ''),
        'description' => (string) ($kb['description'] ?? ''),
        'description_html' => kbGetDescriptionHtml((string) ($kb['description'] ?? '')),
        'description_excerpt' => kbBuildDescriptionExcerpt((string) ($kb['description'] ?? '')),
        'category_id' => (int) ($kb['category_id'] ?? 0),
        'category' => (string) ($kb['category'] ?? ''),
        'author' => kbBuildAuthorLabel(isset($kb['author_login']) ? (string) $kb['author_login'] : ''),
        'author_id' => (int) ($kb['author_id'] ?? 0),
        'anyone_can_modify' => (int) ($kb['anyone_can_modify'] ?? 0),
        'allow_comments' => (int) ($kb['allow_comments'] ?? 0),
        ...kbArticleDatePayload($kb, $SETTINGS),
        'items_count' => count($associatedItems),
        'associated_items' => $associatedItems,
        'attachments' => kbSerializeAttachments((int) $kb['id']),
        'comments' => $comments,
        'comments_count' => $commentsCount,
        'can_comment' => kbCanComment($kb, $session),
        'can_edit' => kbCanEdit($kb, $session),
        'can_delete' => kbCanDelete($kb, $session),
    ];
}

function kbEditionLockHeartbeatTimeout(): int
{
    return defined('EDITION_LOCK_HEARTBEAT_TIMEOUT')
        ? (int) EDITION_LOCK_HEARTBEAT_TIMEOUT
        : 300;
}

function kbLatestEditionLock(int $kbId): ?array
{
    $lock = DB::queryFirstRow(
        'SELECT timestamp, user_id, increment_id
        FROM ' . prefixTable('kb_edition') . '
        WHERE kb_id = %i
        ORDER BY increment_id DESC',
        $kbId
    );

    return $lock === null ? null : $lock;
}

function kbCreateEditionLock(int $kbId, int $userId, int $timestamp): int
{
    DB::insert(
        prefixTable('kb_edition'),
        [
            'timestamp' => $timestamp,
            'kb_id' => $kbId,
            'user_id' => $userId,
        ]
    );
    return (int) DB::insertId();
}

function kbReleaseEditionLock(int $kbId, int $userId, string $userLogin, int $leaseId): void
{
    if (releaseEditorLease('kb_edition', 'kb_id', $kbId, $userId, $leaseId)) {
        emitKbEditionLockEvent('stopped', $kbId, $userLogin, $userId);
    }
}

function kbReleaseAllEditionLocks(int $kbId, string $userLogin, int $userId): void
{
    DB::delete(prefixTable('kb_edition'), 'kb_id = %i', $kbId);
    if (DB::affectedRows() > 0) {
        emitKbEditionLockEvent('stopped', $kbId, $userLogin, $userId);
    }
}

function kbIsLocked(int $kbId, SessionInterface $session, int $userId, string $actionType = '', ?int $leaseRequest = null): array
{
    if ($kbId <= 0 || $userId <= 0) {
        return ['status' => false];
    }
    $guard = EditionLockGuard::acquire('kb_edition', $kbId);
    if ($guard === null) {
        return ['status' => true, 'delay' => 1];
    }

    $now = time();
    $active = activeEditionLocks('kb_edition', 'kb_id', $kbId);
    foreach ($active as $lease) {
        if ((int) $lease['user_id'] !== $userId) {
            return ['status' => true, 'delay' => max(0, kbEditionLockHeartbeatTimeout() - abs($now - (int) $lease['timestamp']))];
        }
    }
    if ($active !== []) {
        if ($actionType !== 'edit') {
            return ['status' => false];
        }
        if ($leaseRequest === 0) {
            return ['status' => false, 'lease_id' => kbCreateEditionLock($kbId, $userId, $now)];
        }
        $leaseId = findEditorLease($active, $userId, $leaseRequest ?? 0);
        if ($leaseId === null) {
            return ['status' => true];
        }
        DB::update(prefixTable('kb_edition'), ['timestamp' => $now], 'increment_id = %i', $leaseId);
        return ['status' => false, 'lease_id' => $leaseId];
    }

    if ($leaseRequest !== null && $leaseRequest !== 0) {
        return ['status' => true];
    }
    $lastLock = kbLatestEditionLock($kbId);
    if ($lastLock !== null) {
        $lockOwnerLogin = DB::queryFirstField(
            'SELECT login FROM ' . prefixTable('users') . ' WHERE id = %i',
            (int) $lastLock['user_id']
        );
        emitKbEditionLockEvent('stopped', $kbId, (string) ($lockOwnerLogin ?? ''), (int) $lastLock['user_id']);
        DB::delete(prefixTable('kb_edition'), 'kb_id = %i', $kbId);

    }
    if ($actionType === 'edit') {
        $leaseId = kbCreateEditionLock($kbId, $userId, $now);
        emitKbEditionLockEvent('started', $kbId, (string) ($session->get('user-login') ?? ''), $userId);
        return ['status' => false, 'lease_id' => $leaseId];
    }
    return ['status' => false];
}

function kbEditionLockSaveStatus(int $kbId, int $userId, int $leaseId = 0): array
{
    if ($kbId <= 0 || $userId <= 0) {
        return ['allowed' => false, 'reason' => 'invalid'];
    }

    $locks = DB::query(
        'SELECT timestamp, user_id, increment_id
        FROM ' . prefixTable('kb_edition') . '
        WHERE kb_id = %i
        ORDER BY increment_id DESC',
        $kbId
    );
    if (count($locks) === 0) {
        return ['allowed' => false, 'reason' => 'missing'];
    }

    $now = time();
    $timeout = kbEditionLockHeartbeatTimeout();
    $active = [];

    foreach ($locks as $lock) {
        $elapsed = abs($now - (int) $lock['timestamp']);
        if ($elapsed > $timeout) {
            continue;
        }

        if ((int) $lock['user_id'] !== $userId) {
            return [
                'allowed' => false,
                'reason' => 'locked_by_other_user',
                'delay' => max(0, $timeout - $elapsed),
            ];
        }

        $active[] = $lock;
    }

    $selectedLease = findEditorLease($active, $userId, $leaseId);
    return $selectedLease !== null
        ? ['allowed' => true, 'lease_id' => $selectedLease]
        : ['allowed' => false, 'reason' => 'missing_active_lock'];
}

function kbEditionLockErrorPayload(Language $lang, array $status): array
{
    return [
        'error' => true,
        'message' => $lang->get('kb_currently_being_updated'),
        'edition_locked' => true,
        'edition_locked_delay' => $status['delay'] ?? null,
    ];
}

function kbInsertLog(array $SETTINGS, SessionInterface $session, int $kbId, string $label, string $action, string $reason = ''): void
{
    $createdAt = time();
    kbInsertMiscRow(
        'kb_log',
        'kb_log_' . $action,
        [
            'kb_id' => $kbId,
            'label' => $label,
            'action' => $action,
            'reason' => $reason,
            'user_id' => (int) $session->get('user-id'),
            'user_login' => (string) $session->get('user-login'),
            'date' => $createdAt,
        ],
        $createdAt,
        $kbId
    );
}

/** Record a successful attachment change without changing the article's creation date. */
function kbMarkArticleUpdated(int $kbId): int
{
    $updatedAt = time();
    DB::update(prefixTable('kb'), ['updated_at' => $updatedAt], 'id = %i', $kbId);

    return $updatedAt;
}

function kbTrashEntry(array $kb, array $associatedItems, SessionInterface $session): void
{
    $createdAt = time();
    kbInsertMiscRow(
        'kb_deleted',
        'kb_deleted',
        [
            'original_id' => (int) ($kb['id'] ?? 0),
            'label' => (string) ($kb['label'] ?? ''),
            'description' => (string) ($kb['description'] ?? ''),
            'category' => (string) ($kb['category'] ?? ''),
            'author_id' => (int) ($kb['author_id'] ?? 0),
            'anyone_can_modify' => (int) ($kb['anyone_can_modify'] ?? 0),
            'allow_comments' => (int) ($kb['allow_comments'] ?? 0),
            ...kbArticleDates($kb),
            'associated_item_ids' => $associatedItems,
            'deleted_by' => (int) $session->get('user-id'),
            'deleted_at' => $createdAt,
        ],
        $createdAt,
        (int) ($kb['id'] ?? 0)
    );
}

function kbLoadDeletedEntries(string $dateFormat): array
{
    $rows = DB::query(
        'SELECT increment_id, valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s
        ORDER BY created_at DESC, increment_id DESC',
        'kb_deleted'
    );

    $userIds = [];
    foreach ($rows as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        if (!empty($payload['deleted_by'])) {
            $userIds[] = (int) $payload['deleted_by'];
        }
    }
    $userIds = array_values(array_unique(array_filter($userIds)));

    $usersById = [];
    if (!empty($userIds)) {
        $users = DB::query(
            'SELECT id, login, name, lastname
            FROM ' . prefixTable('users') . '
            WHERE id IN %li',
            $userIds
        );
        foreach ($users as $user) {
            $usersById[(int) $user['id']] = $user;
        }
    }

    $entries = [];
    $asDisplayText = static fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    foreach ($rows as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        $deletedBy = $usersById[(int) ($payload['deleted_by'] ?? 0)] ?? null;
        $deletedByName = trim((string) ($deletedBy['name'] ?? '') . ' ' . (string) ($deletedBy['lastname'] ?? ''));
        $deletedByLogin = (string) ($deletedBy['login'] ?? '');
        $author = trim($deletedByName . ($deletedByLogin === '' ? '' : ' [' . $deletedByLogin . ']'));
        $deletedAt = kbDateTimestamp($payload['deleted_at'] ?? null);
        $entries[] = [
            'trash_id' => (int) $row['increment_id'],
            'id' => (int) ($payload['original_id'] ?? 0),
            'label' => $asDisplayText((string) ($payload['label'] ?? '')),
            'category' => $asDisplayText((string) ($payload['category'] ?? '')),
            'date' => $deletedAt === null ? '' : date($dateFormat, $deletedAt),
            'deleted_by' => $asDisplayText($author),
        ];
    }

    return $entries;
}

function kbLoadLogRows(): array
{
    $rows = DB::query(
        'SELECT increment_id, intitule, valeur, created_at
        FROM ' . prefixTable('misc') . '
        WHERE type = %s
        ORDER BY created_at DESC, increment_id DESC',
        'kb_log'
    );

    $decodedRows = [];
    foreach ($rows as $row) {
        $payload = kbMiscDecode((string) ($row['valeur'] ?? ''));
        $decodedRows[] = [
            'increment_id' => (int) $row['increment_id'],
            'date' => (int) ($payload['date'] ?? $row['created_at'] ?? 0),
            'label' => (string) ($payload['label'] ?? ''),
            'user_login' => (string) ($payload['user_login'] ?? ''),
            'action' => (string) ($payload['action'] ?? $row['intitule'] ?? ''),
            'reason' => (string) ($payload['reason'] ?? ''),
            'user_id' => (int) ($payload['user_id'] ?? 0),
        ];
    }

    return $decodedRows;
}

$type = (string) $request->request->get('type', $request->query->get('type', ''));
$data = (string) $request->request->get('data', '');
$key = (string) $request->request->get('key', $request->query->get('key', ''));

switch ($type) {
    case 'handle_kb_edition_lock':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $kbId = (int) ($payload['kb_id'] ?? 0);
        $action = (string) ($payload['action'] ?? '');
        $leaseId = (int) ($payload['edition_lease_id'] ?? 0);
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData([
                'error' => true,
                'message' => $lang->get('kb_direct_link_not_found'),
                'edition_lock_lost' => $action === 'renew_lock',
            ], 'encode');
            break;
        }

        if ($action === 'release_lock') {
            $releaseGuard = EditionLockGuard::acquire('kb_edition', $kbId, 2);
            if ($releaseGuard === null) {
                echo (string) prepareExchangedData(['error' => true], 'encode');
                break;
            }
            kbReleaseEditionLock($kbId, (int) $session->get('user-id'), (string) ($session->get('user-login') ?? ''), $leaseId);
            echo (string) prepareExchangedData(['error' => false], 'encode');
            break;
        }

        if ($action === 'renew_lock') {
            $renewed = kbCanEdit($kb, $session)
                ? renewEditionLock('kb_edition', 'kb_id', $kbId, (int) $session->get('user-id'), $leaseId)
                : false;
            echo (string) prepareExchangedData([
                'error' => $renewed !== true,
                'edition_lock_lost' => $renewed === false,
            ], 'encode');
            break;
        }

        echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
        break;

    case 'list_kbs':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $rows = DB::query(
            'SELECT
                k.id,
                k.label,
                k.description,
                k.author_id,
                k.anyone_can_modify,
                k.allow_comments,
                k.created_at,
                k.updated_at,
                c.id AS category_id,
                c.category AS category,
                u.login AS author_login
            FROM ' . prefixTable('kb') . ' AS k
            LEFT JOIN ' . prefixTable('kb_categories') . ' AS c ON (c.id = k.category_id)
            LEFT JOIN ' . prefixTable('users') . ' AS u ON (u.id = k.author_id)
            WHERE k.deleted_at IS NULL
            ORDER BY c.category ASC, k.label ASC'
        );

        $entries = [];
        $showNewBadge = (int) ($SETTINGS['show_new_badge'] ?? 0) === 1;
        $now = time();
        foreach ($rows as $row) {
            $entry = kbBuildEntryPayload($row, $session, (string) ($SETTINGS['cpassman_url'] ?? ''), false);
            if ($showNewBadge) {
                $entry['new_badge_expires_at'] = newBadgeExpiresAt($row['created_at'], $now);
            }
            $entries[] = $entry;
        }

        echo (string) prepareExchangedData(['error' => false, 'entries' => $entries], 'encode');
        break;

    case 'get_kb':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $kbId = (int) ($payload['id'] ?? 0);
        $logView = (int) ($payload['log_view'] ?? 0);
        $lockForEdit = (int) ($payload['lock_for_edit'] ?? 0);
        if ($lockForEdit === 1 && ($openEditorGuard = EditionLockGuard::acquire('kb_edition', $kbId)) === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('edition_lock_busy')], 'encode');
            break;
        }
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
            break;
        }
        if ($lockForEdit === 1) {
            if (!kbCanEdit($kb, $session)) {
                echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
                break;
            }

            $editionLocked = kbIsLocked(
                $kbId,
                $session,
                (int) $session->get('user-id'),
                'edit',
                isset($payload['edition_lease_id']) ? (int) $payload['edition_lease_id'] : null
            );
            if (($editionLocked['status'] ?? false) === true) {
                echo (string) prepareExchangedData(
                    [
                        'error' => false,
                        'edition_locked' => true,
                        'edition_locked_delay' => $editionLocked['delay'] ?? null,
                        'message' => $lang->get('kb_currently_being_updated'),
                    ],
                    'encode'
                );
                break;
            }
        }

        $entry = kbBuildEntryPayload($kb, $session, (string) ($SETTINGS['cpassman_url'] ?? ''));
        if ($lockForEdit === 1) {
            $entry['edition_version'] = kbEditionVersion($kb, kbLoadAssociatedItemIds($kbId));
            $entry['edition_lease_id'] = $editionLocked['lease_id'] ?? null;
        }
        if ($logView === 1) {
            kbInsertLog($SETTINGS, $session, $kbId, (string) $kb['label'], 'at_shown');
        }

        echo (string) prepareExchangedData(['error' => false, 'edition_locked' => false, 'entry' => $entry], 'encode');
        break;

    case 'save_kb':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $kbId = (int) ($payload['id'] ?? 0);
        $label = mb_substr(trim((string) ($payload['label'] ?? '')), 0, 200);
        $category = mb_substr(trim((string) ($payload['category'] ?? '')), 0, 50);
        $description = (string) ($payload['description'] ?? '');
        $anyoneCanModify = (int) ($payload['anyone_can_modify'] ?? 0) === 1 ? 1 : 0;
        $allowComments = (int) ($payload['allow_comments'] ?? 0) === 1 ? 1 : 0;
        $requestedAssociatedItems = is_array($payload['associated_items'] ?? null) ? $payload['associated_items'] : [];
        $keepLockAfterSave = (int) ($payload['keep_lock_after_save'] ?? 0) === 1 ? 1 : 0;

        $label = trim((string) $antiXss->xss_clean($label));
        $category = trim((string) $antiXss->xss_clean($category));
        $description = kbSanitizeArticleContent($description);

        if ($label === '' || $category === '' || $description === '') {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('all_fields_are_required')], 'encode');
            break;
        }
        if (strlen($description) > KB_DESCRIPTION_MAX_BYTES) {
            echo (string) prepareExchangedData([
                'error' => true,
                'message' => $lang->get('description') . ' ' . $lang->get('exceeds_maximum_length_of') . ' ' . kbFormatBytesForMessage(KB_DESCRIPTION_MAX_BYTES),
            ], 'encode');
            break;
        }

        $oldKb = null;
        $oldAssociatedItems = [];
        $leaseId = (int) ($payload['edition_lease_id'] ?? 0);
        if ($kbId > 0) {
            $saveEditionGuard = EditionLockGuard::acquire('kb_edition', $kbId, 2);
            if ($saveEditionGuard === null) {
                echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('edition_lock_busy')], 'encode');
                break;
            }
            $oldKb = kbLoadRow($kbId);
            if ($oldKb === null) {
                echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
                break;
            }
            if (!kbCanEdit($oldKb, $session)) {
                echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
                break;
            }
            $editionLockForSave = kbEditionLockSaveStatus($kbId, (int) $session->get('user-id'), $leaseId);
            if ($editionLockForSave['allowed'] !== true) {
                echo (string) prepareExchangedData(
                    kbEditionLockErrorPayload($lang, $editionLockForSave) + ['edition_lock_lost' => true],
                    'encode'
                );
                break;
            }
            $leaseId = $editionLockForSave['lease_id'];
            $oldAssociatedItems = kbLoadAssociatedItemIds($kbId);
            if (isset($payload['edition_version']) &&
                $payload['edition_version'] !== kbEditionVersion($oldKb, $oldAssociatedItems)) {
                echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('edition_version_changed')], 'encode');
                break;
            }
        }

        $categoryRow = DB::queryFirstRow(
            'SELECT id
            FROM ' . prefixTable('kb_categories') . '
            WHERE category = %s',
            $category
        );
        if ($categoryRow === null) {
            DB::insert(
                prefixTable('kb_categories'),
                [
                    'category' => $category,
                ]
            );
            $categoryId = (int) DB::insertId();
        } else {
            $categoryId = (int) $categoryRow['id'];
        }

        $articleValues = [
            'category_id' => $categoryId,
            'label' => $label,
            'description' => $description,
            'anyone_can_modify' => $anyoneCanModify,
            'allow_comments' => $allowComments,
        ];
        if ($oldKb !== null) {
            $associatedItemsToPersist = kbBuildPersistedAssociatedItemIds($kbId, $requestedAssociatedItems, $session);
            $changes = kbArticleChangedFields(
                $oldKb,
                $articleValues + ['category' => $category],
                $oldAssociatedItems,
                $associatedItemsToPersist
            );
            if ($changes !== []) {
                $articleValues['updated_at'] = time();
            }

            DB::update(
                prefixTable('kb'),
                $articleValues,
                'id = %i',
                $kbId
            );
        } else {
            $associatedItemsToPersist = kbBuildPersistedAssociatedItemIds(0, $requestedAssociatedItems, $session);
            DB::insert(
                prefixTable('kb'),
                $articleValues + [
                    'author_id' => (int) $session->get('user-id'),
                    'created_at' => time(),
                    'updated_at' => null,
                ]
            );
            $kbId = (int) DB::insertId();
            if ($keepLockAfterSave === 1) {
                $leaseId = kbCreateEditionLock($kbId, (int) $session->get('user-id'), time());
                emitKbEditionLockEvent('started', $kbId, (string) ($session->get('user-login') ?? ''), (int) $session->get('user-id'));
            }
        }

        DB::delete(prefixTable('kb_items'), 'kb_id = %i', $kbId);
        foreach ($associatedItemsToPersist as $itemId) {
            DB::insert(
                prefixTable('kb_items'),
                [
                    'kb_id' => $kbId,
                    'item_id' => $itemId,
                ]
            );
        }

        if ($oldKb === null) {
            kbInsertLog($SETTINGS, $session, $kbId, $label, 'at_creation');
        } else {
            kbInsertLog(
                $SETTINGS,
                $session,
                $kbId,
                $label,
                'at_modification',
                empty($changes) ? '' : implode(', ', $changes)
            );
        }

        emitKbEvent(
            $oldKb === null ? 'created' : 'updated',
            $kbId,
            $label,
            (string) ($session->get('user-login') ?? ''),
            (int) $session->get('user-id')
        );

        if ($oldKb === null) {
            // Fan-out to every eligible recipient runs in a background task:
            // the recipient list is the whole non-administrator user base.
            tpQueueKnowledgeBasePublicationNotification(
                $kbId,
                $label,
                (int) $session->get('user-id')
            );
        }

        if ($oldKb !== null && $keepLockAfterSave !== 1) {
            kbReleaseEditionLock($kbId, (int) $session->get('user-id'), (string) ($session->get('user-login') ?? ''), $leaseId);
        }

        $savedKb = kbLoadRow($kbId) ?? [];
        $entry = kbBuildEntryPayload($savedKb, $session, (string) ($SETTINGS['cpassman_url'] ?? ''));
        if ($keepLockAfterSave === 1) {
            $entry['edition_version'] = kbEditionVersion($savedKb, $associatedItemsToPersist);
            $entry['edition_lease_id'] = $leaseId;
        }
        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('kb_saved'), 'id' => $kbId, 'entry' => $entry], 'encode');
        break;

    case 'delete_kb':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $kbId = (int) ($payload['id'] ?? 0);
        $deleteEditionGuard = EditionLockGuard::acquire('kb_edition', $kbId, 2);
        if ($deleteEditionGuard === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('edition_lock_busy')], 'encode');
            break;
        }
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
            break;
        }
        if (!kbCanDelete($kb, $session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        $editionLocked = kbIsLocked($kbId, $session, (int) $session->get('user-id'));
        if (($editionLocked['status'] ?? false) === true) {
            echo (string) prepareExchangedData(kbEditionLockErrorPayload($lang, $editionLocked), 'encode');
            break;
        }

        $associatedRows = DB::query(
            'SELECT item_id
            FROM ' . prefixTable('kb_items') . '
            WHERE kb_id = %i',
            $kbId
        );
        $associatedItems = array_values(array_map(static fn (array $row): int => (int) $row['item_id'], $associatedRows));

        kbTrashEntry($kb, $associatedItems, $session);
        DB::delete(prefixTable('kb_items'), 'kb_id = %i', $kbId);
        DB::delete(prefixTable('kb'), 'id = %i', $kbId);
        kbInsertLog($SETTINGS, $session, $kbId, (string) $kb['label'], 'at_delete');
        kbReleaseAllEditionLocks($kbId, (string) ($session->get('user-login') ?? ''), (int) $session->get('user-id'));
        emitKbEvent(
            'deleted',
            $kbId,
            (string) $kb['label'],
            (string) ($session->get('user-login') ?? ''),
            (int) $session->get('user-id')
        );

        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('kb_deleted')], 'encode');
        break;

    case 'search_categories':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        $term = is_array($payload) ? trim((string) ($payload['term'] ?? '')) : '';
        $terms = $term === '' ? [] : [mb_substr($term, 0, 100)];
        $candidate = storedTextSearchCandidates(['category'], $terms, 'kb_category');
        $page = storedTextSearchPage(
            DB::queryWalk(
                'SELECT id, category FROM ' . prefixTable('kb_categories') . ' WHERE ' . $candidate['sql'],
                $candidate['params']
            ),
            $terms,
            ['category'],
            0,
            20,
            'storedTextSearchCompareRows',
            [],
            static fn (array $row): array => storedTextSearchSortRow($row, 'category')
        );
        $rows = $page['rows'];

        $categories = array_values(array_map(static fn (array $row): string => (string) $row['category'], $rows));
        echo (string) prepareExchangedData(['error' => false, 'categories' => $categories], 'encode');
        break;

    case 'search_items':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        $term = is_array($payload) ? trim((string) ($payload['term'] ?? '')) : '';
        $folders = searchResolveFolderScope(
            kbAccessibleFolders($session),
            array_merge(
                (array) $session->get('user-forbiden_personal_folders'),
                getForeignPersonalFolderIds((int) $session->get('user-id'))
            )
        );
        if (empty($folders)) {
            echo (string) prepareExchangedData(['error' => false, 'results' => []], 'encode');
            break;
        }

        $terms = $term === '' ? [] : [mb_substr($term, 0, 100)];
        $restrictionSql = searchItemRestrictionSql(
            (int) $session->get('user-id'),
            (array) $session->get('user-roles_array'),
            'i',
            prefixTable('restriction_to_roles')
        );
        $selectSql = 'SELECT i.id, i.label FROM ' . prefixTable('items') . ' AS i
            WHERE i.inactif = 0 AND i.deleted_at IS NULL AND i.id_tree IN %li_kb_folders
                AND ' . $restrictionSql;
        $params = ['kb_folders' => $folders];
        if ($terms === []) {
            // Opening the picker needs only its first authorized SQL page.
            $rows = DB::query($selectSql . ' ORDER BY i.label ASC, i.id ASC LIMIT 20', $params);
        } else {
            $candidate = storedTextSearchCandidates(['i.label'], $terms, 'kb_item');
            $page = storedTextSearchPage(
                DB::queryWalk($selectSql . ' AND ' . $candidate['sql'], $candidate['params'] + $params),
                $terms,
                ['label'],
                0,
                20,
                'storedTextSearchCompareRows',
                [],
                static fn (array $row): array => storedTextSearchSortRow($row, 'label')
            );
            $rows = $page['rows'];
        }

        $results = [];
        foreach ($rows as $row) {
            $results[] = [
                'id' => (int) $row['id'],
                'text' => (string) $row['label'],
            ];
        }

        echo (string) prepareExchangedData(['error' => false, 'results' => $results], 'encode');
        break;

    case 'upload_attachment':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $kbId = (int) $request->request->get('kb_id', 0);
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
            break;
        }
        if (!kbCanEdit($kb, $session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        $attachmentGuard = EditionLockGuard::acquire('kb_edition', $kbId, 2);
        if ($attachmentGuard === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('edition_lock_busy')], 'encode');
            break;
        }
        $editionLockForSave = kbEditionLockSaveStatus(
            $kbId, (int) $session->get('user-id'), (int) $request->request->get('edition_lease_id', 0)
        );
        if ($editionLockForSave['allowed'] !== true) {
            echo (string) prepareExchangedData(kbEditionLockErrorPayload($lang, $editionLockForSave), 'encode');
            break;
        }

        $directory = kbAttachmentBaseDirectory($SETTINGS);
        if ($directory === '') {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_cannot_open_file')], 'encode');
            break;
        }

        $uploadedFiles = $request->files->get('attachments');
        if ($uploadedFiles instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            $uploadedFiles = [$uploadedFiles];
        }
        if (!is_array($uploadedFiles) || empty($uploadedFiles)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('no_file_to_upload')], 'encode');
            break;
        }

        $storedFiles = 0;
        try {
            foreach ($uploadedFiles as $uploadedFile) {
                if ($uploadedFile === null) {
                    continue;
                }

                if ($uploadedFile->isValid() === false) {
                    echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_upload_runtime_not_found')], 'encode');
                    break 2;
                }

                $originalName = kbAttachmentSanitizeFilename((string) $uploadedFile->getClientOriginalName());
                if (kbAttachmentExtensionIsAllowed($originalName, $SETTINGS) === false) {
                    echo (string) prepareExchangedData([
                        'error' => true,
                        'message' => str_replace('%s', kbBuildAllowedAttachmentExtensionsLabel($SETTINGS), (string) $lang->get('kb_attachment_extension_not_allowed')),
                    ], 'encode');
                    break 2;
                }

                $fileSize = 0;
                try {
                    $fileSize = (int) $uploadedFile->getSize();
                } catch (Throwable $exception) {
                    $fileSize = (int) ($uploadedFile->getClientSize() ?? 0);
                }
                if ($fileSize <= 0 && (int) ($SETTINGS['upload_zero_byte_file'] ?? 0) !== 1) {
                    echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_attachment_zero_byte_not_allowed')], 'encode');
                    break 2;
                }

                $attachmentId = kbGenerateToken();
                $storedName = $attachmentId . '_' . $originalName;
                $uploadedAt = time();

                $uploadedFile->move($directory, $storedName);

                $storedPath = $directory . DIRECTORY_SEPARATOR . $storedName;
                $mimeType = kbSanitizeMimeType($storedPath);

                if ($fileSize <= 0) {
                    if (is_file($storedPath)) {
                        $resolvedSize = filesize($storedPath);
                        $fileSize = $resolvedSize === false ? 0 : (int) $resolvedSize;
                    }
                }

                DB::insert(
                    prefixTable('misc'),
                    [
                        'type' => 'kb_attachment',
                        'intitule' => kbAttachmentIntitule($kbId, $attachmentId),
                        'valeur' => kbMiscEncode([
                            'attachment_id' => $attachmentId,
                            'kb_id' => $kbId,
                            'original_name' => $originalName,
                            'stored_name' => $storedName,
                            'mime_type' => $mimeType,
                            'size' => $fileSize,
                            'uploaded_by' => (int) $session->get('user-id'),
                            'uploaded_at' => $uploadedAt,
                        ]),
                        'created_at' => $uploadedAt,
                    ]
                );
                $storedFiles++;
            }
        } finally {
            // Persist one mutation even if a later file fails validation or storage.
            if ($storedFiles > 0) {
                $kb['updated_at'] = kbMarkArticleUpdated($kbId);
                kbInsertLog($SETTINGS, $session, $kbId, (string) $kb['label'], 'at_modification', 'attachments_upload');
                emitKbEvent(
                    'updated',
                    $kbId,
                    (string) $kb['label'],
                    (string) ($session->get('user-login') ?? ''),
                    (int) $session->get('user-id')
                );
            }
        }
        $entry = kbBuildEntryPayload($kb, $session, (string) ($SETTINGS['cpassman_url'] ?? ''));
        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('kb_attachment_uploaded'), 'entry' => $entry], 'encode');
        break;

    case 'add_comment':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $kbId = (int) ($payload['kb_id'] ?? 0);
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
            break;
        }
        if (!kbCanComment($kb, $session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_comments_disabled')], 'encode');
            break;
        }

        $comment = kbSanitizeTextInput((string) ($payload['comment'] ?? ''));
        if ($comment === '') {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_comment_required')], 'encode');
            break;
        }
        if (mb_strlen($comment) > 3000) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_comment_too_long')], 'encode');
            break;
        }

        $createdAt = time();
        DB::insert(
            prefixTable('kb_comments'),
            [
                'kb_id' => $kbId,
                'content' => $comment,
                'author_id' => (int) $session->get('user-id'),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]
        );

        kbInsertLog($SETTINGS, $session, $kbId, (string) $kb['label'], 'at_modification', 'comment_add');
        $entry = kbBuildEntryPayload($kb, $session, (string) ($SETTINGS['cpassman_url'] ?? ''));
        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('kb_comment_added'), 'entry' => $entry], 'encode');
        break;

    case 'delete_comment':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $commentId = (int) ($payload['comment_id'] ?? 0);
        $kbId = (int) ($payload['kb_id'] ?? 0);
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
            break;
        }

        $comment = DB::queryFirstRow(
            'SELECT id, kb_id, author_id
            FROM ' . prefixTable('kb_comments') . '
            WHERE id = %i',
            $commentId
        );
        if ($comment === null || (int) ($comment['kb_id'] ?? 0) !== $kbId) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_comment_not_found')], 'encode');
            break;
        }
        if (!kbCanDeleteComment($comment, $kb, $session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }

        DB::delete(prefixTable('kb_comments'), 'id = %i', $commentId);
        kbInsertLog($SETTINGS, $session, $kbId, (string) $kb['label'], 'at_modification', 'comment_delete');
        $entry = kbBuildEntryPayload($kb, $session, (string) ($SETTINGS['cpassman_url'] ?? ''));
        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('kb_comment_deleted'), 'entry' => $entry], 'encode');
        break;

    case 'delete_attachment':
        if (kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }
        $attachmentId = trim((string) ($payload['attachment_id'] ?? ''));
        $kbId = (int) ($payload['kb_id'] ?? 0);
        $kb = kbLoadRow($kbId);
        if ($kb === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('kb_direct_link_not_found')], 'encode');
            break;
        }
        if (!kbCanEdit($kb, $session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        $attachmentGuard = EditionLockGuard::acquire('kb_edition', $kbId, 2);
        if ($attachmentGuard === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('edition_lock_busy')], 'encode');
            break;
        }
        $editionLockForSave = kbEditionLockSaveStatus(
            $kbId, (int) $session->get('user-id'), (int) ($payload['edition_lease_id'] ?? 0)
        );
        if ($editionLockForSave['allowed'] !== true) {
            echo (string) prepareExchangedData(kbEditionLockErrorPayload($lang, $editionLockForSave), 'encode');
            break;
        }

        $attachmentRow = kbFindAttachmentRowById($attachmentId);
        if ($attachmentRow === null) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('file_not_exists')], 'encode');
            break;
        }
        if ((int) ($attachmentRow['payload']['kb_id'] ?? 0) !== $kbId) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }

        kbDeleteAttachmentFileAndRow($attachmentRow, $SETTINGS);
        $kb['updated_at'] = kbMarkArticleUpdated($kbId);
        kbInsertLog($SETTINGS, $session, $kbId, (string) $kb['label'], 'at_modification', 'attachments_delete');
        emitKbEvent(
            'updated',
            $kbId,
            (string) $kb['label'],
            (string) ($session->get('user-login') ?? ''),
            (int) $session->get('user-id')
        );
        $entry = kbBuildEntryPayload($kb, $session, (string) ($SETTINGS['cpassman_url'] ?? ''));
        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('kb_attachment_deleted'), 'entry' => $entry], 'encode');
        break;

    case 'download_attachment':
        if (kbIsAdmin($session)) {
            $session->set('system-error_code', ERR_NOT_ALLOWED);
            include TEAMPASS_ROOT . '/public/error.php';
            exit;
        }
        if ($key !== (string) $session->get('key')) {
            $session->set('system-error_code', ERR_NOT_ALLOWED);
            include TEAMPASS_ROOT . '/public/error.php';
            exit;
        }

        $attachmentId = trim((string) $request->query->get('attachment_id', ''));
        $attachmentRow = kbFindAttachmentRowById($attachmentId);
        if ($attachmentRow === null) {
            http_response_code(404);
            exit;
        }

        $payload = $attachmentRow['payload'];
        $kb = kbLoadRow((int) ($payload['kb_id'] ?? 0));
        if ($kb === null) {
            http_response_code(404);
            exit;
        }
        $directory = kbAttachmentBaseDirectory($SETTINGS);
        $storedName = (string) ($payload['stored_name'] ?? '');
        $filePath = $directory . DIRECTORY_SEPARATOR . $storedName;
        if ($directory === '' || $storedName === '' || is_file($filePath) === false) {
            http_response_code(404);
            exit;
        }

        header('Content-Description: File Transfer');
        header('Content-Type: ' . ((string) ($payload['mime_type'] ?? '') !== '' ? (string) $payload['mime_type'] : 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . rawurlencode((string) ($payload['original_name'] ?? 'attachment')) . '"');
        header('Content-Length: ' . (string) filesize($filePath));
        header('Pragma: public');
        header('Expires: 0');
        readfile($filePath);
        exit;

    case 'load_deleted_kbs':
        if (!kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        echo (string) prepareExchangedData([
            'error' => false,
            'entries' => kbLoadDeletedEntries((string) ($SETTINGS['date_format'] ?? 'Y-m-d')),
        ], 'encode');
        break;

    case 'restore_deleted_kbs':
        if (!kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        $ids = is_array($payload) && is_array($payload['ids'] ?? null) ? array_values(array_unique(array_map('intval', $payload['ids']))) : [];
        if (empty($ids)) {
            echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('done')], 'encode');
            break;
        }

        $rows = DB::query(
            'SELECT increment_id, valeur
            FROM ' . prefixTable('misc') . '
            WHERE type = %s AND increment_id IN %li',
            'kb_deleted',
            $ids
        );

        foreach ($rows as $row) {
            $trashId = (int) $row['increment_id'];
            $entry = kbMiscDecode((string) ($row['valeur'] ?? ''));
            $articleDates = kbArticleDates($entry);
            $label = trim((string) ($entry['label'] ?? ''));
            $category = trim((string) ($entry['category'] ?? ''));
            $description = (string) ($entry['description'] ?? '');
            if ($label === '' || $category === '') {
                DB::delete(prefixTable('misc'), 'increment_id = %i', $trashId);
                continue;
            }

            $categoryRow = DB::queryFirstRow(
                'SELECT id
                FROM ' . prefixTable('kb_categories') . '
                WHERE category = %s',
                $category
            );
            if ($categoryRow === null) {
                DB::insert(prefixTable('kb_categories'), ['category' => $category]);
                $categoryId = (int) DB::insertId();
            } else {
                $categoryId = (int) $categoryRow['id'];
            }

            $requestedId = (int) ($entry['original_id'] ?? 0);
            $rowExists = $requestedId > 0 ? DB::queryFirstField('SELECT COUNT(*) FROM ' . prefixTable('kb') . ' WHERE id = %i', $requestedId) : 0;
            if ($requestedId > 0 && (int) $rowExists === 0) {
                DB::insert(
                    prefixTable('kb'),
                    [
                        'id' => $requestedId,
                        'category_id' => $categoryId,
                        'label' => $label,
                        'description' => $description,
                        'author_id' => (int) ($entry['author_id'] ?? 0),
                        'anyone_can_modify' => (int) ($entry['anyone_can_modify'] ?? 0),
                        'allow_comments' => (int) ($entry['allow_comments'] ?? 0),
                        ...$articleDates,
                    ]
                );
                $newKbId = $requestedId;
            } else {
                DB::insert(
                    prefixTable('kb'),
                    [
                        'category_id' => $categoryId,
                        'label' => $label,
                        'description' => $description,
                        'author_id' => (int) ($entry['author_id'] ?? 0),
                        'anyone_can_modify' => (int) ($entry['anyone_can_modify'] ?? 0),
                        'allow_comments' => (int) ($entry['allow_comments'] ?? 0),
                        ...$articleDates,
                    ]
                );
                $newKbId = (int) DB::insertId();
            }

            $associatedIds = is_array($entry['associated_item_ids'] ?? null)
                ? array_values(array_unique(array_filter(array_map('intval', $entry['associated_item_ids']), static fn (int $value): bool => $value > 0)))
                : [];
            if (!empty($associatedIds)) {
                $existingItems = DB::query(
                    'SELECT id
                    FROM ' . prefixTable('items') . '
                    WHERE inactif = %i AND id IN %li',
                    0,
                    $associatedIds
                );
                foreach ($existingItems as $existingItem) {
                    DB::insert(
                        prefixTable('kb_items'),
                        [
                            'kb_id' => $newKbId,
                            'item_id' => (int) $existingItem['id'],
                        ]
                    );
                }
            }

            kbReassignAttachmentsToKbId((int) ($entry['original_id'] ?? 0), $newKbId);
            kbReassignCommentsToKbId((int) ($entry['original_id'] ?? 0), $newKbId);
            kbInsertLog($SETTINGS, $session, $newKbId, $label, 'at_restored');
            DB::delete(prefixTable('misc'), 'increment_id = %i', $trashId);
        }

        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('done')], 'encode');
        break;

    case 'purge_deleted_kbs':
        if (!kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        $ids = is_array($payload) && is_array($payload['ids'] ?? null) ? array_values(array_unique(array_map('intval', $payload['ids']))) : [];
        if (!empty($ids)) {
            $rows = DB::query(
                'SELECT increment_id, valeur
                FROM ' . prefixTable('misc') . '
                WHERE type = %s AND increment_id IN %li',
                'kb_deleted',
                $ids
            );
            $kbIdsToPurge = [];
            foreach ($rows as $row) {
                $entry = kbMiscDecode((string) ($row['valeur'] ?? ''));
                $kbIdsToPurge[] = (int) ($entry['original_id'] ?? 0);
            }
            kbPurgeAttachmentsForKbIds(array_values(array_unique(array_filter($kbIdsToPurge))), $SETTINGS);
            kbPurgeCommentsForKbIds(array_values(array_unique(array_filter($kbIdsToPurge))));
            DB::delete(prefixTable('misc'), 'type = %s AND increment_id IN %li', 'kb_deleted', $ids);
        }

        echo (string) prepareExchangedData(['error' => false, 'message' => $lang->get('done')], 'encode');
        break;

    case 'datatables_logs':
        if (!kbIsAdmin($session) || $key !== (string) $session->get('key')) {
            echo json_encode([
                'draw' => 0,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
            ]);
            break;
        }

        $draw = (int) $request->request->get('draw', 0);
        $start = max(0, (int) $request->request->get('start', 0));
        $length = max(10, (int) $request->request->get('length', 10));

        // The monitoring page drives this source through the same canonical payload as the two
        // SQL log families, so the facets mean the same thing here and the purge below can be
        // given the very same filters.
        $rawFilters = json_decode((string) $request->request->get('filters', ''), true);
        $logFilters = logsNormalizeFilters(is_array($rawFilters) === true ? $rawFilters : []);
        $searchValue = $logFilters['term'] !== ''
            ? $logFilters['term']
            : trim((string) (($request->request->all()['search']['value'] ?? '') ?: ''));

        $rows = array_values(array_filter(
            kbLoadLogRows(),
            static fn (array $row): bool => kbLogRowMatchesFilters($row, $logFilters)
        ));
        $recordsTotal = count($rows);

        $userIds = array_values(array_unique(array_filter(array_column($rows, 'user_id'), static fn (int $id): bool => $id > 0)));
        $usersById = [];
        if (!empty($userIds)) {
            $users = DB::query(
                'SELECT id, login, name, lastname FROM ' . prefixTable('users') . ' WHERE id IN %li',
                $userIds
            );
            foreach ($users as $user) {
                $usersById[(int) $user['id']] = $user;
            }
        }

        foreach ($rows as &$row) {
            $row = formatKnowledgeBaseLogRow($row, $usersById[$row['user_id']] ?? [], $lang);
        }
        unset($row);

        $filteredRows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => knowledgeBaseLogRowMatchesSearch($row, $searchValue)
        ));

        $recordsFiltered = count($filteredRows);
        $pagedRows = array_slice($filteredRows, $start, $length);
        // Object rows, keyed like logsVisibleColumns('kb', []): the monitoring table builds its
        // columns from that contract, so a positional array would bind the wrong cells.
        $dataRows = [];
        foreach ($pagedRows as $row) {
            $dataRows[] = [
                'date' => date(($SETTINGS['date_format'] ?? 'Y-m-d') . ' ' . ($SETTINGS['time_format'] ?? 'H:i:s'), (int) ($row['date'] ?? time())),
                'label' => normalizeLogDisplayValue($row['label'] ?? ''),
                'user' => normalizeLogDisplayValue($row['user_display'] ?? ''),
                // Already translated here: the knowledge base stores its own action vocabulary.
                'action' => normalizeLogDisplayValue($row['action_display'] ?? ''),
                'details' => normalizeLogDisplayValue($row['reason_display'] ?? ''),
            ];
        }

        echo json_encode([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $dataRows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        break;

    case 'purge_logs':
        if (!kbIsAdmin($session)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }
        if ($key !== (string) $session->get('key')) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('key_is_not_correct')], 'encode');
            break;
        }

        $payload = prepareExchangedData($data, 'decode');
        if (!is_array($payload)) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('json_error_format')], 'encode');
            break;
        }

        $logFilters = logsNormalizeFilters(
            is_array($payload['filters'] ?? null) === true ? $payload['filters'] : []
        );

        // A purge is always bounded in time, like the two SQL sources. Without this the handler
        // deleted every row matching the user and action when both dates were left empty.
        if ($logFilters['date_from'] === null || $logFilters['date_to'] === null
            || $logFilters['date_to'] <= $logFilters['date_from']
            || logsPurgeBlockingFacets($logFilters) !== []
        ) {
            echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('error_not_allowed_to')], 'encode');
            break;
        }

        $deleted = 0;
        foreach (kbLoadLogRows() as $row) {
            if (kbLogRowMatchesFilters($row, $logFilters) === false) {
                continue;
            }
            DB::delete(prefixTable('misc'), 'increment_id = %i', (int) $row['increment_id']);
            $deleted += DB::affectedRows();
        }

        echo (string) prepareExchangedData(
            ['error' => false, 'message' => $lang->get('done'), 'nb_deleted' => $deleted],
            'encode'
        );
        break;

    default:
        echo (string) prepareExchangedData(['error' => true, 'message' => $lang->get('server_answer_error')], 'encode');
        break;
}
