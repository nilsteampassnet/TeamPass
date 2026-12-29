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
 * @file      ui_v2_frame.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use Symfony\Component\HttpFoundation\Session\SessionInterface;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/renewal_logic.php';
require_once __DIR__ . '/ui_v2_logic.php';

/** Texts of frontend/src/frame/, shared by every signed-in page of the new interface. */
const UI_V2_FRAME_TEXTS = [
    'a11y_toggle_theme', 'clipboard_clear_now', 'clipboard_cleared', 'clipboard_error', 'clipboard_unsafe',
    'clipboard_will_be_cleared', 'close', 'disconnect', 'folders', 'frame_copy_password', 'frame_expired',
    'frame_feedback', 'frame_feedback_ask', 'frame_feedback_bad', 'frame_feedback_fair', 'frame_feedback_good',
    'frame_feedback_help', 'frame_feedback_hidden', 'frame_feedback_hide', 'frame_feedback_show',
    'frame_generate', 'frame_generated', 'frame_go_to', 'frame_keys', 'frame_keys_find', 'frame_keys_help',
    'frame_keys_pages', 'frame_keys_palette', 'frame_keys_press', 'frame_keys_usual', 'frame_last_opened', 'frame_manage', 'frame_modified',
    'frame_nothing', 'frame_out_of', 'frame_pages', 'frame_passwords', 'frame_search_help', 'frame_soon',
    'import', 'index_password', 'items', 'kb_menu', 'loading', 'me_home', 'my_profile',
    'onboarding_extension_body', 'onboarding_extension_cta', 'onboarding_extension_title', 'onboarding_folder_body',
    'onboarding_folder_title', 'onboarding_import_body', 'onboarding_import_title', 'onboarding_item_body',
    'onboarding_item_title', 'onboarding_replay_menu', 'onboarding_send_body', 'onboarding_send_title',
    'onboarding_welcome_body', 'onboarding_welcome_title', 'palette_pages', 'palette_placeholder',
    'password_is_empty', 'secure_send_send_a_secret', 'security_score_badge_title',
    'theme_browser', 'theme_color', 'theme_color_amber', 'theme_color_black', 'theme_color_blue', 'theme_color_brand',
    'theme_color_cyan', 'theme_color_emerald', 'theme_color_fuchsia', 'theme_color_green', 'theme_color_indigo',
    'theme_color_lime', 'theme_color_orange', 'theme_color_pink', 'theme_color_purple', 'theme_color_red',
    'theme_color_rose', 'theme_color_sky', 'theme_color_teal', 'theme_color_violet', 'theme_color_yellow',
    'theme_dark', 'theme_light', 'theme_mode', 'theme_neutral', 'theme_neutral_gray', 'theme_neutral_mauve',
    'theme_neutral_mist', 'theme_neutral_neutral', 'theme_neutral_olive', 'theme_neutral_slate',
    'theme_neutral_stone', 'theme_neutral_taupe', 'theme_neutral_zinc', 'theme_radius', 'theme_reset', 'theme_system',
    'theme_title', 'ui_classic_design', 'ui_new_design', 'unable_to_clear_clipboard', 'vault_account', 'vault_clear_search', 'vault_copied',
    'vault_new_item', 'vault_session_ends', 'vault_session_extend', 'vault_session_left',
];

/**
 * Form that collects the opinions about the new interface. The browser of the user opens it, TeamPass
 * sends nothing. Each entry is the number of the question filled in beforehand.
 */
const UI_V2_FEEDBACK_FORM = [
    'url' => 'https://docs.google.com/forms/d/e/1FAIpQLSc-YXWc5Hoe85_I7L43NBd76vTXCZIiZ7rfgaHYhSPMimJXGA/viewform',
    'entries' => ['page' => '1380264489', 'opinion' => '1216246312', 'version' => '1691726772'],
];

/**
 * Bar at the top of the signed-in pages of the new interface: the pages the user can open, what the
 * panorama needs to describe them, and the texts of both.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param SessionInterface     $session  Session of the user
 * @param Language             $lang     Language of the user
 *
 * @return array{feedback: array{url: string, version: string, entries: array<string, string>}|null, guide: array{first: bool, steps: list<string>}|null, menu: list<list<array{page: string, label: string}>>|null, picture: string, settings: array<string, mixed>, texts: array<string, string>}
 */
