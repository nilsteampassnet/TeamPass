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
 * @file      items.js.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as RequestLocal;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;
use TeampassClasses\Language\Language;

// Load functions
require_once __DIR__.'/../sources/main.functions.php';
require_once __DIR__ . '/../sources/folder_list_logic.php';
require_once __DIR__ . '/../sources/secure_send_url.php';
require_once __DIR__ . '/../sources/secure_send_email.php';

// init
loadClasses();
$session = SessionManager::getSession();
$request = RequestLocal::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

if ($session->get('key') === null) {
    die('Hacking attempt...');
}

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();
$secureSendUrls = [];
foreach (['internal' => false, 'public' => true] as $name => $public) {
    try {
        $secureSendUrls[$name] = secureSendBaseUrl($SETTINGS, $public);
    } catch (InvalidArgumentException $e) {
        $secureSendUrls[$name] = '';
    }
}

// Do checks
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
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
// Handle the case
echo $checkUserAccess->caseHandler();
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('items') === false) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

$var = [];
$var['hidden_asterisk'] = '<i class="fa-solid fa-asterisk mr-2"></i><i class="fa-solid fa-asterisk mr-2"></i><i class="fa-solid fa-asterisk mr-2"></i><i class="fa-solid fa-asterisk mr-2"></i><i class="fa-solid fa-asterisk"></i>';

// Load BIP-39 wordlist for current user language (used by the passphrase generator)
require_once __DIR__ . '/../includes/libraries/bip39/loader.php';
$bip39Wordlist = loadBip39Wordlist($session->get('user-language') ?? 'english');

require __DIR__ . '/renewal.preview.js.php';
require __DIR__ . '/icon.picker.js.php';
?>


<script type="text/javascript">
    window.TeamPassCurrentUserId = <?php echo (int) $session->get('user-id'); ?>;

  /**
   * Apply the RFC 6238 profile carried by an otpauth provisioning URI.
   *
   * Only fills the visible controls so the user sees what will be stored.
   * The server remains authoritative and performs the same parsing and
   * validation before storing the normalized secret and profile.
   *
   * @returns {void}
   */
  function applyItemTotpProvisioningUri() {
    const value = String($('#form-item-otpSecret').val() || '').trim()
    if (!value.toLowerCase().startsWith('otpauth://')) {
      return
    }

    // 0 means the field carries no upper bound: only the server then decides.
    const maxPeriod = Number($('#form-item-otpPeriod').attr('max')) || 0

    try {
      const uri = new URL(value)
      if (uri.protocol.toLowerCase() !== 'otpauth:' || uri.hostname.toLowerCase() !== 'totp') {
        return
      }

      const algorithm = (uri.searchParams.get('algorithm') || 'sha1').toLowerCase()
      const digits = uri.searchParams.get('digits') || '6'
      const period = uri.searchParams.get('period') || '30'
      const numericPeriod = Number(period)

      if (['sha1', 'sha256', 'sha512'].includes(algorithm)) {
        $('#form-item-otpAlgorithm').val(algorithm)
      }
      if (['6', '8'].includes(digits)) {
        $('#form-item-otpDigits').val(digits)
      }
      if ((/^\d+$/).test(period) && numericPeriod >= 1 && (maxPeriod === 0 || numericPeriod <= maxPeriod)) {
        $('#form-item-otpPeriod').val(period)
      }
    } catch (uriError) {
      // A malformed URI is left untouched: the server rejects it with a clear message.
    }
  }

  /**
   * Show the TOTP profile (algorithm, digits, period) on the button that unfolds it,
   * so a folded profile can still be read. Call it after any programmatic change.
   *
   * @returns {void}
   */
  function refreshItemOtpSummary() {
    $('#form-item-otp-summary').text(
      $('#form-item-otpAlgorithm option:selected').text() + ' · ' +
      $('#form-item-otpDigits').val() + ' · ' +
      $('#form-item-otpPeriod').val() + ' s'
    )
  }

  // The object identifies one item load, including the OTP form it initializes.
  let itemDetailsState = null

  function resetItemOtpForm(itemId = null, loading = false) {
    itemDetailsState = itemId === null ? null : {itemId: Number(itemId), initial: null, unreadable: false, loading}
    $('#form-item-otp-config').prop('disabled', true)
    $('#form-item-otp').iCheck('uncheck')
    $('#form-item-otpSecret').val('')
    $('#form-item-otpPhoneNumber').val('')
    $('#form-item-otpAlgorithm').val('sha1')
    $('#form-item-otpDigits').val('6')
    $('#form-item-otpPeriod').val('30')
    $('#form-item-otp-unreadable').addClass('hidden')
    $('#form-item-otp-remove').prop('checked', false)
    refreshItemOtpSummary()
    return itemDetailsState
  }

  function loadItemOtpForm(request, data) {
    if (!request || request !== itemDetailsState || typeof data?.otp_secret_unreadable !== 'boolean'
      || typeof data.otp_secret !== 'string') {
      return
    }

    $('#form-item-otp').iCheck(data.otp_for_item_enabled === 1 ? 'check' : 'uncheck')
    $('#form-item-otpPhoneNumber').val(data.otp_phone_number)
    $('#form-item-otpSecret').val(data.otp_secret)
    $('#form-item-otpAlgorithm').val(data.otp_algorithm || 'sha1')
    $('#form-item-otpDigits').val(String(data.otp_digits || '6'))
    $('#form-item-otpPeriod').val(String(data.otp_period || '30'))
    $('#form-item-otp-unreadable').toggleClass('hidden', !data.otp_secret_unreadable)
    refreshItemOtpSummary()
    request.unreadable = data.otp_secret_unreadable
    request.initial = readItemOtpValues()
    $('#form-item-otp-config').prop('disabled', false)
  }

  function readItemOtpValues() {
    return {
      otp_is_enabled: $('#form-item-otp').is(':checked') ? 1 : 0,
      otp_phone_number: String($('#form-item-otpPhoneNumber').val() ?? ''),
      otp_secret: String($('#form-item-otpSecret').val() ?? '').trim(),
      otp_algorithm: $('#form-item-otpAlgorithm').val() || 'sha1',
      otp_digits: parseInt($('#form-item-otpDigits').val(), 10) || 6,
      otp_period: parseInt($('#form-item-otpPeriod').val(), 10) || 30,
    }
  }

  function itemOtpFormValues(action, itemId) {
    const state = itemDetailsState
    const creating = action === 'new_item'
    if (!creating && (!state?.initial || state.itemId !== Number(itemId))) return {}

    const otp = readItemOtpValues()
    if (creating) return otp
    if (state.unreadable && $('#form-item-otp-remove').is(':checked')) return {...otp, otp_secret: ''}

    // Saving other fields must not overwrite an OTP that changed after the details were read.
    if ((state.unreadable && otp.otp_secret === '')
      || Object.keys(otp).every(key => otp[key] === state.initial[key])) return {}

    return otp
  }

  $(document).on('change', '#form-item-otpSecret', function() {
    applyItemTotpProvisioningUri()
    refreshItemOtpSummary()
  })
  $(document).on('input', '#form-item-otpSecret', function() {
    if (this.value.trim() !== '') $('#form-item-otp-remove').prop('checked', false)
  })
  $(document).on('change', '#form-item-otp-remove', function() {
    if (this.checked) $('#form-item-otpSecret').val('').trigger('change')
  })
  $(document).on('change input', '#form-item-otpAlgorithm, #form-item-otpDigits, #form-item-otpPeriod', refreshItemOtpSummary)

    // BIP-39 wordlist for the passphrase generator (language depends on the user's profile).
    const TP_BIP39_WORDLIST = <?php echo json_encode($bip39Wordlist, JSON_UNESCAPED_UNICODE); ?>;
    const TP_NOTIFICATION_ENGAGED = <?php echo json_encode($lang->get('notification_engaged'), JSON_UNESCAPED_UNICODE); ?>;
    const TP_NOTIFICATION_NOT_ENGAGED = <?php echo json_encode($lang->get('notification_not_engaged'), JSON_UNESCAPED_UNICODE); ?>;
    const attachmentsMarkedForRemoval = new Set();
    const attachmentRemovalLabels = <?php echo json_encode([
        'remove' => $lang->get('item_attachments_remove_pending'),
        'undo' => $lang->get('item_attachments_undo_removal'),
        'pending' => $lang->get('item_attachments_removed_pending_save'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
    const TP_ITEM_VIEW_LANG = <?php echo json_encode([
        'previousItem' => $lang->get('item_view_previous_item'),
        'nextItem' => $lang->get('item_view_next_item'),
        'viewedTimes' => $lang->get('item_view_viewed_times'),
        'secureSendLinks' => $lang->get('item_view_secure_send_links'),
        'lastActivity' => $lang->get('item_view_last_activity'),
        'showMore' => $lang->get('item_view_show_more'),
        'showLess' => $lang->get('item_view_show_less'),
        'showOlder' => $lang->get('item_view_show_older'),
        'autoUpdate' => $lang->get('auto_update_enabled'),
        'autoDeletion' => $lang->get('automatic_deletion_engaged'),
        'copy' => $lang->get('copy_to_clipboard'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
    const TP_LAPR_ITEM_LANG = <?php echo json_encode([
        'badgeManaged' => $lang->get('lapr_badge_managed'),
        'badgeCredential' => $lang->get('lapr_badge_credential'),
        'managedNotice' => $lang->get('lapr_item_managed_notice'),
        'credentialNotice' => $lang->get('lapr_item_credential_notice'),
        'schedulerDisabled' => $lang->get('lapr_item_scheduler_disabled'),
        'endpointUnavailable' => $lang->get('lapr_item_endpoint_unavailable'),
        'endpointPaused' => $lang->get('lapr_item_endpoint_paused'),
        'endpoint' => $lang->get('lapr_endpoint'),
        'policy' => $lang->get('lapr_policy'),
        'nextRotation' => $lang->get('lapr_next_rotation'),
        'rotateTitle' => $lang->get('lapr_rotate_now'),
        'rotateConfirm' => $lang->get('lapr_rotate_confirm'),
        'selfRotationWarning' => $lang->get('lapr_self_management_rotation_warning'),
        'pausedEndpointRotationWarning' => $lang->get('lapr_endpoint_paused_rotation_warning'),
        'rotationCancelledEndpointPaused' => $lang->get('lapr_rotation_cancelled_endpoint_paused'),
        'rotationInProgress' => $lang->get('lapr_rotation_in_progress'),
        'rotationSuccess' => $lang->get('lapr_rotation_success'),
        'rotationFailed' => $lang->get('lapr_rotation_failed'),
        'manualResync' => $lang->get('lapr_manual_resync_required'),
        'hostkeyMismatch' => $lang->get('lapr_hostkey_mismatch_blocked'),
        'rotationTimeout' => $lang->get('lapr_rotation_status_timeout'),
        'error' => $lang->get('error'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    const TP_LAPR_ACCOUNTS_URL = 'sources/lapr_accounts.queries.php';
    const TP_LAPR_ROTATION_POLL_MAX_ATTEMPTS = 300;
    const TP_LAPR_SESSION_KEY = <?php echo json_encode((string) $session->get('key'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    // Plain-language coaching strings for the passphrase generator (F9).
    const TP_PASSPHRASE_COACH = {
        summary:       <?php echo json_encode($lang->get('passphrase_coach_summary'), JSON_UNESCAPED_UNICODE); ?>,
        add_word_one:  <?php echo json_encode($lang->get('passphrase_coach_add_word_one'), JSON_UNESCAPED_UNICODE); ?>,
        add_word_many: <?php echo json_encode($lang->get('passphrase_coach_add_word_many'), JSON_UNESCAPED_UNICODE); ?>,
        add_char_one:  <?php echo json_encode($lang->get('passphrase_coach_add_char_one'), JSON_UNESCAPED_UNICODE); ?>,
        add_char_many: <?php echo json_encode($lang->get('passphrase_coach_add_char_many'), JSON_UNESCAPED_UNICODE); ?>,
        strong:        <?php echo json_encode($lang->get('passphrase_coach_strong'), JSON_UNESCAPED_UNICODE); ?>,
        time_instant:   <?php echo json_encode($lang->get('passphrase_coach_time_instant'), JSON_UNESCAPED_UNICODE); ?>,
        time_seconds:   <?php echo json_encode($lang->get('passphrase_coach_time_seconds'), JSON_UNESCAPED_UNICODE); ?>,
        time_minutes:   <?php echo json_encode($lang->get('passphrase_coach_time_minutes'), JSON_UNESCAPED_UNICODE); ?>,
        time_hours:     <?php echo json_encode($lang->get('passphrase_coach_time_hours'), JSON_UNESCAPED_UNICODE); ?>,
        time_days:      <?php echo json_encode($lang->get('passphrase_coach_time_days'), JSON_UNESCAPED_UNICODE); ?>,
        time_months:    <?php echo json_encode($lang->get('passphrase_coach_time_months'), JSON_UNESCAPED_UNICODE); ?>,
        time_years:     <?php echo json_encode($lang->get('passphrase_coach_time_years'), JSON_UNESCAPED_UNICODE); ?>,
        time_centuries: <?php echo json_encode($lang->get('passphrase_coach_time_centuries'), JSON_UNESCAPED_UNICODE); ?>,
        time_ages:      <?php echo json_encode($lang->get('passphrase_coach_time_ages'), JSON_UNESCAPED_UNICODE); ?>,
    };

    // Minimum word count and extra suffix requirements per folder complexity level
    const TP_PASSPHRASE_RULES = {
        0:  { minWords: 3, capitalize: false, appendSuffix: false },
        20: { minWords: 3, capitalize: false, appendSuffix: false },
        38: { minWords: 3, capitalize: true,  appendSuffix: false },
        48: { minWords: 4, capitalize: true,  appendSuffix: false },
        60: { minWords: 4, capitalize: true,  appendSuffix: true  },
    };

    // Minimum random-password requirements per folder complexity level.
    // Mirrors PasswordGeneratorService::COMPLEXITY_PRESETS (server-side enforcement):
    // the folder can only ADD requirements (forced character classes + minimum length).
    const TP_PWD_COMPLEXITY_PRESETS = {
        0:  { minLength: 4,  lowercase: false, uppercase: false, numbers: false, symbols: false },
        20: { minLength: 8,  lowercase: true,  uppercase: false, numbers: true,  symbols: false },
        38: { minLength: 12, lowercase: true,  uppercase: true,  numbers: true,  symbols: false },
        48: { minLength: 16, lowercase: true,  uppercase: true,  numbers: true,  symbols: false },
        60: { minLength: 16, lowercase: true,  uppercase: true,  numbers: true,  symbols: true  },
    };

    var clipboardForLogin,
        clipboardForPassword,
        clipboardForPasswordListItems,
        clipboardForLink,
        clipboardOTPCode,
        screenHeight = $(window).height(),
        quick_icon_query_status = true,
        first_group = 1,
        folderSearchCriteria = $('#jstree_search').val(),
        userDidAChange = false,
        userUploadedFile = false,
        selectedFolder = false,
        selectedFolderId = false,
        itemClipboard,
        startedItemsListQuery = false,
        treeCountersRefreshPending = false,
        itemStorageInformation = '',
        applicationVars,
        initialPageLoad = true,
        previousSelectedFolder = -1,
        intervalId = false,
        editionLockInterval = null,
        editionLockItemId = 0,
        editionLeaseId = 0,
        editionLockLostItemId = 0,
        debugJavascript = false,
        websocketEnabledForItems = <?php echo isset($SETTINGS['websocket_enabled']) === true ? (int) $SETTINGS['websocket_enabled'] : 0; ?>,
        itemDetailsFallbackDelay = 2500,
        pendingItemDetailsFallback = null,
        loadingToast = '',
        showCorruptedItemsInList = <?php echo ((int) ($session->get('user-admin') ?? 0) !== 1 && isset($SETTINGS['show_corrupted_items_in_list']) === true && (int) $SETTINGS['show_corrupted_items_in_list'] === 1) ? 'true' : 'false'; ?>;

    // Same gate as update_folder; read from the session, not from the cached tree (issue #5512)
    const userCanManageSharedFolders = <?php echo folderListUserCanManageSharedFolders(
        (int) $session->get('user-admin'),
        (int) $session->get('user-manager'),
        (int) $session->get('user-can_manage_all_users'),
        (int) $session->get('user-can_create_root_folder'),
        (int) ($SETTINGS['enable_user_can_create_folders'] ?? 0)
    ) ? 'true' : 'false'; ?>;

    let itemListRequest = null;
    let itemListPress = null;

    /**
     * Build the role badges displayed in the item detail header.
     */
    function laprItemBadgesHtml(lapr) {
        if (!lapr) return '';

        let html = '';
        if (lapr.is_managed === true) {
            const status = lapr.managed_account ? lapr.managed_account.status : '';
            const style = status === 'active' ? 'success' : (status === 'error' ? 'danger' : 'secondary');
            html += '<span class="badge badge-' + style + ' mr-1 infotip" title="' + htmlEncode(TP_LAPR_ITEM_LANG.badgeManaged) + '"><i class="fa-solid fa-rotate mr-1"></i>' + htmlEncode(TP_LAPR_ITEM_LANG.badgeManaged) + '</span>';
        }
        if (lapr.is_credential === true) {
            html += '<span class="badge badge-info mr-1 infotip" title="' + htmlEncode(TP_LAPR_ITEM_LANG.credentialNotice) + '"><i class="fa-solid fa-server mr-1"></i>' + htmlEncode(TP_LAPR_ITEM_LANG.badgeCredential) + '</span>';
        }
        return html;
    }

    /**
     * Render the passkeys attached to the displayed item. Every label comes from a third-party
     * site, so everything goes through htmlEncode().
     */
    function renderItemWebauthn(credentials) {
        const $list = $('#card-item-webauthn-list').empty();
        const list = Array.isArray(credentials) ? credentials : [];

        $('#card-item-webauthn-badge').text(list.length);
        $('#item-card-webauthn, #form-item-copy-webauthn-note, #card-item-webauthn-title-badge').toggleClass('hidden', list.length === 0);
        if (list.length === 0) {
            return;
        }

        const canModify = store.get('teampassItem') !== undefined && store.get('teampassItem').user_can_modify === 1;
        let html = '';
        $.each(list, function(i, credential) {
            const site = credential.rp_name !== '' && credential.rp_name !== credential.rp_id
                ? htmlEncode(credential.rp_name) + ' <span class="text-muted">(' + htmlEncode(credential.rp_id) + ')</span>'
                : htmlEncode(credential.rp_id);
            const account = credential.user_display_name !== '' && credential.user_display_name !== credential.user_name
                ? htmlEncode(credential.user_name) + ' <span class="text-muted">— ' + htmlEncode(credential.user_display_name) + '</span>'
                : htmlEncode(credential.user_name);
            const lastUsed = credential.last_used_at === ''
                ? <?php echo json_encode($lang->get('webauthn_never_used'), JSON_UNESCAPED_UNICODE); ?>
                : htmlEncode(credential.last_used_at) + (credential.last_used_by !== '' ? ' — ' + htmlEncode(credential.last_used_by) : '');

            html += '<li class="list-group-item">' +
                (canModify === true
                    ? '<button type="button" class="btn btn-outline-danger btn-sm float-right delete-webauthn-credential infotip" ' +
                        'data-credential-id="' + parseInt(credential.id, 10) + '" data-site="' + htmlEncode(credential.rp_id) + '" ' +
                        'title="' + htmlEncode(<?php echo json_encode($lang->get('webauthn_delete'), JSON_UNESCAPED_UNICODE); ?>) + '">' +
                        '<i class="fa-solid fa-trash"></i></button>'
                    : '') +
                '<div class="font-weight-bold"><i class="fa-solid fa-globe mr-2 text-info"></i>' + site + '</div>' +
                (account !== '' ? '<div><span class="text-muted mr-1">' + <?php echo json_encode($lang->get('webauthn_account'), JSON_UNESCAPED_UNICODE); ?> + ':</span>' + account + '</div>' : '') +
                '<div class="small">' +
                '<span class="text-muted mr-1">' + <?php echo json_encode($lang->get('webauthn_created'), JSON_UNESCAPED_UNICODE); ?> + ':</span>' +
                htmlEncode(credential.created_at) + (credential.created_by !== '' ? ' — ' + htmlEncode(credential.created_by) : '') +
                '<span class="text-muted ml-3 mr-1">' + <?php echo json_encode($lang->get('webauthn_last_used'), JSON_UNESCAPED_UNICODE); ?> + ':</span>' + lastUsed +
                '</div>' +
                '</li>';
        });
        $list.html(html);
    }

    /**
     * Build icon-only LAPR markers for the item list status area.
     */
    function laprItemListMarkersHtml(lapr) {
        if (!lapr) return '';

        let html = '';
        if (lapr.is_managed === true) {
            const status = lapr.managed_account ? lapr.managed_account.status : '';
            const style = status === 'active' ? 'success' : (status === 'error' ? 'danger' : 'secondary');
            html += '<i class="fa-solid fa-rotate mr-1 infotip tp-item-lapr-marker text-' + style + '" title="' + htmlEncode(TP_LAPR_ITEM_LANG.badgeManaged) + '"></i>';
        }
        if (lapr.is_credential === true) {
            html += '<i class="fa-solid fa-server mr-1 infotip tp-item-lapr-marker text-info" title="' + htmlEncode(TP_LAPR_ITEM_LANG.credentialNotice) + '"></i>';
        }
        return html;
    }

    /**
     * Protect the two fields owned by LAPR while leaving the rest of the item editable.
     */
    function laprSetManagedFieldsLocked(locked) {
        $('#form-item-login, #form-item-password, #item-button-generate, #pwd-definition-size, .password-definition, #form-item-generator-mode input, #form-item-passphrase-options input, #form-item-passphrase-options select')
            .prop('disabled', locked === true);
    }

    /**
     * Render LAPR roles, operational context, and the explicit rotation action.
     */
    function laprRenderItemIntegration(data, actionType) {
        const lapr = data.lapr || {};
        const isManaged = lapr.is_managed === true;
        const isCredential = lapr.is_credential === true;
        const badges = laprItemBadgesHtml(lapr);
        const $badges = $('#card-item-lapr-badges');
        const $details = $('#card-item-lapr-info').empty();
        const $notice = $('#form-item-lapr-notice').empty();

        $badges.html(badges).toggleClass('hidden', badges === '');
        $details.addClass('hidden').removeClass('alert-info alert-warning alert-danger');
        $notice.addClass('hidden').removeClass('alert-info alert-warning alert-danger');
        laprSetManagedFieldsLocked(isManaged);
        $('#form-item-renewal-settings').toggleClass('hidden', isManaged || isCredential)
            .data('lapr-excluded', isManaged || isCredential);
        $('#form-item-renewal-enabled').prop('disabled', isManaged || isCredential);
        const renewalEnabled = !isManaged && !isCredential && $('#form-item-renewal-enabled').prop('checked');
        $('#form-item-renewal-period').prop('disabled', !renewalEnabled).prop('required', renewalEnabled);
        // Folder permissions own the normal visibility state; LAPR may add another
        // restriction but must never reveal an action hidden by ACLs.
        const canDelete = data.can_delete === true || data.can_delete === 1;
        $('.tp-action[data-item-action="delete"], .tp-item-view-delete-divider')
            .toggleClass('hidden', !canDelete || isManaged || isCredential);
        $('.tp-action[data-item-action="server"]').toggleClass('hidden', isManaged);

        if (isManaged) {
            const account = lapr.managed_account || {};
            const endpointText = (account.endpoint_label || '') + (account.hostname ? ' (' + account.hostname + ')' : '');
            const $managedLine = $('<div>').append($('<strong>').text(TP_LAPR_ITEM_LANG.badgeManaged + ': '));
            $managedLine.append(document.createTextNode((account.username || data.login || '') + (endpointText ? ' @ ' + endpointText : '')));
            $details.append($managedLine);

            const context = [];
            if (account.policy_label) context.push(TP_LAPR_ITEM_LANG.policy + ': ' + account.policy_label);
            if (account.next_rotation_at) context.push(TP_LAPR_ITEM_LANG.nextRotation + ': ' + account.next_rotation_at);
            if (lapr.scheduler_enabled !== true) context.push(TP_LAPR_ITEM_LANG.schedulerDisabled);
            if (lapr.can_manage === true && account.endpoint_status === 'disabled') {
                context.push(TP_LAPR_ITEM_LANG.endpointPaused);
            } else if (lapr.can_manage === true && account.endpoint_status !== 'active') {
                context.push(TP_LAPR_ITEM_LANG.endpointUnavailable);
            }
            if (context.length) $details.append($('<div>', { class: 'small mt-1' }).text(context.join(' · ')));
            if (account.is_self_target === true) {
                $details.append($('<div>', { class: 'small text-danger font-weight-bold mt-1' }).text(TP_LAPR_ITEM_LANG.selfRotationWarning));
            }

            if (lapr.can_manage === true
                && account.status === 'active'
                && ['active', 'disabled'].includes(account.endpoint_status)
            ) {
                const endpointPaused = account.endpoint_status === 'disabled';
                $details.append(
                    $('<button>', {
                        type: 'button',
                        class: 'btn btn-sm ' + (endpointPaused ? 'btn-outline-warning' : 'btn-success') + ' mt-2',
                        id: 'card-item-lapr-rotate',
                        'data-account-id': account.id,
                        'data-self-target': account.is_self_target === true ? '1' : '0',
                        'data-endpoint-paused': endpointPaused ? '1' : '0'
                    }).append($('<i>', { class: 'fa-solid fa-rotate mr-1' })).append(document.createTextNode(TP_LAPR_ITEM_LANG.rotateTitle))
                );
            }

            $notice.append($('<div>').text(TP_LAPR_ITEM_LANG.managedNotice));
        }

        if (isCredential) {
            const endpoints = (lapr.credential_endpoints || []).map(function (endpoint) {
                return endpoint.label + (endpoint.ssh_username ? ' (' + endpoint.ssh_username + ')' : '');
            });
            if (endpoints.length > 0) {
                const $credentialLine = $('<div>');
                $credentialLine.append($('<strong>').text(TP_LAPR_ITEM_LANG.badgeCredential + ': '));
                $credentialLine.append(document.createTextNode(endpoints.join(', ')));
                $details.append($credentialLine);
            } else if (!isManaged) {
                $details.append($('<div>').text(TP_LAPR_ITEM_LANG.badgeCredential));
            }
            $notice.append($('<div>', { class: isManaged ? 'mt-2' : '' }).text(TP_LAPR_ITEM_LANG.credentialNotice));
        }

        if (isManaged || isCredential) {
            $details.removeClass('hidden').addClass(isCredential ? 'alert-warning' : 'alert-info');
            if (actionType === 'edit') {
                $notice.removeClass('hidden').addClass(isCredential ? 'alert-warning' : 'alert-info');
            }
            $('.infotip').tooltip();
        }
    }

    function laprItemPost(type, payload, onDone) {
        return $.post(TP_LAPR_ACCOUNTS_URL, {
            type: type,
            key: TP_LAPR_SESSION_KEY,
            data: prepareExchangedData(JSON.stringify(payload || {}), 'encode', TP_LAPR_SESSION_KEY)
        }, function (response) {
            let data;
            try {
                data = prepareExchangedData(response, 'decode', TP_LAPR_SESSION_KEY);
            } catch (error) {
                toastr.error(TP_LAPR_ITEM_LANG.error);
                return;
            }
            onDone(data || {});
        }).fail(function () {
            toastr.error(TP_LAPR_ITEM_LANG.error);
        });
    }

    function laprRotateManagedItem(accountId, isSelfTarget, endpointPaused) {
        const warnings = [];
        if (isSelfTarget) warnings.push(TP_LAPR_ITEM_LANG.selfRotationWarning);
        if (endpointPaused) warnings.push(TP_LAPR_ITEM_LANG.pausedEndpointRotationWarning);
        warnings.push(TP_LAPR_ITEM_LANG.rotateConfirm);
        const confirmation = warnings.map(htmlEncode).join('<br><br>');
        launchConfirmDialog(
            TP_LAPR_ITEM_LANG.rotateTitle,
            DOMPurify.sanitize(confirmation),
            function () { laprStartManagedItemRotation(accountId, endpointPaused); },
            TP_LAPR_ITEM_LANG.rotateTitle
        );
    }

    function laprStartManagedItemRotation(accountId, endpointPaused) {
        $('#card-item-lapr-rotate').prop('disabled', true);
        toastr.info('<i class="fas fa-circle-notch fa-spin mr-1"></i>' + TP_LAPR_ITEM_LANG.rotationInProgress);
        laprItemPost('start_rotation', {
            id: accountId,
            confirm_endpoint_paused: endpointPaused ? 1 : 0
        }, function (data) {
            if (data.error === true) {
                toastr.clear();
                toastr.error(data.message || TP_LAPR_ITEM_LANG.error);
                $('#card-item-lapr-rotate').prop('disabled', false);
                return;
            }
            laprPollManagedItemRotation(data.task_id, 0);
        });
    }

    /**
     * Bounded polling: a background task that never reports back must not leave
     * an endless request loop behind (300 × 2 s ≈ 10 min, same cap as the
     * managed accounts page).
     */
    function laprPollManagedItemRotation(taskId, attempt) {
        laprItemPost('rotation_status', { task_id: taskId }, function (data) {
            if (data.error === true) {
                toastr.clear();
                toastr.error(data.message || TP_LAPR_ITEM_LANG.error);
                $('#card-item-lapr-rotate').prop('disabled', false);
                return;
            }
            if (data.finished !== true) {
                if (attempt + 1 >= TP_LAPR_ROTATION_POLL_MAX_ATTEMPTS) {
                    toastr.clear();
                    toastr.warning(TP_LAPR_ITEM_LANG.rotationTimeout);
                    $('#card-item-lapr-rotate').prop('disabled', false);
                    return;
                }
                setTimeout(function () { laprPollManagedItemRotation(taskId, attempt + 1); }, 2000);
                return;
            }

            toastr.clear();
            if (data.success === true) {
                toastr.success(TP_LAPR_ITEM_LANG.rotationSuccess);
                Details(store.get('teampassItem').id, 'show', true);
            } else if (data.message_code === 'MANUAL_RESYNC_REQUIRED') {
                toastr.error(TP_LAPR_ITEM_LANG.manualResync);
            } else if (data.error_code === 'ERR_HOSTKEY_MISMATCH') {
                toastr.error(TP_LAPR_ITEM_LANG.hostkeyMismatch);
            } else if (data.error_code === 'ERR_ENDPOINT_PAUSED') {
                toastr.warning(TP_LAPR_ITEM_LANG.rotationCancelledEndpointPaused);
            } else {
                toastr.error(TP_LAPR_ITEM_LANG.rotationFailed + ' (' + DOMPurify.sanitize(data.error_code || '') + ')');
            }
            $('#card-item-lapr-rotate').prop('disabled', false);
        });
    }

    $(document).on('click', '#card-item-lapr-rotate', function () {
        const accountId = parseInt($(this).attr('data-account-id'), 10) || 0;
        if (accountId > 0) {
            laprRotateManagedItem(
                accountId,
                String($(this).attr('data-self-target')) === '1',
                String($(this).attr('data-endpoint-paused')) === '1'
            );
        }
    });

    var tpFolderProgress = (function () {
        var _timer = null, _wrap = null, _bar = null;
        function _els() {
            if (!_wrap) _wrap = document.getElementById('tp-folder-progress-wrap');
            if (!_bar)  _bar  = document.getElementById('tp-folder-progress-bar');
        }
        function start() {
            _els(); if (!_wrap) return;
            if (_timer) { clearTimeout(_timer); _timer = null; }
            _bar.classList.remove('tp-progress-done');
            _bar.style.transition = 'none';
            _bar.style.width = '0%';
            _wrap.classList.add('tp-progress-active');
            _bar.offsetWidth; // force reflow to reset transition
            _bar.style.transition = '';
            _bar.style.width = '15%';
        }
        function update(pct) {
            _els(); if (!_wrap) return;
            _bar.style.width = Math.min(Math.max(pct, 5), 95) + '%';
        }
        function done() {
            _els(); if (!_wrap) return;
            _bar.style.width = '100%';
            _timer = setTimeout(function () {
                _bar.classList.add('tp-progress-done');
                _timer = setTimeout(function () {
                    _wrap.classList.remove('tp-progress-active');
                    _bar.style.width = '0%';
                    _bar.classList.remove('tp-progress-done');
                    _timer = null;
                }, 400);
            }, 50);
        }
        return { start: start, update: update, done: done };
    }());

    function tpEscapeHtmlAttribute(value) {
        return String(value).replace(/[&<>"']/g, function(char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];
        });
    }

    /**
     * Keep the line breaks of a plain-text item description.
     *
     * API clients (browser extension, mobile application) store the text of a textarea: real
     * line breaks and no markup, which collapse into spaces once rendered as HTML, and were
     * lost when the editor saved them back. Markup from the rich-text editor, and text
     * without any line break, are returned unchanged. The caller still purifies the result.
     * Same rule as otvSanitizeDescription() on the Secure Send page.
     *
     * @param {string} decoded Description after htmlDecode()
     * @return {string} HTML
     */
    function descriptionLineBreaksToHtml(decoded) {
        const text = String(decoded || '');
        if (/[\r\n]/.test(text) === false || /<[a-z!\/][^>]*>/i.test(text) === true) {
            return text;
        }
        return tpEscapeHtmlAttribute(text).replace(/\r\n|\r|\n/g, '<br>');
    }

    /**
     * One status line of the item view: an icon and a sentence.
     *
     * @param {string} icon Font Awesome classes
     * @param {string} text Plain text, encoded here
     * @return {string} HTML of the line content
     */
    function itemViewStatusLineHtml(icon, text) {
        return '<i class="' + icon + ' fa-fw" aria-hidden="true"></i><span>' + tpEscapeHtmlAttribute(text) + '</span>';
    }

    function updateItemNotificationStatusVisual(isEnabled) {
        const enabled = isEnabled === true;
        const title = enabled === true ? TP_NOTIFICATION_ENGAGED : TP_NOTIFICATION_NOT_ENGAGED;

        // The action still opens the notification modal; it only shows the current state
        $('#item-action-notify')
            .toggleClass('is-active', enabled)
            .attr('aria-pressed', enabled === true ? 'true' : 'false')
            .attr('title', title);

        $('#item-action-notify-icon')
            .removeClass('fa-regular fa-solid fa-bell fa-bell-slash text-success text-warning')
            .addClass(enabled === true ? 'fa-solid fa-bell' : 'fa-regular fa-bell');

        if ($('#card-item-misc-notification').length > 0) {
            $('#card-item-misc-notification').html(
                itemViewStatusLineHtml(enabled === true ? 'fa-solid fa-bell' : 'fa-regular fa-bell-slash', title)
            );
        }
    }

    /**
     * Show on a copy button, for a moment, that its value reached the clipboard.
     *
     * @param {Element} button The copy button
     * @return {void}
     */
    function markItemViewCopied(button) {
        const $button = $(button);
        const $icon = $button.find('i').first();
        if ($button.data('copiedTimer') === undefined) {
            $button.data('copiedIcon', $icon.attr('class'));
        } else {
            clearTimeout($button.data('copiedTimer'));
        }
        $icon.attr('class', 'fa-solid fa-check');
        $button.addClass('is-copied').data('copiedTimer', setTimeout(function() {
            $icon.attr('class', $button.data('copiedIcon'));
            $button.removeClass('is-copied').removeData('copiedTimer');
        }, 1500));
    }

    /**
     * Decode the exact UTF-8 bytes after the generic response purifier has run.
     * Render the result as text or escape it for the HTML sink.
     *
     * @param {string} encodedName Base64 transport value from the attachment response
     * @return {string}
     */
    function decodeItemAttachmentFilename(encodedName) {
        const bytes = Uint8Array.from(atob(encodedName || ''), char => char.charCodeAt(0));
        return new TextDecoder('utf-8', {ignoreBOM: true}).decode(bytes);
    }

    /**
     * Card of an attached file, shared by the item view and the edit form so they never drift.
     *
     * @param {object} value Attachment as returned by showDetailsStep2
     * @param {boolean} withDelete True in the edit form: adds the delete action
     * @return {string} HTML of the card
     */
    function itemAttachmentCardHtml(value, withDelete) {
        const fileLabel = htmlEncode(decodeItemAttachmentFilename(value.filename_b64));
        return '<div class="tp-item-file' + (withDelete === true ? ' edit-attachment-div' : '') + '">' +
            '<span class="tp-item-file-icon"><i class="' + value.icon + '" aria-hidden="true"></i></span>' +
            '<div class="tp-item-file-body">' +
            '<div class="tp-item-file-name" title="' + fileLabel + '">' + fileLabel + '</div>' +
            '<div class="tp-item-file-meta">' + (value.extension ? htmlEncode(String(value.extension).toUpperCase()) + ' · ' : '') + htmlEncode(value.size) + '</div>' +
            '</div>' +
            '<div class="tp-item-file-actions">' +
            (value.is_image === 1 ?
                '<button type="button" class="tp-item-file-action preview-image infotip" data-file-id="' + value.id + '" data-file-label="' + fileLabel + '" title="<?php echo $lang->get('see'); ?>" aria-label="<?php echo $lang->get('see'); ?>">' +
                '<i class="fa-solid fa-eye"></i></button>' : '') +
            '<a class="tp-item-file-action infotip" href="sources/downloadFile.php?fileid=' + value.id + '&amp;key=<?php echo $session->get('key'); ?>&amp;key_tmp=' + value.key + '" title="<?php echo $lang->get('download'); ?>" aria-label="<?php echo $lang->get('download'); ?>">' +
            '<i class="fa-solid fa-file-download"></i></a>' +
            (withDelete === true ?
                '<button type="button" class="tp-item-file-action tp-item-file-action-danger delete-file" data-file-id="' + value.id + '" data-file-name="' + fileLabel + '" title="<?php echo $lang->get('delete'); ?>" aria-label="<?php echo $lang->get('delete'); ?>">' +
                '<i class="fa-solid fa-trash" aria-hidden="true"></i></button>' : '') +
            '</div>' +
            '</div>';
    }

    /**
     * Copy through the shared helper and report a rejected write to the caller.
     */
    async function copyToClipboard(text, clearAfter = 0) {
        if (await tpClipboardCopy(text, clearAfter) === false) {
            throw new Error('Clipboard unavailable');
        }
    }

    /**
     * Start edition lock heartbeat via AJAX.
     * Sends a renew_lock request every thirty seconds while the editor is open.
     */
    function startEditionLockHeartbeat(itemId, leaseId) {
        if (editionLockItemId === Number(itemId) && editionLeaseId === leaseId && editionLockInterval !== null) {
            return;
        }
        if (editionLockItemId !== Number(itemId) || editionLeaseId !== leaseId) {
            releaseOpenItemEditor(editionLockItemId);
        }
        stopEditionLockHeartbeat()
        if (!itemId) return
        editionLockLostItemId = 0
        editionLockItemId = Number(itemId)
        editionLeaseId = leaseId

        const timer = setInterval(function() {
            var data = {
                'item_id': parseInt(itemId),
                'action': 'renew_lock',
                'edition_lease_id': leaseId,
            }
            $.post(
                'sources/items.queries.php', {
                    type: 'handle_item_edition_lock',
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                }
            ).done(function(response) {
                if (editionLockInterval !== timer) return
                const data = decodeQueryReturn(response, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'handle_item_edition_lock')
                if (data?.edition_lock_lost === true) markEditionLockLost(itemId)
            })
            if (debugJavascript === true) console.log('Lock heartbeat sent for item ' + itemId)
        }, 30000)
        editionLockInterval = timer

        if (debugJavascript === true) console.log('Edition lock heartbeat started for item ' + itemId)
    }

    function showEditionLockLost() {
        toastr.warning(<?php echo json_encode($lang->get('edition_lock_lost'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>, '', {
            timeOut: 0, closeButton: true
        })
    }

    function markEditionLockLost(itemId) {
        if (editionLockLostItemId === Number(itemId)) return
        editionLockLostItemId = Number(itemId)
        stopEditionLockHeartbeat()
        showEditionLockLost()
    }

    /**
     * Stop edition lock heartbeat
     */
    function stopEditionLockHeartbeat() {
        editionLockItemId = 0
        editionLeaseId = 0
        if (editionLockInterval !== null) {
            clearInterval(editionLockInterval)
            editionLockInterval = null
            if (debugJavascript === true) console.log('Edition lock heartbeat stopped')
        }
    }

    function clearLocalEditionLock(itemId) {
        itemId = parseInt(itemId, 10)
        if (!itemId) return

        if (window.tpLockedItems) {
            delete window.tpLockedItems[itemId]
        }
        if (typeof window.tpWsRemoveEditionLock === 'function') {
            window.tpWsRemoveEditionLock(itemId)
        }
        if (typeof window.tpWsRemoveEditionLockDetail === 'function') {
            window.tpWsRemoveEditionLockDetail(itemId)
        }
    }

    function stopConsultationPresence(itemId) {
        if (typeof window.tpWsStopItemView === 'function') {
            window.tpWsStopItemView(itemId)
        }
    }

    function resumeConsultationPresenceForVisibleItem(itemId) {
        itemId = parseInt(itemId || 0, 10)
        if (!itemId || typeof window.tpWsStartItemView !== 'function') return

        const $detailsContainer = $('#items-details-container')
        if ($detailsContainer.hasClass('hidden')) return
        if (parseInt($detailsContainer.data('id'), 10) !== itemId) return

        const itemState = store.get('teampassItem') || {}
        const folderId = parseInt(
            itemState.folderId ||
            itemState.tree_id ||
            $('#list-item-row_' + itemId).data('item-tree-id') ||
            0,
            10
        )
        if (!folderId) return

        window.tpWsStartItemView(itemId, folderId)
    }

    let cachedEditionItemId = 0
    function sendItemEditionRelease(itemId, leaseId, keepalive) {
        const key = '<?php echo $session->get('key'); ?>'
        const request = {
            type: 'handle_item_edition_lock',
            data: prepareExchangedData(JSON.stringify({item_id: itemId, action: 'release_lock', edition_lease_id: leaseId}), 'encode', key),
            key: key
        }
        if (!keepalive) {
            $.post('sources/items.queries.php', request, reportBackgroundQueryError)
            return
        }
        const headers = {}
        if (typeof CSRFP !== 'undefined') {
            headers[CSRFP.CSRFP_TOKEN] = CSRFP._getAuthKey()
        }
        fetch('sources/items.queries.php', {method: 'POST', headers: headers, body: new URLSearchParams(request), keepalive: true})
            .catch(function() {}) // A failed request leaves the normal lease expiry in effect.
    }

    function releaseOpenItemEditor(itemId, keepalive = false) {
        if (!itemId || Number(itemId) !== editionLockItemId) return
        const leaseId = editionLeaseId
        stopEditionLockHeartbeat()
        sendItemEditionRelease(itemId, leaseId, keepalive)
    }

    window.addEventListener('pagehide', function(event) {
        const itemId = editionLockItemId
        cachedEditionItemId = event.persisted ? itemId : 0
        releaseOpenItemEditor(itemId, true)
        if (!event.persisted) stopConsultationPresence()
    })
    window.addEventListener('pageshow', function(event) {
        if (event.persisted && cachedEditionItemId) {
            markEditionLockLost(cachedEditionItemId)
            cachedEditionItemId = 0
        }
    })

    // Manage memory
    browserSession(
        'init',
        'teampassApplication', {
            lastItemSeen: false,
            itemsListFolderId: false,
            highlightSelected: parseInt(<?php echo (int) ($SETTINGS['highlight_selected'] ?? 0); ?>),
            highlightFavorites: parseInt(<?php echo (int) ($SETTINGS['highlight_favorites'] ?? 0); ?>),
            hibpEnabled: parseInt(<?php echo isset($SETTINGS['hibp_enabled']) ? (int) $SETTINGS['hibp_enabled'] : 0; ?>),
            hibpIntervalDays: parseInt(<?php echo isset($SETTINGS['hibp_check_interval_days']) ? (int) $SETTINGS['hibp_check_interval_days'] : 7; ?>)
        }
    );
    // browserSession('init') only creates the keys missing from an existing store
    // (teampassApplication is already initialized by load.js.php), it never refreshes
    // a value that is already there. Admin settings must therefore be re-applied
    // explicitly, before the folder tree and the first item list are rendered.
    store.update('teampassApplication', function(app) {
        app.highlightSelected = parseInt(<?php echo (int) ($SETTINGS['highlight_selected'] ?? 0); ?>)
        app.highlightFavorites = parseInt(<?php echo (int) ($SETTINGS['highlight_favorites'] ?? 0); ?>)
        app.hibpEnabled = parseInt(<?php echo isset($SETTINGS['hibp_enabled']) ? (int) $SETTINGS['hibp_enabled'] : 0; ?>)
        app.hibpIntervalDays = parseInt(<?php echo isset($SETTINGS['hibp_check_interval_days']) ? (int) $SETTINGS['hibp_check_interval_days'] : 7; ?>)
    })

    if (debugJavascript === true) {
        console.log('User information')
        console.log(store.get('teampassUser'))
    }

    const paymentCards = window.tpPaymentCards?.attach(document.getElementById('payment-cards-modal'));
    const deliverFolderNodes = (parent, nodes, callback) => {
        callback(paymentCards ? paymentCards.withNode(parent, nodes) : nodes);
    };

    // Build tree
    $('#jstree').jstree({
        'core': {
            'animation': 0,
            'check_callback': true,
            'data': function(node, callback) {
                if (debugJavascript === true) {
                    console.info('Les répertoires sont chargés');
                    console.log(node);
                }
                var treeVersion = ''
                try { treeVersion = localStorage.getItem('tp_tree_version') || '' } catch(e) {}

                var forceRefresh = store.get('teampassApplication') !== undefined ?
                    store.get('teampassApplication').jstreeForceRefresh : 0

                // Clear localStorage version on force refresh to get fresh data
                if (parseInt(forceRefresh) === 1) {
                    treeVersion = ''
                    try { localStorage.removeItem('tp_tree_version') } catch(e) {}
                }

                $.ajax({
                    url: './sources/tree.php',
                    dataType: 'json',
                    data: {
                        'id': node.id.split('_')[1],
                        'force_refresh': forceRefresh,
                        'tree_version': treeVersion
                    },
                    success: function(response) {
                        if (response && response.unchanged === true) {
                            // Use cached data from localStorage
                            try {
                                var cached = JSON.parse(localStorage.getItem('tp_tree_data'))
                                if (cached) {
                                    deliverFolderNodes(node.id, cached, callback)
                                    return
                                }
                            } catch(e) {}
                            // Fallback: if cache corrupted, reload without version
                            $.ajax({
                                url: './sources/tree.php',
                                dataType: 'json',
                                data: {
                                    'id': node.id.split('_')[1],
                                    'force_refresh': 1
                                },
                                success: function(resp) {
                                    var treeData = resp.tree || resp
                                    try {
                                        localStorage.setItem('tp_tree_version', resp.version || '')
                                        localStorage.setItem('tp_tree_data', JSON.stringify(treeData))
                                    } catch(e) {}
                                    deliverFolderNodes(node.id, treeData, callback)
                                }
                            })
                        } else if (response && response.tree) {
                            // New data received
                            try {
                                localStorage.setItem('tp_tree_version', response.version || '')
                                localStorage.setItem('tp_tree_data', JSON.stringify(response.tree))
                            } catch(e) {}
                            deliverFolderNodes(node.id, response.tree, callback)
                        } else {
                            // Fallback for unexpected response format (raw array)
                            deliverFolderNodes(node.id, response, callback)
                        }
                    },
                    error: function() {
                        // On error, try localStorage fallback
                        try {
                            var cached = JSON.parse(localStorage.getItem('tp_tree_data'))
                            if (cached) {
                                deliverFolderNodes(node.id, cached, callback)
                                return
                            }
                        } catch(e) {}
                        callback([])
                    }
                })
            },
            'strings': {
                'Loading ...': '<?php echo $lang->get('loading'); ?>...'
            },
            'themes': {
                'icons': false,
            },
        },
        'search': {
            'search_callback': function(str, node) {
                // jsTree labels contain icons and escaped names; search their displayed text.
                return htmlDecode(node.text).toLowerCase().indexOf(str.toLowerCase()) !== -1;
            }
        },
        'plugins': [
            'state', 'search'
        ]
    })
    // On node select
    .bind('select_node.jstree', function(e, data) {
        if (paymentCards && data.node.id === paymentCards.nodeId) {
            data.instance.deselect_node(data.node, true);
            if (previousSelectedFolder > 0) {
                data.instance.select_node('li_' + previousSelectedFolder, true, true);
            }
            paymentCards.open();
            return;
        }
        if (debugJavascript === true) console.log('JSTREE BIND');
        selectedFolder = $('#jstree').jstree('get_selected', true)[0]
        selectedFolderId = parseInt(selectedFolder.id.split('_')[1]);

        // manage icon open/closed
        var selectedFolderIcon = $('#fld_'+selectedFolderId).children('.tree-folder').attr('data-folder'),
            selectedFolderIconSelected = $('#fld_'+selectedFolderId).children('.tree-folder').attr('data-folder-selected');

        // remove selected on previous folder
        $($('#fld_'+previousSelectedFolder).children('.tree-folder'))
            .removeClass($('#fld_'+previousSelectedFolder).children('.tree-folder').attr('data-folder-selected'))
            .addClass($('#fld_'+previousSelectedFolder).children('.tree-folder').attr('data-folder'));
        // show selected icon
        $('#fld_'+selectedFolderId).children('.tree-folder')
            .removeClass(selectedFolderIcon)
            .addClass(selectedFolderIconSelected);

        if (debugJavascript === true) {
            console.info('SELECTED NODE ' + selectedFolderId + " -- " + startedItemsListQuery);
            console.log(selectedFolder);
            console.log(selectedFolder.original.is_pf)
        }

        store.update(
            'teampassApplication',
            function(teampassApplication) {
                teampassApplication.selectedFolder = selectedFolderId,
                teampassApplication.itemsListFolderId = selectedFolderId,
                teampassApplication.selectedFolderTitle = selectedFolder.a_attr['data-title'],
                teampassApplication.selectedFolderParentId = selectedFolder.parent !== "#" ? selectedFolder.parent.split('_')[1] : 0,
                teampassApplication.selectedFolderParentTitle = selectedFolder.a_attr['data-title'],
                teampassApplication.selectedFolderIcon = selectedFolderIcon,
                teampassApplication.selectedFolderIconSelected = selectedFolderIconSelected,
                teampassApplication.selectedFolderIsPF = selectedFolder.original.is_pf,
                teampassApplication.userCanEdit = selectedFolder.original.can_edit
            }
        )
        store.update(
            'teampassItem',
            function(teampassItem) {
                teampassItem.folderId = selectedFolderId
            }
        );
        
        // Prepare list of items
        if (data.event || (startedItemsListQuery === false && treeCountersRefreshPending === false)) {
            startedItemsListQuery = true;
            ListerItems(selectedFolderId, '', 0, 0, true);
        }

        previousSelectedFolder = selectedFolderId;
        initialPageLoad = false;

        // Subscribe to WebSocket notifications for this folder
        if (typeof window.tpWsSubscribeToFolder === 'function') {
            window.tpWsSubscribeToFolder(selectedFolderId);
        }
    })
    // Search in tree
    .bind('search.jstree', function(e, data) {
        if (data.nodes.length == 1) {
            if (paymentCards && data.nodes[0].id === paymentCards.nodeId) {
                return;
            }
            //open the folder
            startedItemsListQuery = true;
            ListerItems($('#jstree li>a.jstree-search').attr('id').split('_')[1], '', 0, 0, true);
        }
    });

    // Find folders in jstree
    $('#jstree_search')
        .keypress(function(e) {
            if (e.keyCode === 13) {
                $('#jstree').jstree('search', $('#jstree_search').val());
            }
        })
        .focus(function() {
            $(this).val('');
        })
        .blur(function() {
            $(this).val(folderSearchCriteria);
        });

    // Is this a short url
    var queryDict = {},
        showItemOnPageLoad = false,
        folderOpenedFromUrl = false,
        itemIdToShow = '',
        itemActionOnLoad = 'show';
    location.search.substr(1).split("&").forEach(function(item) {
        queryDict[item.split("=")[0]] = item.split("=")[1]
    });

    // Deep-link: `group` alone opens the folder (command palette folder result),
    // `group` + `id` also opens the item card.
    var folderIdFromUrl = (queryDict['group'] !== undefined && queryDict['group'] !== '') ?
        parseInt(queryDict['group'], 10) : NaN;

    if (isNaN(folderIdFromUrl) === false) {
        folderOpenedFromUrl = true;
        showItemOnPageLoad = queryDict['id'] !== undefined && queryDict['id'] !== '';

        if (showItemOnPageLoad === true) {
            // Show cog
            toastr.remove();
            loadingToast = toastr.info('<?php echo $lang->get('loading_item'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });

            // Store current view
            savePreviousView();
        }

        // Store the folder to open.
        // Merge into the existing store instead of replacing it: store.set() would
        // drop every other teampassApplication entry (foldersList, itemsList, ...).
        store.update(
            'teampassApplication',
            function(app) {
                app.selectedFolder = folderIdFromUrl
                app.itemsListFolderId = folderIdFromUrl
                if (showItemOnPageLoad === true) {
                    app.selectedItem = parseInt(queryDict['id'])
                }
                app.highlightSelected = parseInt(<?php echo (int) ($SETTINGS['highlight_selected'] ?? 0); ?>)
                app.highlightFavorites = parseInt(<?php echo (int) ($SETTINGS['highlight_favorites'] ?? 0); ?>)
                app.hibpEnabled = parseInt(<?php echo isset($SETTINGS['hibp_enabled']) ? (int) $SETTINGS['hibp_enabled'] : 0; ?>)
                app.hibpIntervalDays = parseInt(<?php echo isset($SETTINGS['hibp_check_interval_days']) ? (int) $SETTINGS['hibp_check_interval_days'] : 7; ?>)
            }
        );
        store.update(
            'teampassItem',
            function(teampassItem) {
                teampassItem.folderId = folderIdFromUrl
            }
        );

        startedItemsListQuery = true;

        if (showItemOnPageLoad === true) {
            itemIdToShow = queryDict['id'];

            // F8 "Fix it now" deep-link: open the item straight in edit mode so the
            // password generator is ready (index.php?page=items&group=..&id=..&action=edit).
            if (queryDict['action'] === 'edit') {
                itemActionOnLoad = 'edit';
            }
        }
    }

    // Close on escape key
    $(document).keyup(function(e) {
        if (e.keyCode == 27) {
            closeItemDetailsCard();
        }
    });

    // Load list of visible folders once jstree data is ready
    // Uses loaded.jstree event instead of arbitrary 500ms delay
    $('#jstree').one('loaded.jstree', function() {
        // Refresh visible folders / session rights, then select the current folder.
        // do_refresh=false: the tree just loaded, no second rebuild needed.
        let groupe_id = store.get('teampassApplication').itemsListFolderId ||
                        store.get('teampassApplication').selectedFolder || '';

        refreshTree(groupe_id, false, true);
    });

    // What do we do if a folder is selected?
    if (store.get('teampassApplication') !== undefined &&
        store.get('teampassApplication').selectedFolder !== undefined &&
        store.get('teampassApplication').selectedFolder !== '' &&
        folderOpenedFromUrl === true
    ) {
        startedItemsListQuery = true;

        // Hide/show list of subfolders
        $('#table_teampass_subfolders_list').toggleClass('hidden', store.get('teampassUser').show_subfolders !== 1);
        // Preload list of items
        ListerItems(store.get('teampassApplication').itemsListFolderId, '', 0);
    } else {
        // What if no folder is selected?
        
        // Hide list of subfolders
        $('#table_teampass_subfolders_list').addClass('hidden');
    }

    // Keep the scroll position
    $(window).on("scroll", function() {
        if ($('#folders-tree-card').hasClass('hidden') === false) {
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    tempScrollTop: $(window).scrollTop()
                }
            );
        }
    });


    // Ensure correct height of folders tree
    $('#jstree').height(screenHeight - 270);
    $('.card-body .table-responsive').height(screenHeight - 270);
    $('#items-details-container').height(screenHeight - 270 + 59); // 59 = tables header/borders

    // Prepare iCheck format for checkboxes
    $('input[type="checkbox"].flat-blue, input[type="radio"].flat-blue').iCheck({
        checkboxClass: 'icheckbox_flat-blue',
        radioClass: 'iradio_flat-blue'
    });

    // Prepare some UI elements
    $('#limited-search').prop('checked', <?php echo (int) $SETTINGS['limited_search_default'] === 1 ? true : false; ?>);
    $('#table_teampass_items_list').toggleClass('tp-show-corrupted-items', showCorruptedItemsInList === true);

    // Icon pickers (assets/js/icon-picker.js): the item icon in the form title, the folder icons
    tpIconPicker.attach({
        input: '#form-item-icon',
        toggle: '#form-item-icon-toggle',
        host: '.tp-item-form-icon-menu',
        preview: '#form-item-icon-show',
        suggestions: 'item',
        onChange: refreshItemFormUnsavedBadge
    });
    tpIconPicker.attachField('#form-folder-add-icon', 'folder');
    tpIconPicker.attachField('#form-folder-add-icon-selected', 'folder');

    // Copy buttons of the item view (login, email, url, custom fields). Bound once: the former
    // per-item binding added one more listener, hence one more copy, at every item shown.
    $(document).on('click', '.btn-copy-clipboard-clear', async function() {
        try {
            // Retrieve the target defined by data-clipboard-target
            const targetId = this.getAttribute('data-clipboard-target');

            if (!targetId) return;

            // Grab the node (login => <span>, url => <span> ou <a>, email => <span>, etc.)
            const $el = $('#'+targetId);
            if ($el.length === 0) throw new Error('target-not-found');

            // Compute text to copy depending on element type
            let textToCopy = '';
            if ($el.is('input, textarea')) {
                textToCopy = $el.val() || '';
            } else if ($el.is('a')) {
                // For links, prefer href; fallback to visible text
                textToCopy = $el.attr('href') || ($el.text() || '').trim();
            } else {
                // span/div/etc.
                textToCopy = ($el.text() || '').trim();
            }
            if (!textToCopy) throw new Error('empty');

            // Copy to clipboard
            await copyToClipboard(textToCopy);
            markItemViewCopied(this);

            // Success toast
            toastr.remove();
            toastr.info(
                '<?php echo $lang->get("copy_to_clipboard"); ?>',
                '', {
                    timeOut: 2000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                }
            );
        } catch (error) {
            toastr.error(
                '<?php echo $lang->get("clipboard_error"); ?>',
                '', {
                    timeOut: 3000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                }
            );
        }
    });

    // Manage the password show button
    // including autohide after a couple of seconds
    let isPasswordVisible = false;
    let passwordTimeout = null;
    const passwordOverviewDelay = <?php echo isset($SETTINGS['password_overview_delay']) && (int) $SETTINGS['password_overview_delay'] > 0 ? (int) $SETTINGS['password_overview_delay'] * 1000 : 4000; ?>;
    $(document).on('click', '#card-item-pwd-toggle-button', function () {
        const $icon = $('.pwd-toggle-icon');
        const $button = $(this);
        const $pwdField = $('#card-item-pwd');

        // Toggle password visibility
        if (!isPasswordVisible) {
            // Get the password
            getItemPassword(
                'at_password_shown',
                'item_id',
                store.get('teampassItem').id
            ).then(item_pwd => {
                if (item_pwd) {
                    isPasswordVisible = true;

                    // Update UI
                    $icon
                        .removeClass('fa-regular fa-eye')
                        .addClass('fa-solid fa-eye-slash text-warning');

                    $pwdField
                        .text(item_pwd)
                        .addClass('pointer_none');

                    // Optional auto-hide after delay
                    clearTimeout(passwordTimeout);
                    passwordTimeout = setTimeout(() => {
                        hidePassword($icon, $pwdField);
                    }, passwordOverviewDelay);
                    startItemViewTimer(document.getElementById('card-item-pwd-timer'), passwordOverviewDelay / 1000, 0);
                }
            });
        } else {
            // Hide password immediately
            clearTimeout(passwordTimeout);
            hidePassword($icon, $pwdField);
        }
    });

    function hidePassword($icon, $pwdField) {
        isPasswordVisible = false;
        stopItemViewTimer(document.getElementById('card-item-pwd-timer'));
        $icon
            .removeClass('fa-solid fa-eye-slash text-warning')
            .addClass('fa-regular fa-eye');
        $pwdField
            .html('<?php echo $var['hidden_asterisk']; ?>')
            .removeClass('pointer_none');
    }

    function resetPasswordDisplay() {
        const $icon = $('.pwd-toggle-icon');
        const $pwdField = $('#card-item-pwd');

        isPasswordVisible = false;
        clearTimeout(passwordTimeout);
        stopItemViewTimer(document.getElementById('card-item-pwd-timer'));

        $icon
            .removeClass('fa-solid fa-eye-slash text-warning')
            .addClass('fa-regular fa-eye');

        $pwdField
            .html('<?php echo $var['hidden_asterisk']; ?>')
            .removeClass('pointer_none');

        $('#card-item-pwd-security-badge').addClass('hidden').removeClass('badge-success badge-danger badge-warning');
    }

    /**
     * Markup of a countdown ring of the item view (shown password, OTP code).
     *
     * @param {string} id - Id of the ring
     * @return {string}
     */
    function itemViewTimerHtml(id) {
        return '<svg class="tp-item-view-timer hidden" id="' + id + '" viewBox="0 0 18 18" aria-hidden="true">' +
            '<circle class="tp-item-view-timer-track" cx="9" cy="9" r="7"></circle>' +
            '<circle class="tp-item-view-timer-arc" cx="9" cy="9" r="7" pathLength="100"></circle></svg>';
    }

    /**
     * Show a countdown ring and empty it over a whole period, starting from the time already gone.
     *
     * @param {Element|null} ring    - The .tp-item-view-timer element
     * @param {number}       period  - Seconds for the ring to empty completely
     * @param {number}       elapsed - Seconds of the period already gone
     * @return {void}
     */
    function startItemViewTimer(ring, period, elapsed) {
        if (ring === null || period <= 0) {
            return;
        }
        ring.classList.remove('is-running', 'hidden');
        ring.style.setProperty('--tp-item-view-timer-period', period + 's');
        ring.style.setProperty('--tp-item-view-timer-elapsed', '-' + Math.min(Math.max(elapsed, 0), period) + 's');
        // Reading the layout restarts the animation when the ring is reused
        void ring.getBoundingClientRect();
        ring.classList.add('is-running');
    }

    /**
     * Hide a countdown ring of the item view.
     *
     * @param {Element|null} ring - The .tp-item-view-timer element
     * @return {void}
     */
    function stopItemViewTimer(ring) {
        if (ring !== null) {
            ring.classList.remove('is-running');
            ring.classList.add('hidden');
        }
    }


    /**
     * Update an existing toast in place: change message, type (color), and auto-close delay.
     * Falls back to creating a new toast if the original was already dismissed.
     *
     * @param {jQuery}  $toast   - The jQuery element returned by toastr.info/success/etc.
     * @param {string}  type     - 'success', 'error', 'warning', or 'info'
     * @param {string}  message  - New HTML message content
     * @param {object}  [options] - { timeOut: ms (default 3000, 0 = no auto-close) }
     */
    function toastrUpdate($toast, type, message, options) {
        if (!$toast || !$toast.length || !$toast.is(':visible')) {
            toastr[type](message, '', options)
            return
        }
        var opts = options || {}
        var timeOut = opts.timeOut !== undefined ? opts.timeOut : 3000

        // Update message
        $toast.find('.toast-message').html(message)

        // Update type/color
        $toast.removeClass('toast-info toast-success toast-error toast-warning')
            .addClass('toast-' + type)

        // Auto-close after delay
        if (timeOut > 0) {
            setTimeout(function () {
                toastr.clear($toast)
            }, timeOut)
        }
    }

    /**
     * Shared callback for background queries (attachments confirmation,
     * edition lock release, ...): surfaces a server-side error that would
     * otherwise fail silently.
     *
     * @param {string} ret - Encrypted server response
     */
    function reportBackgroundQueryError(ret) {
        ret = prepareExchangedData(ret, 'decode', '<?php echo $session->get('key'); ?>')
        if (ret && ret.error === true && ret.message) {
            toastr.error(ret.message, '', { timeOut: 5000, progressBar: true })
        }
    }

    // Manage folders action
    $('.tp-action').click(function() {
        if (itemDetailsState?.loading && $(this).hasClass('tp-item-view-action')) {
            return false;
        }
        // Ensure that the local storage data is consistent with what is
        // displayed on the screen.
        const item_dom_id = parseInt($('#items-details-container').data('id'));
        const item_storage_id = parseInt(store.get('teampassItem').id);

        // Prevent usage of items actions when local storage and DOM are out
        // of sync. Let the user create a new item or refresh data even if the
        // IDs don't match.
        if ($(this).data('folder-action') === undefined
            && $(this).data('item-action') !== undefined
            && $(this).data('item-action') !== 'new'
            && $(this).data('item-action') !== 'reload' 
            && item_dom_id !== item_storage_id) {

            // Display error and stop
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('data_inconsistency'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        // SHow user
        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?><i class="fa-solid fa-circle-notch fa-spin fa-2x ml-3"></i>');

        if ($(this).data('folder-action') === 'refresh') {
            if (selectedFolderId !== '') {
                refreshTree(selectedFolderId, true, true);
            } else {
                refreshTree('', true, true);
            }
            toastr.remove();

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'expand') {
            $('#jstree').jstree('open_all');
            toastr.remove();

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'collapse') {
            $('#jstree').jstree('close_all');
            toastr.remove();

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'add') {
            if (debugJavascript === true) console.info('SHOW ADD FOLDER');
            toastr.remove();

            // Check privileges
            if (store.get('teampassItem').hasAccessLevel < 20 &&
                store.get('teampassUser').can_create_root_folder === 0
            ) {
                toastr.error(
                    '<?php echo $lang->get('error_not_allowed_to'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Store current view
            savePreviousView('.form-folder-add');

            // Store last
            // Show copy form
            $('.form-item, .form-item-action, #folders-tree-card, .columns-position').addClass('hidden');
            $('.form-folder-add').removeClass('hidden');

            // Prepare some data in the form
            if (selectedFolder.parent !== undefined && selectedFolder.parent !== '') {
                $('#form-folder-add-parent').val(selectedFolder.id.split('_')[1]).change();
            }

            $('#form-folder-add-label, #form-folder-add-parent').prop('disabled', false);

            $('#form-folder-add-label')
                .val('')
                .focus();
            $('#form-folder-add-icon-selected, #form-folder-add-icon').val('');
            tpIconPicker.refresh();
            // Preset complexity to the parent folder's minimal level
            // (the server rejects a lower value)
            if (isNaN(parseInt(store.get('teampassItem').folderComplexity)) === false) {
                $('#form-folder-add-complexicity').val(store.get('teampassItem').folderComplexity).change();
            }
            // Set type of action for the form
            $('#form-folder-add').data('action', 'add');

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'edit') {
            if (debugJavascript === true) console.info('SHOW EDIT FOLDER');
            toastr.remove();
            // Check privileges
            if (store.get('teampassItem').hasAccessLevel < 20) {
                toastr.error(
                    '<?php echo $lang->get('error_not_allowed_to'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }
            if (debugJavascript === true) console.log(store.get('teampassApplication'));

            // Store current view
            savePreviousView('.form-folder-add');

            // Show edit form
            $('.form-item, .form-item-action, #folders-tree-card, .columns-position').addClass('hidden');
            $('.form-folder-add').removeClass('hidden');
            // Prepare some data in the form
            $("#form-folder-add-parent option[value='" + store.get('teampassApplication').selectedFolder + "']")
                .prop('disabled', true);
            $('#form-folder-add-parent').val(store.get('teampassApplication').selectedFolderParentId).change();
            $("#form-folder-add-parent option[value='" + store.get('teampassApplication').selectedFolderParentId + "']")
                .prop('disabled', false);
            $('#form-folder-add-label')
                .val(store.get('teampassApplication').selectedFolderParentTitle)
                .focus();
            // is PF 1st level
            if (store.get('teampassApplication').selectedFolderIsPF === 1 && store.get('teampassApplication').selectedFolderParentId !== 0) {
                $('#form-folder-add-label, #form-folder-add-parent').prop('disabled', false);
            } else if (userCanManageSharedFolders === false) {
                $('#form-folder-add-label, #form-folder-add-parent').prop('disabled', true);
            } else {
                $('#form-folder-add-label, #form-folder-add-parent').prop('disabled', false);
            }

            $('#form-folder-add-complexicity').val(store.get('teampassItem').folderComplexity).change();
            $('#form-folder-add-icon')
                .val(store.get('teampassApplication').selectedFolderIcon);
            $('#form-folder-add-icon-selected')
                .val(store.get('teampassApplication').selectedFolderIconSelected);
            tpIconPicker.refresh();
            // Set type of action for the form
            $('#form-folder-add').data('action', 'update');

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'copy') {
            if (debugJavascript === true) console.info('SHOW COPY FOLDER');
            toastr.remove();
            // Check privileges
            if (store.get('teampassItem').hasAccessLevel < 20) {
                toastr.error(
                    '<?php echo $lang->get('error_not_allowed_to'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Store current view
            savePreviousView('.form-folder-copy');

            // Show copy form
            $('.form-item, .form-item-action, #folders-tree-card, .columns-position').addClass('hidden');
            $('.form-folder-copy').removeClass('hidden');
            // Prepare some data in the form
            $('#form-folder-copy-source').val(store.get('teampassApplication').selectedFolder).change();
            //$("#form-folder-copy-destination option[value='"+selectedFolder.id.split('_')[1]+"']")
            //.prop('disabled', true);
            $('#form-folder-copy-destination').val(0).change();
            $('#form-folder-copy-label')
                .val(store.get('teampassApplication').selectedFolderTitle + ' <?php echo strtolower($lang->get('copy')); ?>')
                .focus();

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'delete') {
            if (debugJavascript === true) console.info('SHOW DELETE FOLDER');
            toastr.remove();
            // Check privileges
            if (store.get('teampassItem').hasAccessLevel < 30) {
                toastr.error(
                    '<?php echo $lang->get('error_not_allowed_to'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Store current view
            savePreviousView('.form-folder-delete');

            // Show copy form
            $('.form-item, .form-item-action, #folders-tree-card, .columns-position').addClass('hidden');
            $('.form-folder-delete').removeClass('hidden');

            // Prepare some data in the form
            console.log("> "+store.get('teampassApplication').selectedFolder);
            $('#form-folder-delete-selection').val(store.get('teampassApplication').selectedFolder).change();
            $('#form-folder-confirm-delete').iCheck('uncheck');

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'import') {
            // IMPORT ITEMS
            if (debugJavascript === true) console.info('SHOW IMPORT ITEMS');
            toastr.remove();

            // Store current view
            savePreviousView('.form-folder-import');


            // Show import form
            $('.form-item, .form-item-action, #folders-tree-card, .columns-position').addClass('hidden');
            $('.form-folder-import').removeClass('hidden');

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'new') {
            if (debugJavascript === true) console.info('SHOW NEW ITEM');
            toastr.remove();
            laprSetManagedFieldsLocked(false);
            $('#form-item-lapr-notice').addClass('hidden').empty();
            // Store current view
            savePreviousView();

            // Remove validated class
            $('#form-item').removeClass('was-validated');

            // Release any active edition lock before creating a new item.
            // The user may have been editing another item (heartbeat running + lock in DB).
            // Mirrors what the "Back" button does when leaving edit mode.
            const previousItemId = store.get('teampassItem').id;
            if (previousItemId && parseInt(previousItemId) > 0) {
                stopConsultationPresence(previousItemId);
                releaseOpenItemEditor(previousItemId);
            }

            // Reset item ID to 0 so getPrivilegesOnItem doesn't create a spurious
            // edition lock on the previously-viewed item (isItemLocked short-circuits on 0)
            store.update('teampassItem', function(teampassItem) {
                teampassItem.id = 0;
            });

            // Get some info
            $.when(
                getPrivilegesOnItem(store.get('teampassApplication').itemsListFolderId, 0)
            ).then(function(retData) {
                if (debugJavascript === true) {
                    console.log('getPrivilegesOnItem 1')
                    console.log(retData)
                }
                if (retData.error === true) {
                    toastr.remove();
                    toastr.error(
                        retData.message,
                        '<?php echo $lang->get('error'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    // Finished
                    return false;
                }
                // If previous item was seen then clean session
                store.update(
                    'teampassItem',
                    function(teampassItem) {
                        teampassItem.isNewItem = 1,
                        teampassItem.id = ''
                    }
                );

                // Show Visibility and minimum complexity
                $('#card-item-visibility').html(store.get('teampassItem').itemVisibility);
                $('#card-item-minimum-complexity').html(store.get('teampassItem').itemMinimumComplexity);

                // HIde
                $('.form-item-copy, #folders-tree-card, .columns-position, .form-item-action, #form-item-attachments-zone')
                    .addClass('hidden');
                // Destroy editor
                $('#form-item-description').summernote('destroy');

                // Clean select2 lists
                $('.select2').val('');
                /*if ($('.select2') !== null) {if (debugJavascript === true) console.log($('.select2').length)
                    $('.select2').change();
                }*/
                // Do some form cleaning
                $('.clear-me-val').val('');
                $('.item-details-card').find('.form-control').val('');
                $('.clear-me-html').html('');
                resetItemAttachmentsUpload();
                $('.form-item-control, #form-item-tags-entry').val('');
                renderItemFormTags();
                resetItemOtpForm();
                $('#form-item-otp-config').prop('disabled', false);
                setItemRenewalPeriod(0);
                // Show edition form
                $('.form-item').removeClass('hidden');
                // Force update of simplepassmeter
                $('#form-item-password').focus();
                $('#form-item-label').focus();
                // Prepare editor
                $('#form-item-description').summernote({
                    toolbar: [
                        ['style', ['style']],
                        ['font', ['bold', 'italic', 'underline', 'strikethrough', 'clear']],
                        ['fontsize', ['fontsize']],
                        ['color', ['color']],
                        ['para', ['ul', 'ol', 'paragraph']],
                        ['insert', ['link', 'picture']],
                        //['height', ['height']],
                        ['view', ['codeview']]
                    ],
                    codeviewFilter: true,
                    codeviewIframeFilter: true
                });

                // Buttons more theme compliants
                $('.btn-light').addClass('btn-secondary').removeClass('btn-light');

                // Set folder
                $('#form-item-folder').val(selectedFolderId).change();
                // Preselect
                $('#pwd-definition-size').val(20);
                // Set type of action
                $('#form-item-button-save').data('action', 'new_item');
                // Reset password strength bar so it doesn't carry over from a previous form open
                $('#form-item-password-complex').val(0);
                $('#form-item-password').pwstrength('forceUpdate');
                // Does this folder contain Custom Fields
                if (store.get('teampassItem').hasCustomCategories.length > 0) {
                    // Reset all categories first to avoid stale fields from previous folders
                    $('.form-item-category').addClass('hidden');
                    $('#form-item-field').removeClass('hidden');
                    $.each(store.get('teampassItem').hasCustomCategories, function(i, category) {
                        $('#form-item-category-' + category).removeClass('hidden');
                    })
                } else {
                    $('#form-item-field, .form-item-category').addClass('hidden');
                }



                // Prepare datePicker
                $('#form-item-deleteAfterDate, .datepicker').datepicker({
                    format: '<?php echo str_replace(['Y', 'M'], ['yyyy', 'mm'], $SETTINGS['date_format']); ?>',
                    todayHighlight: true,
                    todayBtn: true,
                    language: '<?php echo $session->get('user-language_code') ?? 'en'; ?>'
                });
                
                // Add track-change class
                //$('#form-item-label, #form-item-description, #form-item-login, #form-item-password, #form-item-email, #form-item-url, #form-item-folder, #form-item-restrictedto, #form-item-tags, #form-item-anyoneCanModify, #form-item-deleteAfterShown, #form-item-deleteAfterDate, #form-item-anounce, .form-item-field-custom').addClass('track-change');

                // Update variable
                userDidAChange = false;
                refreshItemFormUnsavedBadge();

                toastr.remove();
            });

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'edit') {
            const item_tree_id = store.get('teampassItem').tree_id;
            if (debugJavascript === true) console.info('SHOW EDIT ITEM');
            // Set the save action immediately so it can never be lost if the async
            // showItemEditForm() path takes the error branch (which skips line 4370).
            // Mirrors the list-pencil path, which sets it synchronously before Details().
            $('#form-item-button-save').data('action', 'update_item');
            // Reset item
            store.update(
                'teampassItem',
                function(teampassItem) {
                    teampassItem.otp_code_generate = false;
                }
            );
            

            // if item is ready
            if (store.get('teampassItem').readyToUse === false) {
                toastr.remove();
                toastr.warning(
                    '<?php echo $lang->get('item_action_not_yet_possible'); ?>',
                    '', {
                        timeOut: 3000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Check privileges first — do not show form or fetch password until confirmed.
            const itemRequest = itemDetailsState;
            const itemId = store.get('teampassItem').id;
            getPrivilegesOnItem(item_tree_id, 1, 'item_edit_current_folder').then(function(retData) {
                if (itemRequest !== itemDetailsState) return;
                // getPrivilegesOnItem() already showed a toastr for denied access —
                // bail out without duplicating the message.
                if (retData.error === true) {
                    return false;
                }

                // Permission confirmed — now show the form
                stopConsultationPresence(store.get('teampassItem').id);
                savePreviousView();
                // Fields are already populated by Details('show') — only clear password
                resetEditFormSkeleton(false);
                laprRenderItemIntegration({
                    lapr: store.get('teampassItem').lapr || {},
                    login: $('#form-item-login').val(),
                    can_delete: store.get('teampassItem').canDelete === true
                }, 'edit');

                // Fetch password now that we know the user is allowed
                const _pwdPromise = getItemPassword(
                    'at_password_shown_edit_form',
                    'item_id',
                    itemId
                );
                _pwdPromise.then(function(item_pwd) {
                    if (itemRequest === itemDetailsState) {
                        loadPasswordIntoEditForm(Promise.resolve(item_pwd), itemId);
                    }
                });

                // Store not a new item
                store.update(
                    'teampassItem',
                    function(teampassItem) {
                        teampassItem.isNewItem = 0
                    }
                );

                // Remove validated class
                $('#form-item').removeClass('was-validated');

                showItemEditForm(
                    retData.folderId !== undefined && retData.folderId !== ''
                        ? parseInt(retData.folderId, 10)
                        : item_tree_id,
                    null,
                    true  // skipPassword — wired up independently above
                );
            });

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'copy') {
            if (debugJavascript === true) console.info('SHOW COPY ITEM');

            // if item is ready
            if (store.get('teampassItem').readyToUse === false) {
                toastr.remove();
                toastr.warning(
                    '<?php echo $lang->get('item_action_not_yet_possible'); ?>',
                    '', {
                        timeOut: 3000,
                        progressBar: true
                    }
                );
                return false;
            }
            
            if (store.get('teampassItem').user_can_modify === 1) {
                // Prepare form data then open modal
                $('#form-item-copy-new-label').val($('#form-item-label').val());
                $('#form-item-copy-destination').val($('#form-item-folder').val()).change();
                toastr.remove();
                $('#modal-item-copy').modal('show');
            } else {
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_not_allowed_to'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
            }

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'delete') {
            // if item is ready
            if (store.get('teampassItem').readyToUse === false) {
                toastr.remove();
                toastr.warning(
                    '<?php echo $lang->get('item_action_not_yet_possible'); ?>',
                    '', {
                        timeOut: 3000,
                        progressBar: true
                    }
                );
                return false;
            }

            toastr.remove();

            $.when(
                checkAccess(store.get('teampassItem').id, store.get('teampassItem').folderId, <?php echo $session->get('user-id'); ?>, 'delete')
            ).then(function(retData) {
                if (!canOpenItemDeleteConfirmation(retData)) {
                    return false;
                }

                if (debugJavascript === true) console.info('SHOW DELETE ITEM');
                if (store.get('teampassItem').user_can_modify === 1) {
                    showItemDeleteModal(
                        store.get('teampassItem').id,
                        store.get('teampassItem').item_key !== undefined ? store.get('teampassItem').item_key : '',
                        selectedFolderId,
                        store.get('teampassItem').hasAccessLevel,
                        true
                    );
                } else {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('error_not_allowed_to'); ?>',
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                }
            });

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'share') {
            if (debugJavascript === true) console.info('SHOW SHARE ITEM');
            toastr.remove();

            // Open share modal
            $('#modal-item-share').modal('show');

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'notify') {
            if (debugJavascript === true) console.info('SHOW NOTIFY ITEM');
            toastr.remove();

            // Set checkbox to reflect the current notification status (read from store, not DOM)
            if (store.get('teampassItem').notificationStatus === true) {
                $('#form-item-notify-checkbox').iCheck('check');
            } else {
                $('#form-item-notify-checkbox').iCheck('uncheck');
            }
            // Open notify modal
            $('#modal-item-notify').modal('show');

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'otv') {
            if (debugJavascript === true) console.info('SHOW SECURE SEND ITEM');
            toastr.remove();

            // Open the Secure Send modal in item mode (link generated on demand)
            openSecureSendModal('item');

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'reload') {            
            if (debugJavascript === true) console.info('RELOAD ITEM');
            toastr.remove();
            loadingToast = toastr.info('<?php echo $lang->get('loading_item'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });

            $.when(
                Details(store.get('teampassItem').id, 'show', true)
            ).then(function() {
                // Nothing
            });

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'server') {
            if (debugJavascript === true) console.info('SHOW SERVER UPDATE ITEM');
            toastr.remove();

            // Is user allowed
            var levels = [50, 70];
            if (levels.includes(store.get('teampassItem').item_rights) === false) {
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_not_allowed_to'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Store current view
            savePreviousView('.form-item-server');

            $('#form-item-notify-checkbox').iCheck('uncheck');
            // Show notify form
            $('.form-item, .form-item-action').addClass('hidden');
            $('.form-item-server, .item-details-card-menu').removeClass('hidden');

            //
            // > END <
            //
        } else if ($(this).data('item-action') === 'link') {
            // Add link to clipboard.
            const itemLink = "<?php echo $SETTINGS['cpassman_url'];?>/index.php?page=items&group="+store.get('teampassItem').folderId+"&id="+store.get('teampassItem').id
            copyToClipboard(itemLink)

            // Display message.
            toastr.remove();
            toastr.info(
                '<?php echo $lang->get('copy_to_clipboard'); ?>',
                '', {
                    timeOut: 2000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                }
            );

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'items-checkbox') {
            // Vérifier si les cases à cocher existent déjà
            var checkboxesExist = $('.list-item-description .icon-container input[type="checkbox"]').length > 0;

            // Reset the checkbox
            $('#items-selection-checkbox').iCheck('uncheck');
            
            if (!checkboxesExist) {
                // Ajouter les cases à cocher
                $('.list-item-description .icon-container').each(function() {
                    var $container = $(this);
                    var $row = $container.closest('tr');
                    var itemId = $row.data('item-id');
                    
                    // Créer la case à cocher
                    var checkbox = '<input type="checkbox" class="item-checkbox mr-2" data-item-id="' + itemId + '" value="' + itemId + '">';
                    
                    // Insérer la case à cocher au début du conteneur
                    $container.prepend(checkbox);
                });

                $('.show-delete-checkbox').removeClass('hidden');
            } else {
                // Supprimer les cases à cocher si elles existent déjà
                $('.list-item-description .icon-container .item-checkbox').remove();
                $('#select-all-checkbox').closest('th').remove();
                $('.show-delete-checkbox').addClass('hidden');
            }

            // Remove loader.
            toastr.remove();

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'items-delete') {
            // Fonction utilitaire pour obtenir les IDs des éléments sélectionnés
            function getSelectedItemIds() {
                var selectedIds = [];
                $('.item-checkbox:checked').each(function() {
                    selectedIds.push($(this).data('item-id'));
                });
                return selectedIds;
            }

            
            $("#items-delete-user-confirm").modal('show');

            // Handle delete task
            $("#modal-btn-items-delete-launch").on("click", function() {
                toastr.remove();
                loadingToast = toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fas fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });
                
                var selectedItemIds = getSelectedItemIds();

                if (selectedItemIds.length === 0) {
                    toastrUpdate(loadingToast, 'error',
                        '<?php echo $lang->get('no_item_selected'); ?>',
                        { timeOut: 5000 }
                    );
                    $("#items-delete-user-confirm").modal('hide');
                    return false;
                }

                var data = {
                    'selectedItemIds': JSON.stringify(selectedItemIds),
                }
                
                $.post(
                    "sources/items.queries.php", {
                        type: "items_delete",
                        data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: "<?php echo $session->get('key'); ?>"
                    },
                    function(data) {
                        data = prepareExchangedData(data, "decode", "<?php echo $session->get('key'); ?>");

                        $("#items-delete-user-confirm").modal('hide');

                        if (data.error === true) {
                            toastrUpdate(loadingToast, 'error',
                                data.message,
                                { timeOut: 5000 }
                            );
                            return false;
                        }

                        // Inform user
                        toastrUpdate(loadingToast, 'success',
                            '<?php echo $lang->get('message'); ?>',
                            { timeOut: 3000 }
                        );

                        // Reset the checkbox
                        $('#items-selection-checkbox').iCheck('uncheck');

                        // Force refresh of the tree
                        internalRefreshVisibleFolders(true)
                        
                        // Reload items list
                        ListerItems(
                            store.get('teampassItem').folderId,
                            '',
                            0,
                            0,
                            true
                        );
                    }
                ).fail(function() {
                    $("#items-delete-user-confirm").modal('hide');
                    toastrUpdate(loadingToast, 'error',
                        <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        { timeOut: 5000 }
                    );
                });
            });

            $("#modal-btn-items-delete-cancel").on("click", function(){
                $("#items-delete-user-confirm").modal('hide');
            });

            //
            // > END <
            //
        } else if ($(this).data('folder-action') === 'subfolders-show-hide') {
            store.update(
                'teampassUser',
                function(teampassUser) {
                    teampassUser.show_subfolders = teampassUser.show_subfolders === 1 ? 0 : 1;
                }
            );

            $('#table_teampass_subfolders_list').toggleClass(
                'hidden',
                store.get('teampassUser').show_subfolders !== 1
            );

            if (store.get('teampassUser').show_subfolders === 1) {
                const currentFolder = parseInt(
                    store.get('teampassApplication').itemsListFolderId ||
                    store.get('teampassApplication').selectedFolder
                );

                // foldersList is seeded as an empty array by load.js.php, so an empty
                // list means "not loaded yet", not "this folder has no subfolder".
                const cachedFolders = store.get('teampassApplication').foldersList;

                if (!isNaN(currentFolder) && cachedFolders !== undefined && cachedFolders.length > 0) {
                    displaySubfolders(cachedFolders, currentFolder);
                }
            }

            toastr.remove();
        }

        return false;
    });

    
    // Gestionnaire pour la case "Sélectionner tout"
    $('#items-selection-checkbox').on('change', function() {
        var isChecked = $(this).prop('checked');
        
        // Cocher/décocher toutes les cases à cocher des éléments
        $('.item-checkbox').prop('checked', isChecked);
        
        // Optionnel : Ajouter une classe visuelle aux lignes sélectionnées
        if (isChecked) {
            $('.item-checkbox').closest('tr').addClass('selected-row');
        } else {
            $('.item-checkbox').closest('tr').removeClass('selected-row');
        }
    });

    /**
     * Saves the current view of user
     */
    function savePreviousView(newElement = '') {
        var element = '';
        if ($('#folders-tree-card').hasClass('hidden') === false) {
            element = '#folders-tree-card';
        } else if ($('.form-item').hasClass('hidden') === false) {
            element = '.form-item';
        } else if ($('.item-details-card-menu').hasClass('hidden') === false) {
            element = '.item-details-card';
        }
        
        if (debugJavascript === true) {console.log('>>> ' + element + ' -- ' + newElement);}

        if (element === '.item-details-card') element = '#folders-tree-card';

        // Store current view
        store.update(
            'teampassUser',
            function(teampassUser) {
                teampassUser.previousView = element;
            }
        );

        // Store the new one to display
        store.update(
            'teampassUser',
            function(teampassUser) {
                teampassUser.currentView = newElement;
            }
        );
    }


    $('.but-back').click(async function() {
        const cancelItemForm = $(this).hasClass('item-edit');
        if (cancelItemForm && (itemAttachmentOperationInProgress()
            || !await discardItemFormAttachments(pendingItemAttachmentIds()))) {
            return;
        }
        if (itemDetailsState?.loading && $(this).closest('#form-item').length) {
            itemDetailsState = null;
        }
        userDidAChange = false;
        let itemIdToResumeConsultation = 0;
        if ($(this).hasClass('but-back-to-item') === false) {
            // Is this form the edition one?
            if (cancelItemForm && $('#form-item-button-save').data('action') === 'update_item') {
                itemIdToResumeConsultation = parseInt(store.get('teampassItem').id, 10) || 0;
                releaseOpenItemEditor(itemIdToResumeConsultation);

            }

            // Clear the upload rows and the upload queue behind them
            resetItemAttachmentsUpload();

            // Hide all
            $('.form-item, .form-item-action, .form-folder-action, #folders-tree-card, .columns-position, #form-item-upload-pickfilesList')
                .addClass('hidden');

            // Show expected one
            $(store.get('teampassUser').previousView).removeClass('hidden');

            if (itemIdToResumeConsultation > 0) {
                resumeConsultationPresenceForVisibleItem(itemIdToResumeConsultation);
            }
        } else {
            $(store.get('teampassUser').previousView).removeClass('hidden');
            $(store.get('teampassUser').currentView).addClass('hidden');
        }
        // Only hide navigation buttons when no item details panel is open
        if ($('#items-details-container').hasClass('hidden')) {
            // Cancelling a list edit also invalidates pending attachment checks.
            if (cancelItemForm) itemDetailsState = null;
            $('.but-prev-item, .but-next-item').addClass('hidden');
        }
    });


    // Quit item details card back to items list
    $('.but-back-to-list').click(function() {
        closeItemDetailsCard();
        resetPasswordDisplay();
    });



    // Manage if change is performed by user
    $('#form-item .form-item-control')
        .on('change', function() {
            if (!itemDetailsState?.loading) {
                userDidAChange = true;
                if (debugJavascript === true) console.log('User did a change on #form-item > ' + userDidAChange + " - Element " + $(this).attr('id'));
                //$(this).attr('data-change-ongoing', true);
            }
        })
        .on('ifToggled', function() {
            if (!itemDetailsState?.loading) {
                userDidAChange = true;
                if (debugJavascript === true) console.log('User did a change on ifToggled > ' + userDidAChange);
                //$(this).attr('data-change-ongoing', true);
            }
        });

    /**
     * Whether the item form has changes that will be applied when saving.
     * @return {boolean}
     */
    function itemFormHasUnsavedChanges() {
        return userDidAChange === true || userUploadedFile === true || attachmentsMarkedForRemoval.size > 0;
    }

    /**
     * Mirror unsaved changes in the action bar of the item form.
     * Called after every user interaction inside the form, and wherever the flags
     * are reset or set outside such an interaction (form opening, async generators, uploads).
     */
    function refreshItemFormUnsavedBadge() {
        $('#form-item-unsaved').toggleClass('hidden', !itemFormHasUnsavedChanges());
    }

    // Deferred so it reads the flag after the handlers above (and summernote's onChange) ran
    $('#form-item').on('change click keyup ifToggled summernote.change', function() {
        setTimeout(refreshItemFormUnsavedBadge, 0);
    });

    // Folded sections and fields layout of the item form, remembered per browser
    const itemFormCollapsedKey = 'teampassItemFormCollapsed';
    const itemFormFieldsColumnsKey = 'teampassItemFormFieldsColumns';

    /**
     * Fold or unfold a section of the item form.
     *
     * @param {jQuery} section The .tp-item-form-section-collapsible element
     * @param {boolean} collapsed True to fold it
     * @param {boolean} remember True to store the folded sections in the browser
     * @return {void}
     */
    function setItemFormSectionCollapsed(section, collapsed, remember) {
        section.toggleClass('is-collapsed', collapsed)
            .find('.tp-item-form-section-toggle')
            .attr('aria-expanded', collapsed === true ? 'false' : 'true');
        if (remember !== true) {
            return;
        }
        const folded = $('.tp-item-form-section-collapsible.is-collapsed').map(function() {
            return $(this).data('section');
        }).get();
        try { localStorage.setItem(itemFormCollapsedKey, JSON.stringify(folded)); } catch (error) { /* Optional storage. */ }
    }

    /**
     * Show the custom fields of the item form on one or two columns.
     *
     * @param {string} columns '1' or '2'
     * @param {boolean} remember True to store the choice in the browser
     * @return {void}
     */
    function setItemFormFieldsColumns(columns, remember) {
        const twoColumns = columns !== '1';
        $('#form-item-section-fields').toggleClass('is-two-columns', twoColumns);
        $('.tp-item-form-fields-columns').each(function() {
            $(this).attr('aria-pressed', String($(this).data('columns')) === (twoColumns ? '2' : '1') ? 'true' : 'false');
        });
        if (remember === true) {
            try { localStorage.setItem(itemFormFieldsColumnsKey, twoColumns ? '2' : '1'); } catch (error) { /* Optional storage. */ }
        }
    }

    // Restore the last choices
    (function() {
        let folded = [];
        let columns = '2';
        try {
            folded = JSON.parse(localStorage.getItem(itemFormCollapsedKey) || '[]');
            columns = localStorage.getItem(itemFormFieldsColumnsKey) || '2';
        } catch (error) {
            folded = [];
        }
        if (Array.isArray(folded) === true) {
            $('.tp-item-form-section-collapsible').each(function() {
                if (folded.indexOf($(this).data('section')) !== -1) {
                    setItemFormSectionCollapsed($(this), true, false);
                }
            });
        }
        setItemFormFieldsColumns(columns, false);
    })();

    // The whole head line folds its section; its tools do not
    $('#form-item .tp-item-form-section-toggle').on('click', function() {
        const section = $(this).closest('.tp-item-form-section-collapsible');
        setItemFormSectionCollapsed(section, section.hasClass('is-collapsed') === false, true);
    });

    $('.tp-item-form-to-top').on('click', function() {
        $(this).tooltip('hide');
        window.scrollTo({top: 0, behavior: 'smooth'});
    });

    $('.tp-item-form-fields-columns').on('click', function() {
        setItemFormFieldsColumns(String($(this).data('columns')), true);
    });

    // Section shortcuts of the item form; scroll-margin-top keeps the section title clear of the bars
    $('#form-item-jumps').on('click', '.tp-item-form-jump', function(event) {
        event.preventDefault();
        const section = document.querySelector($(this).attr('href'));
        if (section !== null) {
            // Reaching a folded section means the user wants to see it
            if (section.classList.contains('is-collapsed') === true) {
                setItemFormSectionCollapsed($(section), false, true);
            }
            section.scrollIntoView({behavior: 'smooth', block: 'start'});
        }
    });

    /**
     * Count the attachments that will remain on the item after saving.
     */
    function refreshItemFormAttachmentCount() {
        const count = $('#form-item-attachments .tp-item-file:not(.is-pending-removal)').length;
        $('.form-item-attachments-count').text(count).toggleClass('hidden', count === 0);
    }

    /**
     * Show or clear the pending removal on a confirmed attachment card.
     * @param {jQuery} button The removal action on the card
     * @param {boolean} markedForRemoval Whether the removal is queued
     */
    function renderItemAttachmentRemoval(button, markedForRemoval) {
        const card = button.closest('.edit-attachment-div');
        const name = button.attr('data-file-name') || '';
        const label = markedForRemoval ? attachmentRemovalLabels.undo : attachmentRemovalLabels.remove;
        button.attr({title: label, 'aria-label': `${label} ${name}`})
            .toggleClass('tp-item-file-action-danger', !markedForRemoval)
            .find('i').toggleClass('fa-trash', !markedForRemoval).toggleClass('fa-rotate-left', markedForRemoval);
        card.toggleClass('is-pending-removal', markedForRemoval).find('.tp-item-file-removal-note').remove();
        if (markedForRemoval) {
            $('<div>', {class: 'tp-item-file-removal-note tp-item-file-meta'})
                .text(attachmentRemovalLabels.pending).appendTo(card.find('.tp-item-file-body'));
        }
    }

    // The item loaders show or hide #form-item-field from the folder's categories, and rewrite
    // the attachments list: the fields section and the attachment counters follow them
    (function() {
        const fieldsBlock = document.getElementById('form-item-field');
        const filesList = document.getElementById('form-item-attachments');
        if (fieldsBlock !== null) {
            new MutationObserver(function() {
                $('#form-item-section-fields, #form-item-jump-fields')
                    .toggleClass('hidden', fieldsBlock.classList.contains('hidden'));
            }).observe(fieldsBlock, {attributes: true, attributeFilter: ['class']});
        }
        if (filesList !== null) {
            new MutationObserver(refreshItemFormAttachmentCount).observe(filesList, {childList: true});
        }
    })();

    // Folded sections of the item view, remembered per browser; passkeys and history start folded
    const itemViewCollapsedKey = 'teampassItemViewCollapsed';

    /**
     * Fold or unfold a section of the item view.
     *
     * @param {jQuery} section The .tp-item-view-collapsible element
     * @param {boolean} collapsed True to fold it
     * @param {boolean} remember True to store the folded sections in the browser
     * @return {void}
     */
    function setItemViewSectionCollapsed(section, collapsed, remember) {
        section.toggleClass('is-collapsed', collapsed)
            .find('.tp-item-view-section-toggle')
            .attr('aria-expanded', collapsed === true ? 'false' : 'true');
        if (remember !== true) {
            return;
        }
        const folded = $('.tp-item-view-collapsible.is-collapsed').map(function() {
            return $(this).data('section');
        }).get();
        try { localStorage.setItem(itemViewCollapsedKey, JSON.stringify(folded)); } catch (error) { /* Optional storage. */ }
    }

    // Restore the last choice
    (function() {
        let folded = ['webauthn', 'history'];
        try {
            const stored = localStorage.getItem(itemViewCollapsedKey);
            if (stored !== null) {
                folded = JSON.parse(stored);
            }
        } catch (error) {
            folded = ['webauthn', 'history'];
        }
        if (Array.isArray(folded) === false) {
            folded = [];
        }
        $('.tp-item-view-collapsible').each(function() {
            setItemViewSectionCollapsed($(this), folded.indexOf($(this).data('section')) !== -1, false);
        });
    })();

    $('.tp-item-view-section-toggle').on('click', function() {
        const section = $(this).closest('.tp-item-view-collapsible');
        setItemViewSectionCollapsed(section, section.hasClass('is-collapsed') === false, true);
        refreshItemViewDescriptionClamp();
    });

    /**
     * Scroll the item view, which is its own scroll box, to show an element below the action bar.
     *
     * @param {Element|null} element Element to reach, null for the top of the item
     * @return {void}
     */
    function scrollItemView(element) {
        const panel = document.getElementById('items-details-container');
        if (panel === null) {
            return;
        }
        let top = 0;
        if (element !== null) {
            const bar = panel.querySelector('.tp-item-view-bar');
            top = element.getBoundingClientRect().top - panel.getBoundingClientRect().top + panel.scrollTop -
                (bar !== null ? bar.offsetHeight : 0) - 8;
        }
        panel.scrollTo({top: Math.max(0, top), behavior: 'smooth'});
    }

    $('.tp-item-view-to-top').on('click', function() {
        $(this).tooltip('hide');
        scrollItemView(null);
    });

    $('#card-item-jumps').on('click', '.tp-item-form-jump', function(event) {
        event.preventDefault();
        const target = document.querySelector($(this).attr('href'));
        if (target === null) {
            return;
        }
        // Reaching a folded section means the user wants to see it
        if (target.classList.contains('is-collapsed') === true) {
            setItemViewSectionCollapsed($(target), false, true);
            refreshItemViewDescriptionClamp();
        }
        scrollItemView(target);
    });

    /**
     * Show a section shortcut of the item view only when its section is shown, with its count.
     *
     * @return {void}
     */
    function refreshItemViewJumps() {
        $('#card-item-jumps .tp-item-form-jump[data-section]').each(function() {
            const target = $($(this).attr('href'));
            $(this).toggleClass('hidden', target.length === 0 || target.hasClass('hidden'));
            const countSource = $(this).data('count');
            if (countSource !== undefined) {
                const count = parseInt($(countSource).text(), 10);
                $(this).find('.badge')
                    .text(count > 0 ? count : '')
                    .toggleClass('hidden', (count > 0) === false);
            }
        });
    }

    // The item loaders show or hide the sections and rewrite their counters: the shortcuts follow them
    (function() {
        const observer = new MutationObserver(refreshItemViewJumps);
        $('#card-item-jumps .tp-item-form-jump[data-section]').each(function() {
            const target = document.querySelector($(this).attr('href'));
            if (target !== null) {
                observer.observe(target, {attributes: true, attributeFilter: ['class']});
            }
            const countSource = $(this).data('count');
            const counter = countSource !== undefined ? document.querySelector(countSource) : null;
            if (counter !== null) {
                observer.observe(counter, {childList: true, characterData: true, subtree: true});
            }
        });
    })();

    /**
     * Cut a long description after a few lines, with a toggle to read the rest. It needs the
     * description on screen to measure it: a folded section is measured when it opens.
     *
     * @return {void}
     */
    function refreshItemViewDescriptionClamp() {
        const description = document.getElementById('card-item-description');
        if (description === null || description.offsetParent === null || $(description).data('clampChecked') === true) {
            return;
        }
        $(description).data('clampChecked', true).addClass('is-clamped');
        const overflows = description.scrollHeight > description.clientHeight + 1;
        $(description).toggleClass('is-clamped', overflows);
        $('#card-item-description-more').toggleClass('hidden', overflows === false);
    }

    // A long description is cut after a few lines
    $('#card-item-description-more').on('click', function() {
        const clamped = $('#card-item-description').toggleClass('is-clamped').hasClass('is-clamped');
        $(this)
            .text(clamped === true ? TP_ITEM_VIEW_LANG.showMore : TP_ITEM_VIEW_LANG.showLess)
            .attr('aria-expanded', clamped === true ? 'false' : 'true');
    });

    // Older history events are shown on demand
    $('#card-item-history-older').on('click', function() {
        $('#card-item-history').addClass('is-expanded');
        $(this).addClass('hidden');
    });

    /**
     * Click on perform IMPORT
     */
    $(document).on('click', '#form-item-import-perform', function() {
        if (debugJavascript === true) console.log('START IMPORT');
    });


    /**
     * Click on ITEM REQUEST ACCESS
     */
    $(document).on('click', '.fa-clickable-access-request', function() {
        // Store current view
        savePreviousView();

        // Adapt the form
        $('#form-item-request-access-label')
            .html($(this).closest('.list-item-description').find('.list-item-row-description').text());

        // Store current item ID
        var selectedItemId = $(this).closest('.list-item-row').data('item-id');
        store.update(
            'teampassItem',
            function(teampassItem) {
                teampassItem.id = selectedItemId;
            }
        );

        // Show user
        $('.form-item, .form-item-action, #folders-tree-card, .columns-position').addClass('hidden');
        $('.form-item-request-access').removeClass('hidden');
    });

    /**
     * Send an access request to author
     */
    $(document).on('click', '#form-item-request-access-perform', function() {
        // No reason is provided
        if ($('#form-item-request-access-reason').val() === '') {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_provide_reason'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        var data = {
            'id': store.get('teampassItem').id,
            'email': DOMPurify.sanitize($('#form-item-request-access-reason').val()),
        }
        // NOw send the email
        $.post(
            "sources/items.queries.php", {
                type: 'send_request_access',
                data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>', 'items.queries.php', 'send_request_access');
                if (debugJavascript === true) console.log(data);

                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // Change view
                    $('.form-item-request-access').addClass('hidden');
                    $('#folders-tree-card, .columns-position').removeClass('hidden');

                    // Inform user
                    toastr.remove();
                    toastr.info(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
            }
        );

        scrollBackToPosition();
    });



    let itemFolderRulesRefreshRequestId = 0;

    /** Initialize the optional policy without firing a save or resetting password age. */
    function setItemRenewalPeriod(days) {
        const eligible = $('#form-item-renewal-settings').data('lapr-excluded') !== true;
        $('#form-item-renewal-enabled').prop('checked', Number(days) > 0).prop('disabled', !eligible);
        $('#form-item-renewal-period').val(Number(days) > 0 ? days : 90)
            .prop('disabled', !eligible || Number(days) <= 0).prop('required', eligible && Number(days) > 0);
    }

    /** Preview unsaved item policy choices against the selected folder. */
    function refreshItemRenewalNotice(folderId) {
        const itemId = Number(store.get('teampassItem').id) || 0;
        const period = $('#form-item-renewal-enabled').prop('checked') ? $('#form-item-renewal-period').val() : 0;
        tpRenewal.update('#form-item-renewal-notice', folderId, itemId ? [itemId] : [], itemId === 0, period);
    }

    let renewalPreviewTimer;
    $('#form-item-renewal-enabled, #form-item-renewal-period').on('change input', function() {
        const enabled = $('#form-item-renewal-enabled').prop('checked');
        $('#form-item-renewal-period').prop('disabled', !enabled).prop('required', enabled);
        userDidAChange = true;
        clearTimeout(renewalPreviewTimer);
        renewalPreviewTimer = setTimeout(function() {
            refreshItemRenewalNotice($('#form-item-folder').val());
        }, 200);
    });

    /**
     * Refresh the top rules of item form from backend for the selected folder.
     * When opening an existing item for edition, the backend can resolve the
     * current folder directly from the item to avoid stale UI state after a move.
     */
    function refreshItemFolderTopRules(folderId, context) {
        context = context || '';
        tpRenewal.clear('#form-item-renewal-notice');
        itemFolderRulesRefreshRequestId += 1;
        const currentRequestId = itemFolderRulesRefreshRequestId;

        if (folderId === null || folderId === '' || typeof folderId === 'undefined') {
            $('#card-item-visibility').html('<i class="fa-solid fa-ellipsis mr-2 fa-fade"></i>');
            $('#card-item-minimum-complexity').html('<i class="fa-solid fa-ellipsis mr-2 fa-fade"></i>');
            return $.Deferred().resolve({ error: true }).promise();
        }

        $('#card-item-visibility').html('<i class="fa-solid fa-ellipsis mr-2 fa-fade"></i>');
        $('#card-item-minimum-complexity').html('<i class="fa-solid fa-ellipsis mr-2 fa-fade"></i>');

        return $.post(
            'sources/items.queries.php', {
                type: 'get_complixity_level',
                folder_id: folderId,
                context: context,
                item_id: store.get('teampassItem') !== undefined && store.get('teampassItem').id !== undefined
                    ? store.get('teampassItem').id
                    : '',
                key: '<?php echo $session->get('key'); ?>'
            }
        ).then(function(data) {
            data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'get_complixity_level');

            if (debugJavascript === true) {
                console.log('refreshItemFolderTopRules');
                console.log(data);
            }

            // Ignore outdated asynchronous responses when the user changes folder quickly.
            if (currentRequestId !== itemFolderRulesRefreshRequestId) {
                return data;
            }

            if (data.error === false) {
                refreshItemRenewalNotice(data.folderId || folderId);
                $('#card-item-visibility').html(data.visibility || '<?php echo $lang->get('none'); ?>');
                $('#card-item-minimum-complexity').html(data.complexity === undefined ? '' : data.complexity);

                store.update(
                    'teampassItem',
                    function(teampassItem) {
                        teampassItem.folderId = data.folderId === undefined ? parseInt(folderId, 10) : parseInt(data.folderId, 10),
                        teampassItem.tree_id = data.folderId === undefined ? teampassItem.tree_id : parseInt(data.folderId, 10),
                        teampassItem.folderComplexity = data.val === undefined ? '' : parseInt(data.val, 10),
                        teampassItem.folderIsPersonal = data.personal === undefined ? '' : parseInt(data.personal, 10),
                        teampassItem.itemMinimumComplexity = data.complexity === undefined ? '' : data.complexity,
                        teampassItem.itemVisibility = data.visibility === undefined ? '' : data.visibility
                    }
                );

                if (context === 'item_edit_current_folder' && data.folderId !== undefined) {
                    const resolvedFolderId = String(data.folderId);
                    if ($('#form-item-folder').val() !== resolvedFolderId) {
                        $('#form-item-folder').val(resolvedFolderId);
                    }
                }
            }

            return data;
        });
    }

    /**
     * Adapt the top rules of item form on change of folders
     */
    $('#form-item-folder').change(function() {
        refreshItemFolderTopRules($(this).val());
    });

    $('#form-item-copy-destination').on('change', function() {
        tpRenewal.update('#copy-item-renewal-notice', $(this).val(), [Number(store.get('teampassItem').id)], false, null, true);
    });

    /**
     * NOTIFY - Perform save
     */
    $('#form-item-notify-perform').click(function() {
        var form = $('#form-item-notify');
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="fa-solid fa-circle-notch fa-spin mr-1"></i>');

        var data = {
            'notification_status': $('#form-item-notify-checkbox').is(':checked') === true ? 1 : 0,
            'item_id': store.get('teampassItem').id,
        }

        // Launch action
        $.post(
            'sources/items.queries.php', {
                type: 'save_notification_status',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>', 'items.queries.php', 'save_notification_status');

                if (data.error !== false) {
                    // Show error
                    $btn.prop('disabled', false).html('<?php echo $lang->get('confirm'); ?>');
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    const newNotifStatus = $('#form-item-notify-checkbox').is(':checked') === true;

                    // Update store so checkbox is correct if modal is reopened
                    store.update('teampassItem', function(teampassItem) {
                        teampassItem.notificationStatus = newNotifStatus;
                    });

                    // Change the icon for Notification
                    updateItemNotificationStatusVisual(newNotifStatus);

                    $btn.prop('disabled', false).html('<?php echo $lang->get('confirm'); ?>');
                    // Close notify modal
                    $('#modal-item-notify').modal('hide');

                    $('.infotip').tooltip();

                    // Inform user
                    toastr.success(
                        '<?php echo $lang->get('success'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
            }
        );
    });



    /**
     * SHARE - validate the email
     */
    $('#form-item-share-perform').click(function() {
        var form = $('#form-item-share');

        if (form[0].checkValidity() === false) {
            form.addClass('was-validated');
            return false;
        }

        // Show cog
        loadingToast = toastr
            .info('<?php echo $lang->get('loading_item'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });

        // Prepare data
        var data = {
            'id': store.get('teampassItem').id,
            'receipt': DOMPurify.sanitize($('#form-item-share-email').val()),
            'cat': 'share_this_item',
        }

        // Launch action
        $.post(
            'sources/items.queries.php', {
                type: 'send_email',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>', 'items.queries.php', 'send_email');

                if (data.error !== false) {
                    // Show error
                    toastrUpdate(loadingToast, 'error',
                        data.message,
                        { timeOut: 5000 }
                    );
                } else {
                    // Close share modal
                    $('#modal-item-share').modal('hide');

                    // Inform user
                    toastrUpdate(loadingToast, 'info',
                        '<?php echo $lang->get('done'); ?>',
                        { timeOut: 1000 }
                    );

                    // Clear
                    $('#form-item-share-email').val('');
                }
            }
        );
    });


    /**
     * Prepare and show the shared item deletion confirmation modal.
     *
     * @param {number} itemId Item identifier
     * @param {string} itemKey Item encryption key, when available
     * @param {number} folderId Parent folder identifier
     * @param {string|number} hasAccessLevel Current access level, when available
     * @param {boolean} closeItemCard Whether the detail card must close after deletion
     * @return {void}
     */
    function showItemDeleteModal(itemId, itemKey, folderId, hasAccessLevel, closeItemCard)
    {
        $('#form-item-delete-perform')
            .prop('disabled', false)
            .html('<?php echo $lang->get('perform'); ?>')
            .data('deleteContext', {
                itemId: itemId,
                itemKey: itemKey,
                folderId: folderId,
                hasAccessLevel: hasAccessLevel,
                closeItemCard: closeItemCard
            });
        $('#modal-item-delete').modal('show');
    }

    // Reset the reusable deletion modal once it is fully hidden: the button gets its
    // normal state back and the deletion context is dropped, so a future opener that
    // would forget showItemDeleteModal() cannot delete a previously targeted item.
    $('#modal-item-delete').on('hidden.bs.modal', function() {
        $('#form-item-delete-perform')
            .prop('disabled', false)
            .html('<?php echo $lang->get('perform'); ?>')
            .removeData('deleteContext');
    });

    /**
     * DELETE - recycle item
     */
    $('#form-item-delete-perform').click(function() {
        const deleteContext = $(this).data('deleteContext');
        if (deleteContext === undefined || !(parseInt(deleteContext.itemId, 10) > 0)) {
            return false;
        }
        $(this).prop('disabled', true).html('<i class="fa-solid fa-circle-notch fa-spin mr-1"></i>');
        goDeleteItem(
            deleteContext.itemId,
            deleteContext.itemKey,
            deleteContext.folderId,
            deleteContext.hasAccessLevel,
            deleteContext.closeItemCard
        );
    });

    function goDeleteItem(itemId, itemKey, folderId, hasAccessLevel, closeItemCard = true)
    {
        // Show cog
        loadingToast = toastr
            .info('<?php echo $lang->get('loading_item'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });

        // Force user did a change to false
        userDidAChange = false;
        userUploadedFile = false;

        var data = {
            'item_id': itemId,
            'item_key': itemKey,
            'folder_id': folderId,
            'access_level': hasAccessLevel,
        }
        if (debugJavascript === true) {
            console.log(data);
        }

        // Block deletion if item is currently being edited by another user
        if (window.tpLockedItems && window.tpLockedItems[itemId]) {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_item_currently_being_updated'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            $('#form-item-delete-perform').prop('disabled', false).html('<?php echo $lang->get('perform'); ?>');
            return false;
        }

        // Launch action
        $.post(
            'sources/items.queries.php', {
                type: 'delete_item',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'delete_item');

                if (typeof data !== 'undefined' && data.error !== true) {
                    // The button is restored by the modal 'hidden.bs.modal' handler, once the
                    // dialog is no longer visible: restoring it here would expose an enabled
                    // button during the fade-out and allow a second deletion request.
                    $('#modal-item-delete').modal('hide');
                    // Warn user
                    toastrUpdate(loadingToast, 'success',
                        '<?php echo $lang->get('success'); ?>',
                        { timeOut: 1000 }
                    );
                    // Refresh tree and let the selected folder reload the items list only once
                    startedItemsListQuery = false;
                    refreshTree(folderId, true);
                    // Close
                    if (closeItemCard === true) {
                        closeItemDetailsCard();
                    }
                } else {
                    // ERROR
                    $('#form-item-delete-perform').prop('disabled', false).html('<?php echo $lang->get('perform'); ?>');
                    toastrUpdate(loadingToast, 'error',
                        (data && data.message) || <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        { timeOut: 5000 }
                    );
                }
            }
        ).fail(function() {
            $('#form-item-delete-perform').prop('disabled', false).html('<?php echo $lang->get('perform'); ?>');
            toastrUpdate(loadingToast, 'error',
                <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                { timeOut: 5000 }
            );
        });
    }


    /**
     * NOTIFY - save status
     */
    $('#form-item-share-perform').click(function() {
        // Launch action
        $.post(
            'sources/items.queries.php', {
                type: 'notify_user_on_item_change',
                id: store.get('teampassItem').id,
                value: $('#form-item-anyoneCanModify').is(':checked') === true ? 1 : 0,
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                if (data[0].error === '') {
                    $('.form-item, .item-details-card, .form-item-action').removeClass('hidden');
                    $('.form-item-share, .item-details-card-menu').addClass('hidden');
                    // Warn user
                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('success'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                    // Clear
                    $('#form-item-anyoneCanModify').attr('checked', '');
                } else {
                    // ERROR
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                }
            },
            'json'
        );
    });


    /**
     * COPY - perform copy item
     */
    $('#form-item-copy-perform').click(function() {
        var $btn = $(this);

        // Do check
        if ($('#form-item-copy-new-label').val() === '') {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_field_is_mandatory'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        $btn.prop('disabled', true).html('<i class="fa-solid fa-circle-notch fa-spin mr-1"></i>');

        // Show cog
        toastr.remove();
        loadingToast = toastr.info('<?php echo $lang->get('item_copying'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });

        // Force user did a change to false
        userDidAChange = false;
        userUploadedFile = false;

        var sourceItemId = store.get('teampassItem').id;
        var data = {
            'item_id': sourceItemId,
            'source_id': selectedFolderId,
            'dest_id': $('#form-item-copy-destination').val(),
            'new_label': DOMPurify.sanitize($('#form-item-copy-new-label').val()),
        }

        // Launch action
        $.post(
            'sources/items.queries.php', {
                type: 'copy_item',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                //decrypt data
                data = prepareExchangedData(data, "decode", "<?php echo $session->get('key'); ?>");

                if (typeof data !== 'undefined' && data.error !== true) {
                    // Release any edition lock held on the source item
                    releaseOpenItemEditor(sourceItemId);

                    // Warn user
                    toastrUpdate(loadingToast, 'success',
                        '<?php echo $lang->get('success'); ?>',
                        { timeOut: 1000 }
                    );

                    // Select folder of new item in jstree
                    $('#jstree').jstree('deselect_all');
                    $('#jstree').jstree('select_node', '#li_' + $('#form-item-copy-destination').val());

                    // Refresh tree
                    refreshTree(parseInt($('#form-item-copy-destination').val()), true);
                    // Load list of items
                    ListerItems(parseInt($('#form-item-copy-destination').val()), '', 0);

                    // Reopen Item details form
                    Details(
                        data.new_id,
                        'show',
                        true
                    );

                    // Close modal
                    $('#modal-item-copy').modal('hide');
                    $btn.prop('disabled', false).html('<?php echo $lang->get('perform'); ?>');
                } else {
                    // ERROR
                    $btn.prop('disabled', false).html('<?php echo $lang->get('perform'); ?>');
                    toastrUpdate(loadingToast, 'error',
                        (data && data.message) || <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        { timeOut: 5000 }
                    );
                }
            }
        ).fail(function() {
            $btn.prop('disabled', false).html('<?php echo $lang->get('perform'); ?>');
            toastrUpdate(loadingToast, 'error',
                <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                { timeOut: 5000 }
            );
        });
    });


    /**
     * SERVER - perform server update
     */
    $('#form-item-server-perform').click(function() {
        // Decide what action is performing the user

        if ($('#tab-one-shot').hasClass('active') === true) {
            // Do check
            if ($('#form-item-server-login').val() === '' ||
                $('#form-item-server-old-password').val() === '' ||
                $('#form-item-server-password').val() === ''
            ) {
                toastr.error(
                    '<?php echo $lang->get('error_field_is_mandatory'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Show cog
            toastr.remove();
            loadingToast = toastr.info(
                '<i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>',
                '', { timeOut: 0 }
            );

            // Force user did a change to false
            userDidAChange = false;
            userUploadedFile = false;

            // IMPORTANT: Do NOT sanitize passwords - they must be stored exactly as entered (fix 3.1.5.10)
            var data = {
                'item_id': store.get('teampassItem').id,
                'new_pwd': $('#form-item-server-password').val(),
                'ssh_root': DOMPurify.sanitize($('#form-item-server-login').val()),
                'ssh_pwd': $('#form-item-server-old-password').val(),
                'user_id': <?php echo $session->get('user-id'); ?>,
            }

            $.post(
                "sources/utils.queries.php", {
                    type: "server_auto_update_password",
                    data: prepareExchangedData(data, "encode", "<?php echo $session->get('key'); ?>"),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data) {
                    data = prepareExchangedData(data, "decode", "<?php echo $session->get('key'); ?>");
                    if (debugJavascript === true) console.log(data);
                    //check if format error
                    if (data.error === true) {
                        toastrUpdate(loadingToast, 'error',
                            data.message,
                            { timeOut: 5000 }
                        );
                    } else {
                        // Warn user
                        toastrUpdate(loadingToast, 'success',
                            '<?php echo $lang->get('success'); ?>',
                            { timeOut: 1000 }
                        );

                        // Info
                        $("#form-item-server-status")
                            .html("<?php echo $lang->get('done'); ?> " + data.text)
                            .removeClass('hidden');
                    }
                }
            );
        } else if ($('#tab-scheduled').hasClass('active') === true) {
            $.post(
                "sources/utils.queries.php", {
                    type: "server_auto_update_password_frequency",
                    id: store.get('teampassItem').id,
                    freq: $('#form-item-server-cron-frequency').val(),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data) {
                    if (data[0].error != "") {
                        toastrUpdate(loadingToast, 'error',
                            data[0].error,
                            { timeOut: 5000 }
                        );
                    } else {
                        $('#form-item-server-cron-frequency').val(0).change();
                        toastrUpdate(loadingToast, 'success',
                            '<?php echo $lang->get('success'); ?>',
                            { timeOut: 1000 }
                        );
                    }
                },
                "json"
            );
        }
    });


    /**
     * FOLDER NEW - Add a new folder
     */
    $('#form-folder-add-perform').click(function() {
        var form = $('#form-folder-add');
        if (debugJavascript === true) {
            console.log(form[0]);
            console.log(form[0].checkValidity());
        }
        if (form[0].checkValidity() === false) {
            form.addClass('was-validated');

            // Send alert to user
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('form_presents_inconsistencies'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );

            return false;
        }

        // Error if folder text is only numeric
        if (/^\d+$/.test($('#form-folder-add-label').val())) {
            $('#form-folder-add-label').addClass('is-invalid');
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_only_numbers_in_folder_name'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );

            return false;
        }

        // Show cog
        loadingToast = toastr
            .info('<?php echo $lang->get('loading_item'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });

        // Force user did a change to false
        userDidAChange = false;
        userUploadedFile = false;

        // Sanitize text fields
        let formLabel = $('#form-folder-add-label').val(),
            formIcon = fieldDomPurifier('#form-folder-add-icon', false, false, false),
            formIconSelected = fieldDomPurifier('#form-folder-add-icon-selected', false, false, false);
        if (formLabel === false || formIcon === false || formIconSelected === false) {
            // Label is empty
            toastrUpdate(loadingToast, 'warning',
                'XSS attempt detected. Field has been emptied.',
                { timeOut: 5000 }
            );
            return false;
        }

        var data = {
            'title': formLabel,
            'parentId': $('#form-folder-add-parent option:selected').val(),
            'complexity': $('#form-folder-add-complexicity option:selected').val(),
            //'access_rights_strategy': $('#form-folder-add-rights option:selected').val(),
            'icon': formIcon,
            'iconSelected': formIconSelected,
            'id': selectedFolderId,
        }
        if (debugJavascript === true) console.log(data);

        // Launch action
        $.post(
            'sources/folders.queries.php', {
                type: $('#form-folder-add').data('action') + '_folder',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                //decrypt data//decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'folders.queries.php', $('#form-folder-add').data('action') + '_folder');
                if (debugJavascript === true) {
                    console.log(data);
                }
                if (data.error === true) {
                    // ERROR
                    if (data.reason === 'folder_contains_lapr_items') {
                        toastr.clear(loadingToast)
                        showModalDialogBox(
                            '#warningModal',
                            <?php echo json_encode($lang->get('folder_operation_blocked_title'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                            '<div class="alert alert-info mb-0"><i class="fas fa-circle-info mr-2"></i>' + htmlEncode(data.message) + '</div>',
                            '',
                            <?php echo json_encode($lang->get('close'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                            false,
                            true
                        )
                    } else {
                        toastrUpdate(loadingToast, 'error',
                            data.message,
                            { timeOut: 5000 }
                        );
                    }
                } else {
                    if ($('#form-folder-add').data('action') === 'add') {
                        // Refresh tree from updated rights/session data, then select the new folder
                        refreshTree(data.newId, true, true);
                        // Refresh list of items inside the folder
                        ListerItems(data.newId, '', 0);
                    } else {
                        // Refresh tree from updated rights/session data, then reselect current folder
                        refreshTree(selectedFolderId, true, true);
                        // Refresh list of items inside the folder
                        ListerItems(selectedFolderId, '', 0);
                    }
                    // Back to list
                    closeItemDetailsCard();
                    // Warn user
                    toastrUpdate(loadingToast, 'success',
                        '<?php echo $lang->get('success'); ?>',
                        { timeOut: 1000 }
                    );
                }
                // Enable the parent in select
                if (selectedFolder.id !== undefined) {
                    $("#form-folder-add-parent option[value='" + selectedFolder.id.split('_')[1] + "']")
                        .prop('disabled', false);
                }
            }
        );
    });


    /**
     * FOLDER DELETE - Delete an existing folder
     */
    $('#form-folder-delete-perform').click(function() {
        // Do check
        if ($('#form-folder-confirm-delete').is(':checked') === false) {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('please_confirm'); ?>',
                '',
                {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        } else if ($('#form-folder-delete-selection option:selected').text() === '<?php echo $session->get('user-login'); ?>') {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_not_allowed_to'); ?>',
                '',
                {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        // Is a folder selected
        if ($('#form-folder-delete-selection option:selected').val() === '') {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('please_select_a_folder'); ?>',
                '',
                {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        
        // Ensure Root is not selected
        } else if (parseInt($('#form-folder-delete-selection option:selected').val()) === 0 || $('#form-folder-delete-selection option:selected').length === 0) {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('please_select_a_folder'); ?>',
                '',
                {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }
        
        // Show cog
        loadingToast = toastr
            .info('<?php echo $lang->get('loading_item'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });


        var selectedFolders = [],
            data = {
                'selectedFolders': [$('#form-folder-delete-selection option:selected').val()]
            }
        if (debugJavascript === true) {
            console.log(data)
        }

        // Launch action
        $.post(
            'sources/folders.queries.php', {
                type: 'delete_folders',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'folders.queries.php', 'delete_folders');

                if (data.error === true) {
                    // ERROR
                    toastr.clear(loadingToast)
                    if (data.reason === 'folder_deletion_protected' || data.reason === 'folder_contains_lapr_items') {
                        showModalDialogBox(
                            '#warningModal',
                            <?php echo json_encode($lang->get('folder_deletion_blocked_title'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                            '<div class="alert alert-info mb-0"><i class="fas fa-circle-info mr-2"></i>' + htmlEncode(data.message) + '</div>',
                            '',
                            <?php echo json_encode($lang->get('close'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                            false,
                            true
                        )
                    } else {
                        toastr.error(data.message, '', { timeOut: 5000 })
                    }
                } else {
                    // Refresh visible folders/session rights, then rebuild and reselect the parent folder
                    refreshTree(data.parent_id, true, true);
                    // Refresh list of items inside the folder
                    ListerItems(data.parent_id, '', 0);
                    // Back to list
                    closeItemDetailsCard();
                    // Warn user
                    toastrUpdate(loadingToast, 'success',
                        '<?php echo $lang->get('success'); ?>',
                        { timeOut: 1000 }
                    );
                }

                $('#form-folder-confirm-delete').iCheck('uncheck');
            }
        );
    });


    /**
     * FOLDER COPY - Copy an existing folder
     */
    $('#form-folder-copy-perform').click(function() {
        // Do check
        if ($("#form-folder-copy-source").val() === "" || $("#form-folder-copy-destination").val() === "") {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_must_enter_all_fields'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        } else if ($("#form-folder-copy-source").val() === $("#form-folder-copy-destination").val()) {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_source_and_destination_are_equal'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        // Show cog
        toastr.remove();
        loadingToast = toastr
            .info('<?php echo $lang->get('please_wait_folders_in_construction'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>', '', { timeOut: 0 });
        
        // Launch action
        var data = {
            'source_folder_id': $('#form-folder-copy-source option:selected').val(),
            'target_folder_id': $('#form-folder-copy-destination option:selected').val(),
            'folder_label': DOMPurify.sanitize($('#form-folder-copy-label').val(), {USE_PROFILES: {html: false}}),
            'copy_subdirectories': $('#form-folder-copy-sub-directories').is(':checked') === true ? 1 : 0,
            'copy_items': $('#form-folder-copy-items').is(':checked') === true ? 1 : 0,
        }
        $.post(
            'sources/folders.queries.php', {
                type: 'copy_folder',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'folders.queries.php', 'copy_folder');

                if (data.error === true) {
                    // ERROR
                    toastrUpdate(loadingToast, 'error',
                        data.message,
                        { timeOut: 5000 }
                    );
                } else {
                    // Refresh visible folders/session rights, then rebuild and reselect the destination folder
                    refreshTree($('#form-folder-copy-destination option:selected').val(), true, true);
                    // Refresh list of items inside the folder
                    ListerItems($('#form-folder-copy-destination option:selected').val(), '', 0);
                    // Back to list
                    closeItemDetailsCard();
                    $('#folders-tree-card, .columns-position').removeClass('hidden');
                    $('#folder-tree-container').addClass('col-md-5').removeClass('col-md-3').removeClass('hidden');
                    $('#items-list-container').addClass('col-md-7').removeClass('col-md-4').removeClass('hidden');
                    $('#items-details-container').addClass('hidden');
                    $('.form-folder-action').addClass('hidden');

                    // If some items have empty password
                    // Warn user
                    if (data.errorItems.length > 0) {
                        let itemList = '<ul>';
                        data.errorItems.forEach(function(item) {
                            itemList += '<li>' + item + '</li>';
                        });
                        itemList += '</ul>';
                        toastrUpdate(loadingToast, 'warning',
                            '<?php echo $lang->get('some_items_not_copied_empty_password'); ?>:<br>' + itemList,
                            { timeOut: 0 }
                        );
                    } else {
                        toastrUpdate(loadingToast, 'success',
                            '<?php echo $lang->get('success'); ?>',
                            { timeOut: 4000 }
                        );
                    }
                }
            }
        );
    });

    $(document).on('change', '#form-folder-copy-source', function() {
        $('#form-folder-copy-label')
            .val($('#form-folder-copy-source option:selected').text()
                .substring(0, $('#form-folder-copy-source option:selected').text().lastIndexOf('[')).trim() +
                ' <?php echo strtolower($lang->get('copy')); ?>');
    });


    /**
     * Undocumented function
     *
     * @return void
     */
    function closeItemDetailsCard(accessRevoked = false) {
        if (accessRevoked) {
            $('.item-details-card, .form-item, .form-item-action').addClass('hidden');
            // Neither the discard prompt nor the back button may reopen a denied item.
            releaseOpenItemEditor(itemDetailsState?.itemId);
            resetItemAttachmentsUpload();
            resetItemDetailSkeleton();
            store.update('teampassUser', user => { user.previousView = '#folders-tree-card'; });
        }
        if (!accessRevoked && !$('.form-item').hasClass('hidden') && itemAttachmentOperationInProgress()) {
            return;
        }
        if (debugJavascript === true) console.log('CLOSE - user did a change? ' + userDidAChange + " - User previous view: " + store.get('teampassUser').previousView);
        if (!accessRevoked && itemFormHasUnsavedChanges() && $('.form-item').hasClass('hidden') === false) {
            toastr
                .warning(
                    '<?php echo $lang->get('changes_ongoing'); ?><br>' +
                    '<button type="button" class="btn clear" id="discard-changes"><?php echo $lang->get('yes'); ?></button>' +
                    '<button type="button" class="btn clear ml-2" id="keep-changes"><?php echo $lang->get('no'); ?></button>',
                    '<?php echo $lang->get('caution'); ?>', {
                        closeButton: true
                    }
                );
            $(document).off('click.itemFormDiscard', '#discard-changes').on('click.itemFormDiscard', '#discard-changes', async function() {
                if (itemAttachmentOperationInProgress() || !await discardItemFormAttachments(pendingItemAttachmentIds())) {
                    return;
                }
                $(document).off('click.itemFormDiscard', '#discard-changes');
                userDidAChange = false;
                resetItemAttachmentsUpload();
                closeItemDetailsCard();
            });
        } else {
            itemDetailsState = null;
            clearPendingItemDetailsFallback();
            stopConsultationPresence(store.get('teampassItem').id);
            if (store.get('teampassUser').previousView === '.item-details-card' &&
                $('.item-details-card').hasClass('hidden') === false
            ) {
                $('.item-details-card').removeClass('hidden');
                $('#folders-tree-card, .columns-position, .form-item-action, .form-item, .form-folder-action, #card-item-expired')
                    .addClass('hidden');

                // Force previous view to folders list
                store.update(
                    'teampassUser',
                    function(teampassUser) {
                        teampassUser.previousView = '#folders-tree-card';
                    }
                );
            } else {
                if (store.get('teampassUser').previousView === '.item-details-card') {
                    // Force previous view to folders list
                    store.update(
                        'teampassUser',
                        function(teampassUser) {
                            teampassUser.previousView = '#folders-tree-card';
                        }
                    );
                    // Reopen Item details form
                    Details(
                        store.get('teampassItem').id,
                        'show',
                        true
                    );
                    return false;
                }
                if (store.get('teampassUser').previousView === '#folders-tree-card' ||
                    $('.item-details-card').hasClass('hidden') === false
                ) {
                    $('#folders-tree-card, .columns-position').removeClass('hidden');
                    $('.item-details-card, .form-item-action, .form-item, .form-folder-action, #card-item-expired')
                        .addClass('hidden');
                    $('#folder-tree-container').addClass('col-md-5').removeClass('col-md-3').removeClass('hidden');
                    $('#items-list-container').addClass('col-md-7').removeClass('col-md-4').removeClass('hidden');
                    $('#items-details-container').addClass('hidden');

                    // Remove selected item highlighting in list
                    if (store.get('teampassApplication').highlightSelected === 1) {
                        $('.list-item-row .list-item-description').removeClass('bg-black');
                    }

                } else {
                    // Hide all
                    $('.form-item, .form-item-action, .form-folder-action, .item-details-card, #folders-tree-card, #card-item-expired')
                        .addClass('hidden');
                    // Show expected one
                    $(store.get('teampassUser').previousView).removeClass('hidden');
                }

                // Do some form cleaning
                $('.clear-me-val, .form-item-control').val('');
                $('.item-details-card').find('.form-control').val('');
                $('.clear-me-html, .card-item-field-value').html('');
                $('.form-check-input').attr('checked', '');
                //$('.card-item-extra').collapse();
                $('.collapse').removeClass('show');
                $('.to_be_deleted').remove();
                $('#card-item-attachments, #card-item-history').html('');
                $('#card-item-attachments-badge').html('');
                $('#card-item-history').removeClass('is-expanded');
                $('#card-item-history-older').addClass('hidden');
                $('#card-item-last-change').addClass('hidden').text('');
                renderItemWebauthn([]);
                resetItemOtpForm();

                // Move back fields
                $('.fields-to-move')
                    .detach()
                    .appendTo('#card-item-fields');

                // Ensure the form is correct
                $('#list-group-item-main, #item-details-card-categories')
                    .children('.list-group')
                    .removeClass('hidden');

                // SHow save button in card
                //$('#form-item-buttons').removeClass('sticky-footer');

                // Destroy editors
                $('#form-item-description').summernote('destroy');
                $('#form-item-suggestion-description').summernote('destroy');

                // Show loading
                $('.overlay').removeClass('hidden');

                // Collapse accordion
                //$('.collapseme').addClass('collapsed-card');

                // Restore scroll position
                $(window).scrollTop(userScrollPosition);

                userDidAChange = false;                
                //$('.form-item-control').attr('data-change-ongoing', "");

                // Enable the parent in select
                if (selectedFolder.id !== undefined) {
                    $("#form-folder-add-parent option[value='" + selectedFolder.id.split('_')[1] + "']")
                        .prop('disabled', false);
                }
            }

            // Reset item
            store.update(
                'teampassItem',
                function(teampassItem) {
                    teampassItem.otp_code_generate = false;
                }
            );
            if (clipboardOTPCode) {
                clipboardOTPCode.destroy();
            }

            if (intervalId) {
                clearInterval(intervalId);
            }

            if (debugJavascript === true) console.log('Edit for closed');
        }

        // Scroll back to position
        scrollBackToPosition();

        // Extend menu size and trigger event listener
        if ($('body').hasClass('sidebar-collapse') === true) {
            $('a[data-widget="pushmenu"]').click();
        }
    }


    /**
     * Reset the item detail panel to skeleton state before loading a new item.
     * Clears previous item data and removes any dynamic extra elements.
     */
    function resetItemDetailSkeleton() {
        // Skeleton placeholders for main fields
        $('#card-item-label').html('<span class="skeleton-line skeleton-title"></span>');
        $('#card-item-icon').attr('class', 'fa-solid fa-key');
        $('#card-item-row-login, #card-item-row-email, #card-item-row-url').removeClass('hidden');
        $('#card-item-row-otp').addClass('hidden');
        $('#card-item-otp-tools').empty();
        $('#card-item-fields-count').text('');
        $('#card-item-description').removeClass('is-clamped');
        $('#card-item-description-more').addClass('hidden');
        $('#card-item-history').removeClass('is-expanded');
        $('#card-item-history-older').addClass('hidden');
        $('#card-item-last-change').addClass('hidden').text('');
        $('#card-item-pwd').html('<span class="skeleton-line skeleton-md"></span>');
        $('#card-item-login').html('<span class="skeleton-line skeleton-sm"></span>');
        $('#card-item-email').html('<span class="skeleton-line skeleton-sm"></span>');
        $('#card-item-url-text').html('<span class="skeleton-line skeleton-lg"></span>').removeAttr('title');
        $('#card-item-restrictedto').html('<span class="skeleton-line skeleton-md"></span>');
        $('#card-item-tags').html('<span class="skeleton-line skeleton-sm"></span>');
        $('#card-item-kbs').html('<span class="skeleton-line skeleton-sm"></span>');
        $('#card-item-opt_code').html('<span class="skeleton-line skeleton-sm"></span>');
        $('#card-item-opt_code_error').html('');
        $('#card-item-description').html('<span class="skeleton-line skeleton-xl"></span>');
        // Remove dynamic elements inserted by the previous item
        $('#items-details-container .delete-after-usage').remove();
        $('#items-details-container .edition-lock-detail-badge').remove();
        $('#card-item-corrupted-warning').addClass('hidden').html('');
        $('#card-item-lapr-badges, #card-item-lapr-info').addClass('hidden').empty();
        $('#card-item-renewal-badge').addClass('hidden').empty();
        $('#card-item-misc').html(
            '<li><span class="skeleton-line skeleton-md"></span></li>' +
            '<li><span class="skeleton-line skeleton-sm"></span></li>'
        );
        $('#item-hibp-badge').addClass('hidden');
        $('#card-item-pwd-security-badge').addClass('hidden').removeClass('badge-success badge-danger badge-warning');
    }

    /**
     * Reset the edit form to skeleton state before async data arrives.
     * Shows the form immediately with shimmer placeholders.
     *
     * @param {boolean} clearFields  true  = Chemin 1 (pencil from list): fields not yet loaded,
     *                                       replace them with skeleton bars.
     *                               false = Chemin 2 (Edit button from detail view): fields are
     *                                       already populated by Details('show'), keep them as-is.
     */
    function resetEditFormSkeleton(clearFields) {
        laprSetManagedFieldsLocked(false);
        $('#form-item-lapr-notice').addClass('hidden').empty();
        if (clearFields) {
            // Skeleton shimmer on main input fields (the label input is the form title)
            $('#form-item-label, #form-item-login, #form-item-email, #form-item-url')
                .val('').addClass('skeleton-input');
            // Description: show a tall skeleton block while editor initialises
            $('#form-item-description').html(
                '<div class="skeleton-block" style="height:80px;"></div>'
            );
        }
        // Always clear password field and show its dedicated spinner
        $('#form-item-password').val('').attr('placeholder', '');
        $('#form-item-password-loader').removeClass('hidden');
        // Reset form-level state
        userDidAChange = false;
        refreshItemFormUnsavedBadge();
        $('#form-item').removeClass('was-validated');
        // The save paths only hide the form: drop the uploads of the previous edition
        resetItemAttachmentsUpload();
        // Show the form immediately (same show/hide logic as showItemEditForm)
        $('.form-item, #form-item-attachments-zone').removeClass('hidden');
        $('.form-item-copy, .form-item-action, #folders-tree-card, .columns-position')
            .addClass('hidden');
        $('#but_back_top_left, #but_back_top_right').addClass('hidden');
    }

    /**
     * Click on button with class but-navigate-item
     */
    $(document)
        .on('click', '.but-navigate-item', function() {
            toastr.remove();
            resetItemDetailSkeleton();

            // Show target item label immediately (known from list, no need to wait for AJAX)
            const targetId = $(this).hasClass('but-prev-item')
                ? $(this).attr('data-prev-item-id')
                : $(this).attr('data-next-item-id')
            const navRowLabel = unescape($('#list-item-row_' + targetId).data('label') || '')
            if (navRowLabel) {
                $('#card-item-label').text(navRowLabel)
            }

            if (clipboardOTPCode) {
                clipboardOTPCode.destroy();
            }

            // Refresh password visibility
            resetPasswordDisplay();
            stopConsultationPresence(store.get('teampassItem').id);

            // Load item info
            Details(
                //$(this).hasClass('but-prev-item') === true ? $('#list-item-row_' + $(this).attr('data-prev-item-key')) : $('#list-item-row_' + $(this).attr('data-next-item-key')),
                $(this).hasClass('but-prev-item') === true ? $('#list-item-row_' + $(this).attr('data-prev-item-id')) : $('#list-item-row_' + $(this).attr('data-next-item-id')),
                'show'
            );

            $('.but-navigate-item').addClass('hidden');
        });


    /**
     * Click on item
     */
    $('#teampass_items_list').on('pointerdown', '.list-item-clicktoshow', function(event) {
        const pointer = event.originalEvent;
        if (!pointer?.isPrimary || pointer.button !== 0) return;
        itemListPress?.release();
        const press = {id: pointer.pointerId};
        press.finished = new Promise(resolve => { press.release = resolve; });
        itemListPress = press;
    });

    $(window).on('pointerup pointercancel blur', function(event) {
        const press = itemListPress;
        if (!press || (event.type !== 'blur' && press.id !== event.originalEvent?.pointerId)) return;
        // Let the browser dispatch the click before inserting rows above its target.
        setTimeout(() => {
            if (itemListPress === press) itemListPress = null;
            press.release();
        }, 0);
    });

    /** Wait for the pointer gesture before changing the current item list. */
    async function waitForItemListClick(listRequest) {
        while (itemListPress && listRequest === itemListRequest) {
            await itemListPress.finished;
        }
    }

    $(document)
        .on('click', '.list-item-clicktoshow', function() {
            toastr.remove();
            stopConsultationPresence(store.get('teampassItem').id);
            // Highlight the selected row persistently
            $('#teampass_items_list tr').removeClass('item-selected')
            $(this).closest('tr').addClass('item-selected')
            resetItemDetailSkeleton();

            // Show breadcrumb skeleton while folder path loads (search results only)
            if ($(this).closest('tr').data('is-search-result') == 1) {
                $('#form-folder-path').html('<li class="breadcrumb-item"><span class="skeleton-line skeleton-md"></span></li>');
            }

            // Show item label immediately (known from the list row, no need to wait for AJAX)
            const rowLabel = unescape($(this).closest('tr').data('label') || '')
            if (rowLabel) {
                $('#card-item-label').text(rowLabel)
            }

            // Apply full layout switch immediately so skeleton is visible in the right position
            $('.item-details-card').removeClass('hidden');
            $('.form-item').addClass('hidden');
            if (store.get('teampassUser').split_view_mode === 1) {
                $('#folders-tree-card').removeClass('hidden');
                $('#folder-tree-container').removeClass('hidden col-md-5').addClass('col-md-3');
                $('#items-list-container').removeClass('hidden col-md-7').addClass('col-md-4');
                $('#items-details-container').removeClass('hidden col-md-12').addClass('col-md-5');
                if ($('body').hasClass('sidebar-collapse') === false) {
                    $('a[data-widget="pushmenu"]').click();
                }
            } else {
                $('#folder-tree-container').removeClass('col-md-3').addClass('col-md-5 hidden');
                $('#items-list-container').removeClass('col-md-4').addClass('col-md-7 hidden');
                $('#items-details-container').removeClass('col-md-5').addClass('col-md-12');
            }
            const $detailPanel = $('#items-details-container')
            const wasHidden = $detailPanel.hasClass('hidden')
            $detailPanel.removeClass('hidden')
            if (wasHidden) {
                // Trigger slide-in animation only when the panel first appears
                $detailPanel.removeClass('tp-panel-appearing')
                void $detailPanel[0].offsetWidth // force reflow to restart animation
                $detailPanel.addClass('tp-panel-appearing')
            }

            // show top back buttons
            $('#but_back_top_left, #but_back_top_right').removeClass('hidden');

            // Load item info
            Details($(this).closest('tr'), 'show');
        })
        .on('click', '.list-item-clicktoedit', function() {
            toastr.remove();
            stopConsultationPresence(store.get('teampassItem').id);
            // Capture previous view before the skeleton hides/shows panels
            savePreviousView();
            // Fields not yet loaded — show skeleton bars on all inputs
            resetEditFormSkeleton(true);

            // Pre-fill title immediately from list row data so the user knows
            // which item is being edited — AJAX response will overwrite it.
            const rowLabel = unescape($(this).closest('tr').data('label') || '')
            if (rowLabel) {
                $('#form-item-label').val(rowLabel).removeClass('skeleton-input')
            }

            if (debugJavascript === true) console.log('EDIT ME');
            // Set type of action
            $('#form-item-button-save').data('action', 'update_item');

            // Load item info
            Details($(this).closest('tr'), 'edit');
        })
        .on('click', '.list-item-clicktodelete', function(event) {
            event.preventDefault();
            // Delete item
            if (debugJavascript === true) {
                console.info('SHOW DELETE ITEM '+$(this).data('item-id'));
            }
            startedItemsListQuery = false;

            // check if user still has access
            var itemIdToDelete = $(this).data('item-id');

            $.when(
                checkAccess(itemIdToDelete, $(this).data('item-tree-id'), <?php echo $session->get('user-id'); ?>, 'delete')
            ).then(function(retData) {
                if (!canOpenItemDeleteConfirmation(retData)) {
                    return false;
                }

                // Show the same deletion confirmation modal as the item detail card
                showItemDeleteModal(
                    itemIdToDelete,
                    '',
                    selectedFolderId,
                    '',
                    false
                );
            });
        });


    /**
     *  Manage mini icons on mouse over
     */
    $(document)
        .on('mouseenter', '.list-item-row', function() {
            $(this).find(".list-item-actions").removeClass('hidden');
        })
        .on('mouseleave', '.list-item-row', function() {
            $(this).find(".list-item-actions").addClass('hidden');
        });

    $(document)
        .on('change', '.form-check-input-template', function() {
            $('.form-check-input-template').not(this).prop('checked', false);
            userDidAChange = true;
            if (debugJavascript === true) console.log('User did a change on .form-check-input-template > ' + userDidAChange);
        });

    $('.form-check-input-template').on('ifChecked', function() {
        $('.form-check-input-template').not(this).iCheck('uncheck');
        userDidAChange = true;
        if (debugJavascript === true) console.log('User did a change on .form-check-input-template > ' + userDidAChange);
        //$('.form-check-input-template').attr('data-change-ongoing', true);;
    });

    /**
     * Manage change of color
     */
    $(document)
        .on('mouseenter', '.fa-clickable', function() {
            if ($(this).hasClass('warn-user')) $(this).addClass('text-danger');
            else $(this).addClass('text-info');
        })
        .on('mouseleave', '.fa-clickable', function() {
            if ($(this).hasClass('warn-user')) $(this).removeClass('text-danger');
            else $(this).removeClass('text-info');
        });

    /**
     * Make the item favourite by clicking on icon
     */
    $(document)
        .on('click', '.item-favourite', function() {
            if (quick_icon_query_status === true) {
                quick_icon_query_status = false;
                var elem = $(this);

                //Send query
                toastr.remove();
                toastr.info(
                    '<?php echo $lang->get('success'); ?>',
                    '', {
                        timeOut: 1000
                    }
                );

                var data = {
                    item_id: $(this).data('item-id'),
                    action: $(this).data('item-favourited'),
                }

                console.log(data)

                $.post('sources/items.queries.php', {
                        type: 'action_on_quick_icon',
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(ret) {
                        // decrypt data and stop on server-side denial
                        ret = prepareExchangedData(ret, 'decode', '<?php echo $session->get('key'); ?>');
                        if (ret === false || ret.error === true) {
                            toastr.remove();
                            toastr.error(
                                (ret && ret.message) || '<?php echo $lang->get('error_not_allowed_to'); ?>',
                                '', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                            quick_icon_query_status = true;
                            return;
                        }

                        //change quick icon
                        if (elem.data('item-favourited') === 0) {
                            $(elem)
                                .html('<span class="fa-stack fa-clickable item-favourite pointer infotip mr-2" title="<?php echo $lang->get('unfavorite'); ?>" data-item-id="' + data.item_id + '" data-item-favourited="1"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-star fa-stack-1x fa-inverse text-warning"></i></span>');

                            // Remove highlighting
                            if (store.get('teampassApplication').highlightFavorites === 1) {
                                $('#list-item-row_' + data.item_id).addClass('bg-yellow');
                                $('#list-item-row_' + data.item_id + ' .item-favorite-star').addClass('fa-star mr-1');
                            }
                        } else {
                            $(elem)
                                .html('<span class="fa-stack fa-clickable item-favourite pointer infotip mr-2" title="<?php echo $lang->get('favorite'); ?>" data-item-id="' + data.item_id + '" data-item-favourited="0"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-star fa-stack-1x fa-inverse"></i></span>');
                            
                            // Add highlighting
                            if (store.get('teampassApplication').highlightFavorites === 1) {
                                $('#list-item-row_' + data.item_id).removeClass('bg-yellow');
                                $('#list-item-row_' + data.item_id + ' .item-favorite-star').removeClass('fa-star mr-1');
                            }
                        }

                        toastr.remove();
                        toastr.info(
                            '<?php echo $lang->get('success'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                        quick_icon_query_status = true;
                    }
                );
            }
        });

    /**
     * Show or mask the password of the edit form.
     *
     * @param {boolean} visible
     */
    function applyItemFormPasswordVisibility(visible) {
        $('#form-item-password').attr('type', visible === true ? 'text' : 'password')
        $('#item-button-password-show')
            .attr('aria-pressed', visible === true ? 'true' : 'false')
            .find('i')
            .toggleClass('fa-eye', visible !== true)
            .toggleClass('fa-eye-slash', visible === true)
    }

    // Click to reveal or mask the password. The choice is remembered in this browser;
    // the field stays masked until the user asks otherwise.
    $('#item-button-password-show').on('click', function() {
        // Allow $('#form-item .form-item-control').on('change') to be fired
        $('#form-item .form-item-control').blur()
        const visible = $('#form-item-password').attr('type') === 'password'
        applyItemFormPasswordVisibility(visible)
        try {
            localStorage.setItem('tp_item_form_pw_visible', visible === true ? '1' : '0')
        } catch (e) {
            // Storage unavailable (private window, blocked site data): the choice lasts for this page only
        }
    })
    ;(function loadItemFormPasswordVisibility() {
        let visible = false
        try {
            visible = localStorage.getItem('tp_item_form_pw_visible') === '1'
        } catch (e) {
            // Storage unavailable: keep the field masked
        }
        applyItemFormPasswordVisibility(visible)
    })()

    $('.btn-no-click')
        .click(function(e) {
            e.preventDefault();
        });



    // show password during longpress
    var mouseStillDown = false;
    $('.item-details-card').on('mousedown', '.unhide_masked_data', function(event) {
            mouseStillDown = true;
            showPwdContinuous();
        })
        .on('mouseup', '.unhide_masked_data', function(event) {
            mouseStillDown = false;
            showPwdContinuous();
        })
        .on('mouseleave', '.unhide_masked_data', function(event) {
            mouseStillDown = false;
            showPwdContinuous();
        });

    const showPwdContinuous = function() {
        if (mouseStillDown === true 
            && !$('#card-item-pwd').hasClass('pwd-shown')
        ) {
            getItemPassword(
                'at_password_shown',
                'item_id',
                store.get('teampassItem').id
            ).then(item_pwd => {
                if (item_pwd) {                    
                    $('#card-item-pwd').text(item_pwd);
                    $('#card-item-pwd').addClass('pwd-shown');

                    // Auto hide password
                    setTimeout('showPwdContinuous("card-item-pwd")', 50);
                }
            });
            
        } else if(mouseStillDown !== true) {
            $('#card-item-pwd')
                .html('<?php echo $var['hidden_asterisk']; ?>')
                .removeClass('pwd-shown');
        }
    };

    // Fields - show masked field while mouse button is held down
    var selectedElement;
    $('.item-details-card').on('mousedown', '.replace-asterisk', function(event) {
            mouseStillDown = true;
            selectedElement = $(this);
            showContinuousMasked();
        })
        .on('mouseup', '.replace-asterisk', function(event) {
            mouseStillDown = false;
        })
        .on('mouseleave', '.replace-asterisk', function(event) {
            mouseStillDown = false;
        });
    var showContinuousMasked = function() {
        if (mouseStillDown) {
            $(selectedElement)
                .text($('#hidden-card-item-field-value-' + selectedElement.data('field-id')).val());

            setTimeout('showContinuousMasked()', 50);
        } else {
            $(selectedElement).html('<?php echo $var['hidden_asterisk']; ?>');
        }
    };

    // Fields - toggle masked field visibility via reveal button
    $(document).on('click', '.btn-reveal-field', function() {
        const fieldId = $(this).data('field-id')
        const $icon = $(this).find('i')
        const $span = $('#card-item-field-value-' + fieldId).find('.replace-asterisk')
        const isVisible = $icon.hasClass('fa-eye-slash')

        if (isVisible) {
            // Hide: restore asterisks and reset icon
            $span.html('<?php echo $var['hidden_asterisk']; ?>')
            $icon.removeClass('fa-solid fa-eye-slash text-warning').addClass('fa-regular fa-eye')
        } else {
            // Show: display actual value and update icon
            $span.text($('#hidden-card-item-field-value-' + fieldId).val())
            $icon.removeClass('fa-regular fa-eye').addClass('fa-solid fa-eye-slash text-warning')
        }
    })


    /**
     * Launch the items search
     */
    $('#find_items').bind('keypress', function(e) {
        var code = e.keyCode || e.which;
        if (code == 13) {
            searchItems($(this).val());
        }
    });

    $('#find_items_button').click(function() {
        if ($('#find_items').val() !== '') {
            searchItems($('#find_items').val());
        }
    });


    // Password strength
    var pwdOptions = {
        common: {
            zxcvbn: true,
            debug: false,
            minChar: 4,
            onScore: function (options, word, totalScoreCalculated) {
                if (word.length === 20 && totalScoreCalculated < options.ui.scores[1]) {
                    // Score doesn't meet the score[1]. So we will return the min
                    // numbers of points to get that score instead.
                    return options.ui.score[1]
                }
                $("#form-item-password-complex").val(totalScoreCalculated);
                return totalScoreCalculated;
            },
            usernameField: "#form-item-login",
        },
        rules: {},
        ui: {
            colorClasses: ["text-danger", "text-danger", "text-danger", "text-warning", "text-warning", "text-success"],
            showPopover: false,
            showStatus: true,
            showErrors: false,
            showVerdictsInsideProgressBar: true,
            container: "#form-item-section-main",
            viewports: {
                progress: "#form-item-password-strength",
                score: "#form-item-password-strength"
            },
            scores: [<?php echo TP_PW_STRENGTH_1;?>, <?php echo TP_PW_STRENGTH_2;?>, <?php echo TP_PW_STRENGTH_3;?>, <?php echo TP_PW_STRENGTH_4;?>, <?php echo TP_PW_STRENGTH_5;?>],
        },
        i18n : {
            t: function (key) {
                var phrases = {
                    weak: '<?php echo $lang->get('complex_level1'); ?>',
                    normal: '<?php echo $lang->get('complex_level2'); ?>',
                    medium: '<?php echo $lang->get('complex_level3'); ?>',
                    strong: '<?php echo $lang->get('complex_level4'); ?>',
                    veryStrong: '<?php echo $lang->get('complex_level5'); ?>'
                };
                var result = phrases[key];

                return result === key ? '' : result;
            }
        }
    };
    $('#form-item-password').pwstrength(pwdOptions);

    // Live quality coaching for anything typed in the password field. Generators set
    // their own (richer) coaching via passphraseCoaching/passwordCoaching and write the
    // field with .val() (which does not fire 'input'), so they are not overridden here.
    $('#form-item-password').on('input', function () {
        showFieldPasswordCoaching($(this).val());
    });

    function normalizeGeneratedPassword(generatedPassword) {
        if (Array.isArray(generatedPassword) === true) {
            return generatedPassword.length > 0 ? String(generatedPassword[0] ?? '') : '';
        }

        if (typeof generatedPassword === 'string') {
            return generatedPassword;
        }

        return generatedPassword === null || typeof generatedPassword === 'undefined' ? '' : String(generatedPassword);
    }

    function encodeTransportSecret(secretValue) {
        const normalizedSecret = secretValue === null || typeof secretValue === 'undefined'
            ? ''
            : String(secretValue);

        return btoa(unescape(encodeURIComponent(normalizedSecret)));
    }

    function syncItemPasswordComplexity(passwordValue = null) {
        // Any password change other than a fresh passphrase clears the coaching
        // text; the element keeps its reserved height so nothing below shifts.
        $('#form-item-password-coach').empty();

        const normalizedPassword = normalizeGeneratedPassword(passwordValue);
        if (normalizedPassword !== '') {
            $('#form-item-password').val(normalizedPassword);
        }

        $('#form-item-password-complex').val(0);
        $('#form-item-password').pwstrength('forceUpdate');

        return new Promise(function(resolve) {
            let attempts = 0;
            let lastScore = null;

            function readUpdatedComplexity() {
                const raw = parseInt($('#form-item-password-complex').val(), 10);
                const passwordComplexityScore = Number.isNaN(raw) ? 0 : raw;

                if (attempts >= 2 && passwordComplexityScore === lastScore) {
                    resolve(passwordComplexityScore);
                    return;
                }

                lastScore = passwordComplexityScore;
                attempts += 1;
                setTimeout(readUpdatedComplexity, 25);
            }

            setTimeout(readUpdatedComplexity, 25);
        });
    }

    function requestGeneratedPassword(passwordGenerationOptions) {
        return $.post(
            'sources/main.queries.php',
            passwordGenerationOptions
        ).then(function(data) {
            return prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
        });
    }

    /**
     * PLUPLOAD
     */
    <?php
    $max_file_size = '';
    if (strrpos($SETTINGS['upload_maxfilesize'], 'mb') === false) {
        $max_file_size = $SETTINGS['upload_maxfilesize'] . 'mb';
    } else {
        $max_file_size = $SETTINGS['upload_maxfilesize'];
    }

    $mime_types = [];
    if (
        !isset($SETTINGS['upload_all_extensions_file'])
        || (int) $SETTINGS['upload_all_extensions_file'] === 0
    ) {
        $mime_types = [
            [
                'title' => 'Image files',
                'extensions' => $SETTINGS['upload_imagesext']
            ],
            [
                'title' => 'Package files',
                'extensions' => $SETTINGS['upload_pkgext']
            ],
            [
                'title' => 'Documents files',
                'extensions' => $SETTINGS['upload_docext']
            ],
            [
                'title' => 'Other files',
                'extensions' => $SETTINGS['upload_otherext']
            ]
        ];
    }

    $prevent_empty = isset($SETTINGS['upload_zero_byte_file']) === true && (int) $SETTINGS['upload_zero_byte_file'] === 1 ? false : true;

    $resize = null;
    if ((int) $SETTINGS['upload_imageresize_options'] === 1) {
        $resize = [
            'width' => $SETTINGS['upload_imageresize_width'],
            'height' => $SETTINGS['upload_imageresize_height'],
            'quality' => $SETTINGS['upload_imageresize_quality']
        ];
    }
    ?>

    var max_file_size = '<?php echo $max_file_size; ?>';
    var mime_types = <?php echo json_encode($mime_types); ?>;
    var prevent_empty = <?php echo json_encode($prevent_empty); ?>;
    var resize = <?php echo json_encode($resize); ?>;
    let fileId;
    // True from the token request of a batch until plupload reports the batch complete
    let attachmentUploadBatch = null;
    let itemAttachmentTargetId = 0;
    let itemAttachmentStagingId = '';
    let pendingAttachmentRemoval = false;
    let itemFormSaving = false;

    /**
     * Read the server IDs for completed uploads in this form.
     * @return {number[]}
     */
    function pendingItemAttachmentIds() {
        return $('#form-item-attachments .is-pending').map(function() {
            return $(this).data('pending-file-id');
        }).get();
    }

    /**
     * Prevent saving or leaving the form while an attachment operation is settling.
     * @return {boolean}
     */
    function itemAttachmentOperationInProgress() {
        if (attachmentUploadBatch || pendingAttachmentRemoval || itemFormSaving) {
            toastr.info(<?php echo json_encode($lang->get('please_wait'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
            return true;
        }
        return false;
    }

    /**
     * Discard completed uploads from this form and update the UI after the server replies.
     * @param {number[]} fileIds Server IDs of the uploads to discard
     * @return {Promise<boolean>}
     */
    async function discardItemFormAttachments(fileIds) {
        if (fileIds.length === 0) {
            return true;
        }

        pendingAttachmentRemoval = true;
        try {
            const key = '<?php echo $session->get('key'); ?>';
            const type = 'delete_uploaded_files_but_not_saved';
            const data = await $.post('sources/items.queries.php', {
                type,
                key,
                data: prepareExchangedData(JSON.stringify({
                    item_id: itemAttachmentTargetId,
                    file_ids: fileIds
                }), 'encode', key)
            });
            const result = decodeQueryReturn(data, key, 'items.queries.php', type);
            if (result?.error !== false) {
                toastr.error(htmlEncode(result?.message || <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>));
                return false;
            }

            $('#form-item-attachments .is-pending').filter(function() {
                return fileIds.includes($(this).data('pending-file-id'));
            }).remove();
            userUploadedFile = pendingItemAttachmentIds().length > 0;
            refreshItemFormUnsavedBadge();
            return true;
        } catch (error) {
            toastr.error(<?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
            return false;
        } finally {
            pendingAttachmentRemoval = false;
        }
    }

    $('#form-item-attachments').on('click', '.remove-pending-attachment', async function() {
        if (pendingAttachmentRemoval || itemFormSaving) {
            return;
        }
        const button = $(this).prop('disabled', true);
        const card = button.closest('.is-pending');
        const focusTarget = card.nextAll().find('button.remove-pending-attachment').first();
        const removed = await discardItemFormAttachments([card.data('pending-file-id')]);
        if (!removed) {
            button.prop('disabled', false).trigger('focus');
        } else if (focusTarget.length) {
            focusTarget.trigger('focus');
        } else {
            $('#form-item-attach-pickfiles').trigger('focus');
        }
    });

    var uploader_attachments = new plupload.Uploader({
        runtimes: 'html5,flash,silverlight,html4',
        browse_button: 'form-item-attach-pickfiles',
        drop_element: 'form-item-attach-pickfiles',
        container: 'form-item-upload-zone',
        max_file_size: max_file_size,
        chunk_size: '1mb',
        dragdrop: true,
        url: '<?php echo $SETTINGS['cpassman_url']; ?>/sources/upload.attachments.php',
        flash_swf_url: '<?php echo $SETTINGS['cpassman_url']; ?>/plugins/plupload/js/Moxie.swf',
        silverlight_xap_url: '<?php echo $SETTINGS['cpassman_url']; ?>/plugins/plupload/js/Moxie.xap',
        filters: {
            mime_types: mime_types,
            prevent_empty: prevent_empty
        },
        resize: resize,
        init: {
            BeforeUpload: function(up, file) {
                fileId = file.id;

                if (!attachmentUploadBatch) {
                    return false;
                }

                up.setOption('multipart_params', {
                    PHPSESSID: '<?php echo $session->get('user-id'); ?>',
                    itemId: attachmentUploadBatch.itemId,
                    type_upload: 'item_attachments',
                    isNewItem: attachmentUploadBatch.isNewItem,
                    isPersonal: attachmentUploadBatch.isPersonal,
                    edit_item: false,
                    user_upload_token: attachmentUploadBatch.token,
                    upload_id: file.id,
                    randomId: itemAttachmentStagingId,
                    files_number: $('#form-item-hidden-pickFilesNumber').val(),
                    file_size: file.size
                });
            },
            UploadProgress: function(up, file) {
                // Update the per-file progress in the upload list
                $('#fileProgress_' + file.id).css('width', file.percent + '%');
                $('#filePercent_' + file.id).text(file.percent + '%');
            },
            UploadComplete: function(up, files) {
                attachmentUploadBatch = null;
                up.disableBrowse(false);
            },
            Error: function(up, args) {
                console.log("ERROR arguments:");
                console.log(args);
            }
        }
    });

    /**
     * Show an upload row of the attachments section as failed.
     *
     * @param {string} id plupload file id
     * @return {void}
     */
    function markItemAttachmentUploadFailed(id) {
        $('#upload-file_' + id).addClass('is-failed');
        $('#fileProgress_' + id).addClass('bg-danger');
        $('#fileStatus_' + id).html('<i class="fa-solid fa-circle-xmark text-danger"></i>');
    }

    /**
     * Upload the batch of files just added. The server counts the files of a batch
     * against its token (files_number), so each batch asks for its own token.
     *
     * @param {number} filesCount Number of files in the batch
     * @return {void}
     */
    function startItemAttachmentsUpload(filesCount) {
        const item = store.get('teampassItem');
        const isNewItem = $('#form-item-button-save').data('action') === 'new_item';
        if (isNewItem && itemAttachmentStagingId === '') {
            itemAttachmentStagingId = CreateRandomString(9, 'num_no_0');
        }
        itemAttachmentTargetId = Number(isNewItem ? itemAttachmentStagingId : item.id);
        const batch = {
            itemId: isNewItem ? '' : itemAttachmentTargetId,
            isNewItem: isNewItem ? 1 : 0,
            isPersonal: item.folderIsPersonal,
            token: null
        };
        attachmentUploadBatch = batch;
        uploader_attachments.disableBrowse(true);
        $('#form-item-hidden-pickFilesNumber').val(filesCount);

        $.post(
            "sources/main.queries.php", {
                type: "save_token",
                type_category: 'action_system',
                size: 25,
                capital: true,
                numeric: true,
                ambiguous: true,
                reason: "item_attachments",
                duration: 10,
                key: '<?php echo $session->get('key'); ?>'
            },
            null,
            "json"
        ).then(function(data) {
            if (attachmentUploadBatch === batch) {
                batch.token = data?.[0]?.token;
                if (!batch.token) {
                    throw new Error('Missing attachment upload token');
                }
                uploader_attachments.start();
            }
        }).catch(function() {
            if (attachmentUploadBatch !== batch) {
                return;
            }
            // No token, nothing can be sent: drop the batch so it does not ride on the next one
            $.each(uploader_attachments.files.slice(), function(i, queued) {
                if (queued.state === plupload.QUEUED) {
                    markItemAttachmentUploadFailed(queued.id);
                    uploader_attachments.removeFile(queued);
                }
            });
            attachmentUploadBatch = null;
            uploader_attachments.disableBrowse(false);
            toastr.remove();
            toastr.error(
                <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        });
    }

    /**
     * Reset the pending attachment changes when leaving or opening an item form.
     *
     * @return {void}
     */
    function resetItemAttachmentsUpload() {
        attachmentUploadBatch = null;
        uploader_attachments.stop();
        const queued = uploader_attachments.files.length;
        if (queued > 0) {
            uploader_attachments.splice(0, queued);
        }
        uploader_attachments.disableBrowse(false);
        itemAttachmentStagingId = '';
        itemAttachmentTargetId = 0;
        $('#form-item-hidden-pickFilesNumber').val(0);
        $('#form-item-upload-pickfilesList').html('');
        $('#form-item-attachments .tp-item-file.is-pending').remove();
        attachmentsMarkedForRemoval.clear();
        $('#form-item-attachments .is-pending-removal .delete-file').each(function() {
            renderItemAttachmentRemoval($(this), false);
        });
        userUploadedFile = false;
        refreshItemFormAttachmentCount();
        refreshItemFormUnsavedBadge();
    }

    // Adopt only a mutation that immediately followed the revision in this editor.
    window.advanceItemEditionRevision = function(itemId, response) {
        const item = store.get('teampassItem')
        if (!item || Number(item.id) !== Number(itemId) || typeof item.edition_revision !== 'string' ||
            response.previous_edition_revision !== item.edition_revision || typeof response.edition_revision !== 'string') {
            return
        }
        store.update('teampassItem', function(current) {
            current.edition_revision = response.edition_revision
        })
    }

    uploader_attachments.bind('FileUploaded', function(up, file, result) {
        const uploadedCard = $('#upload-file_' + file.id);
        if (!attachmentUploadBatch || !uploadedCard.length) {
            return;
        }
        // A few server errors answer HTTP 200 with a JSON-RPC error
        let response;
        try {
            response = JSON.parse(result.response);
        } catch (e) {
            response = null;
        }
        const pendingFileId = Number(response?.id);
        if (response?.error || !Number.isSafeInteger(pendingFileId) || pendingFileId <= 0) {
            markItemAttachmentUploadFailed(file.id);
            toastr.remove();
            toastr.error(
                htmlEncode(response?.error?.message || <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>) + ' ' + htmlEncode(file.name),
                '', {
                    timeOut: 10000,
                    progressBar: true
                }
            );
            return;
        }

        if (!attachmentUploadBatch.isNewItem) {
            window.advanceItemEditionRevision(attachmentUploadBatch.itemId, response);
        }
        // Uploaded: the row leaves the upload list and joins the item's files, above the drop zone
        uploadedCard.data('pending-file-id', pendingFileId).addClass('is-pending').find('.tp-item-file-progress').remove();
        $('#filePercent_' + file.id).text(<?php echo json_encode($lang->get('item_attachments_uploaded_pending_save'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
        $('#fileStatus_' + file.id).html('<i class="fa-solid fa-circle-check text-success"></i>');
        const removeLabel = <?php echo json_encode($lang->get('item_attachments_remove_pending'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
        $('<div>', {class: 'tp-item-file-actions'}).append(
            $('<button>', {
                type: 'button',
                class: 'tp-item-file-action tp-item-file-action-danger remove-pending-attachment',
                title: removeLabel
            }).attr('aria-label', `${removeLabel} ${file.name}`)
                .append($('<i>', {class: 'fa-solid fa-trash', 'aria-hidden': 'true'}))
        ).appendTo(uploadedCard);
        uploadedCard.appendTo('#form-item-attachments');
        $('#form-item-attachments-zone').removeClass('hidden');
        userUploadedFile = true;
        refreshItemFormUnsavedBadge();
    });
    uploader_attachments.bind('Error', function(up, err) {
        // Extraire le message d'erreur
        let errorMessage = '<?php echo addslashes($lang->get('error_unknown')); ?>';
        if (err.response) {
            try {
                const response = JSON.parse(err.response);
                if (response.error && response.error.message) {
                    errorMessage = response.error.message;
                }
            } catch (e) {
                errorMessage = err.response; // Si la réponse n'est pas JSON
            }
        }

        // Vérifie si l'erreur est due à un dépassement de taille ou une autre erreur critique
        if (err.code === -200 || err.status === 413) {
            // Arrêter l'upload des chunks
            up.stop();
            errorMessage += ' - Upload stopped.';

            // Affiche l'erreur dans l'interface utilisateur
            toastr.remove();
            toastr.error(
                htmlEncode(errorMessage) + (err.file ? ', File: ' + htmlEncode(err.file.name) : ''),
                '', {
                    timeOut: 10000,
                    progressBar: true
                }
            );

            markItemAttachmentUploadFailed(err.file ? err.file.id : fileId);
            return false;
        } else if (err.file && $('#upload-file_' + err.file.id).length === 0) {
            // Rejected by the filters (size, type, empty file) before reaching the queue
            toastr.remove();
            toastr.warning(
                htmlEncode(err.file.name) + ': ' + htmlEncode(err.message || errorMessage),
                '', {
                    timeOut: 8000,
                    progressBar: true
                }
            );
        } else {
            up.refresh(); // Reposition Flash/Silverlight
        }
    });

    uploader_attachments.init();
    uploader_attachments.bind('FilesAdded', function(up, files) {
        if (debugJavascript === true) {
            console.log('uploader_attachments.FilesAdded')
        }
        // The token of the running batch only covers its own files.
        const editingExistingItem = $('#form-item-button-save').data('action') !== 'new_item';
        const itemId = Number(store.get('teampassItem').id);
        const formIsLoading = editingExistingItem && (itemDetailsState?.loading
            || itemId <= 0 || itemId !== Number($('#items-details-container').data('id')));
        if (attachmentUploadBatch || pendingAttachmentRemoval || itemFormSaving || formIsLoading) {
            $.each(files, function(i, file) {
                up.removeFile(file);
            });
            toastr.remove();
            toastr.warning(
                attachmentUploadBatch
                    ? <?php echo json_encode($lang->get('item_attachments_upload_running'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>
                    : <?php echo json_encode($lang->get('please_wait'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return;
        }
        // Files an interrupted batch left queued would ride on this batch's token
        $.each(up.files.slice(), function(i, queued) {
            if (files.indexOf(queued) === -1 && queued.state === plupload.QUEUED) {
                markItemAttachmentUploadFailed(queued.id);
                up.removeFile(queued);
            }
        });

        $('#form-item-upload-pickfilesList').removeClass('hidden');
        $.each(files, function(i, file) {
            $('#form-item-upload-pickfilesList').append(
                '<div class="tp-item-file" id="upload-file_' + file.id + '">' +
                '<span class="tp-item-file-icon"><i class="fa-solid fa-file" aria-hidden="true"></i></span>' +
                '<div class="tp-item-file-body">' +
                '<div class="tp-item-file-name" title="' + htmlEncode(file.name) + '">' + htmlEncode(file.name) + '</div>' +
                '<div class="progress tp-item-file-progress">' +
                '<div class="progress-bar" id="fileProgress_' + file.id + '" role="progressbar" style="width: 0%"></div>' +
                '</div>' +
                '<div class="tp-item-file-meta">' + plupload.formatSize(file.size) + ' · <span id="filePercent_' + file.id + '">0%</span></div>' +
                '</div>' +
                '<span class="tp-item-file-status" id="fileStatus_' + file.id + '"><i class="fa-solid fa-circle-notch fa-spin text-muted"></i></span>' +
                '</div>'
            );
            if (debugJavascript === true) {
                console.info('Info du fichier :');
                console.log(file);
            }
        });
        up.refresh(); // Reposition Flash/Silverlight
        startItemAttachmentsUpload(files.length);
    });

    // Drop zone: keyboard access to the file dialog and a highlight while files hover it
    $('#form-item-attach-pickfiles')
        .on('keydown', function(event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                this.click();
            }
        })
        .on('dragenter dragover', function() {
            $(this).addClass('is-dragover');
        })
        .on('dragleave drop', function() {
            $(this).removeClass('is-dragover');
        });

    // A file dropped beside the zone would make the browser open it and leave the form
    $('#form-item').on('dragover drop', function(event) {
        const transfer = event.originalEvent.dataTransfer;
        if (transfer && Array.prototype.indexOf.call(transfer.types || [], 'Files') !== -1) {
            event.preventDefault();
        }
    });
    //->



    /**
     * Save item changes
     */
    $('#form-item-button-save').click(function() {
        if (itemAttachmentOperationInProgress() || itemDetailsState?.loading) {
            return false;
        }
        if (editionLockLostItemId > 0 && editionLockLostItemId === Number(store.get('teampassItem')?.id)) {
            showEditionLockLost();
            return false;
        }
        // A tag still being typed (Ctrl+S keeps the focus in the entry) belongs to the save
        commitItemFormTagsEntry();
        var arrayQuery = [],
            originalFolderId = $('#form-item-folder').val(),
            itemsList = [],
            userItemRight = '';

        // What action is this?
        if ($('#form-item-button-save').data('action') === '' ||
            $('#form-item-button-save').data('action') === undefined
        ) {
            // Defensive fallback: the flag may have been lost if the edit form was
            // entered through an async path that never set it. Infer it from the
            // current item state rather than blocking a legitimate save.
            const _item = store.get('teampassItem');
            const _formVisible = !$('.form-item').hasClass('hidden');
            if (_formVisible && parseInt(_item.isNewItem, 10) === 1) {
                $('#form-item-button-save').data('action', 'new_item');
            } else if (_formVisible && parseInt(_item.id, 10) > 0) {
                $('#form-item-button-save').data('action', 'update_item');
            } else {
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_no_action_identified'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }
        }

        // Don't save if no change
        if (!itemFormHasUnsavedChanges()) {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('no_change_performed'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        // Validate form
        applyItemTotpProvisioningUri()
        var form = $('#form-item');
        if (form[0].checkValidity() === false) {
            form.addClass('was-validated');
            // Send alert to user
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('form_presents_inconsistencies'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );

            return false;
        }

        // Show loading
        toastr.remove();
        loadingToast = toastr.info(
            '<i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>',
            '<?php echo $lang->get('please_wait'); ?>',
            { timeOut: 0 }
        );

        // Loop on all changed fields
        $('.form-item-field-custom').each(function(i, obj) {
            if ($(this).data('change-ongoing') === true) {
                // Create an array with changed inputs
                arrayQuery.push({
                    'input': $(this).attr('id'),
                    'field': $(this).data('field-name'),
                    'value': $(this).val(),
                });
            }
        });
        if (debugJavascript === true) {
            console.log('CHANGED FIELDS '+userUploadedFile + ' ' + userDidAChange);
            console.log(arrayQuery);
        }

        // is user allowed to edit this item
        if (typeof store.get('teampassApplication').itemsList !== 'undefined') {
            itemsList = JSON.parse(store.get('teampassApplication').itemsList);
        }
        if (itemsList.length > 0) {
            userItemRight = itemsList[store.get('teampassItem').id]?.rights;
        }

        

        // Do checks
        if (arrayQuery.length > 0 || itemFormHasUnsavedChanges()) {
            var reg = itemTagForbiddenCharacters;

            // Sanitize text fields
            purifyRes = fieldDomPurifierLoop('#form-item .purify');
            if (purifyRes.purifyStop === true) {
                // if purify failed, stop
                return false;
            }
            
            // Do some easy checks
            if (purifyRes.arrFields['label'] === '') {
                // Label is empty
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_label'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            } else if (purifyRes.arrFields['tags'] !== '' && reg.test(purifyRes.arrFields['tags'])
            ) {
                // Tags not wel formated
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_tags'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            } else if ($('#form-item-folder option:selected').val() === '' ||
                typeof $('#form-item-folder option:selected').val() === 'undefined'
            ) {
                // No folder selected
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_no_selected_folder'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            } else if ($('#form-item-folder option:selected').attr('disabled') === 'disabled' && userItemRight && userItemRight <= 40) {
                // Folder is not allowed
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_folder_not_allowed'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            } else {
                // Continue preparation of saving query

                //Manage restriction
                var restriction = new Array(),
                    restrictionRole = new Array(),
                    userInRestrictionList = false;
                $('#form-item-restrictedto option:selected').each(function() {
                    if ($(this).val() !== '') {
                        if ($(this).hasClass('restriction_is_role') === true) {
                            restrictionRole.push($(this).val().substring(5));
                        } else {
                            restriction.push($(this).val());
                            // Is the user part of the restriction option
                            if ($(this).val() === '<?php echo $session->get('user-id'); ?>') {
                                userInRestrictionList = true;
                            }
                        }
                    }
                });
                // IF any restriction, then ensure the author is in
                if (userInRestrictionList === false && restriction.length > 0) {
                    restriction.push('<?php echo $session->get('user-id'); ?>;');
                }

                // Manage diffusion list
                var diffusion = new Array();
                var diffusionNames = new Array();
                $('#form-item-anounce option:selected').each(function() {
                    diffusion.push($(this).val());
                    diffusionNames.push($(this).text());
                });

                // Get item field values
                // Ensure that mandatory ones are filled in too
                // and they are compliant to regexes
                var fields = [];
                var errorExit = false;
                var reason = '';
                $('.form-item-field-custom').each(function(key, data) {
                    fields.push({
                        'id': $(this).data('field-name'),
                        'value': $(this).val(),
                    });

                    // Mandatory?
                    if (parseInt($(this).data('field-mandatory')) === 1 &&
                        $(this).val() === '' &&
                        $('#form-item-field-' + $(this).data('field-name')).closest('.form-item-category').hasClass('hidden') === false
                    ) {
                        //if (debugJavascript === true) console.log($(this))
                        errorExit = true;
                        return false;
                    }
                    if ($(this).val().length > 0 && $(this).data('field-regex').length > 0 &&
                        !$(this).val().match($(this).data('field-regex'))
                    ) {
                        //if (debugJavascript === true) console.log($(this))
                        errorExit = true;
                        reason = 'regex';
                        return false;
                    }
                });
                if (errorExit === true) {
                    // The faulty field must be visible
                    setItemFormSectionCollapsed($('#form-item-section-fields'), false, false);
                    toastr.remove();
                    if (reason === 'regex') {
                        toastr.error(
                            '<?php echo $lang->get('error_field_regex'); ?>',
                            '', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        toastr.error(
                            '<?php echo $lang->get('error_field_is_mandatory'); ?>',
                            '', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    }
                    return false;
                }

                //prepare data
                var data = {
                    'anyone_can_modify': $('#form-item-anyoneCanModify').is(':checked') ? 1 : 0,
                    'renewal_period': $('#form-item-renewal-enabled').prop('checked') ? $('#form-item-renewal-period').val() : 0,
                    'complexity_level': parseInt($('#form-item-password-complex').val()),
                    'description': $('#form-item-description').summernote('code') === '<p><br></p>' ? '' : $('#form-item-description').summernote('code'),
                    'diffusion_list': diffusion,
                    'diffusion_list_names': diffusionNames,
                    'folder': parseInt($('#form-item-folder').val()),
                    'email': purifyRes.arrFields['email'],
                    'fields': fields,
                    'id': store.get('teampassItem').id,
                    'label': purifyRes.arrFields['label'],
                    'login': purifyRes.arrFields['login'],
                    'pw': encodeTransportSecret($('#form-item-password').val()),
                    'pw_is_b64': 1,
                    'restricted_to': restriction,
                    'restricted_to_roles': restrictionRole,
                    'tags': purifyRes.arrFields['tags'],
                    'template_id': parseInt($('input.form-check-input-template:checkbox:checked').data('category-id')),
                    'to_be_deleted_after_date': purifyRes.arrFields['deleteAfterDate'] !== '' ? purifyRes.arrFields['deleteAfterDate'] : '',
                    'to_be_deleted_after_x_views': parseInt(purifyRes.arrFields['deleteAfterShown']) > 0 ? parseInt(purifyRes.arrFields['deleteAfterShown']) : '',
                    'url': purifyRes.arrFields['url'],
                    'user_id': parseInt('<?php echo $session->get('user-id'); ?>'),
                    'uploaded_file_id': itemAttachmentStagingId,
                    'attachment_file_ids': pendingItemAttachmentIds(),
                    'removed_attachment_ids': Array.from(attachmentsMarkedForRemoval),
                    'fa_icon': purifyRes.arrFields['icon'],
                };
                Object.assign(data, itemOtpFormValues($('#form-item-button-save').data('action'), data.id));

                // Purify now
                data = purifyData(data, true, false, false);
                const editionRevision = store.get('teampassItem')?.edition_revision;
                if ($('#form-item-button-save').data('action') === 'update_item' && typeof editionRevision === 'string') {
                    data.edition_revision = editionRevision;
                }
                if (Number(data.id) === editionLockItemId && editionLeaseId > 0) {
                    data.edition_lease_id = editionLeaseId;
                }
                if ((data.attachment_file_ids.length > 0 && !itemAttachmentStagingId && itemAttachmentTargetId !== Number(data.id))
                    || (data.removed_attachment_ids.length > 0 && Number($('#items-details-container').data('id')) !== Number(data.id))) {
                    toastrUpdate(loadingToast, 'error',
                        <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        { timeOut: 5000 }
                    );
                    return false;
                }

                //Send query
                const submittedEditionTimer = editionLockInterval;
                itemFormSaving = true;
                $.post(
                    "sources/items.queries.php", {
                        type: $('#form-item-button-save').data('action'),
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>", '', '', false),   // don't purify, already done
                        key: "<?php echo $session->get('key'); ?>"
                    },
                    function(data) {
                        //decrypt data
                        try {
                            data = prepareExchangedData(data, "decode", "<?php echo $session->get('key'); ?>");
                        } catch (e) {
                            // error
                            $("#div_loading").addClass("hidden");
                            $("#div_dialog_message_text").html("<?php echo addslashes($lang->get('server_answer_error')); ?><br />Returned data:<br />" + data);
                            $("#div_dialog_message").dialog("open");

                            toastrUpdate(loadingToast, 'error',
                                <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                                { timeOut: 5000 }
                            );
                            return false;
                        }
                        // prepareExchangedData returns false (without throwing) on unusable response
                        if (data === false) {
                            toastrUpdate(loadingToast, 'error',
                                <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                                { timeOut: 5000 }
                            );
                            return false;
                        }
                        if (debugJavascript === true) {
                            console.log('RETURNED DATA');
                            console.log(data);
                        }
                        if (data.error === true && data.item_saved !== true) {
                            if (data.edition_lock_lost === true && data.id &&
                                submittedEditionTimer === editionLockInterval &&
                                Number(data.id) === Number(store.get('teampassItem')?.id)) {
                                markEditionLockLost(data.id);
                            }
                            toastrUpdate(loadingToast, 'error',
                                data.message,
                                { timeOut: 5000 }
                            );
                            return false;
                        } else {
                            resetItemAttachmentsUpload();
                            // Stop edition lock heartbeat on successful save
                            stopEditionLockHeartbeat()
                            clearLocalEditionLock(store.get('teampassItem').id)
                            resetItemOtpForm();

                            // Refresh tree
                            if ($('#form-item-button-save').data('action') === 'update_item') {
                                if ($('#form-item-folder').val() !== '' &&
                                    originalFolderId !== $('#form-item-folder').val()
                                ) {
                                    // Pass empty node_to_select: we handle select_node ourselves below
                                    // to avoid triggering a duplicate ListerItems via select_node.jstree handler
                                    refreshTree('', false);
                                }
                                // Save server response flag before local var shadows it
                                var encryptionTaskCreated = data.encryption_task_created === true;

                                // Prevent duplicate ListerItems via jstree select_node event handler
                                startedItemsListQuery = true;

                                // Select folder of item in jstree
                                $('#jstree').jstree('deselect_all');
                                $('#jstree').jstree('select_node', '#li_' + $('#form-item-folder').val());
                                
                                // Refresh list of items (single call, not duplicated by jstree handler)
                                ListerItems($('#form-item-folder').val(), '', 0);

                                // Reset flags
                                userDidAChange = false;
                                userUploadedFile = false;

                                // Hide edit form
                                $('.form-item, #form-item-attachments-zone').addClass('hidden');

                                // Show parent row but pre-hide tree/list to prevent visual flash
                                $('#folder-tree-container, #items-list-container').addClass('hidden');
                                $('#folders-tree-card').removeClass('hidden');

                                // Show read form immediately with skeleton placeholders
                                resetItemDetailSkeleton();
                                $('.item-details-card, #item-details-card-categories').removeClass('hidden');
                                $('#items-details-container')
                                    .removeClass('col-md-5 hidden')
                                    .addClass('col-md-12');

                                // Clear loading toast
                                toastr.clear(loadingToast);

                                if (data.error === true) {
                                    toastr.warning(data.message, '', {timeOut: 15000, progressBar: true});
                                }

                                // Custom fields submitted empty but kept untouched because
                                // their stored value could not be decrypted (#5342)
                                if (Array.isArray(data.preserved_fields) && data.preserved_fields.length > 0) {
                                    toastr.warning(
                                        '<?php echo $lang->get('custom_fields_preserved_undecryptable'); ?>',
                                        '<?php echo $lang->get('warning'); ?>', {
                                            timeOut: 15000,
                                            progressBar: true,
                                            positionClass: 'toast-top-right'
                                        }
                                    );
                                }

                                // Reload item details
                                // When an encryption task exists, prefer the WebSocket refresh path
                                // but keep a timed fallback for instances where WebSocket is disabled
                                // or unavailable so the page does not stay stuck on the loading state.
                                reloadItemDetailsAfterSave(store.get('teampassItem').id, encryptionTaskCreated);
                                return;

                            } else if ($('#form-item-button-save').data('action') === 'new_item') {
                                // Refresh tree to update folder item count
                                // Pass empty node_to_select: we handle select_node ourselves below
                                // to avoid a race condition where the async jstree refresh
                                // triggers a second ListerItems via the select_node.jstree handler
                                refreshTree('', true);

                                // Update store with new item id
                                store.update(
                                    'teampassItem',
                                    function(teampassItem) {
                                        teampassItem.id = parseInt(data.item_id);
                                        teampassItem.isNewItem = 0;
                                    }
                                );

                                // Select folder in jstree (prevent duplicate ListerItems via event handler)
                                startedItemsListQuery = true;
                                $('#jstree').jstree('deselect_all');
                                $('#jstree').jstree('select_node', '#li_' + $('#form-item-folder').val());

                                // Refresh list of items in background
                                ListerItems($('#form-item-folder').val(), '', 0);

                                // Reset flags
                                userDidAChange = false;
                                userUploadedFile = false;

                                // Hide edit form immediately
                                $('.form-item, #form-item-attachments-zone').addClass('hidden');

                                // Show parent row but pre-hide tree/list to prevent visual flash
                                // (#items-details-container is inside #folders-tree-card, so the row must be visible)
                                $('#folder-tree-container, #items-list-container').addClass('hidden');
                                $('#folders-tree-card').removeClass('hidden');

                                // Show read form immediately with skeleton placeholders
                                resetItemDetailSkeleton();
                                $('.item-details-card, #item-details-card-categories').removeClass('hidden');
                                $('#items-details-container')
                                    .removeClass('col-md-5 hidden')
                                    .addClass('col-md-12');

                                // Clear loading toast
                                toastr.clear(loadingToast);

                                // Load item details
                                // When an encryption task exists, prefer the WebSocket refresh path
                                // but keep a timed fallback for instances where WebSocket is disabled
                                // or unavailable so the page does not stay stuck on the loading state.
                                reloadItemDetailsAfterSave(data.item_id, data.encryption_task_created === true);
                                return;
                            } else {
                                refreshTree($('#form-item-folder').val(), true);
                            }

                            // Refresh list of items inside the folder
                            ListerItems($('#form-item-folder').val(), '', 0);

                            // Inform user
                            toastrUpdate(loadingToast, 'success',
                                '<?php echo $lang->get('success'); ?>',
                                { timeOut: 1000 }
                            );

                            // Close
                            userDidAChange = false;
                            userUploadedFile = false;

                            // Close edit form and reopen folders-tree-card with refreshed item.
                            $('.form-item, #form-item-attachments-zone').addClass('hidden');
                            $('#folders-tree-card').removeClass('hidden');
                            item_id = store.get('teampassItem').id !== '' ? store.get('teampassItem').id : data.item_id;
                            Details(item_id, 'show', true);
                        }
                    }
                ).fail(function() {
                    // HTTP-level failure (500, network...): close the spinner and unblock edition
                    toastrUpdate(loadingToast, 'error',
                        <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        { timeOut: 5000 }
                    );
                }).always(function() {
                    itemFormSaving = false;
                });
            }
        } else {
            if (debugJavascript === true) console.info('NOTHING TO SAVE');
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('nothing_to_save'); ?>',
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        }
    });
    //->


    // TAGS of the item form, one chip per tag. #form-item-tags keeps the space separated, lower
    // case list the server stores (30 characters per tag, see the tags table).
    // Characters refused in a tag, also checked when the item is saved
    const itemTagForbiddenCharacters = new RegExp("[.|,|;|:|!|=|+|-|*|/|#|\"|'|&]");

    /**
     * Tags currently held by the item form.
     *
     * @return {Array<string>}
     */
    function itemFormTags() {
        return String($('#form-item-tags').val() || '').split(/\s+/).filter(tag => tag !== '');
    }

    /**
     * Show the tags of the item form as chips, each with its remove button.
     *
     * @return {void}
     */
    function renderItemFormTags() {
        const list = $('#form-item-tags-list').empty();
        itemFormTags().forEach(function(tag) {
            $('<span class="tp-tag"></span>')
                .append($('<span class="tp-tag-text"></span>').text(tag))
                .append(
                    $('<button type="button" class="tp-tag-remove"></button>')
                        .attr({
                            'data-tag': tag,
                            'title': <?php echo json_encode($lang->get('delete'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                            'aria-label': <?php echo json_encode($lang->get('delete'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?> + ' ' + tag
                        })
                        .append('<i class="fa-solid fa-xmark" aria-hidden="true"></i>')
                )
                .appendTo(list);
        });
    }

    /**
     * Store the tags of the item form and flag the change.
     *
     * @param {Array<string>} tags
     * @return {void}
     */
    function setItemFormTags(tags) {
        $('#form-item-tags').val(tags.join(' ')).trigger('change');
        renderItemFormTags();
        refreshItemFormUnsavedBadge();
    }

    /**
     * Turn what was typed in the tag entry into chips. Spaces, commas and semicolons separate
     * tags; a tag holding a refused character stays in the entry with a warning.
     *
     * @return {void}
     */
    function commitItemFormTagsEntry() {
        const entry = $('#form-item-tags-entry');
        const tags = itemFormTags();
        const refused = [];
        String(entry.val() || '').toLowerCase().split(/[\s,;]+/).forEach(function(tag) {
            tag = tag.substring(0, 30);
            if (tag === '') {
                return;
            }
            if (itemTagForbiddenCharacters.test(tag) === true) {
                refused.push(tag);
            } else if (tags.indexOf(tag) === -1) {
                tags.push(tag);
            }
        });
        entry.val(refused.join(' '));
        if (tags.join(' ') !== itemFormTags().join(' ')) {
            setItemFormTags(tags);
        }
        if (refused.length > 0) {
            toastr.remove();
            toastr.warning(
                <?php echo json_encode($lang->get('error_tags'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        }
    }

    $('#form-item-tags-entry')
        .on('keydown', function(event) {
            if (event.key === 'Enter' || event.key === ' ' || event.key === ',' || event.key === ';') {
                // Enter on a highlighted suggestion is the autocomplete's own select
                if (event.key === 'Enter' && $(this).autocomplete('widget').find('.ui-state-active').is(':visible')) {
                    return;
                }
                event.preventDefault();
                commitItemFormTagsEntry();
                $(this).autocomplete('close');
            } else if (event.key === 'Backspace' && $(this).val() === '') {
                // Backspace in an empty entry takes back the last tag
                const tags = itemFormTags();
                if (tags.length > 0) {
                    tags.pop();
                    setItemFormTags(tags);
                }
            }
        })
        .on('blur', function() {
            commitItemFormTagsEntry();
        })
        .autocomplete({
            minLength: 1,
            source: function(request, response) {
                $.getJSON('sources/items.queries.php?type=autocomplete_tags&t=1', {
                    term: request.term
                }, function(data) {
                    // Suggest only the tags the item does not hold yet
                    const current = itemFormTags();
                    response((Array.isArray(data) ? data : [])
                        .map(tag => htmlDecode(String(tag)))
                        .filter(tag => current.indexOf(tag) === -1));
                });
            },
            focus: function() {
                // prevent value inserted on focus
                return false;
            },
            select: function(event, ui) {
                $(this).val(ui.item.value);
                commitItemFormTagsEntry();
                return false;
            }
        });
    $('#form-item-tags-list').on('click', '.tp-tag-remove', function() {
        const removed = this.getAttribute('data-tag');
        setItemFormTags(itemFormTags().filter(tag => tag !== removed));
        $('#form-item-tags-entry').trigger('focus');
    });
    // A click in the field, beside the chips, goes to the entry
    $('#form-item-tags-field').on('click', function(event) {
        if (event.target === this || event.target.id === 'form-item-tags-list') {
            $('#form-item-tags-entry').trigger('focus');
        }
    });

    // Warn in case of limited search
    $(document).on('click', '#limited-search', function() {
        if ($(this).is(":checked") !== <?php echo (int) $SETTINGS['limited_search_default'] === 1 ? 'true' : 'false'; ?>) {
            $('#find_items').addClass('bg-red');
        } else {
            $('#find_items').removeClass('bg-red');
        }
    });


    /**
     * Reset the password field to a loading state and asynchronously apply the real password.
     * Used by both showItemEditForm() (edit button) and Details() (pencil from list).
     *
     * @param {Promise|null} prefetchedPasswordPromise  Already-in-flight promise, or null to start a new request.
     * @param {number}       itemId                     The item whose password to load.
     */
    function loadPasswordIntoEditForm(prefetchedPasswordPromise, itemId) {
        const itemRequest = itemDetailsState;
        // Clear the field and show the spinner (between input and buttons)
        $('#form-item-password')
            .val('')
            .attr('placeholder', '<?php echo $lang->get('loading_data'); ?>...');
        $('#form-item-password-loader').removeClass('hidden');

        // Reset the strength bar to "weak" without destroying pwstrength's internal DOM
        $('#form-item-password-complex').val(0);
        $('#form-item-password').pwstrength('forceUpdate');

        const _pwdPromise = prefetchedPasswordPromise !== null
            ? prefetchedPasswordPromise
            : getItemPassword('at_password_shown_edit_form', 'item_id', itemId);

        // setTimeout(0) ensures the browser repaints the loading state before the
        // strength bar is updated (microtasks from Promise.resolve run before repaint).
        _pwdPromise.then(item_pwd => {
            setTimeout(() => {
                if (itemRequest !== itemDetailsState || $('.form-item').hasClass('hidden')) return;
                $('#form-item-password-loader').addClass('hidden');
                $('#form-item-password').attr('placeholder', '<?php echo $lang->get('password'); ?>');
                if (item_pwd || item_pwd === '') {
                    syncItemPasswordComplexity(item_pwd).then(function () {
                        // Surface the existing password's quality without regenerating one.
                        if (itemRequest === itemDetailsState && !$('.form-item').hasClass('hidden')) {
                            showFieldPasswordCoaching(item_pwd);
                        }
                    });
                }
            }, 0);
        });
    }

    function showItemEditForm(selectedFolderId, prefetchedPassword, skipPassword = false) {
        if (debugJavascript === true) console.info('SHOW EDIT ITEM ' + selectedFolderId);
        stopConsultationPresence(store.get('teampassItem').id);
        // Reset item
        store.update(
            'teampassItem',
            function(teampassItem) {
                teampassItem.otp_code_generate = false;
            }
        );

        if (store.get('teampassItem').error === true) {
            toastr.remove();
            toastr.error(
                store.get('teampassItem').message,
                '', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        } else {
            // Remove skeleton state set by resetEditFormSkeleton() (chemin 2: edit from detail view)
            $('#form-item-label, #form-item-login, #form-item-email, #form-item-url')
                .removeClass('skeleton-input');

            // Set selected folder id.
            // getPrivilegesOnItem already called get_complixity_level and populated
            // the store with fresh visibility/complexity — read from it directly.
            $('#form-item-folder').val(selectedFolderId);
            const _editItem = store.get('teampassItem');
            $('#card-item-visibility').html(_editItem.itemVisibility || '<?php echo $lang->get('none'); ?>');
            $('#card-item-minimum-complexity').html(_editItem.itemMinimumComplexity || '');

            // show top back buttons
            $('#but_back_top_left, #but_back_top_right').addClass('hidden');

            // Show edition form
            $('.form-item, #form-item-attachments-zone')
                .removeClass('hidden');
            $('.form-item-copy, .form-item-action, #folders-tree-card, .columns-position')
                .addClass('hidden');

            // Initial 'user did a change'
            userDidAChange = false;
            refreshItemFormUnsavedBadge();

            $('#form-item-label').focus();

            // Set type of action
            $('#form-item-button-save').data('action', 'update_item');

            // Does this folder contain Custom Fields
            if (store.get('teampassItem').hasCustomCategories.length > 0) {
                // Reset all categories first to avoid stale fields from previous folders
                $('.form-item-category').addClass('hidden');
                $('#form-item-field').removeClass('hidden');
                $.each(store.get('teampassItem').hasCustomCategories, function(i, category) {
                    $('#form-item-category-' + category).removeClass('hidden');
                })
            } else {
                $('#form-item-field, .form-item-category').addClass('hidden');
            }

            // is user allowed to edit this item - overpass readonly folder
            if (typeof store.get('teampassApplication').itemsList !== 'undefined') {
                var itemsList = JSON.parse(store.get('teampassApplication').itemsList);
                userItemRight = itemsList[store.get('teampassItem').id]?.rights;
                if (userItemRight && userItemRight > 40 && $('#form-item-folder option:selected').attr('disabled') === 'disabled') {
                    $('#form-item-folder option:selected').removeAttr('disabled');
                }
            }

            toastr.remove();

            // Show loading state in password field and apply password asynchronously.
            // skipPassword = true when the caller already wired up loadPasswordIntoEditForm
            // independently (Chemin 2 decoupled path) to avoid a redundant fetch.
            if (!skipPassword) {
                const _prefetchedPromise = (prefetchedPassword !== undefined && prefetchedPassword !== null)
                    ? Promise.resolve(prefetchedPassword)
                    : null;
                loadPasswordIntoEditForm(_prefetchedPromise, store.get('teampassItem').id);
            }
        }
        //});
    }


    /**
     * Start items search
     */
    function searchItems(criteria) {
        if (criteria !== '') {
            const listRequest = beginItemListRequest();
            startedItemsListQuery = false;
            tpRenewal.clear('#folder-renewal-notice');
            tpFolderProgress.done();

            // wait
            toastr.remove();
            toastr.info(
                '<?php echo $lang->get('searching'); ?>'
            );

            // clean
            $('#id_label, #id_desc, #id_pw, #id_login, #id_email, #id_url, #id_files, #id_restricted_to ,#id_tags, #id_kbs, .fields_div, .fields, #item_extra_info').html('');
            $('#button_quick_login_copy, #button_quick_pw_copy').addClass('hidden');
            $('#teampass_items_list').html('');

            // Hide subfolder list during search
            $('#table_teampass_subfolders_list').addClass('hidden');
            // Update items table header to reflect search mode
            $('#table_teampass_items_list thead th').html(
                '<i class="fa-solid fa-search mr-1"></i><?php echo $lang->get('search_results'); ?>'
                + ' : <em class="text-muted" id="search-criteria-label"></em>'
                + '<span class="badge badge-secondary ml-2" id="count-items-badge"></span>'
                + '<button type="button" class="btn btn-sm btn-link float-right p-0 text-muted" id="search-results-close" title="<?php echo $lang->get('close'); ?>">'
                + '<i class="fa-solid fa-times"></i>'
                + '</button>'
            );
            $('#search-criteria-label').text(criteria);

            // Close button restores the previous folder view
            $('#search-results-close').off('click').on('click', function() {
                const currentFolder = store.get('teampassApplication').selectedFolder;
                if (currentFolder !== undefined && currentFolder !== '') {
                    ListerItems(currentFolder, '', 0);
                } else {
                    beginItemListRequest().finish();
                    $('#table_teampass_items_list thead th').html(
                        '<i class="fa-solid fa-key mr-1"></i><?php echo $lang->get('items'); ?>'
                        + '<span class="badge badge-secondary ml-2" id="count-items-badge"></span>'
                    );
                    $('#table_teampass_subfolders_list').toggleClass('hidden', store.get('teampassUser').show_subfolders !== 1);
                    $('#teampass_items_list').html('');
                }
            });

            // Continu the list of results
            finishingItemsFind(
                'search_for_items',
                $('#limited-search').is(":checked") === true ? store.get('teampassApplication').selectedFolder : false,
                criteria,
                0,
                0,
                listRequest
            );
        }
    }

    /**
     * 
     */
    function finishingItemsFind(type, limited, criteria, start, totalItems, listRequest) {
        // send query
        listRequest.xhr = $.get(
            'sources/find.queries.php', {
                type: type,
                limited: limited,
                search: criteria,
                start: start,
                length: 10,
                totalItems: totalItems,
                key: '<?php echo $session->get('key'); ?>'
            },
            async function(data) {
                if (itemListPress) await waitForItemListClick(listRequest);
                if (listRequest !== itemListRequest) return;
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'find.queries.php', type);
                if (!data || !data.html_json) {
                    failItemListRequest(listRequest, data?.message);
                    return;
                }
                if (debugJavascript === true) {
                    console.log('CE que nous avons trouvé');
                    console.log(data);
                }

                // Ensure correct div is not hidden
                $('#info_teampass_items_list').addClass('hidden');
                $('#table_teampass_items_list').removeClass('hidden');

                // Show Items list
                sList(data.html_json);
                const totalItemsFound = parseInt(data.totalItems);

                if (data.start !== -1 && (data.start <= data.total)) {
                    // Continu the list of results
                    finishingItemsFind(type, limited, criteria, data.start, totalItemsFound, listRequest);
                } else {
                    toastr.remove();
                    toastr.info(
                        totalItemsFound + htmlEncode(data.message),
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );

                    // Do some post treatments
                    $('#form-folder-path').html('');
                    $('#find_items').val('');

                    // Do drag'n'drop for the folders
                    prepareFolderDragNDrop();

                    // Prepare copy to clipboard
                    PrepareCopyToClipboard();
                    listRequest.finish();
                }
            }
        ).fail(function() {
            failItemListRequest(listRequest);
        });
    }


    /**
     * Undocumented function
     *
     * @return void
     */
    function internalRefreshVisibleFolders(forceRefreshCache = false, onDone = null) {
        var foldersVersion = ''
        try { foldersVersion = localStorage.getItem('tp_folders_version') || '' } catch(e) {}
        // Clear version on force refresh
        if (forceRefreshCache === true) {
            foldersVersion = ''
            try { localStorage.removeItem('tp_folders_version') } catch(e) {}
        }

        var data = {
            'force_refresh_cache': forceRefreshCache,
            'folders_version': foldersVersion,
        }
        if (debugJavascript === true) {
            console.log('Refresh visible folders');
            console.log(data);
        }

        $.post(
            'sources/items.queries.php', {
                type: 'refresh_visible_folders',
                data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'refresh_visible_folders');
                if (debugJavascript === true) {
                    console.log('TREE');
                    console.log(data);
                }

                // Handle unchanged response — use cached folders from store
                if (typeof data !== 'undefined' && data.unchanged === true) {
                    if (debugJavascript === true) {
                        console.log('Folders unchanged, using cached data');
                    }
                    // Store version
                    try { localStorage.setItem('tp_folders_version', data.folders_version || '') } catch(e) {}
                    // foldersList is already in the store — still trigger subfolder display
                    // in case ListerItems() was called before this AJAX completed.
                    if (store.get('teampassUser').show_subfolders === 1) {
                        const cachedFolders = store.get('teampassApplication').foldersList
                        const currentFolder = parseInt(
                            store.get('teampassApplication').itemsListFolderId ||
                            store.get('teampassApplication').selectedFolder
                        )
                        if (cachedFolders !== undefined && cachedFolders.length > 0 && !isNaN(currentFolder)) {
                            displaySubfolders(cachedFolders, currentFolder)
                        }
                    }
                    if (typeof onDone === 'function') {
                        onDone(data)
                    }
                    return;
                }

                //check if format error
                if (typeof data !== 'undefined' && data.error !== true) {
                    // Build html lists
                    var html_visible = '',
                        html_full_visible = '',
                        html_active_visible = '',
                        indentation = '',
                        disabled = '';

                    if (typeof data.html_json === 'undefined' || typeof data.html_json.folders === 'undefined') {
                        $('#jstree').html('<div class="alert alert-warning mt-3 mr-1 ml-1"><i class="fa-solid fa-exclamation-triangle mr-2"></i>' +
                            '<?php echo $lang->get('no_data_to_display'); ?>' +
                            '</div>');
                    } else {
                        refreshFoldersInfo(data.html_json.folders, 'clear');

                        // Shall we show the root folder
                        if (data.html_json.can_create_root_folder === 1) {
                            html_visible = '<option value="0"><?php echo $lang->get('root'); ?></option>';
                            html_full_visible = '<option value="0"><?php echo $lang->get('root'); ?></option>';
                            html_active_visible = '<option value="0"><?php echo $lang->get('root'); ?></option>';
                        }

                        let foldersArray = Array.isArray(data.html_json.folders) ? data.html_json.folders : [data.html_json.folders];

                        $.each(foldersArray, function(i, value) {
                            // Prepare options lists
                            html_visible += '<option value="' + value.id + '"' +
                                ((value.disabled === 1) ? ' disabled="disabled"' : '') +
                                ' data-parent-id="' + value.parent_id + '">' +
                                '&nbsp;'.repeat(value.level) +
                                htmlEncode(value.title) + (value.path !== '' ? ' [' + htmlEncode(value.path) + ']' : '') + '</option>';
                        });

                        // Append new list
                        $('#form-item-folder, #form-item-copy-destination, #form-folder-add-parent,' +
                                '#form-folder-delete-selection, #form-folder-copy-source, #form-folder-copy-destination')
                            .find('option')
                            .remove()
                            .end()
                            .append(html_visible);

                        if (debugJavascript === true) {
                            console.info('HTML VISIBLE:')
                            console.log(html_visible);
                        }

                        // Store in teampassUser
                        store.update(
                            'teampassUser',
                            function(teampassUser) {
                                teampassUser.folders = html_visible;
                            }
                        );

                        // Store version for client-side caching
                        try {
                            if (data.folders_version) {
                                localStorage.setItem('tp_folders_version', data.folders_version)
                            }
                        } catch(e) {}

                        // remove ROOT option if exists
                        $('#form-item-copy-destination option[value="0"]').remove();
                    }

                    if (typeof onDone === 'function') {
                        onDone(data)
                    }
                } else {
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    if (typeof onDone === 'function') {
                        onDone(false)
                    }
                    return false;
                }
            }
        );
    }

    /**
     * Display subfolders of a given parent
     * 
     * @param {Array} folders
     * @param {number} parentId
     */
    function displaySubfolders(folders, parentId) {
        // Manage case where no folders
        if (folders === '' || folders === undefined) {
            $('#teampass_subfolders_list').html('<tr><td colspan="2" class="text-center text-muted"><?php echo $lang->get('no_folder_selected');?></td></tr>');
            $('#count-subfolders-badge').text('');
            return false;
        }

        // Use requestAnimationFrame to avoid blocking UI
        requestAnimationFrame(() => {
            const directChildren = folders.filter(folder => folder.parent_id === parentId);

            // Build all HTML at once (better performance)
            const html = directChildren.map(folder => `
                <tr data-tree-id="${folder.id}" class="pointer open-folder">
                    <td style="width: 100%;">
                        <i class="fas fa-folder${folder.disabled ? '-closed text-muted' : ' text-warning'}"></i>
                        <strong class="ml-2">${htmlEncode(folder.title)}</strong>
                    </td>
                </tr>
            `).join('');

            // Inject all at once (single reflow)
            $('#teampass_subfolders_list').html(html);
            $('#count-subfolders-badge').text(directChildren.length);
        });
    }

    /**
     * Get more info about folders (Categories)
     *
     * @return void
     */
    function refreshFoldersInfo(folders, action) {
        const listRequest = itemListRequest;
        var action = action || '',
            sending = '';

        if (null === folders) return false;
        
        if (action === 'clear') {
            let foldersArray = Array.isArray(folders) ? folders : [folders];
            sending = JSON.stringify(foldersArray.map(a => parseInt(a.id)));
        } else if (action === 'update') {
            sending = JSON.stringify([folders]);
        }
        if (debugJavascript === true) {
            console.info('INPUTS for refresh_folders_other_info');
            console.log(sending);
        }
        
        $.post(
            'sources/items.queries.php', {
                type: 'refresh_folders_other_info',
                data: sending,
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                if (action === 'update' && listRequest !== itemListRequest) return;
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'refresh_folders_other_info');
                if (debugJavascript === true) {
                    console.info('RESULTS for refresh_folders_other_info');
                    console.log(data);
                }

                //check if format error
                if (typeof data !== 'undefined' && data.error !== true) {
                    // Store in session
                    if (action === 'clear') {
                        // Handle the data
                        $.each(folders, function(index, item) {
                            if (typeof data.result !== 'undefined' && typeof data.result[item.id] !== 'undefined') {
                                folders[index]['categories'] = data.result[item.id].categories;
                                folders[index]['complexity'] = data.result[item.id].complexity;
                                folders[index]['visibilityRoles'] = data.result[item.id].visibilityRoles;
                            }
                        });
                        // Stare the data
                        store.update(
                            'teampassApplication',
                            function(teampassApplication) {
                                teampassApplication.foldersList = folders;
                            }
                        );
                        // Trigger subfolder display now that foldersList is populated.
                        // This covers the case where ListerItems() was called before this
                        // AJAX completed (race condition on page load with a restored session).
                        if (store.get('teampassUser').show_subfolders === 1) {
                            const currentFolder = parseInt(
                                store.get('teampassApplication').itemsListFolderId ||
                                store.get('teampassApplication').selectedFolder
                            )
                            if (!isNaN(currentFolder)) {
                                displaySubfolders(folders, currentFolder)
                            }
                        }
                    } else if (action === 'update') {
                        // Store the data
                        var currentFoldersList = store.get('teampassApplication').foldersList;
                        $.each(currentFoldersList, function(index, item) {
                            if (item.id === parseInt(folders) && typeof data.result[folders] !== 'undefined') {
                                currentFoldersList[index].categories = data.result[folders].categories;
                                currentFoldersList[index].complexity = data.result[folders].complexity;
                                currentFoldersList[index].visibilityRoles = data.result[folders].visibilityRoles;

                                store.update(
                                    'teampassApplication',
                                    function(teampassApplication) {
                                        foldersList = currentFoldersList;
                                        subFoldersList = data.subfolders;
                                    }
                                );

                                return true;
                            }
                        });

                    }
                } else {
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return false;
                }
                // Show success toastr only when this response is still for the currently selected folder.
                // If the user has already navigated to another folder, this is a stale response:
                // do NOT call toastr.remove() so we don't wipe out the loading toastr of the new folder.
                if (action === 'update') {
                    if (parseInt(folders) === store.get('teampassApplication').selectedFolder) {
                        tpFolderProgress.done();
                    }
                    // else: stale response for a folder the user already left — do nothing
                } else {
                    toastr.remove();
                }
            }
        );
    }


    /*
     * builds the folders tree
     */
    function refreshTree(node_to_select = '', do_refresh = false, refresh_visible_folders = true) {
        let folderToSelect = node_to_select;

        if (folderToSelect === '' || folderToSelect === false || typeof folderToSelect === 'undefined' || folderToSelect === null) {
            if (store.get('teampassApplication') !== undefined) {
                folderToSelect = store.get('teampassApplication').itemsListFolderId ||
                    store.get('teampassApplication').selectedFolder ||
                    '';
            }
        }

        if (refresh_visible_folders === true) {
            internalRefreshVisibleFolders(true, function(result) {
                if (result === false) {
                    return;
                }
                refreshTree(folderToSelect, do_refresh, false);
            });
            return false;
        }

        if (do_refresh === true || (store.get('teampassApplication') !== undefined && store.get('teampassApplication').jstreeForceRefresh === 1)) {
            // Force tree.php to bypass the session/user cache on this rebuild.
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.jstreeForceRefresh = 1;
                }
            );

            // Clear client-side tree cache on force refresh
            try {
                localStorage.removeItem('tp_tree_version');
                localStorage.removeItem('tp_tree_data');
            } catch(e) {}

            $('#jstree').one('refresh.jstree', function(e, data) {
                const parsedFolderToSelect = parseInt(folderToSelect, 10);
                if (!isNaN(parsedFolderToSelect) && data.instance.get_node('#li_' + parsedFolderToSelect)) {
                    data.instance.deselect_all();
                    data.instance.select_node('#li_' + parsedFolderToSelect);
                } else {
                    toastr.remove();
                }

                store.update(
                    'teampassApplication',
                    function(teampassApplication) {
                        teampassApplication.jstreeForceRefresh = 0;
                    }
                );
            });

            $('#jstree').jstree(true).refresh();
            return true;
        }

        const parsedFolderToSelect = parseInt(folderToSelect, 10);
        if (!isNaN(parsedFolderToSelect) && $('#jstree').jstree(true).get_node('#li_' + parsedFolderToSelect)) {
            $('#jstree').jstree('deselect_all');
            $('#jstree').jstree('select_node', '#li_' + parsedFolderToSelect);
        } else {
            toastr.remove();
        }

        return true;
    }

    /** Keep tree badges consistent with the current server setting and their three-part format. */
    function updateFolderTreeCounter(folderId, counter, enabled) {
        const tree = $('#jstree').jstree(true);
        const node = tree ? tree.get_node('li_' + folderId) : false;
        if (enabled !== 1) {
            $('#jstree .items_count').remove();
        }
        if (node && (!node.data || node.data.tree_counters !== (enabled === 1))) {
            // An already open page learns about an admin change on its next item load.
            if (treeCountersRefreshPending === true) return;
            // Pagination resets startedItemsListQuery while jsTree is still restoring selection.
            treeCountersRefreshPending = true;
            $('#jstree').one('refresh.jstree', function() {
                treeCountersRefreshPending = false;
            });
            tree.refresh();
            return;
        }
        if (enabled !== 1 || !Number.isInteger(counter) || counter < 0) return;

        // Only the tree renderer creates badges: a list count cannot reconstruct a triplet.
        const $badge = $('#itcount_' + folderId);
        if ($badge.length === 0) return;
        const counts = $badge.text().split('/');
        if (counts.length === 3) {
            counts[0] = counter;
            $badge.text(counts.join('/'));
        } else {
            $badge.text(counter);
        }
    }

    /** Give each folder selection or search ownership of its results. */
    function beginItemListRequest(folderId = null) {
        const previous = itemListRequest;
        const request = {folderId, refreshQueued: false};
        request.finished = new Promise(resolve => { request.finish = resolve; });
        itemListRequest = request;
        previous?.finish();
        previous?.xhr?.abort();
        store.update('teampassApplication', function(application) {
            application.itemsList = '{}';
        });
        return request;
    }

    /** Report a failed list load and unblock a refresh queued for that list. */
    function failItemListRequest(listRequest, message) {
        if (listRequest !== itemListRequest) return;
        startedItemsListQuery = false;
        $('#teampass_items_list .tp-skeleton-row').remove();
        tpFolderProgress.done();
        toastr.remove();
        toastr.error(message || itemDetailsServerError, '', {
            timeOut: 5000,
            progressBar: true,
            preventDuplicates: false,
        });
        listRequest.finish();
    }

    /** Coalesce real-time notifications into one refresh of the current folder. */
    async function refreshVisibleItems(isCurrent, expectedFolder) {
        const folderId = Number(store.get('teampassApplication')?.selectedFolder);
        if (!Number.isInteger(folderId) || folderId <= 0) return;
        if (expectedFolder !== undefined && expectedFolder !== folderId) return;
        const listRequest = itemListRequest;
        if (listRequest) {
            if (listRequest.folderId !== folderId) return;
            listRequest.nextRefresh = isCurrent;
            if (listRequest.refreshQueued) return;
            listRequest.refreshQueued = true;
            await listRequest.finished;
        }

        if (itemListPress) await waitForItemListClick(listRequest);
        if (listRequest) {
            listRequest.refreshQueued = false;
            isCurrent = listRequest.nextRefresh;
        }
        if (listRequest === itemListRequest && folderId === Number(store.get('teampassApplication')?.selectedFolder)
            && !window.tpWsSessionExpired && (!isCurrent || isCurrent())) {
            ListerItems(folderId, '', 0, true);
        }
    }

    /** List the items accessible in the selected folder. */
    function ListerItems(groupe_id, restricted, start = 0, backgroundRefresh = false) {
        const folderId = Number(groupe_id);
        if (!Number.isInteger(folderId) || folderId <= 0) return false;
        const firstBatch = Number(start) === 0;
        const listRequest = firstBatch ? beginItemListRequest(folderId) : itemListRequest;
        if (!listRequest) return false;
        if (firstBatch) {
            listRequest.backgroundRefresh = backgroundRefresh === true;
            tpFolderProgress.start();
        }

        // Evaluate number of items to display
        let nb_items_by_query = '<?php echo !empty($SETTINGS['nb_items_by_query']) ? htmlspecialchars($SETTINGS['nb_items_by_query']) : 'auto'; ?>';
        if (nb_items_by_query === 'auto' || isNaN(parseInt(nb_items_by_query))) {
            // Based on screen height
            nb_items_by_query = Math.max(Math.round((screenHeight - 450) / 23), 2);
        } else {
            // Admin choosen value
            nb_items_by_query = parseInt(nb_items_by_query);
        }

        // Store parameter in teampassApplication.itemsShownByQuery
        store.update(
            'teampassApplication',
            function(teampassApplication) {
                teampassApplication.itemsShownByQuery = nb_items_by_query;
            }
        );

        if (firstBatch) {
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.selectedFolder = folderId;
                    teampassApplication.itemsListFolderId = folderId;
                }
            );
        }
        
        // Show list of sub directories - Load only once
        if (store.get('teampassUser').show_subfolders === 1 && firstBatch) {
            // foldersList is seeded as an empty array by load.js.php, so an empty list
            // means "not loaded yet", not "this folder has no subfolder".
            const cachedFoldersList = store.get('teampassApplication').foldersList;
            if (cachedFoldersList === undefined || cachedFoldersList.length === 0) {
                // foldersList not yet available: internalRefreshVisibleFolders() is still running.
                // displaySubfolders() will be called from its AJAX callback once the data arrives.
                // This timeout is a last-resort fallback only (e.g. very slow network).
                setTimeout(() => {
                    const fl = store.get('teampassApplication').foldersList
                    if (listRequest === itemListRequest && fl !== undefined && fl.length > 0) {
                        displaySubfolders(fl, folderId)
                    }
                }, 3000);
            } else {
                displaySubfolders(cachedFoldersList, folderId);
            }
        }

        const showFolderRenewal = firstBatch ? tpRenewal.beginFolder('#folder-renewal-notice') : null;

        // Hide any info
        $('#info_teampass_items_list').addClass('hidden');

        if (firstBatch) {
            //clean form
            $('#items_folder_path').html('');
            // Restore normal items header when entering folder view
            $('#table_teampass_items_list thead th').html(
                '<i class="fa-solid fa-key mr-1"></i><?php echo $lang->get('items'); ?>'
                + '<span class="badge badge-secondary ml-2" id="count-items-badge"></span>'
            );
            $('#count-items-badge').text('');
            // Show skeleton rows while items load so the list is never blank
            let skeletonRows = ''
            for (let i = 0; i < 8; i++) {
                skeletonRows +=
                    '<tr class="tp-skeleton-row"><td class="list-item-description px-3 py-2">' +
                    '<span class="skeleton-line skeleton-sm mr-2"></span>' +
                    '<span class="skeleton-line skeleton-lg"></span>' +
                    '<span class="d-block mt-1"><span class="skeleton-line skeleton-md"></span></span>' +
                    '</td></tr>'
            }
            $('#teampass_items_list').html(skeletonRows)
        }

        if (!listRequest.backgroundRefresh && $('.tr_fields') !== undefined) {
            $('.tr_fields, .newItemCat, .editItemCat').addClass('hidden');
        }

        // Clear storage.
        store.update(
            'teampassUser',
            function(teampassUser) {
                teampassUser.itemsList = '';
            }
        );

        // Prepare data to be sent
        const dataArray = {
            id: folderId,
            restricted,
            start,
            nb_items_to_display_once: store.get('teampassApplication').itemsShownByQuery,
        };

        if (debugJavascript === true) {
            console.log('Do list of items in folder with next parameters:');
            console.log(JSON.stringify(dataArray));
        }

        // Hide/show list of subfolders
        $('#table_teampass_subfolders_list').toggleClass('hidden', store.get('teampassUser').show_subfolders !== 1);

        //ajax query
        listRequest.xhr = $.post('sources/items.queries.php', {
                type: 'do_items_list_in_folder',
                data: prepareExchangedData(JSON.stringify(dataArray), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>',
            },
            async function(retData) {
                if (itemListPress) await waitForItemListClick(listRequest);
                if (listRequest !== itemListRequest) return;
                // A socket disconnect does not invalidate an in-flight HTTP response.
                if (window.tpWsSessionExpired) {
                    startedItemsListQuery = false;
                    $('#teampass_items_list .tp-skeleton-row').remove();
                    tpFolderProgress.done();
                    listRequest.finish();
                    return;
                }
                //get data
                const data = decodeQueryReturn(retData, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'do_items_list_in_folder');

                if (debugJavascript === true) {
                    console.log('LIST ITEMS');
                    console.log(data);
                }

                // reset doubleclick prevention
                startedItemsListQuery = false;

                // Remove skeleton placeholder rows — the real content (or error) is now available
                $('#teampass_items_list .tp-skeleton-row').remove()

                // manage not allowed
                if (!data || data.error === true) {
                    failItemListRequest(listRequest, data?.message);
                    return false;
                }

                // Check if more items to be loaded
                const call_to_be_continued = !!data.list_to_be_continued;
                const isNotAuthorized = data.error === 'not_authorized';
                const hasUniqueLoadData = typeof data.uniqueLoadData === 'string' && data.uniqueLoadData !== '';
                if (firstBatch && !isNotAuthorized && hasUniqueLoadData) {
                    showFolderRenewal($.parseJSON(data.uniqueLoadData).folder_renewal_days);
                }

                // Hide New button if restricted folder or folder is not accessible
                $('#btn-new-item').toggleClass('hidden', data.access_level === 10 || isNotAuthorized === true);

                // to be done only in 1st list load
                if (isNotAuthorized === true) {
                    $('#items_folder_path').html('<i class="fa-solid fa-folder-open-o"></i>&nbsp;' + rebuildPath(data.arborescence));
                } else if (call_to_be_continued === false) {
                    var initialQueryData = hasUniqueLoadData === true ? $.parseJSON(data.uniqueLoadData) : { path: [] };

                    // Update hidden variables
                    store.update(
                        'teampassItem',
                        function(teampassItem) {
                            teampassItem.IsPersonalFolder = parseInt(data.IsPersonalFolder),
                                teampassItem.hasAccessLevel = parseInt(data.access_level),
                                teampassItem.folderComplexity = parseInt(data.folder_complexity),
                                teampassItem.hasCustomCategories = data.categoriesStructure
                        }
                    );

                    // Keep both generators' options aligned with the
                    // selected folder's complexity rules.
                    syncPassphraseOptionsWithComplexity();
                    syncRandomOptionsWithComplexity();


                    // display path of folders
                    $('#form-folder-path').html(
                        initialQueryData.path.length > 0 ? rebuildPath(initialQueryData.path) : ''
                    );

                } else {
                    if (data.counter_full > 0) {
                        tpFolderProgress.update(
                            Math.round(data.next_start * 100 / data.counter_full)
                        );
                    }
                }
                //-----
                if (data.array_items !== undefined &&
                    data.array_items.length === 0 &&
                    $('#teampass_items_list').html() === ''
                ) {
                    // Show warning to user
                    $('#info_teampass_items_list')
                        .html('<div class="alert alert-info text-center col col-10" role="alert">' +
                            '<i class="fa-solid fa-info-circle mr-2"></i><?php echo $lang->get('no_item_to_display'); ?></b>' +
                            '</div>')
                        .removeClass('hidden');
                }

                if (data.error === 'is_pf_but_no_saltkey') {
                    tpFolderProgress.done();
                    //warn user about his saltkey
                    toastr.remove();
                    toastr.warning(
                        '<?php echo $lang->get('home_personal_saltkey_label'); ?>',
                        '', {
                            timeOut: 10000
                        }
                    );
                    listRequest.finish();
                    return false;
                } else if (data.error === 'not_authorized' || data.access_level === '') {
                    tpFolderProgress.done();
                    // Show warning to user
                    $('#info_teampass_items_list')
                        .html('<div class="alert alert-info text-center col col-lg-10" role="alert">' +
                            '<i class="fa-solid fa-warning mr-2"></i><?php echo $lang->get('not_allowed_to_see_pw'); ?></b>' +
                            '</div>')
                        .removeClass('hidden');

                    listRequest.finish();
                    return;
                }

                $('#item_details_no_personal_saltkey, #item_details_nok').addClass('hidden');
                $('#item_details_ok, #items_list').removeClass('hidden');
                store.update('teampassApplication', function(application) {
                    application.bypassComplexityOnCreation = parseInt(data.bloquer_creation_complexite);
                    application.bypassComplexityOnEdition = parseInt(data.bloquer_modification_complexite);
                });

                sList(data.html_json);
                if (data.counter_full !== undefined) {
                    $('#count-items-badge').text(data.counter_full);
                    updateFolderTreeCounter(folderId, data.counter_full, data.tree_counters);
                }

                proceed_list_update(listRequest, folderId, restricted, call_to_be_continued ? Number(data.next_start) : null, Number(start));
            }
        ).fail(function() {
            failItemListRequest(listRequest);
        });
    }

    function sList(listOfItems) {
        if (debugJavascript === true) {
            console.log('DEBUG: sList start')
            console.log(listOfItems);
        }
        const $newRows = $('<tbody>');

        store.update(
            'teampassApplication',
            function(teampassApplication) {
                const itemsById = JSON.parse(teampassApplication.itemsList || '{}');
                teampassApplication.itemsList = JSON.stringify({...itemsById, ...listOfItems});
            }
        );
        
        $.each(listOfItems, function(i, value) {
            var new_line = '',
                pwd_error = '',
                icon_all_can_modify = '',
                icon_cannot_see = '',
                icon_open= '',
                icon_login = '',
                icon_link = '',
                icon_pwd = '',
                icon_favorite = '',
                item_flag = '',
                item_grippy = '',
                corruption_marker = '',
                corruption_row_class = '',
                visible_by_user = '';

            // ENsure numbers are ints
            value.anyone_can_modify = parseInt(value.anyone_can_modify);
            value.canMove = parseInt(value.canMove);
            value.can_delete = parseInt(value.can_delete || 0);
            value.expired = parseInt(value.expired);
            value.is_favourited = parseInt(value.is_favourited ?? value.is_favorite ?? 0);
            value.is_result_of_search = parseInt(value.is_result_of_search);
            value.item_id = parseInt(value.item_id);
            value.is_corrupted = parseInt(value.is_corrupted || 0);
            value.open_edit = parseInt(value.open_edit);
            value.rights = parseInt(value.rights);
            value.tree_id = parseInt(value.tree_id);
            value.display = parseInt(value.display);
            value.display_item = parseInt(value.display_item);
            value.enable_favourites = parseInt(value.enable_favourites);

            // Check access restriction
            if (value.rights > 0 && value.user_restriction_allowed_for_user === true) {
                // Prepare anyone can modify icon
                if (value.open_edit === 1) {
                    icon_all_can_modify = '<span class="fa-stack fa-clickable pointer infotip list-item-clicktoedit mr-2" title="<?php echo $lang->get('edit'); ?>"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-pen fa-stack-1x fa-inverse"></i></span>';
                }

                // Open item icon
                icon_open = '<span class="fa-stack fa-clickable pointer infotip list-item-clicktoshow mr-2" title="<?php echo $lang->get('open'); ?>"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-book-open-reader fa-stack-1x fa-inverse"></i></span>';

                // Prepare mini icons
                if (store.get('teampassSettings') !== undefined && parseInt(store.get('teampassSettings').copy_to_clipboard_small_icons) === 1 &&
                    value.rights > 10
                ) {
                    // Login icon
                    if (value.login !== '') {
                        icon_login = '<span class="fa-stack fa-clickable fa-clickable-login pointer infotip mr-2" title="<?php echo $lang->get('item_menu_copy_login'); ?>" data-clipboard-text="' + sanitizeString(value.login) + '"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-user fa-stack-1x fa-inverse"></i></span>';
                    }
                    // Pwd icon
                    if (value.pw_status !== 'pw_is_empty' && value.pw_status !== 'encryption_error') {
                        icon_pwd = '<span class="fa-stack fa-clickable fa-clickable-password pointer infotip mr-2" title="<?php echo $lang->get('item_menu_copy_pw'); ?>" data-item-key="' + value.item_key + '" data-item-label="' + htmlEncode(value.label) + '" data-item-id="' + value.item_id + '"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-key fa-stack-1x fa-inverse"></i></span>';
                    }

                    // Now check if pwd is empty. If it is then warn user
                    if (value.pw_status === 'pw_is_empty') {
                        pwd_error = '<span class="fa-stack fa-clickable fa-clickable-password pointer infotip mr-2" title="<?php echo $lang->get('password_is_empty'); ?>"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-exclamation-triangle text-warning fa-stack-1x fa-inverse"></i></span>';
                    }
                }

                // Link icon
                if (value.link !== '') {
                    icon_link = '<span class="fa-stack fa-clickable pointer infotip mr-2" title="<?php echo $lang->get('open_website'); ?>"><a href="' + sanitizeString(value.link) + '" target="_blank" class="no-link"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-link fa-stack-1x fa-inverse"></i></a></span>';
                }

                // Prepare Favorite icon
                if (store.get('teampassSettings') !== undefined && parseInt(store.get('teampassSettings').enable_favourites) === 1 &&
                    value.rights > 10
                ) {
                    if (value.is_favourited === 1) {
                        icon_favorite = '<span class="fa-stack fa-clickable item-favourite pointer infotip mr-2" title="<?php echo $lang->get('unfavorite'); ?>" data-item-id="' + value.item_id + '" data-item-key="' + value.item_key + '" data-item-favourited="1"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-star fa-stack-1x fa-inverse text-warning"></i></span>';
                    } else {
                        icon_favorite = '<span class="fa-stack fa-clickable item-favourite pointer infotip mr-2" title="<?php echo $lang->get('favorite'); ?>" data-item-id="' + value.item_id + '" data-item-key="' + value.item_key + '" data-item-favourited="0"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-regular fa-star fa-stack-1x fa-inverse"></i></span>';
                    }
                }

                // Trash icon
                trash_link = value.can_delete !== 1
                    || (value.lapr && (value.lapr.is_managed === true || value.lapr.is_credential === true))
                    ? ''
                    : '<span class="fa-stack fa-clickable warn-user pointer infotip mr-2 list-item-clicktodelete" title="<?php echo $lang->get('delete'); ?>" data-item-id="' + value.item_id + '" data-item-tree-id="' + value.tree_id + '"><i class="fa-solid fa-circle fa-stack-2x"></i><i class="fa-solid fa-trash fa-stack-1x fa-inverse"></i></span>';

                var description = '',
                    itemLabel = '';
                // Add username, email and url if requested
                if (store.get('teampassSettings') !== undefined && parseInt(store.get('teampassSettings').show_item_data) === 1) {
                    if (value.login !== '' || value.email !== '' || value.link !== '') {
                        itemLabel =
                            (value.login !== '' ? '<i class="fa-regular fa-circle-user mr-1 ml-2"></i>' + htmlEncode(value.login) : '') +
                            (value.email !== undefined && value.email !== '' ? '<i class="fa-solid fa-at mr-1 ml-2"></i>' + htmlEncode(value.email) : '') +
                            (value.link !== '' ? '<i class="fa-solid fa-link mr-1 ml-2"></i>' + value.link : '');
                    }
                }
                // Add Description
                // The backend already returns a plain-text preview (tags stripped). Treat it as text:
                // strip any residual markup and HTML-encode before inserting it into the row markup.
                const descPreview = (value.desc ?? '')
                    .replace(/<[^>]*>/g, '')
                    .replace(/\u00A0/g, ' ')
                    .replace(/\s+/g, ' ')
                    .trim();
                description = (descPreview !== '' ? '<i>'+itemLabel + '</i><i class="fa-solid fa-heading mr-1 ml-2"></i>' + htmlEncode(descPreview) : '<i>'+itemLabel + '</i>');
                // Consolidate item label
                if (description !== '') {
                    description = '<span class="text-secondary small d-inline-block text-truncate">' + description + '</span>';
                }

                if (showCorruptedItemsInList === true && value.is_corrupted === 1) {
                    // Only accept the two severities supported by the stylesheet.
                    // Unknown or missing values stay red to preserve the safest legacy behaviour.
                    const corruptionSeverity = value.corruption_severity === 'warning' ? 'warning' : 'danger';
                    const corruptionLabel = value.corruption_reason_label || <?php echo json_encode($lang->get('items_corrupted_marker_unreadable'), JSON_UNESCAPED_UNICODE); ?>;
                    corruption_row_class = ' tp-item-corrupted-' + corruptionSeverity;
                    corruption_marker = '<i class="fa-solid fa-triangle-exclamation mr-1 infotip tp-item-corrupted-marker text-' + corruptionSeverity + '" title="' + htmlEncode(corruptionLabel) + '"></i>';
                }

                $newRows.append(
                    '<tr class="list-item-row' + corruption_row_class + (value.canMove === 1 ? ' is-draggable' : '') + ((store.get('teampassApplication').highlightFavorites === 1 && value.is_favourited === 1) ? ' bg-yellow' : '') + '" id="list-item-row_' + value.item_id + '" data-item-key="' + value.item_key + '" data-item-edition="' + value.open_edit + '" data-item-id="' + value.item_id + '" data-item-sk="' + value.sk + '" data-item-expired="' + value.expired + '" data-item-rights="' + value.rights + '" data-item-display="' + value.display + '" data-item-open-edit="' + value.open_edit + '" data-item-tree-id="' + value.tree_id + '" data-is-search-result="' + value.is_result_of_search + '" data-label="' + escape(value.label) + '" data-item-folder="' + escape(value.folder !== undefined ? value.folder : '') + '">' +
                    '<td class="list-item-description px-3 py-0 align-middle d-flex">' +
                    '<span class="icon-container">' +
                    // Show user a grippy bar to move item
                    (value.canMove === 1  ? '<i class="fa-solid fa-ellipsis-v mr-1 dragndrop"></i>' : '') + //&& value.is_result_of_search === 0
                    // Show user a ban icon if expired
                    (value.expired === 1 && !value.renewal ? '<i class="fa-regular fa-calendar-times mr-1 text-warning infotip" title="<?php echo $lang->get('not_allowed_to_see_pw_is_expired'); ?>"></i>' : '') +
                    // Show user that Item is not accessible
                    (value.rights === 10 ? '<i class="fa-regular fa-eye-slash fa-xs mr-1 text-primary infotip" title="<?php echo $lang->get('item_with_restricted_access'); ?>"></i>' : '') +
                    // Show user that password is badly encrypted
                    (value.pw_status === 'encryption_error' ? '<i class="fa-solid fa-exclamation-triangle fa-xs text-danger infotip mr-1" title="<?php echo $lang->get('pw_encryption_error'); ?>"></i>' : '') +
                    // Group renewal and LAPR icons beside the password health marker.
                    tpRenewal.badgeHtml(value.renewal, true) +
                    laprItemListMarkersHtml(value.lapr) +
                    // Show that the item holds a passkey
                    (value.webauthn_count > 0 && value.rights !== 10 ? '<i class="fa-solid fa-fingerprint mr-1 infotip text-info" title="' + htmlEncode(<?php echo json_encode($lang->get('webauthn_list_marker'), JSON_UNESCAPED_UNICODE); ?>) + '"></i>' : '') +
                    // Prepare item info
                    '</span>' +
                    '<span class="list-item-clicktoshow d-inline-flex align-items-center' + (value.rights === 10 ? '' : ' pointer') + '" data-item-id="' + value.item_id + '" data-item-key="' + value.item_key + '">' +
                    corruption_marker +
                    // Show item fa_icon if set
                    (value.fa_icon !== '' ? '<i class="'+htmlEncode(value.fa_icon)+' mr-1 user-fa-icon"></i>' : '') +
                    '<span class="list-item-row-description d-inline-block' + (value.rights === 10 ? ' font-weight-light' : '') + '"><i class="item-favorite-star fa-solid' + ((store.get('teampassApplication').highlightFavorites === 1 && value.is_favourited === 1) ? ' fa-star mr-1' : '') + '"></i>' + htmlEncode(value.label) + '</span>' +
                    newBadges.html(value.new_badge_expires_at) +
                    (value.rights === 10 ? '' : description) +
                    '<span class="list-item-row-description-extend"></span>' +
                    '</span>' +
                    '<span class="list-item-actions hidden">' +
                    (value.rights === 10 ?
                        '<span class="fa-stack fa-clickable fa-clickable-access-request pointer infotip mr-1" title="<?php echo $lang->get('need_access'); ?>"><i class="fa-solid fa-circle fa-stack-2x text-danger"></i><i class="fa-regular fa-handshake fa-stack-1x fa-inverse"></i></span>' :
                        pwd_error + icon_open + icon_all_can_modify + icon_login + icon_pwd + icon_link + icon_favorite + trash_link) +
                    '</span>' +
                    (value.folder !== undefined ?
                        '<br><span class="text-secondary small font-italic pointer open-folder" data-tree-id="' +
                        value.tree_id + '"">[' + htmlEncode(value.folder) + ']</span>' : '') +
                    '</td>' +
                    '</tr>'
                );

            }
        });

        insertItemListRows(document.getElementById('teampass_items_list'), $newRows[0].rows);
        newBadges.refresh();

        // Show tooltips
        $('.infotip').tooltip();

        // Apply edition lock badges for items already being edited.
        // The WebSocket subscribe response may have arrived before the DOM
        // rows existed (race condition between WS and AJAX), so we re-apply
        // any known locks now that the rows are in the DOM.
        if (window.tpLockedItems && typeof window.tpWsShowEditionLock === 'function') {
            Object.keys(window.tpLockedItems).forEach(function(itemId) {
                window.tpWsShowEditionLock(parseInt(itemId), window.tpLockedItems[itemId])
            })
        }
        if (window.tpViewingItems && typeof window.tpWsSetItemViewers === 'function') {
            Object.keys(window.tpViewingItems).forEach(function(itemId) {
                window.tpWsSetItemViewers(parseInt(itemId), window.tpViewingItems[itemId])
            })
        }
<?php if ((int) ($SETTINGS['security_dashboard_enabled'] ?? 0) === 1 && (int) ($SETTINGS['security_nudges_enabled'] ?? 0) === 1) { ?>
        // F8: mark at-risk rows in the list (complements the item-card HIBP badge).
        applyHealthBadges();
<?php } ?>
    }

    /**
     * Merge each batch by displayed label without detaching rows already available to click.
     */
    function insertItemListRows(tbody, newRows) {
        const byLabel = row => ({
            row,
            label: row.querySelector('.list-item-row-description').textContent.toLowerCase(),
        });
        const existing = Array.from(tbody.rows, byLabel);
        const incoming = Array.from(newRows, byLabel).sort((a, b) => {
            if (a.label < b.label) return -1;
            if (a.label > b.label) return 1;
            return 0;
        });
        let next = 0;
        for (const {row, label} of incoming) {
            while (next < existing.length && existing[next].label <= label) {
                next++;
            }
            tbody.insertBefore(row, existing[next]?.row ?? null);
        }
    }

    let healthBadgeRequestGeneration = 0

    /**
     * F8 — decorate at-risk items in the current list with a single health marker.
     * Complements (never duplicates) the item-card HIBP badge shown only when an item
     * is opened. Metadata-only; combines live item metadata and per-user scan flags.
     */
    function applyHealthBadges() {
        const requestGeneration = ++healthBadgeRequestGeneration
        const ids = []
        $('#teampass_items_list tr[data-item-id]').each(function () {
            const id = parseInt($(this).data('item-id'), 10)
            if (id > 0 && ids.indexOf(id) === -1) ids.push(id)
        })

        $('#teampass_items_list .tp-item-health-marker').tooltip('dispose').remove()
        if (ids.length === 0) return

        const nudgeLabels = {
            breached: '<?php echo addslashes($lang->get('security_dashboard_breached')); ?>',
            weak: '<?php echo addslashes($lang->get('security_dashboard_weak')); ?>',
            unassessed: '<?php echo addslashes($lang->get('security_dashboard_unassessed')); ?>',
            reused: '<?php echo addslashes($lang->get('security_dashboard_reused')); ?>',
            overdue: '<?php echo addslashes($lang->get('security_dashboard_overdue')); ?>'
        }
        const badgeTitlePrefix = '<?php echo addslashes($lang->get('security_nudges_list_badge_title')); ?>'
        const nudgeSessionKey = '<?php echo $session->get('key'); ?>'
        const requests = []

        // The endpoint intentionally accepts at most 500 ids. Chunk the full rendered list and
        // merge every response so progressively loaded or very large folders remain complete.
        for (let offset = 0; offset < ids.length; offset += 500) {
            const chunk = ids.slice(offset, offset + 500)
            requests.push(new Promise(function (resolve) {
                $.post(
                    'sources/dashboard.queries.php',
                    {type: 'get_folder_flags', item_ids: chunk.join(','), key: nudgeSessionKey}
                ).done(function (response) {
                    try {
                        const data = prepareExchangedData(response, 'decode', nudgeSessionKey)
                        resolve(data && data.error !== true && data.flags ? data.flags : {})
                    } catch (e) {
                        resolve({})
                    }
                }).fail(function () {
                    resolve({})
                })
            }))
        }

        Promise.all(requests).then(function (responses) {
            // Ignore responses from a folder/list generation that has already been replaced.
            if (requestGeneration !== healthBadgeRequestGeneration) return

            const flags = {}
            responses.forEach(function (responseFlags) {
                Object.keys(responseFlags).forEach(function (itemId) {
                    flags[itemId] = responseFlags[itemId]
                })
            })

            Object.keys(flags).forEach(function (itemId) {
                const f = flags[itemId]
                const labels = []
                if (f.breached === 1) labels.push(nudgeLabels.breached)
                if (f.weak === 1) labels.push(nudgeLabels.weak)
                if (f.unassessed === 1) labels.push(nudgeLabels.unassessed)
                if (f.reused === 1) labels.push(nudgeLabels.reused)
                if (f.overdue === 1) labels.push(nudgeLabels.overdue)
                if (labels.length === 0) return

                const $container = $('#list-item-row_' + itemId + ' .icon-container')
                if ($container.length === 0) return

                const cls = f.breached === 1
                    ? 'text-danger'
                    : (f.weak === 1 || f.reused === 1 || f.overdue === 1 ? 'text-warning' : 'text-secondary')
                const $healthMarker = $('<i>')
                    .addClass('fa-solid fa-shield-halved mr-1 infotip tp-item-health-marker ' + cls)
                    .attr('title', badgeTitlePrefix + ' — ' + labels.join(', '))
                const $firstStatusMarker = $container.find('.tp-item-renewal-marker, .tp-item-lapr-marker').first()

                if ($firstStatusMarker.length > 0) {
                    $healthMarker.insertBefore($firstStatusMarker)
                } else {
                    $container.append($healthMarker)
                }
                $healthMarker.tooltip()
            })
        })
    }

    $(document).on('click', '.open-folder', function() {
        if ($(this).data('tree-id') !== undefined) {
            if (debugJavascript === true) console.log($(this).data('tree-id'))

            // Prepare
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.itemsListFolderId = parseInt($(this).data('tree-id'));
                }
            );
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.selectedFolder = parseInt($(this).data('tree-id'));
                }
            );
            // Prevent duplicate ListerItems via the select_node.jstree event handler
            startedItemsListQuery = true;
            
            // Show loading toastr and load items
            ListerItems(
                $(this).data('tree-id'),
                '',
                0,
                0,
                true
            );

            $('#jstree').jstree('deselect_all');
            $('#jstree').jstree('select_node', '#li_' + $(this).data('tree-id'));
        }
    });

    /**
     * Builds the HTML path
     * @param  {[type]} data [description]
     * @return {[type]}      [description]
     */
    function rebuildPath(data) {
        var new_path = new_path_elem = ''
        $.each((data), function(i, value) {
            new_path_elem = ''
            if (value['visible'] === 1) {
                new_path_elem = ' data-id="' + value['id'] + '"'
            }
            const iconHtml = value['icon'] ? '<i class="' + value['icon'] + ' mr-1"></i>' : ''
            new_path += '<li class="breadcrumb-item pointer path-elem" id="path_elem_' + value['id'] + '"' + new_path_elem + '>' + iconHtml + value['title'] + '</li>'
        })

        return new_path
    }

    /** Fetch the next batch or finalize the current folder list. */
    function proceed_list_update(listRequest, folderId, restricted, nextStart, start) {
        if (nextStart !== null) {
            if (Number.isInteger(nextStart) && nextStart > start) {
                ListerItems(folderId, restricted, nextStart);
            } else {
                failItemListRequest(listRequest);
            }
            return;
        }

        $('.infotip').tooltip();
        refreshFoldersInfo(folderId, 'update');
        prepareFolderDragNDrop();
        PrepareCopyToClipboard();
        // Let the realtime layer reapply edition locks and viewer badges.
        $(document).trigger('teampass:items:rendered');
        listRequest.finish();
    }

    function PrepareCopyToClipboard() {
        // Prepare clipboard for PAssword
        // Click handler to copy passwords
        document.querySelectorAll('.fa-clickable-password').forEach(element => {
            element.addEventListener('click', async function() {
                try {
                    // Get the item key
                    const itemKey = this.getAttribute('data-item-key');

                    // Fetch the password from the server
                    const password = await getItemPassword('at_password_copied', 'item_key', itemKey);

                    if (!password) {
                        // A password can be empty. Just exit.
                        return;
                    }

                    const clipboardDuration = Math.max(0, parseInt(store.get('teampassSettings')?.clipboard_life_duration, 10) || 0);
                    await copyToClipboard(password, clipboardDuration);

                    if (clipboardDuration === 0) {
                        toastr.info('<?php echo $lang->get("copy_to_clipboard"); ?>', '', {
                            timeOut: 2000,
                            positionClass: 'toast-bottom-right',
                            progressBar: true
                        });
                    } else {
                        toastr.warning(<?php echo json_encode($lang->get('clipboard_will_be_cleared'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, '', {
                            timeOut: clipboardDuration * 1000,
                            progressBar: true
                        });
                    }
                } catch (error) {
                    toastr.error('<?php echo $lang->get("clipboard_error"); ?>', '', {
                        timeOut: 3000,
                        positionClass: 'toast-bottom-right',
                        progressBar: true
                    });
                }
            });
        });

        // Select all elements with class .fa-clickable-login
        document.querySelectorAll('.fa-clickable-login').forEach(element => {
            element.addEventListener('click', async function() {
                try {
                    // Get text in attribute data-clipboard-text
                    const loginText = this.getAttribute('data-clipboard-text');
                    
                    if (!loginText) {
                        return;
                    }

                    // Copy text to clipboard
                    await copyToClipboard(loginText);

                    // Send notification to user
                    toastr.info(
                        '<?php echo $lang->get("copy_to_clipboard"); ?>',
                        '', {
                            timeOut: 2000,
                            positionClass: 'toast-bottom-right',
                            progressBar: true
                        }
                    );
                } catch (error) {
                    toastr.error(
                        '<?php echo $lang->get("clipboard_error"); ?>',
                        '', {
                            timeOut: 3000,
                            positionClass: 'toast-bottom-right',
                            progressBar: true
                        }
                    );
                }
            });
        });
    }

    const itemDetailsServerError = <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;

    function checkAccess(itemId, treeId, userId, actionType, requestedLeaseId) {
        var data = {
            'itemId': parseInt(itemId),
            'treeId': parseInt(treeId),
            'userId': parseInt(userId),
            'action': actionType,
        };
        if (requestedLeaseId !== undefined) {
            data.edition_lease_id = requestedLeaseId;
        }
        if (debugJavascript === true) {
            console.log(data);
        }

        const failure = {error: true, message: itemDetailsServerError};
        return new Promise(function(resolve) {
            $.post(
                'sources/items.queries.php', {
                    type: 'check_current_access_rights',
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    try {
                        const result = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                        resolve(result?.error === true || typeof result?.access === 'boolean' ? result : failure);
                    } catch (_) {
                        resolve(failure);
                    }
                }
            ).fail(function() {
                resolve(failure);
            });
        });
    }

    /** Open the confirmation only after the access check explicitly grants deletion. */
    function canOpenItemDeleteConfirmation(result) {
        if (result?.error !== true && result?.access === true && result?.delete === true) {
            return true;
        }

        const message = result?.error === true
            ? result.message || itemDetailsServerError
            : <?php echo json_encode($lang->get('error_not_allowed_to'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
        toastr.remove();
        toastr.error(message, '', {timeOut: 5000, progressBar: true, preventDuplicates: false});
        return false;
    }

    /**
     *
     */
    function Details(itemDefinition, actionType, hotlink = false, isCurrent = null)
    {
        if (isCurrent && !isCurrent()) return;
        clearPendingItemDetailsFallback();
        if (debugJavascript === true) {
            console.info('EXPECTED ACTION on ' + itemDefinition + ' is ' + actionType + ' -- ');
            console.log(itemDefinition);
        }

        // Clear old editors (otherwise the content is not updated)
        $('#form-item-description').summernote('destroy');
        $('#form-item-suggestion-description').summernote('destroy');

        // Reset badge and action buttons immediately so state from the previous item
        // doesn't bleed through while the new item's data is loading.
        if (actionType === 'show') {
            $('.but-navigate-item').addClass('hidden');
            $('#card-item-readonly-badge').addClass('hidden');
            $('[data-item-action="edit"]').removeClass('hidden');
            $('[data-item-action="delete"], .tp-item-view-delete-divider').removeClass('hidden');
        }

        // Init
        var hasItemAccess = false;
        if (hotlink === false) {
            var itemId = parseInt($(itemDefinition).data('item-id')) || '';
            var itemKey = parseInt($(itemDefinition).data('item-key')) || '';
            var itemTreeId = parseInt($(itemDefinition).data('item-tree-id')) || '';
            var itemSk = parseInt($(itemDefinition).data('item-sk')) || 0;
            var itemExpired = parseInt($(itemDefinition).data('item-expired')) || '';
            var itemRestricted = parseInt($(itemDefinition).data('item-restricted-id')) || '';
            var itemDisplay = parseInt($(itemDefinition).data('item-display')) || 0;
            var itemOpenEdit = parseInt($(itemDefinition).data('item-open-edit')) || 0;
            var itemReload = parseInt($(itemDefinition).data('item-reload')) || 0;
            var itemRights = parseInt($(itemDefinition).data('item-rights')) || 10;
            var itemFolder = unescape($(itemDefinition).data('item-folder') || '');
        } else {
            var itemId = itemDefinition || '';
            var itemKey = itemDefinition || '';
            var itemTreeId = store.get('teampassApplication').selectedFolder || '';
            var itemSk = 0;
            var itemExpired = '';
            var itemRestricted = '';
            var itemDisplay = 1;
            var itemOpenEdit = 0;
            var itemReload = 0;
            var itemRights = parseInt($(itemDefinition).data('item-rights')) || 10;
            var itemFolder = '';
        }

        const otpRequest = resetItemOtpForm(itemId, true);
        if (isCurrent) {
            // A reconnect can supersede this reload before the first detail response.
            otpRequest.folderId = Number(itemTreeId);
        }

        function detailsRequestIsCurrent() {
            if (otpRequest !== itemDetailsState || window.tpWsSessionExpired) return false;
            // Folder navigation can leave the same card open even after its subscription changed.
            if (isCurrent && Number(store.get('teampassApplication')?.selectedFolder) !== Number(itemTreeId)) {
                closeItemDetailsCard();
                return false;
            }
            return true;
        }

        function failItemDetailsLoad(message) {
            if (!detailsRequestIsCurrent()) return;
            if (actionType === 'edit') releaseOpenItemEditor(itemId);
            closeItemDetailsCard();
            toastr.remove();
            toastr.error(message || itemDetailsServerError, '', {
                timeOut: 5000,
                progressBar: true,
                preventDuplicates: false,
            });
        }

        // Check the editor's lease before loading item details.
        const requestedLeaseId = actionType === 'edit'
            ? (Number(itemId) === editionLockItemId ? editionLeaseId : 0)
            : undefined;
        $.when(
            checkAccess(itemId, itemTreeId, <?php echo $session->get('user-id'); ?>, actionType, requestedLeaseId)
        ).then(function(retData) {
            const leaseId = Number(retData.edition_lease_id) || 0;
            if (!detailsRequestIsCurrent()) {
                if (leaseId > 0 && leaseId !== editionLeaseId) sendItemEditionRelease(itemId, leaseId, true);
                return;
            }
            // is there an error?
            if (retData.error === true) {
                failItemDetailsLoad(retData.message);
                return false;
            }

            // if edition and retData.edition_locked === true then show message
            if (actionType === 'edit' && retData.edition_locked === true) {
                failItemDetailsLoad(
                    '<?php echo $lang->get('error_item_currently_being_updated').'<br/>'.
                        $lang->get('remaining_lock_time'); ?>' +
                        (retData.edition_locked_delay === null ?
                        ''
                        :
                        ' : ' + retData.edition_locked_delay + ' <?php echo $lang->get('seconds');?>')
                );
                // Track this item so WebSocket can notify when it becomes available
                window.tpBlockedEditItemId = parseInt(itemId);
                return false;
            }
            // Is the user allowed?
            if (retData.access === false
                || (actionType === 'edit' && retData.edit === false)
                || (actionType === 'delete' && retData.delete === false)
            ) {
                failItemDetailsLoad('<?php echo $lang->get('error_not_allowed_to'); ?>');
                return false;
            }

            // Apply badge and action-button visibility for the 'show' view using the
            // authoritative check_current_access_rights result — no need to wait for
            // the show_details_item response.
            const canEdit = retData.edit === true
            const canDelete = retData.delete === true
            if (actionType === 'edit') startEditionLockHeartbeat(itemId, leaseId);

            if (actionType === 'show') {

                // Badge visible whenever at least one right is missing.
                if (!canEdit || !canDelete) {
                    $('#card-item-readonly-badge').removeClass('hidden');
                } else {
                    $('#card-item-readonly-badge').addClass('hidden');
                }

                if (!canEdit) {
                    $('[data-item-action="edit"]').addClass('hidden');
                } else {
                    $('[data-item-action="edit"]').removeClass('hidden');
                }

                if (!canDelete) {
                    $('[data-item-action="delete"], .tp-item-view-delete-divider').addClass('hidden');
                } else {
                    $('[data-item-action="delete"], .tp-item-view-delete-divider').removeClass('hidden');
                }
            }

            // Store current view — for 'edit' it was already captured before the skeleton was shown
            if (actionType !== 'edit') {
                savePreviousView();
            }

            userDidAChange = false;
            refreshItemFormUnsavedBadge();

            // Don't show details
            if (itemDisplay === 'no_display') {
                if (actionType === 'edit') releaseOpenItemEditor(itemId);
                // Inform user
                toastr.remove();
                toastr.warning(
                    '<?php echo $lang->get('no_item_to_display'); ?>',
                    '', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );

                // Clear ongoing request status
                otpRequest.loading = false;

                // Finished
                return false;
            }

            // If opening new item, reinit hidden fields
            if (store.get('teampassApplication').lastItemSeen !== itemId) {
                store.update(
                    'teampassApplication',
                    function(teampassApplication) {
                        teampassApplication.lastItemSeen = parseInt(itemId);
                    }
                );
                if (debugJavascript === true) console.log("Last seen item " + store.get('teampassApplication').lastItemSeen)
            }

            // do
            $('#card-item-password-history-button').addClass('hidden');

            // For edit: pre-update store so parallel getPrivilegesOnItem uses the correct item ID,
            // then start it immediately in parallel with show_details_item.
            if (actionType === 'edit' && itemId) {
                store.update('teampassItem', function(teampassItem) {
                    teampassItem.id = parseInt(itemId);
                    teampassItem.tree_id = parseInt(itemTreeId);
                });
            }
            const _editPrivilegesPromise = (actionType === 'edit')
                ? getPrivilegesOnItem(itemTreeId, 1, 'item_edit_current_folder', otpRequest)
                : null;
            // OPT-C: prefetch password in parallel with show_details_item (no dependency)
            const _editPasswordPromise = (actionType === 'edit')
                ? getItemPassword('at_password_shown_edit_form', 'item_id', itemId)
                : null;

            // Prepare data to be sent
            var data = {
                'id': parseInt(itemId),
                'folder_id': parseInt(itemTreeId),
                'salt_key_required': itemSk,
                'expired_item': itemExpired,
                'restricted': itemRestricted,
                'folder_access_level': store.get('teampassItem').hasAccessLevel,
                'page': 'items',
                'rights': itemRights,
            };

            if (debugJavascript === true) {
                console.log("SEND");
                console.log(data);
            }

            //Send query
            $.post(
                'sources/items.queries.php', {
                    type: 'show_details_item',
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    if (!detailsRequestIsCurrent()) return;
                    //decrypt data
                    try {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                    } catch (_) {
                        failItemDetailsLoad();
                        return;
                    }
                    if (!data || typeof data !== 'object') {
                        failItemDetailsLoad();
                        return;
                    }
                    if (debugJavascript === true) {
                        console.log("RECEIVED object details");
                        console.log(data);
                    }

                    // Store not a new item
                    store.update(
                        'teampassItem',
                        function(teampassItem) {
                            teampassItem.isNewItem = 0
                        }
                    );

                    $('.delete-after-usage').remove();

                    // remove any track-change class on item form
                    //$('.form-item-control').removeClass('track-change');

                    if (data.error === true) {
                        closeItemDetailsCard();
                        toastr.remove();

                        // Manage personal items key error
                        if (data.error_type !== 'undefined' && data.error_type === 'private_items_to_encrypt') {
                            toastr.error(
                                data.message,
                                '', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );

                            store.update(
                                'teampassUser', {},
                                function(teampassUser) {
                                    teampassUser.special = 'private_items_to_encrypt';
                                }
                            );
                            document.location.href = "index.php?page=items";
                        } else if (data.error_type !== 'undefined' && data.error_type === 'user_should_reencrypt_private_key' && store.get('teampassUser').temporary_code === '') {
                            // we have to ask the user to re-encrypt his privatekey
                            toastr.error(
                                data.message,
                                '', {
                                    timeOut: 10000,
                                    progressBar: true
                                }
                            );
                            
                            if (debugJavascript === true) console.log('LDAP user password has to encrypt his private key with hos new LDAP password')
                            // HIde
                            $('.content-header, .content').addClass('hidden');

                            // Show passwords inputs and form
                            $('#dialog-ldap-user-change-password-info')
                                .html('<i class="icon fa-solid fa-info mr-2"></i><?php echo $lang->get('ldap_user_has_changed_his_password');?>')
                                .removeClass('hidden');
                            $('#dialog-ldap-user-change-password').removeClass('hidden');
                        } else if (data.error_type !== 'undefined') {
                            toastr.warning(
                                data.message,
                                '', {
                                    // no parameter
                                }
                            );

                            // On toastr button click
                            $(document).on('click', '.toastr-inside-button', function() {
                                if (debugJavascript === true) console.log('LDAP user password has to change his auth password')
                                // HIde
                                $('.content-header, .content').addClass('hidden');

                                // Show passwords inputs and form
                                $('#dialog-ldap-user-change-password-info')
                                    .html('<i class="icon fa-solid fa-info mr-2"></i><?php echo $lang->get('ldap_user_has_changed_his_password');?>')
                                    .removeClass('hidden');
                                $('#dialog-ldap-user-change-password').removeClass('hidden');
                            });
                            
                        }


                        return false;
                    } else if ((data.user_can_modify === 0 && actionType === 'edit') ||
                        parseInt(data.show_details) === 0
                    ) {
                        failItemDetailsLoad('<?php echo $lang->get('error_not_allowed_to'); ?>');
                        return false;
                    }

                    if (actionType === 'edit') {
                        stopConsultationPresence(itemId);
                    }

                    otpRequest.folderId = Number(data.folder);
                    otpRequest.revision = data.item_revision;

                    // Store scroll position
                    userScrollPosition = $(window).scrollTop();

                    // Scroll to top
                    $(window).scrollTop(0);

                    // Use the server's current deadline, including direct links and changed policies.
                    itemExpired = Number(data.expired_item) || 0;
                    const renewalBadge = tpRenewal.badgeHtml(data.renewal);
                    $('#card-item-renewal-badge').html(renewalBadge).toggleClass('hidden', renewalBadge === '');
                    $('#card-item-expired').toggleClass('hidden', itemExpired !== 1);
                    // Show header info.
                    // For edition, clear the values first and let the backend reload the
                    // effective folder rules to avoid displaying stale values coming from
                    // a previously selected folder.
                    if (actionType === 'edit') {
                        $('#card-item-visibility').html('<i class="fa-solid fa-ellipsis mr-2 fa-fade"></i>');
                        $('#card-item-minimum-complexity').html('<i class="fa-solid fa-ellipsis mr-2 fa-fade"></i>');
                    } else {
                        $('#card-item-visibility').html(store.get('teampassItem').itemVisibility);
                        $('#card-item-minimum-complexity').html(store.get('teampassItem').itemMinimumComplexity);
                    }

                    // Hide NEW button in case access_level <span 30
                    if (store.get('teampassItem').hasAccessLevel === 10) {
                        $('#item-form-new-button').addClass('hidden');
                    } else {
                        $('#item-form-new-button').removeClass('hidden');
                    }

                    // we have an error in the password : pwd_encryption_error
                    if (data.pwd_encryption_error === 'inconsistent_password') {
                        $('#card-item-pwd').after('<i class="fa-solid fa-bell text-orange fa-shake ml-3 delete-after-usage infotip" title="'+data.pwd_encryption_error_message+'"></i>');
                    }

                    $('#card-item-corrupted-warning')
                        .addClass('hidden')
                        .removeClass('alert-warning alert-danger')
                        .html('');

                    if (data.corruption_notice !== undefined && data.corruption_notice.display === true) {
                        $('#card-item-corrupted-warning')
                            .removeClass('hidden')
                            .addClass(data.corruption_notice.severity === 'danger' ? 'alert-danger' : 'alert-warning')
                            .html('<i class="fa-solid fa-triangle-exclamation mr-2"></i>' + htmlEncode(data.corruption_notice.message));
                    }

                    // Show decryption errors for custom fields
                    if (data.decryption_errors !== undefined && data.decryption_errors.length > 0) {
                        toastr.warning(
                            '<?php echo $lang->get('decryption_failed_for_some_fields'); ?>',
                            '<?php echo $lang->get('warning'); ?>', {
                                timeOut: 10000,
                                progressBar: true,
                                positionClass: 'toast-top-right'
                            }
                        );
                    }

                    // Update hidden variables
                    store.update(
                        'teampassItem',
                        function(teampassItem) {
                            teampassItem.id = parseInt(data.id),
                            teampassItem.edition_revision = data.edition_revision,
                            teampassItem.tree_id = parseInt(data.folder),
                            teampassItem.folderId = parseInt(data.folder),
                            teampassItem.timestamp = data.timestamp,
                            teampassItem.user_can_modify = data.user_can_modify,
                            teampassItem.otp_for_item_enabled = parseInt(data.otp_for_item_enabled),
                            teampassItem.anyone_can_modify = data.anyone_can_modify,
                            teampassItem.edit_item_salt_key = data.edit_item_salt_key,
                            teampassItem.id_restricted_to = data.id_restricted_to,
                            teampassItem.id_restricted_to_roles = data.id_restricted_to_roles,
                            teampassItem.item_rights = itemRights,
                            teampassItem.notificationStatus = data.notification_status === true,
                            teampassItem.lapr = data.lapr || {},
                            teampassItem.canDelete = canDelete
                        }
                    );

                    // Manual history entries: for who can modify the item, when the setting allows it
                    $('#card-item-section-history .add-button').toggleClass(
                        'hidden',
                        parseInt(data.user_can_modify) !== 1 ||
                            parseInt((store.get('teampassSettings') || {}).insert_manual_entry_item_history) !== 1
                    );

                    if (actionType === 'show') {
                        // Prepare Views
                        $('.item-details-card, #item-details-card-categories').removeClass('hidden');
                        $('.form-item').addClass('hidden');

                        // Highlight selected item in list
                        if (store.get('teampassApplication').highlightSelected === 1) {
                            $('.list-item-row .list-item-description').removeClass('bg-black');
                            $('#list-item-row_' + data.id + ' .list-item-description').addClass('bg-black');
                        }

                        // show split mode or not
                        if (store.get('teampassUser').split_view_mode === 1) {
                            // Optional split item view
                            $('#folders-tree-card').removeClass('hidden');

                            $('#folder-tree-container')
                                .removeClass('hidden col-md-5')
                                .addClass('col-md-3');

                            $('#items-list-container')
                                .removeClass('hidden col-md-7')
                                .addClass('col-md-4');

                            $('#items-details-container')
                                .removeClass('hidden col-md-12')
                                .addClass('col-md-5');

                            // Reduce menu size and trigger event listener
                            if ($('body').hasClass('sidebar-collapse') === false) {
                                $('a[data-widget="pushmenu"]').click();
                            }
                        } else {
                            // Default = full screen item view
                            $('#folder-tree-container')
                                .removeClass('col-md-3')
                                .addClass('col-md-5 hidden');

                            $('#items-list-container')
                                .removeClass('col-md-4')
                                .addClass('col-md-7 hidden');

                            $('#items-details-container')
                                .removeClass('col-md-5')
                                .addClass('col-md-12');
                        }
                        
                        // Show item details
                        $('#items-details-container').removeClass('hidden');

                        $('#form-item-suggestion-password').focus();
                    } else {
                        $('.form-item').removeClass('hidden');
                        $('#folders-tree-card').addClass('hidden');
                    }
                    $('#pwd-definition-size').val(data.pw_length);

                    // Store current item id in the DOM (cannot be updated in
                    // an other tab or window)
                    $('#items-details-container').data('id', data.id);

                    // Remove skeleton state set by resetEditFormSkeleton() before populating fields
                    if (actionType === 'edit') {
                        $('#form-item-label, #form-item-login, #form-item-email, #form-item-url')
                            .removeClass('skeleton-input');
                    }

                    // Encode the icon before it lands in a class attribute: a value stored by an
                    // older release (when the API accepted any string for fa_icon) could otherwise
                    // break out of the attribute. Entities are decoded back by the HTML parser,
                    // so legitimate Font Awesome classes keep working.
                    const itemIcon = (data.fa_icon !== "") ? '<i class="'+htmlEncode(data.fa_icon)+' mr-1"></i>' : '';
                    $('#card-item-label').html(htmlEncode(data.label));
                    // .attr() stores the classes as a value: nothing can break out of it
                    $('#card-item-icon').attr('class', data.fa_icon !== '' ? data.fa_icon : 'fa-solid fa-key');
                    data.can_delete = canDelete;
                    laprRenderItemIntegration(data, actionType);

                    // Populate breadcrumb with folder path when item comes from a search result
                    if (itemFolder !== '') {
                        var breadcrumbHtml = '';
                        itemFolder.split(' » ').forEach(function(part) {
                            breadcrumbHtml += '<li class="breadcrumb-item">' + $('<span>').text(part).html() + '</li>';
                        });
                        $('#form-folder-path').html(breadcrumbHtml);
                    }

                    // HIBP badge — show cached status and trigger async re-check if needed
                    const hibpApp = store.get('teampassApplication') || {}
                    if (hibpApp.hibpEnabled === 1) {
                        _showHibpBadge(data.hibp_status, data.hibp_count)
                        const hibpAge = data.hibp_checked_at ? (Date.now() / 1000) - parseInt(data.hibp_checked_at) : Infinity
                        const hibpInterval = (hibpApp.hibpIntervalDays || 7) * 86400
                        if (data.hibp_status === 0 || hibpAge > hibpInterval) {
                            _triggerHibpCheck(data.id)
                        }
                    }

                    // Remove any stale real-time badges from a previously viewed item
                    $('#items-details-container').find('.edition-lock-detail-badge, .item-view-detail-badge').remove();
                    // If this item is already being edited by another user, show the lock badge
                    if (window.tpLockedItems && window.tpLockedItems[data.id] &&
                        typeof window.tpWsShowEditionLockDetail === 'function') {
                        window.tpWsShowEditionLockDetail(data.id, window.tpLockedItems[data.id]);
                    }
                    if (window.tpViewingItems && window.tpViewingItems[data.id] &&
                        typeof window.tpWsSetItemViewers === 'function') {
                        window.tpWsSetItemViewers(data.id, window.tpViewingItems[data.id]);
                    }
                    if (actionType === 'show' && typeof window.tpWsStartItemView === 'function') {
                        window.tpWsStartItemView(data.id, data.folder);
                    }
                    // htmlDecode() parses in an inert DOMParser document. The former
                    // $('<div>').html(...) built a live detached node, so a payload that
                    // survived the purifier fired its handlers before .text() dropped it.
                    $('#form-item-label, #form-item-suggestion-label').val(htmlDecode(data.label));
                    $('#card-item-description, #form-item-suggestion-description').html(
                        DOMPurify.sanitize(
                            descriptionLineBreaksToHtml(htmlDecode(data.description || '')),
                            {USE_PROFILES: {html: true}}
                        )
                    );
                    // An empty description hides its section
                    $('#card-item-section-description').toggleClass(
                        'hidden',
                        data.description === '' || data.description === '<p>&nbsp;</p>'
                    );
                    $('#card-item-description').removeData('clampChecked');
                    $('#card-item-description-more')
                        .attr('aria-expanded', 'false')
                        .text(TP_ITEM_VIEW_LANG.showMore);
                    refreshItemViewDescriptionClamp();
                    $('#card-item-pwd').html('<?php echo $var['hidden_asterisk']; ?>');

                    // Password health marker (replaces the old binary secure/not-secure shield):
                    // surfaces the same posture signals as the dashboard (weak / reused). breached
                    // is not shown here — the HIBP badge already covers it on the card.
                    const $pwBadge = $('#card-item-pwd-security-badge')
                    const pwHealth = data.pw_health
                    if (pwHealth && (pwHealth.weak === 1 || pwHealth.unassessed === 1 || pwHealth.reused === 1)) {
                        const pwIssues = []
                        if (pwHealth.weak === 1) pwIssues.push('<?php echo addslashes($lang->get('security_dashboard_weak')); ?>')
                        if (pwHealth.unassessed === 1) pwIssues.push('<?php echo addslashes($lang->get('security_dashboard_unassessed')); ?>')
                        if (pwHealth.reused === 1) pwIssues.push('<?php echo addslashes($lang->get('security_dashboard_reused')); ?>')
                        $pwBadge
                            .removeClass('hidden badge-success badge-danger badge-warning badge-secondary')
                            .addClass((pwHealth.weak === 1 || pwHealth.reused === 1 ? 'badge-warning' : 'badge-secondary') + ' infotip')
                            .attr('title', '<?php echo addslashes($lang->get('security_nudges_list_badge_title')); ?>' + ' — ' + pwIssues.join(', '))
                            .html('<i class="fa-solid fa-shield-halved mr-1 infotip"></i>')
                        $pwBadge.find('.infotip').tooltip()
                    } else {
                        $pwBadge.addClass('hidden').removeClass('badge-success badge-danger badge-warning badge-secondary')
                    }

                    // .text(), like the email and url below: the login is data, and it is
                    // also the clipboard target, which reads the node's text. It is stored
                    // entity-encoded (FULL_SPECIAL_CHARS), so decode it first, like the label.
                    const itemLogin = htmlDecode(data.login || '');
                    $('#card-item-login').text(itemLogin);
                    $('#form-item-login, #form-item-suggestion-login, #form-item-server-login').val(itemLogin);

                    $('#card-item-email').text(data.email);
                    $('#form-item-email, #form-item-suggestion-email').val(data.email);
                    // Title keeps the full URL reachable when the display is truncated
                    $('#card-item-url-text').text(data.url).attr('title', data.url);
                    $('#card-item-url').attr("href", $('#card-item-url-text').text());
                    $('#form-item-url, #form-item-suggestion-url').val($('#card-item-url-text').text());
                    $('#form-item-restrictedToUsers').val(JSON.stringify(data.id_restricted_to));
                    $('#form-item-restrictedToRoles').val(JSON.stringify(data.id_restricted_to_roles));
                    $('#form-item-folder').val(data.folder);
                    setItemRenewalPeriod(data.renewal_period || 0);
                    refreshItemRenewalNotice(data.folder);
                    $('#form-item-tags').val(htmlDecode(data.tags.join(' ')));
                    $('#form-item-tags-entry').val('');
                    renderItemFormTags();
                    $('#form-item-icon').val(data.fa_icon);
                    tpIconPicker.refresh('#form-item-icon');

                    syncItemPasswordComplexity('');

                    // For the direct-edit path (pencil from list), wire the pre-fetched
                    // password promise — it has been in-flight since checkAccess returned.
                    if (actionType === 'edit') {
                        loadPasswordIntoEditForm(_editPasswordPromise, itemId);
                    }

                    $('#form-item-label').focus();

                    // Editor for description field
                    if (debugJavascript === true) {
                        console.log('>>>> create summernote');
                    }
                    // htmlDecode() turns entities back into live markup, so the result must be
                    // purified before it reaches .html() — same treatment as the detail card.
                    $('#form-item-description')
                        .html(DOMPurify.sanitize(descriptionLineBreaksToHtml(htmlDecode(data.description)), {USE_PROFILES: {html: true}}))
                        .summernote({
                            toolbar: [
                                ['style', ['style']],
                                ['font', ['bold', 'italic', 'underline', 'strikethrough', 'clear']],
                                ['fontsize', ['fontsize']],
                                ['color', ['color']],
                                ['para', ['ul', 'ol', 'paragraph']],
                                ['insert', ['link', 'picture']],
                                //['height', ['height']],
                                ['view', ['codeview']]
                            ],
                            codeviewFilter: true,
                            codeviewIframeFilter: true,
                            callbacks: {
                                onChange: function(contents, $editable) {
                                    if (debugJavascript === true) console.log('Editor onChange:' + userDidAChange);
                                    if (userDidAChange === false && !itemDetailsState?.loading) {
                                        if (debugJavascript === true) console.log('onChange:', contents, $editable);
                                        userDidAChange = true;
                                        if (debugJavascript === true) console.log('User did a change on #form-item-description > ' + userDidAChange);
                                        //$('#form-item-description').attr('data-change-ongoing', true);;
                                    }
                                }
                            }
                        })
                    //.summernote('editor.insertText', data.description);

                    $('#form-item-suggestion-description')
                        .html(DOMPurify.sanitize(descriptionLineBreaksToHtml(htmlDecode(data.description)), {USE_PROFILES: {html: true}}))
                        .summernote({
                            toolbar: [
                                ['style', ['style']],
                                ['font', ['bold', 'italic', 'underline', 'strikethrough', 'clear']],
                                ['fontsize', ['fontsize']],
                                ['color', ['color']],
                                ['para', ['ul', 'ol', 'paragraph']],
                                ['insert', ['link', 'picture']],
                                //['height', ['height']],
                                ['view', ['codeview']]
                            ],
                            codeviewFilter: true,
                            codeviewIframeFilter: true,
                            callbacks: {
                                onChange: function(contents, $editable) {
                                    if (userDidAChange === false && !itemDetailsState?.loading) {
                                        if (debugJavascript === true) console.log('onChange:', contents, $editable);
                                        userDidAChange = true;
                                        if (debugJavascript === true) console.log('User did a change on #form-item-suggestion-description > ' + userDidAChange);
                                    }
                                }
                            }
                        });

                    // Buttons more theme compliants
                    $('.btn-light').addClass('btn-secondary').removeClass('btn-light');

                    //prepare nice list of users / groups
                    var html_users = '',
                        html_groups = '';

                    // Tags come back decoded by the purifier: text sinks only, and no inline handler
                    // (a tag such as "');alert(1);//" used to run in the onclick attribute)
                    const tagsContainer = $('#card-item-tags').empty();
                    $(data.tags).each(function(index, value) {
                        const tag = htmlDecode(String(value));
                        $('<span class="tp-item-view-chip is-success pointer tip card-item-tag"></span>')
                            .attr({'title': <?php echo json_encode($lang->get('list_items_with_tag'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>, 'data-tag': tag})
                            .append('<i class="fa-solid fa-hashtag fa-sm" aria-hidden="true"></i>')
                            .append($('<span class="item_tag"></span>').text(tag))
                            .appendTo(tagsContainer);
                    });
                    if (tagsContainer.children().length === 0) {
                        tagsContainer.text(<?php echo json_encode($lang->get('none'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
                    }

                    // Same for the Knowledge Base labels: a double-encoded label comes back from the
                    // purifier as live markup. The container is absent when the KB is not available.
                    const kbsContainer = $('#card-item-kbs').empty();
                    $(data.links_to_kbs || []).each(function(index, value) {
                        $('<a class="tp-item-view-chip is-info pointer tip"></a>')
                            .attr('href', '<?php echo $SETTINGS['cpassman_url']; ?>/index.php?page=kb&id=' + parseInt(value.id, 10))
                            .append('<i class="fa-solid fa-map-pin fa-sm" aria-hidden="true"></i>')
                            .append($('<span></span>').text(htmlDecode(String(value.label))))
                            .appendTo(kbsContainer);
                    });
                    if (kbsContainer.length > 0 && kbsContainer.children().length === 0) {
                        kbsContainer.text(<?php echo json_encode($lang->get('none'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
                    }


                    // Manage CATEGORIES / CUSTOM FIELDS
                    if (data.categories.length === 0) {
                        $('.card-item-category, .card-item-field, .form-item-category, #item-details-card-categories')
                            .addClass('hidden');
                        $('.no-item-fields').removeClass('hidden');
                        $('#card-item-fields').closest().addClass('collapsed');
                    } else {
                        // 
                        if (data.template_id === '') {
                            $('#list-group-item-main')
                                .children('.list-group')
                                .removeClass('hidden');
                            $('#card-item-category').removeClass('hidden');
                        }

                        if (data.fields.length === 0) {
                            if (actionType === 'show') {
                                $('#item-details-card-categories').addClass('hidden');
                                // Refresh last item seen
                                refreshListLastSeenItems();
                            } else {
                                // Show the inputs for EDITION
                                $(data.categories).each(function(index, category) {
                                    $('#form-item-field, #form-item-category-' + category).removeClass('hidden');
                                });
                            }
                        } else {
                            // Show expected categories
                            $('.no-item-fields, .form-item-category, .card-item-category').addClass('hidden');

                            // In edition mode, show all fields in expected Categories
                            $(data.categories).each(function(index, category) {
                                $('#form-item-field, #form-item-category-' + category).removeClass('hidden');
                            });
                            
                            // Now show expected fields and values
                            $(data.fields).each(function(index, field) {
                                // Show cateogry
                                $('#card-item-category-' + field.parent_id).removeClass('hidden');

                                // Is data encrypted
                                // Then base64 decode is required
                                if (field.encrypted === 1) {
                                    if (data.item_ready === true) {
                                        field.value = atob(field.value);
                                    } else {
                                        field.value = '';
                                        $('#card-item-field-title-' + field.id).after('<i class="fa-solid fa-ban text-danger ml-3 delete-after-usage"></i>');
                                    }
                                }

                                // Show field
                                if (field.masked === 1) {
                                    // Item card
                                    $('#card-item-field-' + field.id)
                                        .removeClass('hidden')
                                        .children(".card-item-field-value")
                                        .html(
                                            '<span data-field-id="' + field.id + '" class="pointer replace-asterisk"><?php echo $var['hidden_asterisk']; ?></span>'
                                        )
                                        .append(
                                            $('<input>', {
                                                type: 'text',
                                                style: 'width:0px; height:0px; border:0px;',
                                                id: 'hidden-card-item-field-value-' + field.id,
                                            }).val(field.value)
                                        )
                                    $('#card-item-field-' + field.id)
                                        .children(".btn-copy-clipboard-clear")
                                        .attr('data-clipboard-target', 'hidden-card-item-field-value-' + field.id)
                                    // Show reveal button and reset its icon state
                                    $('#card-item-field-' + field.id)
                                        .find('.btn-reveal-field')
                                        .removeClass('hidden')
                                        .find('i')
                                        .removeClass('fa-solid fa-eye-slash text-warning')
                                        .addClass('fa-regular fa-eye');
                                } else {
                                    // Show Field
                                    $('#card-item-field-' + field.id)
                                        .removeClass('hidden')
                                        .children(".card-item-field-value")
                                        .text(field.value);
                                }
                                // Item edit form
                                $('#form-item-field-' + field.id)
                                    .children(".form-item-field-custom")
                                    .val(field.value);
                            });

                            // Manage template to show
                            if (data.template_id !== '' && $.inArray(data.template_id, data.categories) > -1) {
                                // Tick the box in edit mode
                                $('#template_' + data.template_id).iCheck('check');

                                // Hide existing data as replaced by Category template                                
                                $('#list-group-item-main, #item-details-card-categories')
                                    .children('.list-group')
                                    .addClass('hidden');

                                // Move the template in place of item main  
                                $('#card-item-category-' + data.template_id)
                                    .addClass('fields-to-move')
                                    .detach()
                                    .appendTo('#list-group-item-main');

                                // If only one category of Custom Fields
                                // Then hide the CustomFields div
                                if (actionType === 'show') {
                                    if (data.categories.length === 1) {
                                        $('#item-details-card-categories').addClass('hidden');
                                    } else {
                                        $('#item-details-card-categories').removeClass('hidden');
                                    }
                                }
                            }
                        }
                    }
                    const shownFields = $('#card-item-fields .card-item-category').not('.hidden')
                        .find('.card-item-field').not('.hidden').length;
                    $('#card-item-fields-count').text(shownFields > 0 ? shownFields : '');


                    // Handle the fact that KEYS may not yet be ready for this user
                    if (data.item_ready === false) {
                        $('#card-item-label').after('<i class="fa-solid fa-bell fa-shake fa-lg infotip ml-4 text-warning delete-after-usage" title="<?php echo $lang->get('sharekey_not_ready'); ?>"></i>');
                        store.update(
                            'teampassItem',
                            function(teampassItem) {
                                teampassItem.readyToUse = false
                            }
                        );
                    } else {
                        store.update(
                            'teampassItem',
                            function(teampassItem) {
                                teampassItem.readyToUse = true
                            }
                        );
                    }

                    // The attachments section shows once step 2 has found files
                    $('#card-item-section-attachments').addClass('hidden');

                    // Empty rows are not shown; the OTP row waits for its first code (showOTPCode)
                    $('#card-item-row-login').toggleClass('hidden', data.login === '');
                    $('#card-item-row-otp').addClass('hidden');
                    $('#card-item-otp-tools').empty();
                    $('#pwd_empty_igloo').remove();

                    // A passkey item has no password to reveal: its line points to the passkeys instead
                    $('#card-item-pwd-toggle-button').toggleClass('hidden', data.pw_replaced_by_passkey === true);

                    // Prepare clipboard - COPY PASSWORD
                    if (data.pw_length > 0 && store.get('teampassItem').readyToUse === true) {
                        // Delete existing clipboard
                        if (clipboardForPasswordListItems) {
                            clipboardForPasswordListItems.destroy();
                        }
                        $('#card-item-pwd-button').attr('data-id', data.id);

                        // Prepare clipboard using async function
                        const button = document.getElementById('card-item-pwd-button');
                        // Clone button in order to avoid issues with event listeners
                        const newButton = button.cloneNode(true);
                        button.parentNode.replaceChild(newButton, button);
                        // Add event listener to the new button
                        newButton.addEventListener('click', async function() {
                            try {
                                // Retrieve the password
                                const password = await getItemPassword('at_password_copied', 'item_id', data.id);

                                if (!password) {
                                    // A password can be empty. Just exit.
                                    return;
                                }

                                const clipboardDuration = Math.max(0, parseInt(store.get('teampassSettings')?.clipboard_life_duration, 10) || 0);
                                await copyToClipboard(password, clipboardDuration);
                                markItemViewCopied(this);

                                if (clipboardDuration === 0) {
                                    toastr.info('<?php echo $lang->get("copy_to_clipboard"); ?>', '', {
                                        timeOut: 2000,
                                        positionClass: 'toast-bottom-right',
                                        progressBar: true
                                    });
                                } else {
                                    toastr.warning(<?php echo json_encode($lang->get('clipboard_will_be_cleared'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, '', {
                                        timeOut: clipboardDuration * 1000,
                                        progressBar: true
                                    });
                                }
                            } catch (error) {
                                toastr.error('<?php echo $lang->get("clipboard_error"); ?>', '', {
                                    timeOut: 3000,
                                    positionClass: 'toast-bottom-right',
                                    progressBar: true
                                });
                            }
                        });
                        $('#card-item-pwd-button, #card-item-pwd, #card-item-pwd-show-button').removeClass('hidden');
                    } else {
                        $('#card-item-pwd-button, #card-item-pwd, #card-item-pwd-show-button').addClass('hidden');
                        // Case where pw is not ready (encryption on going)
                        if (data.pw_decrypt_info === 'error_no_sharekey_yet') {
                            $('#card-item-label').after('<i class="fa-solid fa-bell fa-shake fa-lg infotip ml-4 text-warning delete-after-usage" title="<?php echo $lang->get('sharekey_not_ready'); ?>"></i>');
                        }
                        if (data.pw_replaced_by_passkey === true) {
                            $('#card-item-pwd').after(
                                '<a href="#" class="float-right text-info tp-item-pwd-passkey delete-after-usage">' +
                                '<i class="fa-solid fa-fingerprint mr-1"></i>' +
                                htmlEncode(<?php echo json_encode($lang->get('webauthn_password_replaced'), JSON_UNESCAPED_UNICODE); ?>) +
                                '</a>'
                            );
                        } else {
                            $('#card-item-pwd-show-button').before('<i class="fa-solid fa-igloo infotip ml-2" id="pwd_empty_igloo" style="float:right" title="<?php echo $lang->get('password_is_empty'); ?>"></i>');
                            $('#card-item-pwd').after('<i class="fa-solid fa-ban text-teal ml-3 delete-after-usage"></i>');
                        }
                    }

                    $('#card-item-row-email').toggleClass('hidden', data.email === '');
                    $('#card-item-row-url').toggleClass('hidden', data.url === '');

                    // Status of the item, one readable line each
                    $('#card-item-misc').html('');
                    // A number: it used to be compared with the string '0', which showed it on every item
                    if (parseInt(data.auto_update_pwd_frequency, 10) > 0) {
                        $('#card-item-misc').append($('<li>').html(itemViewStatusLineHtml(
                            'fa-solid fa-shield-halved',
                            TP_ITEM_VIEW_LANG.autoUpdate + ' ' + data.auto_update_pwd_frequency
                        )));
                    }

                    // Show Notification engaged
                    $('#card-item-misc').append('<li id="card-item-misc-notification"></li>');
                    updateItemNotificationStatusVisual(data.notification_status === true);

                    // Prepare counter
                    $('#card-item-misc').append($('<li>').html(itemViewStatusLineHtml(
                        'fa-regular fa-eye',
                        TP_ITEM_VIEW_LANG.viewedTimes.replace('%s', parseInt(data.viewed_no, 10) || 0)
                    )));

                    // Delete after X views
                    if (data.to_be_deleted !== '') {
                        if (parseInt(data.to_be_deleted_type) === 1) {
                            $('#form-item-deleteAfterShown').val(data.to_be_deleted);
                            $('#form-item-deleteAfterDate').val('');
                        } else {
                            $('#form-item-deleteAfterShown').val('');
                            $('#form-item-deleteAfterDate').val(data.to_be_deleted);
                        }
                        // Status line, only for an item that has a deletion rule (to_be_deleted
                        // holds the word "No" when the feature is disabled)
                        if (data.to_be_deleted_type !== undefined) {
                            $('#card-item-misc').append($('<li>').html(itemViewStatusLineHtml(
                                'fa-regular fa-trash-alt',
                                TP_ITEM_VIEW_LANG.autoDeletion + ': ' + data.to_be_deleted
                            )));
                        }
                    }

                    // reset password shown info
                    $('#card-item-pwd').removeClass('pwd-shown');

                    //Anyone can modify button
                    if (parseInt(data.anyone_can_modify) === 1) {
                        $('#form-item-anyoneCanModify').iCheck('check');
                    } else {
                        $('#form-item-anyoneCanModify').iCheck('uncheck');
                    }

                    if (parseInt(data.show_details) === 1) {
                        // continue loading data — pass pre-fetched promises to avoid scope issues
                        showDetailsStep2(itemId, actionType, otpRequest, _editPrivilegesPromise, _editPasswordPromise);
                        // OPT-A: load history in parallel with showDetailsStep2 (only needs itemId)
                        if (actionType === 'show') {
                            loadItemHistory(itemId);
                        }
                    } else {
                        otpRequest.loading = false;
                        //Dont show details
                        $('#item_details_nok').removeClass('hidden');
                        $('#item_details_nok_restriction_list').html('<div style="margin:10px 0 0 20px;"><b><?php echo $lang->get('author'); ?>: </b>' + data.author + '<br /><b><?php echo $lang->get('restricted_to'); ?>: </b>' + data.restricted_to + '<br /><br /><u><a href="#" onclick="openReasonToAccess()"><?php echo $lang->get('request_access_ot_item'); ?></a></u></div>');

                        $('#reason_to_access').remove();
                        $('#item_details_nok')
                            .append('<input type="hidden" id="reason_to_access" value="' + data.id + ',' + data.id_user + '">');

                        // Protect
                        $('#item_details_ok').addClass('hidden');
                        $('#item_details_expired').addClass('hidden');
                        $('#menu_button_edit_item, #menu_button_del_item, #menu_button_copy_item, #menu_button_add_fav, #menu_button_del_fav, #menu_button_show_pw, #menu_button_copy_pw, #menu_button_copy_login, #menu_button_copy_link').attr('disabled', 'disabled');
                        $('#div_loading').addClass('hidden');
                    }

                    // Previous / next items of the list, their label in the button title
                    if ($('#list-item-row_'+data.id).prev('.list-item-row').attr('data-item-id') !== undefined) {
                        const prevLabel = TP_ITEM_VIEW_LANG.previousItem + ' ' + unescape($('#list-item-row_'+data.id).prev('.list-item-row').attr('data-label'));
                        $('.but-prev-item')
                            .attr({
                                'title': prevLabel,
                                'aria-label': prevLabel,
                                'data-prev-item-id': $('#list-item-row_'+data.id).prev('.list-item-row').attr('data-item-id')
                            })
                            .removeClass('hidden');
                    }
                    if ($('#list-item-row_'+data.id).next('.list-item-row').attr('data-item-id') !== undefined) {
                        const nextLabel = TP_ITEM_VIEW_LANG.nextItem + ' ' + unescape($('#list-item-row_'+data.id).next('.list-item-row').attr('data-label'));
                        $('.but-next-item')
                            .attr({
                                'title': nextLabel,
                                'aria-label': nextLabel,
                                'data-next-item-id': $('#list-item-row_'+data.id).next('.list-item-row').attr('data-item-id')
                            })
                            .removeClass('hidden');
                    }

                    // Dismiss loading indicator once item is visible
                    toastr.remove();

                    return true;
                }
            ).fail(function() {
                failItemDetailsLoad();
            });
        });
    }


    function renderItemAttachmentCards(id, attachments) {
        if (Number(store.get('teampassItem')?.id) !== Number(id)) {
            return;
        }
        secureSendItemFiles = {itemId: Number(id), files: attachments};
        if ($('#modal-item-otv').hasClass('show') && $('#form-secure-send-mode').val() === 'item') {
            renderSecureSendItemFiles(secureSendItemFiles.files);
        }
        $('#card-item-section-attachments').toggleClass('hidden', attachments.length === 0);
        $('#card-item-attachments').html(attachments.map(file => itemAttachmentCardHtml(file, false)).join(''));
        $('#card-item-attachments-badge').text(attachments.length || '');
        const editAttachments = $('#form-item-attachments');
        editAttachments.children(':not(.is-pending)').remove();
        editAttachments.prepend(attachments.map(file => itemAttachmentCardHtml(file, true)).join(''));
        editAttachments.find('.delete-file').each(function() {
            const button = $(this);
            renderItemAttachmentRemoval(button, attachmentsMarkedForRemoval.has(Number(button.data('file-id'))));
        });
        if (attachments.length > 0) {
            $('#form-item-attachments-zone').removeClass('hidden');
        }
        $('#card-item-attachments').nextAll().addClass('hidden');
    }

    /*
     * Loading Item details step 2
     */
    function showDetailsStep2(id, actionType, otpRequest, editPrivilegesPromise = null, editPasswordPromise = null) {
        if (otpRequest !== itemDetailsState) return;
        $.post(
            'sources/items.queries.php', {
                type: 'showDetailsStep2',
                id: id,
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                if (otpRequest !== itemDetailsState || Number(store.get('teampassItem')?.id) !== Number(id)) return;
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'showDetailsStep2');
                renderItemAttachmentCards(id, Array.isArray(data?.attachments) ? data.attachments : []);
                if (!Array.isArray(data?.attachments) || data.error === true) {
                    return;
                }

                // Passkeys
                renderItemWebauthn(data !== false ? data.webauthn : []);

                // Show restrictions with Badges
                var html_restrictions = '';
                $.each(store.get('teampassItem').id_restricted_to, function(i, value) {
                    html_restrictions +='<span class="tp-item-view-chip is-info"><i class="fa-solid fa-user fa-sm" aria-hidden="true"></i>' +
                        htmlEncode(data.users_list.find(x => x.id === parseInt(value)).name) + '</span>';
                });

                $.each(store.get('teampassItem').id_restricted_to_roles, function(i, value) {
                    const role = data.roles_list.find(x => x.id === parseInt(value));
                    html_restrictions += (role ? '<span class="tp-item-view-chip is-info"><i class="fa-solid fa-users fa-sm" aria-hidden="true"></i>' + htmlEncode(role.title) + '</span>' : '');
                });     
                        
                if (html_restrictions === '') {
                    $('#card-item-restrictedto').html('<?php echo $lang->get('no_special_restriction'); ?>');
                } else {
                    $('#card-item-restrictedto').html(html_restrictions);
                }


                $('#edit_past_pwds').attr('title', (data.history_of_pwds)); //htmlspecialchars_decode 
                $('#edit_past_pwds_div').html((data.history_of_pwds)); //htmlspecialchars_decode 

                //$('#id_files').html(data.files_id);
                //$('#hid_files').val(data.files_id);
                //$('#item_edit_list_files').html(data.files_edit);

                //$('#index-last-pwds').html(htmlspecialchars_decode(data.div_last_items));


                // set indicator if item has change proposal
                if (parseInt(data.has_change_proposal) > 0) {
                    $('#item_extra_info').prepend('<i class="fa-solid fa-lightbulb-o fa-sm mi-yellow tip" title="<?php echo $lang->get('item_has_change_proposal'); ?>"></i>&nbsp;');
                }


                $('.infotip').tooltip();

                // For edit mode, apply privileges (already fetched in parallel with show_details_item).
                // show_details_item has now hydrated the store, so restriction selection is correct.
                if (actionType === 'edit') {
                    $.when(editPrivilegesPromise).then(function(retData) {
                        if (otpRequest !== itemDetailsState) return;
                        if (debugJavascript === true) {
                            console.log('getPrivilegesOnItem 3');
                            console.log(retData);
                        }
                        if (retData.error === true) {
                            toastr.remove();
                            toastr.error(
                                retData.message,
                                '', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );

                            // Finished
                            return false;
                        } else {
                            if (retData.folderId !== undefined && retData.folderId !== '') {
                                $('#form-item-folder').val(String(retData.folderId));
                            }

                            // Re-apply restriction selection: getPrivilegesOnItem may have run before
                            // show_details_item updated the store, so enforce correct values now.
                            const _restrictedUsers = store.get('teampassItem').id_restricted_to;
                            const _restrictedRoles  = store.get('teampassItem').id_restricted_to_roles;
                            const _selectedValues = [];
                            if (Array.isArray(_restrictedUsers)) {
                                _restrictedUsers.forEach(function(uid) { if (uid) _selectedValues.push(String(uid)); });
                            } else if (_restrictedUsers) {
                                String(_restrictedUsers).split(';').forEach(function(uid) { if (uid) _selectedValues.push(uid); });
                            }
                            if (Array.isArray(_restrictedRoles)) {
                                _restrictedRoles.forEach(function(rid) { if (rid) _selectedValues.push('role_' + rid); });
                            } else if (_restrictedRoles) {
                                String(_restrictedRoles).split(';').forEach(function(rid) { if (rid) _selectedValues.push('role_' + rid); });
                            }
                            $('#form-item-restrictedto').val(_selectedValues).trigger('change');

                            // Re-sync complexity meter after privileges are confirmed;
                            // reuse the pre-fetched promise — no second network request.
                            $.when(editPasswordPromise).then(function(item_pwd) {
                                if (otpRequest !== itemDetailsState) return;
                                if (item_pwd || item_pwd === '') {
                                    syncItemPasswordComplexity(item_pwd).then(function () {
                                        // Keep the existing password's quality line after the re-sync.
                                        if (otpRequest === itemDetailsState) showFieldPasswordCoaching(item_pwd);
                                    });
                                }
                            });
                        }
                    });
                }

                // Prepare Select2 inputs
                $('.select2').select2({
                    language: '<?php echo $session->get('user-language_code') ?? 'en'; ?>',
                    theme: "bootstrap4",
                });

                // Prepare datePicker
                $('#form-item-deleteAfterDate, .datepicker').datepicker({
                    format: '<?php echo str_replace(['Y', 'M'], ['yyyy', 'mm'], $SETTINGS['date_format']); ?>',
                    todayHighlight: true,
                    todayBtn: true,
                    language: '<?php echo $session->get('user-language_code') ?? 'en'; ?>'
                });

                // Prepare Date range picker with time picker
                $('.timepicker').timepicker({
                    minuteStep: 5,
                    template: false,
                    showSeconds: true,
                    showMeridian: false,
                    showInputs: false,
                    explicitMode: true
                });

                // Valid OTV links
                if (data.otv_links !== undefined && data.otv_links > 0) {
                    $('#card-item-misc').append($('<li>').html(itemViewStatusLineHtml(
                        'fa-solid fa-paper-plane',
                        TP_ITEM_VIEW_LANG.secureSendLinks.replace('%s', parseInt(data.otv_links, 10))
                    )));
                }

                loadItemOtpForm(otpRequest, data);

                // Load OTP stuff
                store.update(
                    'teampassItem',
                    function(teampassItem) {
                        teampassItem.otp_code_generate = true
                    }
                );

                // Display OTP Code
                showOTPCode(id, otpRequest);
            }
        ).fail(function() {
            if (otpRequest === itemDetailsState) {
                renderItemAttachmentCards(id, []);
            }
        }).always(function() {
            otpRequest.loading = false;
        });
    };

    function showOTPCode(id, otpRequest) {
        if (otpRequest !== itemDetailsState || store.get('teampassItem').otp_code_generate === false) {
            return false;
        }
        return new Promise((resolve, reject) => {
            $.post(
                'sources/items.queries.php', {
                    type: 'show_opt_code',
                    id: id,
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    if (otpRequest !== itemDetailsState) {
                        resolve(false);
                        return;
                    }
                    //decrypt data
                    data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'showDetailsStep3');

                    if (data.otp_code !== '' && data.otp_expires_in !== '' && parseInt(data.otp_enabled) === 1 && data.message === '') {
                        // Digits shown in two groups, copied as one string
                        const otpDigits = String(data.otp_code);
                        const otpShown = /^(\d{6}|\d{8})$/.test(otpDigits) ?
                            otpDigits.slice(0, otpDigits.length / 2) + ' ' + otpDigits.slice(otpDigits.length / 2) :
                            otpDigits;
                        $('#card-item-opt_code').html(
                            '<span class="tp-item-view-secret tp-item-view-otp">' + htmlEncode(otpShown) + '</span>' +
                            itemViewTimerHtml('countdown_otp')
                        );
                        $('#card-item-opt_code_error').html('');
                        $('#card-item-otp-tools').html(
                            '<button type="button" class="tp-item-view-btn" id="clipboard_otpcode" title="' + tpEscapeHtmlAttribute(TP_ITEM_VIEW_LANG.copy) + '" aria-label="' + tpEscapeHtmlAttribute(TP_ITEM_VIEW_LANG.copy) + '">' +
                            '<i class="fa-regular fa-copy" aria-hidden="true"></i></button>'
                        );
                        $('#card-item-row-otp').removeClass('hidden');
                        
                        // Same ring as the shown password: a full turn is the code period
                        const otpExpiresIn = parseInt(data.otp_expires_in, 10);
                        const otpPeriod = parseInt(data.otp_period, 10) > 0 ? parseInt(data.otp_period, 10) : otpExpiresIn;
                        startItemViewTimer(document.getElementById('countdown_otp'), otpPeriod, otpPeriod - otpExpiresIn);

                        // Prepare Clipboard for OTP Code                        
                        document.getElementById('clipboard_otpcode').addEventListener('click', async function() {
                            try {
                                const otpCode = data.otp_code;

                                if (!otpCode) {
                                    return;
                                }

                                // Copy to clipboard
                                await copyToClipboard(otpCode);
                                markItemViewCopied(this);

                                // Send success notification
                                toastr.info(
                                    '<?php echo $lang->get("copy_to_clipboard"); ?>',
                                    '', {
                                        timeOut: 2000,
                                        positionClass: 'toast-bottom-right',
                                        progressBar: true
                                    }
                                );
                            } catch (error) {
                                toastr.error(
                                    '<?php echo $lang->get("clipboard_error"); ?>',
                                    '', {
                                        timeOut: 3000,
                                        positionClass: 'toast-bottom-right',
                                        progressBar: true
                                    }
                                );
                            }
                        });

                        // Prepare recursive call to get new OTP code
                        var replayDelayInMilliseconds = data.otp_expires_in*1000;
                        intervalId = setTimeout(function() {
                            showOTPCode(id, otpRequest);
                        }, replayDelayInMilliseconds);

                        resolve(replayDelayInMilliseconds);
                    } else {
                        $('#card-item-otp-tools').empty();
                        if (data.error === false) {
                            // No OTP on this item: no row
                            $('#card-item-opt_code').html('');
                            $('#card-item-row-otp').addClass('hidden');
                        } else {
                            $('#card-item-opt_code').html('');
                            $('#card-item-opt_code_error').html('<span class="text-warning pointer infotip" title="<?php echo $lang->get('error_otp_secret'); ?>"><i class="fa-solid fa-triangle-exclamation mr-1"></i><?php echo $lang->get('error'); ?></span>');
                            $('#card-item-row-otp').removeClass('hidden');
                            $('.infotip').tooltip();
                        }
                    }

                    resolve(false);
                }
            );
        });
    }


    // Clear history form
    $(document)
        .on('click', '#form-item-history-clear', function() {
            $('.history').val('');
        })
        .on('click', '#form-item-history-insert', function() {
            if ($('#form-item-history-label').val() === '' ||
                $('#form-item-history-date').val() === '' ||
                $('#form-item-history-time').val() === ''
            ) {
                // Inform user
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('all_fields_mandatory'); ?>',
                    '<?php echo $lang->get('warning'); ?>', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Insert new entry
            var data = {
                'item_id': store.get('teampassItem').id,
                'label': DOMPurify.sanitize($('#form-item-history-label').val()),
                'date': DOMPurify.sanitize($('#form-item-history-date').val()),
                'time': DOMPurify.sanitize($('#form-item-history-time').val()),
            }
            $.post(
                "sources/items.queries.php", {
                    type: 'history_entry_add',
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>', 'items.queries.php', 'history_entry_add');
                    if (debugJavascript === true) console.log(data);
                    $('.history').val('');

                    // Inform user
                    toastr.info(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
            );
        });

    // Keep confirmed-file removals in the editor until the item is saved.
    $('#form-item-attachments').on('click', '.delete-file', function() {
        const button = $(this);
        const fileId = Number(button.data('file-id'));
        if (itemFormSaving || itemDetailsState?.loading || !Number.isSafeInteger(fileId) || fileId <= 0) {
            return;
        }

        const markedForRemoval = !attachmentsMarkedForRemoval.delete(fileId);
        if (markedForRemoval) {
            attachmentsMarkedForRemoval.add(fileId);
        }
        renderItemAttachmentRemoval(button, markedForRemoval);
        refreshItemFormAttachmentCount();
        refreshItemFormUnsavedBadge();
    });

    // Password line of a passkey item: open the passkeys card it points to
    $(document).on('click', '.tp-item-pwd-passkey', function(event) {
        event.preventDefault();
        $('#card-item-webauthn').collapse('show');
        document.getElementById('item-card-webauthn').scrollIntoView({behavior: 'smooth', block: 'center'});
    });

    // When click on the passkey delete button
    $(document).on('click', '.delete-webauthn-credential', function() {
        const credentialId = parseInt($(this).data('credential-id'), 10);
        if (isNaN(credentialId) === true) {
            return;
        }

        showModalDialogBox(
            '#warningModal',
            '<i class="fa-solid fa-fingerprint mr-2"></i>' + <?php echo json_encode($lang->get('webauthn_delete'), JSON_UNESCAPED_UNICODE); ?>,
            <?php echo json_encode($lang->get('webauthn_delete_confirm'), JSON_UNESCAPED_UNICODE); ?>.replace('#site#', htmlEncode(String($(this).data('site')))),
            '<?php echo $lang->get('delete'); ?>',
            '<?php echo $lang->get('cancel'); ?>',
            false,
            true
        );

        // Direct, namespaced and single-shot: the delegated #warningModalButtonAction handlers
        // other dialogs leave behind must not run for this confirmation.
        $('#warningModal').one('hidden.bs.modal', function() {
            $('#warningModalButtonAction').off('click.webauthn');
        });
        $('#warningModalButtonAction').off('click.webauthn').on('click.webauthn', function(event) {
            event.stopPropagation();
            $(this).off('click.webauthn');
            $('#warningModal').modal('hide');

            $.post(
                'sources/items.queries.php', {
                    type: 'delete_webauthn_credential',
                    data: prepareExchangedData(JSON.stringify({credential_id: credentialId}), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'delete_webauthn_credential');
                    toastr.remove();
                    if (data.error === true) {
                        toastr.error(data.message, '', {timeOut: 5000, progressBar: true});
                        return;
                    }

                    if (Number(data.item_id) !== Number(store.get('teampassItem')?.id)) {
                        return;
                    }
                    window.advanceItemEditionRevision(data.item_id, data);
                    const remaining = $('#card-item-webauthn-list .delete-webauthn-credential').filter(function() {
                        return parseInt($(this).data('credential-id'), 10) !== credentialId;
                    }).length;
                    $('#card-item-webauthn-list .delete-webauthn-credential[data-credential-id="' + credentialId + '"]').closest('li').remove();
                    $('#card-item-webauthn-badge').text(remaining);
                    $('#item-card-webauthn, #form-item-copy-webauthn-note, #card-item-webauthn-title-badge').toggleClass('hidden', remaining === 0);
                    if (remaining === 0) {
                        $('.tp-item-pwd-passkey').remove();
                    }

                    // Refresh the history card, which now records the deletion
                    loadItemHistory(store.get('teampassItem').id);

                    toastr.info('<?php echo $lang->get('done'); ?>', '', {timeOut: 1000});
                }
            );
        });
    });

    // Handle quick add button for History and Attachments
    /*$(document).on('click', '#add-item-attachment', function() {
        if ($(this).next().hasClass('hidden') === true && store.get('teampassItem').user_can_modify === 1) {
            $(this).next().removeClass('hidden');
        } else {
            $(this).next().addClass('hidden');
        }
    });*/

    // Handle the icon + is clicked
    $(document).on('click', '.add-button', function() {
        if ($(this).data('add-type') === 'history') {
            // HISTORY
            // SHow dialog
            showModalDialogBox(
                '#warningModal',
                "<?php echo $lang->get('history_insert_entry'); ?>",
                $('#add_history_element').html(),
                '<?php echo $lang->get('history_insert_entry'); ?>',
                '<?php echo $lang->get('close'); ?>',
                'modal-xl'
            );

            // Prepare datepicker
            $('.datepicker').datepicker({
                format: '<?php echo str_replace(['Y', 'M'], ['yyyy', 'mm'], $SETTINGS['date_format']); ?>',
                todayHighlight: true,
                todayBtn: true,
                language: '<?php echo $session->get('user-language_code') ?? 'en'; ?>'
            });

            $('#warningModal #add-history-label').focus();

            // Launch insertion
            $(document).on('click', '#warningModalButtonAction', function() {
                console.log($('#warningModal #add-history-label').val())
                if ($('#warningModal #add-history-label').val() === '' ||
                    $('#warningModal #add-history-date').val() === '' ||
                    $('#warningModal #add-history-time').val() === ''
                ) {
                    // Inform user
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('all_fields_mandatory'); ?>',
                        '<?php echo $lang->get('warning'); ?>', {
                            timeOut: 2000,
                            progressBar: true
                        }
                    );
                    return false;
                }

                // Insert new entry
                var data = {
                    'item_id': store.get('teampassItem').id,
                    'label': DOMPurify.sanitize($('#warningModal #add-history-label').val()),
                    'date': DOMPurify.sanitize($('#warningModal #add-history-date').val()),
                    'time': DOMPurify.sanitize($('#warningModal #add-history-time').val()),
                }
                $.post(
                    "sources/items.queries.php", {
                        type: 'history_entry_add',
                        data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>', 'items.queries.php', 'history_entry_add');
                        if (debugJavascript === true) console.log(data);

                        if (data.error !== false) {
                            toastr.remove();
                            toastr.error(
                                data.message || '<?php echo $lang->get('error'); ?>',
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                            return false;
                        }
                        $('#warningModal .history').val('');

                        // Reload history
                        loadItemHistory(store.get('teampassItem').id);

                        // Inform user
                        toastr.info(
                            '<?php echo $lang->get('done'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                    }
                );
            });
            
        } else if ($(this).data('add-type') === 'attachment') {
            // ATTACHMENTS
            console.log('attachment')
        }
    });


    // Open the attachment preview from the item view or edit form.
    $(document).on('click', '.preview-image', function(event) {
        event.preventDefault();
        const $button = $(this);
        previewImage($button.data('file-id'), $button.attr('data-file-label'));
    });

    /**
     * Fetch an image attachment and show it in the warning modal.
     *
     * @param {number} fileId Attachment id
     * @param {string} [fileLabel] Decoded filename shown on the attachment card, used as the title
     * @return {void}
     */
    function previewImage(fileId, fileLabel) {
        toastr.remove();
        toastr.info(
            '<?php echo $lang->get('loading_image'); ?>...<i class="fa-solid fa-circle-notch fa-spin fa-2x ml-2"></i>'
        );

        $.post(
            "sources/items.queries.php", {
                type: "image_preview_preparation",
                id: fileId,
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>', 'items.queries.php', 'image_preview_preparation');
                toastr.remove();
                if (data === false) {
                    return;
                }

                if (data.error === true) {
                    toastr.error(
                        data.message,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return;
                }

                const filename = fileLabel ?? decodeItemAttachmentFilename(data.filename_b64);
                const image = document.createElement('img');
                image.className = 'img-fluid';
                image.alt = filename;
                image.src = 'data:' + data.file_type + ';base64,' + data.file_content;

                showModalDialogBox(
                    '#warningModal',
                    htmlEncode(filename),
                    image,
                    '',
                    <?php echo json_encode($lang->get('close'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                    true
                );
                $('#warningModal').one('hidden.bs.modal', function() {
                    image.remove();
                });

                toastr.info(
                    '<?php echo $lang->get('done'); ?>',
                    '', {
                        timeOut: 1000
                    }
                );
            }
        );
    }

    function loadItemHistory(item_id, collapsed = true)
    {
        const itemRequest = itemDetailsState;
        $.post(
            "sources/items.queries.php", {
                type: "load_item_history",
                item_id: item_id,
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                if (itemRequest !== itemDetailsState || Number(store.get('teampassItem').id) !== Number(item_id)) return;
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'load_item_history');
                if (debugJavascript === true) {
                    console.info('History:');
                    console.log(data);
                }
                if (data.error === '') {
                    var html = '',
                        nbHistoryEvents = 0,
                        previousPasswords = '<h6 class="mb-3"><?php echo $lang->get('next_passwords_were_valid_until_date'); ?></h6>';
                    // Newest first: the latest events are shown, the older ones on demand
                    const historyShownFirst = 5;
                    $.each(data.history, function(i, value) {
                        const sourceBadge = value.is_api === true ? '<span class="badge badge-info ml-2 align-middle">API</span>' : ''
                        const detail = value.attachment_name_b64
                            ? decodeItemAttachmentFilename(value.attachment_name_b64)
                            : value.detail;
                        html += '<li class="tp-item-view-history-row' + (nbHistoryEvents >= historyShownFirst ? ' is-older' : '') + '">' +
                            '<img class="tp-item-view-history-avatar" src="' + value.avatar + '" alt="">' +
                            '<div class="tp-item-view-history-what">' +
                            '<span class="tp-item-view-history-who">' + htmlEncode(value.name) + sourceBadge + '</span> ' +
                            '<span class="text-capitalize">' + (value.action === '' ? '' : (value.action)) + '</span>' +
                            (detail === '' ? '' : (' | ' + htmlEncode(detail))) +
                            '</div>' +
                            '<span class="tp-item-view-history-when">' + htmlEncode(value.date) + '</span>' +
                            '</li>';
                        if (nbHistoryEvents === 0) {
                            $('#card-item-last-change')
                                .text(TP_ITEM_VIEW_LANG.lastActivity.replace('%1$s', value.date).replace('%2$s', value.name))
                                .removeClass('hidden');
                        }
                        nbHistoryEvents += 1;
                    });
                    // Display
                    $('#card-item-history').html(html).removeClass('is-expanded');
                    $('#card-item-history-badge').html(nbHistoryEvents);
                    $('#card-item-history-older')
                        .text(TP_ITEM_VIEW_LANG.showOlder.replace('%s', nbHistoryEvents - historyShownFirst))
                        .toggleClass('hidden', nbHistoryEvents <= historyShownFirst);
                }

                // Collapse History
                if (collapsed === true) {
                    $('#card-item-history').closest().addClass('collapsed');
                }

                // Display password history
                if (data.previous_passwords.length > 0) {
                    $.each(data.previous_passwords, function(i, value) {
                        previousPasswords += '<div class="row"><div class="col-8"><i class="fa-solid fa-key fa-2xs mr-2"></i><code>' + value.password + '</code></div><div class="col-4"><span class="badge bg-info text-dark">' + value.date + '</span></div></div>';
                    });
                    
                    // SHow dialog
                    $(document).on('click', '#card-item-password-history-button', function() {
                        showModalDialogBox(
                            '#warningModal',
                            '<i class="fa-solid fa-clock-rotate-left mr-2"></i><?php echo $lang->get('previously_used_passwords'); ?>',
                            previousPasswords,
                            '',
                            '<?php echo $lang->get('close'); ?>',
                            'modal-xl'
                        );
                    });

                    // show button
                    $('#card-item-password-history-button').removeClass('hidden');
                } else {
                    // hide button
                    $('#card-item-password-history-button').addClass('hidden');
                }

                // Hide loading state
                $('#card-item-history').nextAll().addClass('hidden');
            }
        );
    }

    /**
     */
    function itemLog(logCase, itemId, itemLabel) {
        itemId = itemId || $('#id_item').val();

        var data = {
            "id": itemId,
            "label": DOMPurify.sanitize(itemLabel),
            "user_id": "<?php echo $session->get('user-id'); ?>",
            "action": logCase,
            "login": "<?php echo $session->get('user-login'); ?>"
        };

        $.post(
            "sources/items.logs.php", {
                type: "log_action_on_item",
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            }
        );
    }

    /**
     * Bind the copy-to-clipboard button to a Secure Send URL.
     *
     * @param {string} url
     * @return void
     */
    function bindSecureSendClipboard(url) {
        $('#form-item-otv-copy-button').prop('disabled', !url);
        $('#form-item-otv-copy-button').off('click.securesend').on('click.securesend', async function() {
            try {
                if (!url) {
                    return;
                }
                await copyToClipboard(url);
                toastr.info(
                    <?php echo json_encode($lang->get('copy_to_clipboard'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                    '', {
                        timeOut: 2000,
                        positionClass: 'toast-bottom-right',
                        progressBar: true
                    }
                );
            } catch (error) {
                toastr.error(
                    <?php echo json_encode($lang->get('clipboard_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                    '', {
                        timeOut: 3000,
                        positionClass: 'toast-bottom-right',
                        progressBar: true
                    }
                );
            }
        });
    }

    /**
     * Map a Secure Send backend error code to a readable message.
     *
     * @param {string} code
     * @return {string}
     */
    function secureSendErrorLabel(code) {
        var map = {
            'email_not_allowed': <?php echo json_encode($lang->get('secure_send_email_not_allowed'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'passphrase_required': <?php echo json_encode($lang->get('secure_send_passphrase_required_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'empty_note': <?php echo json_encode($lang->get('secure_send_empty_note_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'invalid_attachment': <?php echo json_encode($lang->get('secure_send_invalid_attachment'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'attachment_too_large': <?php echo json_encode($lang->get('secure_send_attachment_too_large'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'attachments_not_allowed': <?php echo json_encode($lang->get('secure_send_attachments_not_allowed'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'notes_not_allowed': <?php echo json_encode($lang->get('error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'invalid_public_url': <?php echo json_encode($lang->get('secure_send_invalid_public_url'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'cannot_decrypt': <?php echo json_encode($lang->get('secure_send_cannot_decrypt'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'totp_unusable': <?php echo json_encode($lang->get('secure_send_totp_unusable'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'invalid_payload': <?php echo json_encode($lang->get('secure_send_invalid_payload'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'server_error': <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'not_allowed': <?php echo json_encode($lang->get('error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'invalid_email': <?php echo json_encode($lang->get('secure_send_email_invalid'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'email_rate_limited': <?php echo json_encode($lang->get('secure_send_email_rate_limited'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'email_not_configured': <?php echo json_encode($lang->get('secure_send_email_not_configured'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
            'email_requires_https': <?php echo json_encode($lang->get('secure_send_email_requires_https'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>
        };
        return map[code] || <?php echo json_encode($lang->get('error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
    }

    let secureSendFormVersion = 0;
    let secureSendItemFiles = {itemId: 0, files: []};
    let secureSendListVersion = 0;
    let secureSendGenerating = false;
    let secureSendEmailGenerating = false;
    const secureSendEmailAvailable = <?php echo json_encode((int) ($SETTINGS['secure_send_allow_email'] ?? 0) === 1 && secureSendEmailIsConfigured($SETTINGS)); ?>;
    const secureSendBaseUrls = <?php echo json_encode($secureSendUrls, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
    const secureSendEmailLabels = {
        not_sent: <?php echo json_encode($lang->get('secure_send_email_not_sent'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
        queued: <?php echo json_encode($lang->get('secure_send_email_queued'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
        accepted: <?php echo json_encode($lang->get('secure_send_email_accepted'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
        failed: <?php echo json_encode($lang->get('secure_send_email_failed'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
        unknown: <?php echo json_encode($lang->get('secure_send_email_unknown'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>
    };

    /**
     * Load the current user's usable and policy-suspended Secure Send links.
     *
     * @return void
     */
    function loadSecureSendsList() {
        const listVersion = ++secureSendListVersion;
        $.post(
            "sources/items.queries.php", {
                type: "list_secure_sends",
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                if (listVersion !== secureSendListVersion) {
                    return;
                }
                // A real server error must not be displayed as an empty list
                if (data === null || typeof data !== 'object' || Array.isArray(data) || data.error !== "" || !Array.isArray(data.sends)) {
                    toastr.error(
                        <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return;
                }
                if (data.sends === undefined || data.sends.length === 0) {
                    $('#secure-send-list').html('<p class="text-muted mb-0 py-3">' + htmlEncode(<?php echo json_encode($lang->get('secure_send_no_active'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>) + '</p>');
                    return;
                }
                var html = '<ul class="list-unstyled mb-0">';
                data.sends.forEach(function(s) {
                    var lock = s.has_passphrase === 1 ? ' <i class="fa-solid fa-lock text-success" aria-hidden="true"></i><span class="sr-only">' + htmlEncode(<?php echo json_encode($lang->get('secure_send_protected'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>) + '</span>' : '';
                    var icon = s.send_type === 'note' ? 'fa-note-sticky' : 'fa-key';
                    var suspended = s.suspended === true ? '<span class="badge badge-warning text-wrap text-left mt-1">' + htmlEncode(<?php echo json_encode($lang->get('secure_send_suspended'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>) + '</span>' : '';
                    const email = ['queued', 'accepted', 'failed', 'not_sent', 'unknown'].includes(s.email_status)
                        ? '<span class="d-block small text-muted mt-1">' + htmlEncode(secureSendEmailLabels[s.email_status]) + '</span>' : '';
                    html += '<li class="secure-send-entry d-flex align-items-center">' +
                        '<i class="fa-solid ' + icon + ' text-muted mr-3" aria-hidden="true"></i>' +
                        '<div class="secure-send-entry-content flex-grow-1"><span class="d-block font-weight-bold">' + htmlEncode(s.label) + lock + '</span>' +
                        '<span class="d-block text-muted mt-1">' + (s.download_pending === true
                            ? htmlEncode(<?php echo json_encode($lang->get('secure_send_download_pending'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)
                            : Number(s.remaining_views) + ' ' + htmlEncode(<?php echo json_encode($lang->get('secure_send_remaining_views'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)) + ' &middot; ' + htmlEncode(s.expires_label) + '</span>' + suspended + email + '</div>' +
                        '<button type="button" class="btn btn-sm btn-outline-danger secure-send-revoke ml-3" data-id="' + Number(s.id) + '"><i class="fa-solid fa-trash mr-1" aria-hidden="true"></i>' + htmlEncode(<?php echo json_encode($lang->get('secure_send_revoke'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>) + '</button>' +
                        '</li>';
                });
                html += '</ul>';
                $('#secure-send-list').html(html);
            },
            "json"
        ).fail(function() {
            if (listVersion === secureSendListVersion) {
                toastr.error(secureSendErrorLabel('server_error'), '', { timeOut: 5000 });
            }
        });
    }

    /** Clear the previous URL whenever the form no longer describes that link. */
    function invalidateSecureSendLink() {
        if (secureSendEmailGenerating) return;
        secureSendFormVersion += 1;
        $('#form-item-otv-link').val('').data('otv-id', 0);
        $('#form-secure-send-passphrase-reminder').addClass('hidden');
        $('#secure-send-email-result').text('').addClass('hidden');
        bindSecureSendClipboard('');
        const address = secureSendBaseUrls[$('#form-item-otv-subdomain').is(':checked') ? 'public' : 'internal'];
        $('#secure-send-address-preview').text(address
            ? <?php echo json_encode($lang->get('secure_send_address_preview'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>.replace('#URL#', address)
            : secureSendErrorLabel('invalid_public_url'));
    }

    /** Keep the file name and remove action in sync with the native picker. */
    function renderSecureSendNoteFile(file) {
        $('#secure-send-note-file-name').text(file?.name ?? '');
        $('#secure-send-note-file-selection').toggleClass('hidden', !file);
    }

    function resetSecureSendNoteFile() {
        const picker = document.getElementById('form-secure-send-file');
        if (picker) picker.value = '';
        $('#secure-send-note-dropzone').removeClass('is-dragover');
        renderSecureSendNoteFile();
    }

    function secureSendNoteFileError(file, picker) {
        if (file.size === 0) return 'invalid_attachment';
        return file.size > Number(picker.dataset.maxSize) ? 'attachment_too_large' : '';
    }

    $(document).on('click', '#secure-send-note-dropzone', function() {
        document.getElementById('form-secure-send-file').click();
    }).on('change', '#form-secure-send-file', function() {
        const file = this.files[0];
        const error = file ? secureSendNoteFileError(file, this) : '';
        if (error) {
            resetSecureSendNoteFile();
            toastr.error(secureSendErrorLabel(error));
            return;
        }
        renderSecureSendNoteFile(file);
    }).on('click', '#secure-send-note-file-remove', function() {
        resetSecureSendNoteFile();
        invalidateSecureSendLink();
        $('#secure-send-note-dropzone').trigger('focus');
    }).on('dragenter dragover dragleave drop', '#secure-send-note-dropzone', function(event) {
        const transfer = event.originalEvent?.dataTransfer;
        const $zone = $(this);
        if (event.type === 'dragleave') {
            $zone.removeClass('is-dragover');
            return;
        }
        if (!Array.from(transfer?.types ?? []).includes('Files')) return;
        event.preventDefault();
        const picker = document.getElementById('form-secure-send-file');
        if (picker.disabled) return;
        if (event.type !== 'drop') {
            transfer.dropEffect = 'copy';
            $zone.addClass('is-dragover');
            return;
        }
        $zone.removeClass('is-dragover');
        if (transfer.files.length !== 1) {
            toastr.error(<?php echo json_encode($lang->get('secure_send_single_attachment'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
            return;
        }
        const file = transfer.files[0];
        const error = secureSendNoteFileError(file, picker);
        if (error) {
            toastr.error(secureSendErrorLabel(error));
            return;
        }
        picker.files = transfer.files;
        renderSecureSendNoteFile(file);
        invalidateSecureSendLink();
    });

    // A missed file drop must not navigate away from a draft note.
    $('#modal-item-otv').on('dragover drop', function(event) {
        if ($('#form-secure-send-mode').val() === 'note'
            && document.getElementById('form-secure-send-file')
            && Array.from(event.originalEvent?.dataTransfer?.types ?? []).includes('Files')) {
            event.preventDefault();
        }
    });
    $(document).on('input change ifChanged', '#modal-item-otv input:not(#form-item-otv-link), #modal-item-otv textarea', invalidateSecureSendLink);
    $('#modal-item-otv').on('hide.bs.modal', function(event) {
        if (secureSendEmailGenerating) event.preventDefault();
    });
    $('#modal-item-otv').on('hidden.bs.modal', function() {
        invalidateSecureSendLink();
        secureSendListVersion += 1;
        $('#form-secure-send-passphrase, #form-secure-send-secret, #form-secure-send-note').val('');
        $('#form-secure-send-email-recipient').val('');
        resetSecureSendNoteFile();
    });

    /**
     * Open the Secure Send modal in the given mode.
     *
     * @param {string} mode 'item' or 'note'
     * @return void
     */
    function openSecureSendModal(mode) {
        if (secureSendEmailGenerating) return;
        $('#form-secure-send-mode').val(mode);
        // Reset the form
        $('#form-item-otv-link').val('').data('otv-id', 0);
        $('#form-secure-send-passphrase').val('');
        $('#form-secure-send-email-recipient').val('');
        resetSecureSendNoteFile();
        $('#form-secure-send-passphrase-reminder').addClass('hidden');
        $('#form-item-otv-days').val($('#form-item-otv-days').attr('max'));
        $('#form-item-otv-views').val('1');
        $('#form-item-otv-subdomain').iCheck('uncheck');
        $('#form-secure-send-include-totp').iCheck('uncheck');
        invalidateSecureSendLink();
        $('#secure-send-modal-title').text(<?php echo json_encode($lang->get('secure_send'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
        const itemFiles = mode === 'item' && secureSendItemFiles.itemId === Number(store.get('teampassItem')?.id)
            ? secureSendItemFiles.files : [];
        renderSecureSendItemFiles(itemFiles, false);

        if (mode === 'note') {
            $('#secure-send-note-fields').removeClass('hidden');
            $('#secure-send-snapshot-hint').addClass('hidden');
            $('#secure-send-totp-option').addClass('hidden');
            $('#form-secure-send-title, #form-secure-send-secret, #form-secure-send-note, #form-secure-send-login, #form-secure-send-url').val('');
        } else {
            $('#secure-send-note-fields').addClass('hidden');
            $('#secure-send-snapshot-hint').removeClass('hidden');
            if (Number(store.get('teampassItem').otp_for_item_enabled) === 1) {
                $('#secure-send-totp-option').removeClass('hidden');
            } else {
                $('#secure-send-totp-option').addClass('hidden');
            }
        }

        loadSecureSendsList();
        $('#modal-item-otv').modal('show');
    }

    /** Populate the picker without carrying selections from a previously opened share. */
    function renderSecureSendItemFiles(files, preserveSelection = true) {
        const $list = $('#secure-send-item-file-list');
        if (!$list.length) return;
        const selected = preserveSelection ? new Set($list.find('input:checked').map(function() { return this.value; }).get()) : new Set();
        $list.empty();
        files.forEach(function(attachment) {
            const $row = $('<div>', {class: 'form-check'});
            const value = String(attachment.id);
            const inputId = 'secure-send-file-' + value;
            $('<input>', {type: 'checkbox', class: 'form-check-input', id: inputId, value})
                .prop('checked', selected.has(value)).appendTo($row);
            $('<label>', {class: 'form-check-label text-break', for: inputId})
                .text(decodeItemAttachmentFilename(attachment.filename_b64)).appendTo($row);
            $row.appendTo($list);
        });
        $('#secure-send-item-files').toggleClass('hidden', files.length === 0);
        if (selected.size !== $list.find('input:checked').length) invalidateSecureSendLink();
    }

    /**
     * Revoke a link created after its form became stale, then refresh the list.
     *
     * @param {number} id
     * @return void
     */
    function revokeStaleSecureSend(id) {
        $.post(
            "sources/items.queries.php", {
                type: "revoke_secure_send",
                data: prepareExchangedData(JSON.stringify({"id": id}), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            null,
            "json"
        ).always(function() {
            loadSecureSendsList();
            $(document).trigger('tp-secure-send-changed', ['items']);
        });
    }

    /** Create a link, optionally reserving one email invitation in the same request. */
    function generateSecureSend(sendEmail) {
        if (secureSendGenerating) {
            return;
        }
        if (sendEmail) {
            if (!secureSendEmailAvailable) return;
            const input = document.getElementById('form-secure-send-email-recipient');
            input.required = true;
            const valid = input.reportValidity();
            input.required = false;
            if (!valid) return;
        }
        var mode = $('#form-secure-send-mode').val();
        const picker = document.getElementById('form-secure-send-file');
        const file = mode === 'note' ? picker?.files?.[0] : undefined;
        const fileError = file ? secureSendNoteFileError(file, picker) : '';
        if (fileError) {
            toastr.error(secureSendErrorLabel(fileError));
            return;
        }
        var passphrase = $('#form-secure-send-passphrase').val();
        if ($('#form-secure-send-passphrase').prop('required') === true && passphrase.trim() === '') {
            toastr.error(secureSendErrorLabel('passphrase_required'), '', { timeOut: 3000, progressBar: true });
            return;
        }
        if (new TextEncoder().encode(passphrase).length > 1024) {
            toastr.error(secureSendErrorLabel('invalid_payload'), '', { timeOut: 3000, progressBar: true });
            return;
        }

        var data = {
            "send_type": mode,
            "passphrase": passphrase,
            "days": $('#form-item-otv-days').val(),
            "views": $('#form-item-otv-views').val(),
            "shared_globaly": $('#form-item-otv-subdomain').is(":checked") === true ? 1 : 0,
            "include_totp": mode === 'item'
                && Number(store.get('teampassItem').otp_for_item_enabled) === 1
                && $('#form-secure-send-include-totp').is(':checked') === true ? 1 : 0
        };
        if (sendEmail) data.recipient_email = $('#form-secure-send-email-recipient').val().trim();

        if (mode === 'note') {
            var secret = $('#form-secure-send-secret').val();
            var note = $('#form-secure-send-note').val();
            if (!file && secret.trim() === '' && note.trim() === '') {
                toastr.error(<?php echo json_encode($lang->get('secure_send_empty_note_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>, '', { timeOut: 3000, progressBar: true });
                return;
            }
            data.payload = {
                "title": $('#form-secure-send-title').val(),
                "secret": secret,
                "note": note,
                "login": $('#form-secure-send-login').val(),
                "url": $('#form-secure-send-url').val()
            };
        } else {
            data.id = store.get('teampassItem').id;
            const fileList = document.getElementById('secure-send-item-files');
            if (fileList && typeof fileList.querySelectorAll === 'function') {
                const selected = Array.from(fileList.querySelectorAll('input:checked'), input => Number(input.value));
                const maxFiles = Number(fileList.dataset.maxFiles);
                if (selected.length > maxFiles) {
                    const message = <?php echo json_encode($lang->get('secure_send_attachment_count_limit'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>;
                    toastr.error(message.replace('#COUNT#', String(maxFiles)));
                    return;
                }
                if (selected.length > 0) data.attachment_ids = selected;
            }
        }

        invalidateSecureSendLink();
        const formVersion = secureSendFormVersion;
        secureSendGenerating = true;
        secureSendEmailGenerating = sendEmail;
        $('#form-secure-send-generate').prop('disabled', true);
        $('#form-secure-send-email').prop('disabled', true);
        if (sendEmail) {
            $('#modal-item-otv input:not(:disabled), #modal-item-otv textarea:not(:disabled), #modal-item-otv button[data-dismiss="modal"], #secure-send-note-dropzone, #secure-send-note-file-remove')
                .attr('data-email-busy', '1').prop('disabled', true);
            $('#modal-item-otv').attr('aria-busy', 'true');
            $('#secure-send-email-result').text(<?php echo json_encode($lang->get('secure_send_email_preparing'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>).removeClass('hidden');
        }

        const requestData = {
            type: "generate_OTV_url",
            data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
            key: "<?php echo $session->get('key'); ?>"
        };
        let uploadData;
        if (file) {
            uploadData = new FormData();
            Object.entries(requestData).forEach(([name, value]) => uploadData.append(name, value));
            uploadData.append('secure_send_file', file);
        }
        $.ajax({
            url: 'sources/items.queries.php',
            method: 'POST',
            dataType: 'json',
            timeout: (file || data.attachment_ids?.length) ? 0 : 30000,
            processData: !file,
            contentType: file ? false : 'application/x-www-form-urlencoded; charset=UTF-8',
            data: uploadData || requestData
        }).done(function(data) {
            if (sendEmail) $('#secure-send-email-result').text('').addClass('hidden');
            const responseId = data !== null && typeof data === 'object' && !Array.isArray(data)
                ? Number(data.otv_id)
                : 0;
            if (formVersion !== secureSendFormVersion) {
                if (!sendEmail && Number.isInteger(responseId) && responseId > 0) {
                    revokeStaleSecureSend(responseId);
                } else {
                    loadSecureSendsList();
                }
                return;
            }
            loadSecureSendsList();
            if (data === null || typeof data !== 'object' || Array.isArray(data) || typeof data.error !== 'string') {
                toastr.error(secureSendErrorLabel('server_error'), '', { timeOut: 5000 });
            } else if (data.error === "" && typeof data.url === 'string' && data.url !== '' && Number.isInteger(responseId) && responseId > 0) {
                $(document).trigger('tp-secure-send-changed', ['items']);
                $('#form-item-otv-link').val(data.url).data('otv-id', data.otv_id);
                bindSecureSendClipboard(data.url);
                if (sendEmail && data.email_queued === true) {
                    $('#secure-send-email-result').text(<?php echo json_encode($lang->get('secure_send_email_queued_help'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>).removeClass('hidden');
                } else if (sendEmail) {
                    toastr.error(secureSendErrorLabel('server_error'), '', { timeOut: 5000 });
                }
                if (data.description_truncated === true) {
                    toastr.warning(<?php echo json_encode($lang->get('secure_send_description_truncated'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        '', { timeOut: 10000, escapeHtml: true });
                }
                if (data.has_passphrase === 1) {
                    $('#form-secure-send-passphrase-reminder').removeClass('hidden');
                } else {
                    $('#form-secure-send-passphrase-reminder').addClass('hidden');
                }
            } else if (data.error !== "") {
                toastr.error(secureSendErrorLabel(data.error), '', { timeOut: 3000, progressBar: true });
            } else {
                toastr.error(secureSendErrorLabel('server_error'), '', { timeOut: 5000 });
            }
        }).fail(function(xhr) {
            if (formVersion === secureSendFormVersion) {
                if (file && xhr.status === 413) {
                    toastr.error(secureSendErrorLabel('attachment_too_large'));
                    return;
                }
                if (sendEmail) $('#secure-send-email-result').text(<?php echo json_encode($lang->get('secure_send_email_network_unknown'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>).removeClass('hidden');
                toastr.error(sendEmail ? <?php echo json_encode($lang->get('secure_send_email_network_unknown'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?> : secureSendErrorLabel('server_error'), '', { timeOut: 10000 });
            }
        }).always(function() {
            secureSendGenerating = false;
            secureSendEmailGenerating = false;
            $('#modal-item-otv').removeAttr('aria-busy');
            $('#modal-item-otv [data-email-busy="1"]').prop('disabled', false).removeAttr('data-email-busy');
            $('#form-secure-send-generate').prop('disabled', false);
            $('#form-secure-send-email').prop('disabled', !secureSendEmailAvailable);
        });
    }

    $(document).on('click', '#form-secure-send-generate', function() { generateSecureSend(false); });
    $(document).on('click', '#form-secure-send-email', function() { generateSecureSend(true); });

    // Open the Secure Send modal in note mode from the top-level entry
    $(document).on('click', '#secure-send-note-open', function() {
        openSecureSendModal('note');
    });

    // Refresh the "My secure sends" list
    $(document).on('tp-secure-send-changed', function(event, source, id) {
        if (source !== 'global') {
            return;
        }
        if (Number($('#form-item-otv-link').data('otv-id')) === Number(id)) {
            invalidateSecureSendLink();
        }
        if ($('#modal-item-otv').hasClass('show')) {
            loadSecureSendsList();
        }
    });

    $(document).on('click', '#secure-send-list-refresh', function() {
        loadSecureSendsList();
    });

    // Revoke a Secure Send link
    $(document).on('click', '.secure-send-revoke', function() {
        var $button = $(this);
        if ($button.prop('disabled') === true) {
            return;
        }
        $button.prop('disabled', true);
        var data = {
            "id": $button.data('id')
        };
        $.post(
            "sources/items.queries.php", {
                type: "revoke_secure_send",
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                if (data === null || typeof data !== 'object' || Array.isArray(data) || typeof data.error !== 'string') {
                    toastr.error(secureSendErrorLabel('server_error'), '', { timeOut: 5000 });
                    return;
                }
                if (data.error !== '') {
                    toastr.error(secureSendErrorLabel(data.error), '', { timeOut: 5000 });
                    return;
                }
                if (Number($('#form-item-otv-link').data('otv-id')) === Number(data.id)) {
                    invalidateSecureSendLink();
                }
                loadSecureSendsList();
            },
            "json"
        ).fail(function() {
            toastr.error(secureSendErrorLabel('server_error'), '', { timeOut: 5000 });
        }).always(function() {
            $(document).trigger('tp-secure-send-changed', ['items']);
            $button.prop('disabled', false);
        });
    });

    // Handle max value for OTV days number
    $('#form-item-otv-days').change(function () {
        if ($(this).val() > parseInt($(this).attr('max'))) {
            $(this).val($(this).attr('max'));
        }
    });

    /**
     */
    function getPrivilegesOnItem(val, edit, context, itemRequest = itemDetailsState) {
        context = context || ""; // make context optional
        tpRenewal.clear('#form-item-renewal-notice');

        // make sure to use correct selected folder
        if (val === false) {
            val = selectedFolderId;
        }
        if (debugJavascript === true) console.log('Get privilege for folder ' + val);        

        return new Promise(function(resolve, reject) {
            if (val === "" || typeof val === "undefined" || val === false) {
                resolve({
                    "error": true,
                    "message": '<?php echo $lang->get('please_select_a_folder'); ?>',
                });

                return false;
            }

            const itemId = Number(store.get('teampassItem').id) || 0;
            const requestedLeaseId = edit === 1 && itemId > 0
                ? (itemId === editionLockItemId ? editionLeaseId : 0)
                : undefined;
            $.when(
                checkAccess(itemId, val, <?php echo $session->get('user-id'); ?>, 'edit', requestedLeaseId)
            ).then(function(retData) {
                const leaseId = Number(retData.edition_lease_id) || 0;
                if (itemRequest !== itemDetailsState) {
                    if (leaseId > 0 && leaseId !== editionLeaseId) {
                        sendItemEditionRelease(itemId, leaseId, true);
                    }
                    resolve({error: true});
                    return;
                }
                // is there an error?
                if (retData.error === true) {
                    toastr.remove();
                    toastr.error(
                        retData.message,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    // Finished — resolve with error so callers' .then() always fires
                    resolve({ error: true, message: retData.message });
                    return;
                }

                // if edition and retData.edition_locked === true then show message
                if (retData.edition_locked === true) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('error_item_currently_being_updated'); ?>',
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    // Track this item so WebSocket can notify when it becomes available
                    window.tpBlockedEditItemId = parseInt(store.get('teampassItem').id);
                    // Finished — resolve with error so callers' .then() always fires
                    resolve({ error: true, message: '<?php echo $lang->get('error_item_currently_being_updated'); ?>' });
                    return;
                }

                // Is the user allowed?
                // edit===0 means new item creation: check create right (NDNE allows it, R does not).
                // edit===1 means editing an existing item: check edit right instead.
                if (retData.access === false
                    || (edit === 0 && retData.create === false)
                    || (edit !== 0 && retData.edit === false)
                ) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('error_not_allowed_to'); ?>',
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    // Finished — resolve with error so callers' .then() always fires
                    resolve({ error: true, message: '<?php echo $lang->get('error_not_allowed_to'); ?>' });
                    return;
                }
                if (edit === 1 && itemId > 0) {
                    startEditionLockHeartbeat(itemId, leaseId);
                }
                $.post(
                    "sources/items.queries.php", {
                        type: "get_complixity_level",
                        folder_id: val,
                        context: context,
                        item_id: store.get('teampassItem').id,
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        if (itemRequest !== itemDetailsState) {
                            resolve({error: true});
                            return;
                        }
                        //decrypt data
                        data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'get_complixity_level');
                        if (!data || data.error === true) {
                            if (edit === 1 && leaseId === editionLeaseId) releaseOpenItemEditor(itemId);
                            resolve({error: true, message: data?.message || itemDetailsServerError});
                            return;
                        }

                        if (debugJavascript === true) {
                            console.info('GET COMPLEXITY LEVEL');
                            console.log(data);
                        }
                        var executionStatus = true;

                        if (data.error === false) {
                            // Do some prepartion

                            // Prepare list of users where needed
                            $('#form-item-restrictedto, #form-item-anounce').empty().change(); //.val('')
                            // Users restriction list
                            var html_restrictions = '';

                            $(data.usersList).each(function(index, value) {
                                // Prepare list for FORM
                                $("#form-item-restrictedto")
                                    .append('<option value="' + value.id + '" class="restriction_is_user">' + htmlEncode(value.name) + '</option>');

                                // Prepare list of emailers
                                // Emails of directory-created users are stored unfiltered, and
                                // purifyData() decodes &quot; back to a quote: encode the attribute.
                                $('#form-item-anounce').append('<option value="' + htmlEncode(value.email) + '">' + htmlEncode(value.name) + '</option>');
                            });
                            if (data.setting_restricted_to_roles === 1) {
                                //add optgroup
                                var optgroup = $('<optgroup label="<?php echo $lang->get('users'); ?>">');
                                $(".restriction_is_user").wrapAll(optgroup);

                                // Now add the roles to the list
                                $(data.rolesList).each(function(index, value) {
                                    $("#form-item-restrictedto")
                                        .append('<option value="role_' + value.id + '" class="restriction_is_role">' +
                                            value.title + '</option>');
                                });
                                /// Add a group label for Groups
                                $('.restriction_is_role').wrapAll($('<optgroup label="<?php echo $lang->get('roles'); ?>">'));
                            }


                            // Display the visibility and complexity for the current folder.
                            // This direct edit path (pencil from the list) must stay aligned with
                            // showItemEditForm()/refreshItemFolderTopRules so the header does not
                            // remain empty after we cleared the stale values before opening edit.
                            $('#card-item-visibility').html(data.visibility || '<?php echo $lang->get('none'); ?>');
                            $('#card-item-minimum-complexity').html(data.complexity === undefined ? '' : data.complexity);
                            refreshItemRenewalNotice(data.folderId || val);

                            // Prepare Select2
                            $('.select2').select2({
                                language: '<?php echo $session->get('user-language_code'); ?>',
                                theme: "bootstrap4",
                            });

                            // Show selected restricted inputs — use the item's actual restrictions
                            // (id_restricted_to = user IDs, id_restricted_to_roles = role IDs)
                            // stored by show_details_item, NOT the available-options lists.
                            const restrictedUsers = store.get('teampassItem').id_restricted_to
                            const restrictedRoles = store.get('teampassItem').id_restricted_to_roles
                            const selectedValues = []
                            if (Array.isArray(restrictedUsers)) {
                                restrictedUsers.forEach(id => { if (id) selectedValues.push(String(id)) })
                            } else if (restrictedUsers) {
                                String(restrictedUsers).split(';').forEach(id => { if (id) selectedValues.push(id) })
                            }
                            if (Array.isArray(restrictedRoles)) {
                                restrictedRoles.forEach(id => { if (id) selectedValues.push('role_' + id) })
                            } else if (restrictedRoles) {
                                String(restrictedRoles).split(';').forEach(id => { if (id) selectedValues.push('role_' + id) })
                            }
                            $('#form-item-restrictedto').val(selectedValues).trigger('change')
                        }

                        store.update(
                            'teampassItem',
                            function(teampassItem) {
                                teampassItem.folderId = data.folderId === undefined ? val : parseInt(data.folderId, 10),
                                teampassItem.tree_id = data.folderId === undefined ? teampassItem.tree_id : parseInt(data.folderId, 10),
                                    teampassItem.error = data.error === undefined ? '' : data.error,
                                    teampassItem.message = data.message === undefined ? '' : data.message,
                                    teampassItem.folderComplexity = data.val === undefined ? '' : parseInt(data.val),
                                    teampassItem.folderIsPersonal = data.personal === undefined ? '' : parseInt(data.personal),
                                    teampassItem.itemMinimumComplexity = data.complexity === undefined ? '' : data.complexity,
                                    teampassItem.itemVisibility = data.visibility === undefined ? '' : data.visibility,
                                    // Do NOT overwrite id_restricted_to / id_restricted_to_roles here:
                                    // they were set by show_details_item and hold the item's actual
                                    // restrictions. data.usersList / data.rolesList are the available
                                    // options for the folder, not the item's current selection.
                                    teampassItem.item_rights = data.itemAccessRight === undefined ? '' : data.itemAccessRight
                            }
                        );
                        //if (debugJavascript === true) console.log('Content of teampassItem;')
                        //if (debugJavascript === true) console.log(store.get('teampassItem'))
                        resolve({
                            "error": data.error === undefined ? '' : data.error,
                            "message": data.message === undefined ? '' : data.message,
                            "folderId": data.folderId === undefined ? val : parseInt(data.folderId, 10),
                        });
                    }
                ).fail(function() {
                    if (itemRequest === itemDetailsState && edit === 1 && leaseId === editionLeaseId) {
                        releaseOpenItemEditor(itemId);
                    }
                    resolve({error: true, message: itemDetailsServerError});
                });
            });
        });
    }

    // Bound to the generic .password-generate buttons (e.g. server-password field)
    // and reused by the main item generate button when in "random" mode.
    $('.password-generate').click(function() {
        generateRandomPasswordFor($(this).data('id'));
    });

    /**
     * Generate a random password (server-side smart generator) into a field.
     *
     * @param {string} elementId  Target input id (e.g. 'form-item-password').
     */
    function generateRandomPasswordFor(elementId) {
        $('#' + elementId).focus();
        if (debugJavascript === true) console.log(elementId);

        // If no criteria is set then do secure
        var secure_pwd = false;
        var anyBoxesChecked = false;
        if ($('.password-definition:checked').length > 0) {
            anyBoxesChecked = true;
        }
        if (anyBoxesChecked === false || $('#pwd-definition-secure').prop('checked') === true) {
            secure_pwd = true;
        }

        var passwordGenerationOptions = {
            type: 'generate_smart_password',
            type_category: 'action_user',
            size: $('#pwd-definition-size').val() ?? 20,
            lowercase: $('#pwd-definition-lcl').prop('checked'),
            numerals: $('#pwd-definition-numeric').prop('checked'),
            capitalize: $('#pwd-definition-ucl').prop('checked'),
            symbols: $('#pwd-definition-symbols').prop('checked'),
            secure_pwd: secure_pwd,
            folder_id: elementId === 'form-item-password' ? (store.get('teampassItem').folderId ?? 0) : 0,
            force: 'false',
            key: '<?php echo $session->get('key'); ?>'
        };

        requestGeneratedPassword(passwordGenerationOptions).done(function(data) {
            if (debugJavascript === true) console.log(data)
            if (data.error == 'true') {
                // error
                toastr.remove();
                toastr.error(
                    data.error_msg,
                    '<?php echo $lang->get('error'); ?>', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            $('#' + elementId).val(data.key).focus();
            if (elementId === 'form-item-password' && data.effective_options) {
                const opts = data.effective_options;
                $('#pwd-definition-size').val(String(opts.size));
                $.each({
                    '#pwd-definition-lcl': opts.lowercase,
                    '#pwd-definition-ucl': opts.capitalize,
                    '#pwd-definition-numeric': opts.numerals,
                    '#pwd-definition-symbols': opts.symbols,
                    '#pwd-definition-secure': opts.secure_pwd,
                }, function(sel, checked) {
                    $(sel).prop('checked', checked === true).closest('label').toggleClass('active', checked === true);
                });
                syncItemPasswordComplexity(data.key ?? '');
                passwordCoaching(opts);
            }

            // Form has changed
            userDidAChange = true;
            refreshItemFormUnsavedBadge();
            if (debugJavascript === true) console.log('User did a change during generate_smart_password > ' + userDidAChange);

            // SHow button in sticky footer
            //$('#form-item-buttons').addClass('sticky-footer');
        });
    }

    /**
     * Generate a BIP-39 passphrase using cryptographically secure randomness.
     * Applies minimum word count and optional suffix based on folder complexity.
     *
     * @param {number}  wordCount   Requested number of words (may be raised by complexity rules).
     * @param {string}  separator   Word separator ('-', '_', '.', ' ', or '').
     * @param {boolean} capitalize  Whether to capitalise the first letter of each word.
     * @returns {{passphrase: string, wordCount: number, hasSuffix: boolean}}
     */
    function generateBip39Passphrase(wordCount, separator, capitalize) {
        const folderComplexity = store.get('teampassItem') ? (store.get('teampassItem').folderComplexity ?? 0) : 0
        const rules = TP_PASSPHRASE_RULES[folderComplexity] || TP_PASSPHRASE_RULES[0]
        const actualWordCount = Math.max(wordCount, rules.minWords)
        const doCapitalize = capitalize || rules.capitalize

        const indices = new Uint32Array(actualWordCount)
        crypto.getRandomValues(indices)

        const words = Array.from(indices).map(n => {
            const word = TP_BIP39_WORDLIST[n % TP_BIP39_WORDLIST.length]
            return doCapitalize ? word.charAt(0).toUpperCase() + word.slice(1) : word
        })

        let passphrase = words.join(separator)

        // Complexity level 60 requires digits + symbols: append a short suffix
        if (rules.appendSuffix) {
            const extra = new Uint8Array(2)
            crypto.getRandomValues(extra)
            const digit = extra[0] % 10
            const symbolPool = ['!', '@', '#', '$', '%', '&', '*', '?']
            const symbol = symbolPool[extra[1] % symbolPool.length]
            passphrase += digit + symbol
        }

        return { passphrase: passphrase, wordCount: actualWordCount, hasSuffix: rules.appendSuffix }
    }

    // Crack-time buckets, ordered ascending. Each entry: [upper bound in seconds, i18n key].
    // A value below a bound falls in that bucket; above the last bound it is "ages".
    const TP_CRACK_BUCKETS = [
        [1,            'time_instant'],
        [60,           'time_seconds'],
        [3600,         'time_minutes'],
        [86400,        'time_hours'],
        [2592000,      'time_days'],      // 30 days
        [31536000,     'time_months'],    // 1 year
        [3153600000,   'time_years'],     // 100 years
        [315360000000, 'time_centuries'], // 10 000 years
    ]
    // Index in TP_CRACK_BUCKETS considered "strong enough" (centuries or more).
    const TP_CRACK_STRONG_INDEX = 7
    // Bits of entropy added by the digit+symbol suffix (10 digits × 8 symbols).
    const TP_SUFFIX_BITS = Math.log2(80)
    // Assumed offline attack rate (GPU-class), used only for the plain-language estimate.
    const TP_CRACK_GUESSES_PER_SECOND = 1e10

    /**
     * Returns the bucket index for a given entropy, using the average number of
     * guesses (2^(bits-1)) divided by the assumed attack rate.
     *
     * @param {number} entropyBits
     * @returns {number} Index into TP_CRACK_BUCKETS, or its length for "ages".
     */
    function crackBucketIndex(entropyBits) {
        const seconds = Math.pow(2, entropyBits - 1) / TP_CRACK_GUESSES_PER_SECOND
        for (let i = 0; i < TP_CRACK_BUCKETS.length; i++) {
            if (seconds < TP_CRACK_BUCKETS[i][0]) return i
        }
        return TP_CRACK_BUCKETS.length
    }

    /**
     * Returns the localized plain-language crack-time label for an entropy value.
     *
     * @param {number} entropyBits
     * @returns {string}
     */
    function crackLabel(entropyBits) {
        const idx = crackBucketIndex(entropyBits)
        const key = idx < TP_CRACK_BUCKETS.length ? TP_CRACK_BUCKETS[idx][1] : 'time_ages'
        return TP_PASSPHRASE_COACH[key]
    }

    /**
     * Render the coaching line (entropy summary + optional nudge) under the bar.
     * Shared by the passphrase and the random-password generators so the UI is
     * consistent between both modes.
     *
     * @param {number} entropyBits  Estimated entropy of the generated secret.
     * @param {string} tip          Already-localized nudge, or '' for none.
     */
    function renderPasswordCoaching(entropyBits, tip) {
        const summary = TP_PASSPHRASE_COACH.summary
            .replace('%bits%', String(entropyBits))
            .replace('%time%', crackLabel(entropyBits))

        // Two fixed lines (summary + nudge) so the reserved height never changes
        // and the generate buttons below do not jump when coaching appears.
        const tipLine = tip !== '' ? '<div>' + tip + '</div>' : ''
        $('#form-item-password-coach')
            .html('<div><i class="fa-solid fa-shield-halved mr-1"></i>' + summary + '</div>' + tipLine)
    }

    /**
     * Estimate the entropy (bits) of an arbitrary, already-existing password using
     * zxcvbn — the honest measure for a non-generated secret — with a charset-based
     * fallback when zxcvbn is unavailable.
     *
     * @param {string} pw
     * @returns {number} Estimated entropy in bits.
     */
    function estimatePasswordBits(pw) {
        if (typeof zxcvbn === 'function') {
            try {
                const z = zxcvbn(pw)
                if (z && z.guesses && z.guesses > 1) {
                    return Math.round(Math.log2(z.guesses))
                }
            } catch (e) { /* fall through to the charset estimate */ }
        }
        let charset = 0
        if (/[a-z]/.test(pw)) charset += 26
        if (/[A-Z]/.test(pw)) charset += 26
        if (/[0-9]/.test(pw)) charset += 10
        if (/[^a-zA-Z0-9]/.test(pw)) charset += 23
        return Math.round(pw.length * Math.log2(charset || 26))
    }

    /**
     * Show the coaching line (entropy + plain-language crack time) for whatever
     * password is currently in the edit field. This makes the quality of the
     * EXISTING password visible when an item is opened for edition, without having
     * to regenerate one, and keeps the line fresh while the user types. Empties the
     * line for an empty field.
     *
     * @param {string} passwordValue
     */
    function showFieldPasswordCoaching(passwordValue) {
        const pw = normalizeGeneratedPassword(passwordValue)
        if (pw === '') {
            $('#form-item-password-coach').empty()
            return
        }
        const bits = estimatePasswordBits(pw)
        const tip = crackBucketIndex(bits) >= TP_CRACK_STRONG_INDEX ? TP_PASSPHRASE_COACH.strong : ''
        renderPasswordCoaching(bits, tip)
    }

    /**
     * Coaching for a generated passphrase. Uses the generator's own entropy
     * (uniformly random words) — the honest measure for a generated secret —
     * and nudges the user to add words until the "strong" bucket is reached.
     *
     * @param {number}  wordCount  Number of words actually used.
     * @param {boolean} hasSuffix  Whether a digit+symbol suffix was appended.
     */
    function passphraseCoaching(wordCount, hasSuffix) {
        const bitsPerWord = Math.log2(TP_BIP39_WORDLIST.length || 2048)
        const suffixBits = hasSuffix ? TP_SUFFIX_BITS : 0
        const curBits = Math.round(wordCount * bitsPerWord + suffixBits)

        let tip = ''
        if (crackBucketIndex(curBits) >= TP_CRACK_STRONG_INDEX) {
            tip = TP_PASSPHRASE_COACH.strong
        } else {
            // Smallest number of extra words that reaches the "strong" bucket.
            for (let extra = 1; extra <= 8; extra++) {
                const bits = (wordCount + extra) * bitsPerWord + suffixBits
                if (crackBucketIndex(bits) >= TP_CRACK_STRONG_INDEX) {
                    const template = extra === 1
                        ? TP_PASSPHRASE_COACH.add_word_one
                        : TP_PASSPHRASE_COACH.add_word_many.replace('%count%', String(extra))
                    tip = template.replace('%time%', crackLabel(bits))
                    break
                }
            }
        }

        renderPasswordCoaching(curBits, tip)
    }

    // Character-class sizes used by the server-side generator (Hackzilla
    // ComputerPasswordGenerator): lower 26, upper 26, digits 10, symbols 23.
    function passwordCharsetSize(opts) {
        let size = 0
        if (opts.lowercase)  size += 26
        if (opts.capitalize) size += 26
        if (opts.numerals)   size += 10
        if (opts.symbols)    size += 23
        return size || 26
    }

    /**
     * Coaching for a generated random password. Entropy is length × log2(charset)
     * and the nudge suggests adding characters until the "strong" bucket is reached.
     *
     * @param {object} opts  effective_options returned by the generator
     *                       ({size, lowercase, capitalize, numerals, symbols}).
     */
    function passwordCoaching(opts) {
        const length = parseInt(opts.size, 10) || 0
        const bitsPerChar = Math.log2(passwordCharsetSize(opts))
        const curBits = Math.round(length * bitsPerChar)

        let tip = ''
        if (crackBucketIndex(curBits) >= TP_CRACK_STRONG_INDEX) {
            tip = TP_PASSPHRASE_COACH.strong
        } else {
            // Smallest number of extra characters that reaches the "strong" bucket.
            for (let extra = 1; extra <= 64; extra++) {
                const bits = (length + extra) * bitsPerChar
                if (crackBucketIndex(bits) >= TP_CRACK_STRONG_INDEX) {
                    const template = extra === 1
                        ? TP_PASSPHRASE_COACH.add_char_one
                        : TP_PASSPHRASE_COACH.add_char_many.replace('%count%', String(extra))
                    tip = template.replace('%time%', crackLabel(bits))
                    break
                }
            }
        }

        renderPasswordCoaching(curBits, tip)
    }

    /**
     * Sync the passphrase options with the current folder's complexity rules.
     *
     * The user's last-used word count and capitalize choice (restored from
     * localStorage) are preserved; the folder rules only tighten them: the word
     * count is raised to the folder minimum when it is below it, and capitalize
     * is forced on when the folder requires it. Options below the folder minimum
     * are disabled in the selector.
     */
    function syncPassphraseOptionsWithComplexity() {
        const folderComplexity = store.get('teampassItem') ? (store.get('teampassItem').folderComplexity ?? 0) : 0
        const rules = TP_PASSPHRASE_RULES[folderComplexity] || TP_PASSPHRASE_RULES[0]
        const minWords = rules.minWords

        // Always disable options below the folder minimum
        $('#passphrase-word-count option').each(function() {
            $(this).prop('disabled', parseInt($(this).val(), 10) < minWords)
        })

        // Keep the user's last-used word count, only raised to the folder floor.
        const currentVal = parseInt($('#passphrase-word-count').val(), 10) || minWords
        if (currentVal < minWords) {
            $('#passphrase-word-count').val(String(minWords))
        }

        // A folder requiring uppercase forces it on; otherwise keep the user's choice.
        if (rules.capitalize) {
            $('#passphrase-capitalize').prop('checked', true).closest('label').addClass('active')
        }
    }

    /**
     * Returns the random-password preset for a complexity level (closest lower
     * preset when the level does not match exactly), mirroring the server.
     *
     * @param {number} level  Folder complexity (TP_PW_STRENGTH_* value).
     */
    function pwdPresetForComplexity(level) {
        let selected = TP_PWD_COMPLEXITY_PRESETS[0]
        Object.keys(TP_PWD_COMPLEXITY_PRESETS).forEach(function(k) {
            if (level >= parseInt(k, 10)) selected = TP_PWD_COMPLEXITY_PRESETS[k]
        })
        return selected
    }

    /**
     * Reflect the folder's complexity in the random-password options: the
     * character classes it requires are forced ON and locked (disabled), and
     * lengths below its minimum are disabled — so the selector matches what the
     * server will actually enforce instead of silently reverting the user's input.
     */
    function syncRandomOptionsWithComplexity() {
        const folderComplexity = store.get('teampassItem') ? (store.get('teampassItem').folderComplexity ?? 0) : 0
        const preset = pwdPresetForComplexity(folderComplexity)

        $.each({
            '#pwd-definition-lcl':     preset.lowercase,
            '#pwd-definition-ucl':     preset.uppercase,
            '#pwd-definition-numeric': preset.numbers,
            '#pwd-definition-symbols': preset.symbols,
        }, function(sel, required) {
            const $cb = $(sel)
            if (required) {
                $cb.prop('checked', true).prop('disabled', true)
                   .closest('label').addClass('active disabled')
            } else {
                $cb.prop('disabled', false).closest('label').removeClass('disabled')
            }
        })

        // Disable lengths below the folder minimum and raise the value if needed.
        $('#pwd-definition-size option').each(function() {
            $(this).prop('disabled', parseInt($(this).val(), 10) < preset.minLength)
        })
        if ((parseInt($('#pwd-definition-size').val(), 10) || 0) < preset.minLength) {
            $('#pwd-definition-size').val(String(preset.minLength))
        }
    }

    /**
     * Generate a BIP-39 passphrase into the item password field.
     */
    function generateItemPassphrase() {
        syncPassphraseOptionsWithComplexity()

        const wordCount = parseInt($('#passphrase-word-count').val(), 10) || 4
        const separator = $('#passphrase-separator').val()
        const capitalize = $('#passphrase-capitalize').prop('checked')

        const result = generateBip39Passphrase(wordCount, separator, capitalize)
        $('#form-item-password').val(result.passphrase).focus()

        syncItemPasswordComplexity(result.passphrase)
        passphraseCoaching(result.wordCount, result.hasSuffix)

        userDidAChange = true
        refreshItemFormUnsavedBadge()
        if (debugJavascript === true) console.log('Passphrase generated: ' + result.passphrase)
    }

    // -------------------------------------------------------------------------
    // Generator mode (random vs passphrase) — drives which options panel shows
    // and what the single generate button produces.
    // -------------------------------------------------------------------------

    /**
     * Returns the active generator mode ('random' or 'passphrase').
     */
    function currentGeneratorMode() {
        return $('#form-item-generator-mode label.active').data('mode') || 'random'
    }

    /**
     * Show only the options panel matching the given mode.
     *
     * @param {string} mode  'random' or 'passphrase'.
     */
    function showGeneratorOptions(mode) {
        const isPassphrase = mode === 'passphrase'
        $('#form-item-password-options').toggleClass('hidden', isPassphrase)
        $('#form-item-passphrase-options').toggleClass('hidden', !isPassphrase)
        if (isPassphrase) {
            syncPassphraseOptionsWithComplexity()
        } else {
            syncRandomOptionsWithComplexity()
        }
    }

    /**
     * Apply a mode to both the toggle buttons and the visible options panel.
     *
     * @param {string} mode  'random' or 'passphrase'.
     */
    function applyGeneratorMode(mode) {
        $('#form-item-generator-mode label').each(function() {
            const active = $(this).data('mode') === mode
            // Selected mode: solid primary button. Unselected: muted outline.
            // Keeps the visible panel, the .active class and the button colour
            // always in sync (currentGeneratorMode() reads label.active).
            $(this).toggleClass('active btn-primary', active)
                   .toggleClass('btn-outline-secondary', !active)
            $(this).find('input[type=radio]').prop('checked', active)
        })
        showGeneratorOptions(mode)
    }

    /**
     * Generate a secret into the item password field for the given mode.
     *
     * @param {string} mode  'random' or 'passphrase'.
     */
    function generateInMode(mode) {
        if (mode === 'passphrase') {
            generateItemPassphrase()
        } else {
            generateRandomPasswordFor('form-item-password')
        }
    }

    // Pick a mode: swap the options panel, remember it, and generate right away
    // so the field, the strength bar and the coaching always match the mode.
    // Bound on the radio 'change' (fires exactly once) rather than the label
    // 'click' (label-wrapped radios fire click twice, which desynced the
    // .active class from the shown panel and made Generate use the wrong mode).
    $('#form-item-generator-mode input[type=radio]').on('change', function() {
        const mode = $(this).closest('label').data('mode')
        applyGeneratorMode(mode)
        try { localStorage.setItem('tp_generator_mode', mode) } catch (_) {}
        generateInMode(mode)
    })

    // Single generate button: dispatches to the active mode.
    $('#item-button-generate').click(function() {
        generateInMode(currentGeneratorMode())
    })

    // Manual edits invalidate the generated-passphrase coaching (programmatic
    // .val() does not fire 'input', so the generator's coaching is preserved).
    $('#form-item-password').on('input', function() {
        $('#form-item-password-coach').empty()
    })

    // -------------------------------------------------------------------------
    // Persist generator options in localStorage
    // -------------------------------------------------------------------------

    /**
     * Save password generator options to localStorage and regenerate the
     * password so the result always reflects the current settings.
     */
    $('#pwd-definition-size, .password-definition').on('change', function() {
        try {
            localStorage.setItem('tp_pwd_gen_opts', JSON.stringify({
                size:    $('#pwd-definition-size').val(),
                lcl:     $('#pwd-definition-lcl').prop('checked'),
                ucl:     $('#pwd-definition-ucl').prop('checked'),
                numeric: $('#pwd-definition-numeric').prop('checked'),
                symbols: $('#pwd-definition-symbols').prop('checked'),
                secure:  $('#pwd-definition-secure').prop('checked'),
            }))
        } catch (_) {}
        generateRandomPasswordFor('form-item-password')
    })

    /**
     * Save all passphrase options to localStorage and regenerate on any
     * passphrase option change (word count, separator, capitalize). The saved
     * values are the user's last-used preferences and are restored on the next
     * page load; folder complexity only tightens them (raises the word count to
     * the folder minimum, forces capitalize when required).
     */
    $('#passphrase-word-count, #passphrase-separator, #passphrase-capitalize').on('change', function() {
        try {
            localStorage.setItem('tp_passphrase_gen_opts', JSON.stringify({
                wordCount:  $('#passphrase-word-count').val(),
                separator:  $('#passphrase-separator').val(),
                capitalize: $('#passphrase-capitalize').prop('checked'),
            }))
        } catch (_) {}
        generateItemPassphrase()
    })

    /**
     * Load generator options from localStorage on page load.
     * - Password generator: all options restored (size, character types).
     * - Passphrase generator: word count, separator and capitalize restored;
     *   folder complexity only tightens them via syncPassphraseOptionsWithComplexity().
     */
    ;(function loadGeneratorOptionsFromStorage() {
        try {
            const pwdOpts = JSON.parse(localStorage.getItem('tp_pwd_gen_opts') || 'null')
            if (pwdOpts) {
                if (pwdOpts.size) $('#pwd-definition-size').val(pwdOpts.size)
                $.each({
                    '#pwd-definition-lcl':     pwdOpts.lcl,
                    '#pwd-definition-ucl':     pwdOpts.ucl,
                    '#pwd-definition-numeric': pwdOpts.numeric,
                    '#pwd-definition-symbols': pwdOpts.symbols,
                    '#pwd-definition-secure':  pwdOpts.secure,
                }, function(sel, checked) {
                    $(sel).prop('checked', !!checked).closest('label').toggleClass('active', !!checked)
                })
            }
        } catch (_) {}

        try {
            const ppOpts = JSON.parse(localStorage.getItem('tp_passphrase_gen_opts') || 'null')
            if (ppOpts) {
                if (ppOpts.separator !== undefined) {
                    $('#passphrase-separator').val(ppOpts.separator)
                }
                if (ppOpts.wordCount !== undefined) {
                    $('#passphrase-word-count').val(String(ppOpts.wordCount))
                }
                if (ppOpts.capitalize !== undefined) {
                    $('#passphrase-capitalize').prop('checked', !!ppOpts.capitalize)
                        .closest('label').toggleClass('active', !!ppOpts.capitalize)
                }
            }
        } catch (_) {}

        try {
            applyGeneratorMode(localStorage.getItem('tp_generator_mode') || 'random')
        } catch (_) {}
    })()

    /**
     * On tag badge click, launch the search query
     */
    function searchItemsWithTags(criteria) {
        if (criteria !== '') {
            closeItemDetailsCard();

            $('#find_items').val(criteria);

            searchItems(criteria);
        }
    }
    $(document).on('click', '#card-item-tags .card-item-tag', function() {
        searchItemsWithTags(this.getAttribute('data-tag') || '');
    });

    /**
     * Checks if string is base64 encoded
     *
     * @return bool
     */
    function isBase64(str) {
        try {
            return btoa(atob(str)) == str;
        } catch (err) {
            return false;
        }
    }

    /**
     * Scroll back to previous vertical position
     *
     * @return void
     */
    function scrollBackToPosition() {
        // Scroll back to position
        if (store.get('teampassApplication').tempScrollTop > 0) {
            window.scrollTo({
                top: store.get('teampassApplication').tempScrollTop
            });
        }
    }


    function prepareFolderDragNDrop()
    {
        $('.is-draggable').draggable({
            handle: '.dragndrop',
            cursor: 'move',
            cursorAt: {
                top: -5,
                left: -5
            },
            opacity: 0.8,
            appendTo: 'body',
            stop: function(event, ui) {
                $(this).removeClass('bg-warning');
            },
            start: function(event, ui) {
                $(this).addClass('bg-warning');
            },
            helper: function(event) {
                return $('<div>')
                            .addClass('bg-gray p-2 font-weight-light')
                            .text($(this).find('.list-item-row-description').text());
            }
        });
        $('.folder').droppable({
            hoverClass: 'bg-warning',
            tolerance: 'pointer',
            drop: async function(event, ui) {
                // Check if same folder
                if (parseInt($(this).attr('id').substring(4)) === parseInt(ui.draggable.data('item-tree-id'))) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('error_not_allowed_to'); ?>',
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return false;
                }

                // Block move if item is currently being edited by another user
                if (window.tpLockedItems && window.tpLockedItems[ui.draggable.data('item-id')]) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('error_item_currently_being_updated'); ?>',
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return false;
                }

                // Block move if item is currently open in the detail panel (being read or edited)
                const $detailContainer = $('#items-details-container');
                if (!$detailContainer.hasClass('hidden') &&
                    parseInt($detailContainer.data('id')) === parseInt(ui.draggable.data('item-id'))) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('error_item_currently_being_updated'); ?>',
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return false;
                }

                const destinationFolderId = $(this).attr('id').substring(4);
                if (ui.draggable.data('renewal-move-pending')) return;
                ui.draggable.data('renewal-move-pending', true);
                if (!await tpRenewal.confirmMove(destinationFolderId, [ui.draggable.data('item-id')])) {
                    ui.draggable.removeData('renewal-move-pending');
                    return;
                }

                // Warn user that it starts
                toastr.info(
                    '<i class="fa-solid fa-circle-notch fa-spin fa-2x"></i><?php echo $lang->get('please_wait'); ?>'
                );

                // Hide helper
                ui.draggable.addClass('hidden');

                //move item
                var data = {
                    'item_id': ui.draggable.data('item-id'),
                    'folder_id': destinationFolderId
                }
                $.post(
                    'sources/items.queries.php', {
                        type: 'move_item',
                        data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        //decrypt data
                        data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'move_item');

                        if (debugJavascript === true) console.log(data)

                        if (data.error === true) {
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                            ui.draggable.removeClass('hidden');
                            return false;
                        }
                        
                        //increment / decrement number of items in folders
                        $('#itcount_' + data.from_folder).text(refreshFolderCounters($('#itcount_' + data.from_folder).text(), 'decrement'));
                        $('#itcount_' + data.to_folder).text(refreshFolderCounters($('#itcount_' + data.to_folder).text(), 'increment'));

                        toastr.remove();
                        toastr.success(
                            '<?php echo $lang->get('done'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                    }
                ).fail(function() {
                    toastr.remove();
                    toastr.error(
                        <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        '', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    ui.draggable.removeClass('hidden');
                }).always(function() {
                    ui.draggable.removeData('renewal-move-pending');
                });
            }
        });
    }

    /**
     * Permits to refresh the folder counters when performing an item drag and drop
     */
    function refreshFolderCounters(counter, operation)
    {
        var splitCounter = counter.split('/');
        if (splitCounter.length <= 3) {
            if (operation === 'increment') {
                splitCounter[0]++;
                if (splitCounter.length === 3) {
                    splitCounter[1]++;
                }
            } else {
                splitCounter[0]--;
                if (splitCounter.length === 3) {
                    splitCounter[1]--;
                }
            }
        }
        
        return splitCounter.join('/');
    }

    function clearPendingItemDetailsFallback()
    {
        if (pendingItemDetailsFallback !== null) {
            window.clearTimeout(pendingItemDetailsFallback);
            pendingItemDetailsFallback = null;
        }
    }

    function reloadItemDetailsAfterSave(itemId, encryptionTaskCreated)
    {
        var normalizedItemId = parseInt(itemId, 10);
        var websocketExpected = parseInt(websocketEnabledForItems, 10) === 1;

        clearPendingItemDetailsFallback();

        if (isNaN(normalizedItemId) === true || normalizedItemId <= 0) {
            return;
        }

        if (encryptionTaskCreated !== true || websocketExpected === false) {
            Details(normalizedItemId, 'show', true);
            return;
        }

        pendingItemDetailsFallback = window.setTimeout(function() {
            pendingItemDetailsFallback = null;

            if ($('#items-details-container .delete-after-usage').length > 0) {
                Details(normalizedItemId, 'show', true);
            }
        }, itemDetailsFallbackDelay);
    }

    $(document).ready(function() {
        let saveInProgress = false;

        // Hide/show list of subfolders
        //$('#table_teampass_subfolders_list').toggleClass('hidden', store.get('teampassUser').show_subfolders !== 1);

        /**
         * Save the item form once, committing the field being typed in first: its native
         * 'change' only fires on blur, and userDidAChange depends on it.
         */
        function saveItemFormFromKeyboard() {
            if (saveInProgress) {
                return;
            }
            saveInProgress = true;
            if (document.activeElement && $(document.activeElement).closest('#form-item').length > 0) {
                document.activeElement.blur();
            }
            $('#form-item-button-save').click();
            setTimeout(() => { saveInProgress = false; }, 1000);
        }

        // Prevent Enter key from propagating in label and password fields and do single save
        // Enter triggers save in these:
        $('#form-item-label, #form-item-password').on('keydown keyup keypress', function(e) {
            if ((e.key === 'Enter' || e.which === 13)) {
                e.preventDefault();
                e.stopPropagation();
                if (e.type === 'keydown') {
                    saveItemFormFromKeyboard();
                }
                return false;
            }
        });

        // Ctrl+S (Cmd+S on macOS) saves the item form while it is open
        $(document).on('keydown', function(e) {
            if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey
                && (e.key === 's' || e.key === 'S')
                && $('.form-item').hasClass('hidden') === false
            ) {
                e.preventDefault();
                saveItemFormFromKeyboard();
            }
        });

        // Enter does nothing in these:
        $('#form-item-login, #form-item-email, #form-item-url').on('keydown keyup keypress', function(e) {
            if ((e.key === 'Enter' || e.which === 13)) {
                e.preventDefault();
                e.stopPropagation();
                return false;
            }
        });
        // Event listener for path elems
        $(document).on('click', '.path-elem', function() {
            // Read folder id
            let folder_id = $(this).data('id');

            // Only if valid id
            if (!isNaN(folder_id)) {
                // Close any open item detail/edit form before navigating to the new folder
                closeItemDetailsCard();

                // Prevent duplicate ListerItems via the select_node.jstree event handler
                startedItemsListQuery = true;

                // List items on folder
                ListerItems(folder_id, '', 0, 0, true);

                // Update jstree selection
                $('#jstree').jstree('deselect_all');
                $('#jstree').jstree('select_node', '#li_' + folder_id);
            }
        });

        // WebSocket: Expose item details refresh for real-time updates
        window.refreshItemDetails = function(itemId, isCurrent) {
            clearPendingItemDetailsFallback();
            Details(itemId, 'show', true, isCurrent);
        };

        window.refreshOpenFolderItem = function(folderId, viewIsCurrent) {
            const details = itemDetailsState;
            const viewIsOpen = () => !$('.form-item').hasClass('hidden') || !$('#items-details-container').hasClass('hidden');
            if (!details || details.folderId !== folderId || !details.itemId || !viewIsOpen()) return;
            const itemId = details.itemId;
            $.post('sources/items.queries.php', {
                type: 'refreshItemAttachments',
                id: itemId,
                key: '<?php echo $session->get('key'); ?>'
            }, function(response) {
                if (!viewIsCurrent() || details !== itemDetailsState || !viewIsOpen()) {
                    return;
                }
                const data = decodeQueryReturn(response, '<?php echo $session->get('key'); ?>',
                    'items.queries.php', 'refreshItemAttachments');
                if (data?.view_unavailable === true) {
                    closeItemDetailsCard(true);
                    toastr.warning(<?php echo json_encode($lang->get('ws_item_unavailable'), JSON_HEX_TAG); ?>);
                    return;
                }
                if (!data || data.error) {
                    return;
                }
                const editing = !$('.form-item').hasClass('hidden');
                const revision = editing ? store.get('teampassItem')?.edition_revision : details.revision;
                if (typeof data.item_revision === 'string' &&
                    ((typeof revision === 'string' && revision !== data.item_revision) ||
                        (!editing && details.loading && revision === undefined))) {
                    if (editing) {
                        toastr.warning(<?php echo json_encode($lang->get('ws_item_draft_conflict'), JSON_HEX_TAG); ?>,
                            '', {timeOut: 0, closeButton: true});
                    } else {
                        window.refreshItemDetails(itemId, viewIsCurrent);
                    }
                    return;
                }
                if (editing) return;
                renderItemAttachmentCards(itemId, Array.isArray(data?.attachments) ? data.attachments : []);
                refreshItemViewJumps();
            });
        };

        // WebSocket: Expose refresh function for real-time updates
        window.refreshVisibleItems = refreshVisibleItems;

        // WebSocket: Listen for refresh events
        $(document).on('teampass:items:refresh', function() {
            window.refreshVisibleItems();
        });

        // WebSocket: Expose tree refresh function without bypassing the real helper logic.
        const tpRefreshTreeHandler = refreshTree;
        window.refreshTree = function(node_to_select = '', do_refresh = true, refresh_visible_folders = true) {
            return tpRefreshTreeHandler(node_to_select, do_refresh, refresh_visible_folders);
        };

        // WebSocket: Expose visible folders refresh function
        window.refreshVisibleFolders = function(forceRefreshCache) {
            internalRefreshVisibleFolders(forceRefreshCache);
        };

        $(document).on('teampass:folders:refresh', function() {
            const currentFolder = store.get('teampassApplication')
                ? (store.get('teampassApplication').itemsListFolderId || store.get('teampassApplication').selectedFolder || '')
                : '';
            window.refreshTree(currentFolder, true, true);
        });

        // WebSocket: Handle role permission changes
        // Refreshes session rights via AJAX, then forces jstree rebuild
        $(document).on('teampass:permissions:refresh', function() {
            // Force tree.php to bypass its cache on next call
            store.update('teampassApplication', function(teampassApplication) {
                teampassApplication.jstreeForceRefresh = 1;
            });

            // Clear client-side tree/folders cache
            try {
                localStorage.removeItem('tp_tree_version');
                localStorage.removeItem('tp_tree_data');
                localStorage.removeItem('tp_folders_version');
            } catch(e) {}

            // AJAX call to items.queries.php goes through core.php
            // which recalculates identifyUserRights() from DB
            $.post(
                'sources/items.queries.php', {
                    type: 'refresh_visible_folders',
                    data: prepareExchangedData(JSON.stringify({'force_refresh_cache': true}), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>', 'items.queries.php', 'refresh_visible_folders');
                    if (typeof data !== 'undefined' && data.error !== true) {
                        // Update folder select elements
                        var html_visible = '';
                        if (typeof data.html_json !== 'undefined' && typeof data.html_json.folders !== 'undefined') {
                            var foldersArray = Array.isArray(data.html_json.folders) ? data.html_json.folders : [data.html_json.folders];
                            if (data.html_json.can_create_root_folder === 1) {
                                html_visible = '<option value="0"><?php echo $lang->get('root'); ?></option>';
                            }
                            $.each(foldersArray, function(i, value) {
                                html_visible += '<option value="' + value.id + '"' +
                                    ((value.disabled === 1) ? ' disabled="disabled"' : '') +
                                    ' data-parent-id="' + value.parent_id + '">' +
                                    '&nbsp;'.repeat(value.level) +
                                    htmlEncode(value.title) + (value.path !== '' ? ' [' + htmlEncode(value.path) + ']' : '') + '</option>';
                            });
                            $('#form-item-folder, #form-item-copy-destination, #form-folder-add-parent,' +
                                    '#form-folder-delete-selection, #form-folder-copy-source, #form-folder-copy-destination')
                                .find('option').remove().end()
                                .append(html_visible);
                            store.update('teampassUser', function(teampassUser) {
                                teampassUser.folders = html_visible;
                            });
                        }

                        // Now refresh jstree with force_refresh=1
                        $('#jstree').jstree('refresh');
                        $('#jstree').one('refresh.jstree', function() {
                            store.update('teampassApplication', function(teampassApplication) {
                                teampassApplication.jstreeForceRefresh = 0;
                            });
                            toastr.remove();
                        });
                    }
                }
            );
        });
    });

    // -------------------------------------------------------
    // HIBP (HaveIBeenPwned) helpers
    // -------------------------------------------------------

    /**
     * Render the HIBP badge next to the item title.
     * status: 0=unknown, 1=safe, 2=pwned
     */
    function _showHibpBadge(status, count) {
        let html = ''
        if (status === 2) {
            html = '<span class="badge badge-warning"><i class="fas fa-unlock-keyhole mr-1 infotip" title="' + '<?php echo addslashes($lang->get('hibp_pwned')); ?>'.replace('%s', count) + '"></i></span>';
            $('#item-hibp-badge')
                .html(html)
                .removeClass('hidden');
            return;
        }
        
        $('#item-hibp-badge').html(html).addClass('hidden');        
    }

    /**
     * Trigger an async HIBP password check for the given item.
     * Updates the badge on success; silent on network error.
     */
    function _triggerHibpCheck(itemId) {
        $.post(
            'sources/items.queries.php',
            {
                type: 'check_hibp_password',
                id: itemId,
                key: '<?php echo $session->get('key'); ?>'
            },
            function(resp) {
                try {
                    const data = prepareExchangedData(resp, 'decode', '<?php echo $session->get('key'); ?>')
                    if (!data.error && data.status !== 'error' && data.status !== 'disabled') {
                        _showHibpBadge(data.status === 'pwned' ? 2 : 1, data.count || 0)
                    }
                } catch (e) {
                    // Silent failure — no badge update on error
                }
            }
        )
    }

    // Open deep links after the item page state has been initialized.
    if (showItemOnPageLoad === true) {
        // Display item details (or jump straight to edit for an F8 "Fix it now" deep-link)
        $.when(
            Details(itemIdToShow, itemActionOnLoad, true)
        ).then(function() {
            // Force previous view to Tree folders
            store.update(
                'teampassUser',
                function(teampassUser) {
                    teampassUser.previousView = '#folders-tree-card';
                }
            );
        });
    }
</script>