function uiV2Frame(array $SETTINGS, SessionInterface $session, Language $lang): array
{
    $isManager = (int) $session->get('user-manager') === 1;
    // Administrators have no access to the items, nor to the pages built on them
    $menu = (int) $session->get('user-admin') === 1 ? null : array_merge(
        [['items' => 'frame_passwords']],
        uiV2ItemsMenu(
            $SETTINGS,
            explode(';', (string) $session->get('user-roles')),
            $isManager || (int) $session->get('user-can_manage_all_users') === 1,
            (int) $session->get('user-can_manage_lapr') === 1
        )
    );
    // Only the new passwords page opens on an action
    $hasActions = uiV2IsOffered($SETTINGS);
    $longest = (int) ($SETTINGS['pwd_maximum_length'] ?? 0);
    $length = max(8, (int) ($SETTINGS['pwd_default_length'] ?? 14));

    $texts = [];
    foreach (UI_V2_FRAME_TEXTS as $key) {
        $texts[$key] = (string) $lang->get($key);
    }

    return [
        'feedback' => (int) ($SETTINGS['ui_v2_feedback'] ?? 1) === 1
            ? UI_V2_FEEDBACK_FORM + ['version' => TP_VERSION . '.' . TP_VERSION_MINOR]
            : null,
        'guide' => uiV2Guide($SETTINGS, $session),
        'menu' => $menu === null ? null : array_map(
            static fn (array $group): array => array_map(
                static fn (string $page, string $key): array => ['page' => $page, 'label' => (string) $lang->get($key)],
                array_keys($group),
                $group
            ),
            $menu
        ),
        // Written in the session at the login, and each time the user changes it
        'picture' => (string) $session->get('user-avatar') === ''
            ? ''
            : getUserAvatarUrl([$session->get('user-avatar_thumb'), $session->get('user-avatar')]),
        'settings' => [
            'recent' => (int) ($SETTINGS['show_last_items'] ?? 1) === 1,
            'newItem' => $hasActions && (int) $session->get('user-read_only') !== 1,
            'sendSecret' => $hasActions && (int) ($SETTINGS['otv_is_enabled'] ?? 0) === 1
                && (int) ($SETTINGS['secure_send_allow_notes'] ?? 0) === 1,
            // Same switch as the palette of the classic pages. Its handler checks it too.
            'palette' => $menu !== null && (int) ($SETTINGS['command_palette_enabled'] ?? 0) === 1,
            'soonDays' => RENEWAL_DUE_SOON_DAYS,
            'clipboardDelay' => max((int) ($SETTINGS['clipboard_life_duration'] ?? 0), 0),
            'passwordLength' => $longest > 0 ? min($length, $longest) : $length,
        ],
        'texts' => $texts,
    ];
}

/**
 * Setup guide: the steps the user can follow, under the conditions of the classic one
 * (app/core/onboarding.js.php), and whether it is still to be shown at the first sign-in.
 *
 * @param array<string, mixed> $SETTINGS TeamPass settings
 * @param SessionInterface     $session  Session of the user
 *
 * @return array{first: bool, steps: list<string>}|null Null when there is nothing to set up
 */
function uiV2Guide(array $SETTINGS, SessionInterface $session): ?array
{
    // Administrators have no access to the items
    if ((int) $session->get('user-admin') === 1) {
        return null;
    }
    $isOn = static fn (string $setting): bool => (int) ($SETTINGS[$setting] ?? 0) === 1;
    $steps = array_keys(array_filter([
        'folder' => (int) $session->get('user-manager') === 1 || (int) $session->get('user-can_manage_all_users') === 1,
        // Only the new passwords page opens on an action
        'item' => uiV2IsOffered($SETTINGS) && (int) $session->get('user-read_only') !== 1,
        'send' => $isOn('otv_is_enabled'),
        'import' => $isOn('allow_import'),
        'extension' => uiV2ExtensionIsAllowed($SETTINGS, (string) $session->get('user-auth_type')),
    ]));

    return $steps === [] ? null : [
        'first' => (bool) $session->get('user-first_connection') && (int) $session->get('user-onboarding_completed') !== 1,
        'steps' => $steps,
    ];
}

/**
 * Outline of a page, shown until its application starts: the bar in the colour the user chose, and a few lines.
 * The application replaces it. Drawn by `.tp-boot` (frontend/src/shared/main.css).
 *
 * @return string HTML to write inside `#app`
 */
function uiV2Boot(): string
{
    // Same choices as frontend/src/shared/theme.js, which takes over. Only names of colours are read back.
    return <<<'HTML'
<script>
        (function (root) {
            var saved = null
            try {
                saved = JSON.parse(localStorage.getItem('tpTheme'))
            } catch (error) {
                // Private browsing: the usual colours
            }
            var name = function (value, usual) {
                value = /^[a-z]+$/.test(value) ? value : usual
                return value === 'neutral' ? 'old-neutral' : value
            }
            if (!/(?:^|; )teampass_theme=/.test(document.cookie) && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                root.classList.add('dark')
            }
            var dark = root.classList.contains('dark')
            var greys = name(saved && saved.neutral, 'zinc')
            var color = name(saved && saved.color, 'brand')
            var paint = function (part, value, shade) {
                root.style.setProperty('--tp-boot-' + part, 'var(--color-' + value + '-' + shade + ')')
            }
            paint('page', greys, dark ? 800 : 50)
            paint('bone', greys, dark ? 700 : 200)
            if (color === 'black') {
                paint('bar', greys, dark ? 800 : 900)
            } else {
                paint('bar', color, dark ? 900 : color === 'brand' ? 500 : 700)
            }
        })(document.documentElement)
        </script>
        <div class="tp-boot" aria-hidden="true"><i></i><i style="width:30%;height:1.75rem"></i><i style="width:75%"></i><i style="width:60%"></i><i style="width:80%"></i><i style="width:50%"></i></div>
HTML;
}
