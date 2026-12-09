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
 * @file      users.js.php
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

// Load functions
require_once __DIR__.'/../sources/main.functions.php';

// init
loadClasses();
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

if ($session->get('key') === null) {
    die('Hacking attempt...');
}

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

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
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('users') === false) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}
?>


<script type='text/javascript'>
    //<![CDATA[
    // Initialization
    var userDidAChange = false,
        userTemporaryCode = '',
        userClipboard,
        ProcessInProgress = false,
        debugJavascript = false,
        allFolderData = [];

    // Prepare tooltips
    $('.infotip').tooltip();

    // Prepare Select2
    $('.select2').select2({
        language: '<?php echo $session->get('user-language_code'); ?>'
    });

    // Prepare iCheck format for checkboxes
    $('input[type="checkbox"].flat-blue, input[type="radio"].flat-blue').iCheck({
        radioClass: 'iradio_flat-blue',
        checkboxClass: 'icheckbox_flat-blue',
    });
    $('#form-create-special-folder').iCheck('disable');

    // Prevent submit on button
    $('.btn-no-click')
        .click(function(e) {
            e.preventDefault();
    });

    var loadingToast = null;

    function setFormUserAvatar(avatarUrl) {
        const hasCustomAvatar = typeof avatarUrl === 'string' && avatarUrl !== '';

        if (hasCustomAvatar === true) {
            $('#form-user-avatar-img').attr('src', avatarUrl);
            $('#form-user-avatar-wrapper').removeClass('hidden');
        } else {
            $('#form-user-avatar-img').attr('src', './assets/images/photo.jpg');
            $('#form-user-avatar-wrapper').addClass('hidden');
        }
    }

    /**
     * Filter a directory synchronization table using the identity fields already loaded.
     *
     * @param {string} directory LDAP or OAuth2 selector prefix.
     * @return void
     */
    function filterDirectoryUsersTable(directory) {
        const searchValue = ($('#' + directory + '-users-search').val() || '').toString()
        const criteria = searchValue.trim().toLowerCase()
        const $rows = $('#row-' + directory + '-body .' + directory + '-user-row')
        let visibleRows = 0

        $rows.each((index, row) => {
            const searchableIdentity = ($(row).attr('data-search') || '').toLowerCase()
            const isVisible = criteria === '' || searchableIdentity.indexOf(criteria) !== -1

            $(row).toggleClass('hidden', isVisible === false)
            if (isVisible === true) {
                visibleRows++
            }
        })

        $('#' + directory + '-users-search-clear').prop('disabled', searchValue === '')
        $('#' + directory + '-users-search-no-results').toggleClass(
            'hidden',
            criteria === '' || visibleRows > 0 || $rows.length === 0
        )
    }

    ['ldap', 'oauth2'].forEach(directory => {
        const input = '#' + directory + '-users-search'
        $(document).on('input', input, () => filterDirectoryUsersTable(directory))
        $(document).on('click', input + '-clear', () => {
            $(input).val('').trigger('input').focus()
        })
    })

    let oauth2UsersRequest;
    $(document).on('change', '#oauth2-users-filters input[type="checkbox"]', refreshListUsersOAuth2);

    //Launch the datatables pluggin
    var oTable = $('#table-users').DataTable({
        'paging': true,
        'searching': true,
        'order': [
            [1, 'asc']
        ],
        'info': true,
        'processing': false,
        'serverSide': true,
        'responsive': false,
        'select': false,
        'stateSave': true,
        'autoWidth': true,
        'ajax': {
            url: '<?php echo $SETTINGS['cpassman_url']; ?>/sources/users.datatable.php',
            // POST: the column definitions make a GET query string long enough to be refused
            // with a 403 by reverse proxies that cap the URI length.
            type: 'POST',
            error: function(d) {
                loadingToast.remove();
                toastr.error("<?php echo $lang->get('users_fetch_error'); ?>", '', {timeOut: 5000, progressBar: true, extendedCloseButton: true});
            }
        },
        'language': {
            'url': '<?php echo $SETTINGS['cpassman_url']; ?>/includes/language/datatables.<?php echo $session->get('user-language'); ?>.txt'
        },
        'columns': [{
                'width': '80px',
                className: 'details-control',
                'render': function(data, type, row, meta) {
                    const fullName = htmlEncode($(data).attr('data-fullname') || '')
                    return '<div class="group-btn btn-user-action">' +
                        '' +
                        '<button type="button" class="btn btn-info dropdown-toggle" data-toggle="dropdown"><i class="fa-solid fa-cog"></i>&nbsp;' +
                        '</button>' +
                        '<ul class="dropdown-menu" role="menu">' +
                        ($(data).data('auth-type') === 'local' ?
                            '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-action="new-password"><i class="fa-solid fa-lock mr-2"></i><?php echo $lang->get('change_login_password'); ?></li>' :
                            ''
                        ) +
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-action="edit"><i class="fa-solid fa-pen mr-2"></i><?php echo $lang->get('edit'); ?></li>' +
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-fullname="' + fullName + '" data-action="reset-antibruteforce"><i class="fa-solid fa-lock mr-2"></i><?php echo $lang->get('bruteforce_reset_account'); ?></li>' +
                        ($(data).data('auth-type') === 'oauth2' ?
                            '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-action="oauth2-identity-reset"><i class="fa-solid fa-link-slash mr-2"></i><?php echo $lang->get('oauth2_identity_reset'); ?></li>'
                            : '') +
                        ($(data).data('auth-type') !== 'local' ?
                            '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-fullname="' + fullName + '" data-action="new-enc-code"><i class="fa-solid fa-key mr-2"></i><?php echo $lang->get('generate_new_keys'); ?></li>'
                            : '') +
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') +
                        '" data-fullname="' + fullName +
                        '" data-action="logs"><i class="fa-solid fa-newspaper mr-2" aria-hidden="true"></i>' +
                        htmlEncode(<?php echo json_encode($lang->get('see_logs'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>) +
                        '</li>' +
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-action="qrcode"><i class="fa-solid fa-qrcode mr-2"></i><?php echo $lang->get('user_ga_code'); ?></li>' +
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-fullname="' + fullName + '"data-action="visible-folders"><i class="fa-solid fa-sitemap mr-2"></i><?php echo $lang->get('user_folders_rights'); ?></li>' +
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-fullname="' + fullName + '"data-action="disable-user"><i class="fa-solid fa-user-slash text-warning mr-2" disabled></i><?php echo $lang->get('disable_enable'); ?></li>' +
                        <?php echo (int) ($SETTINGS['webauthn_login_mode'] ?? 0) !== 0 ? "'<li class=\"dropdown-item pointer tp-action\" data-id=\"' + \$(data).data('id') + '\" data-fullname=\"' + fullName + '\" data-action=\"webauthn-login\"><i class=\"fa-solid fa-fingerprint mr-2\"></i>" . $lang->get('webauthn_login_passkeys') . "</li>' +" : ''; ?>
                        <?php echo (int) ($SETTINGS['leaver_risk_enabled'] ?? 0) === 1 ? "'<li class=\"dropdown-item pointer tp-action\" data-id=\"' + \$(data).data('id') + '\" data-fullname=\"' + fullName + '\" data-action=\"leaver-risk\"><i class=\"fa-solid fa-person-walking-arrow-right text-warning mr-2\"></i>" . $lang->get('leaver_risk') . "</li>' +" : ''; ?>
                        '<li class="dropdown-item pointer tp-action" data-id="' + $(data).data('id') + '" data-fullname="' + fullName + '"data-action="delete-user"><i class="fa-solid fa-user-minus text-danger mr-2" disabled></i><?php echo $lang->get('delete'); ?></li>' +
                        '</ul>' +
                        '</div>';
                }
            },
            {
                className: 'dt-body-left'
            },
            {
                className: 'dt-body-left'
            },
            {
                className: 'dt-body-left'
            },
            {
                className: 'dt-body-left'
            },
            {
                className: 'dt-body-left'
            },
            {
                'width': '70px',
                className: 'dt-body-center'
            },
            {
                'width': '70px',
                className: 'dt-body-center'
            },
            {
                'width': '70px',
                className: 'dt-body-center'
            }
        ],
        'preDrawCallback': function() {
            loadingToast = toastr.info(
                '<?php echo $lang->get('loading'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i><span class="close-toastr-progress"></span>',
                ''
            );
        },
        'drawCallback': function() {
            // Tooltips
            $('.infotip').tooltip();

            // Remove progress toast
            $('.toast').remove();

            // Decorate users list with LDAP/AD account status icons
            scheduleDecorateUsersLdapStatus();
        },
    });

    // ---------------------------------------------------------------------
    // LDAP/AD account status icons on main Users list
    // ---------------------------------------------------------------------
    var tpLdapStatusCache = {};
    var tpLdapStatusDebounceTimer = null;
    var tpLdapStatusRequestInFlight = false;

    function scheduleDecorateUsersLdapStatus() {
        // LDAP enabled?
        if (parseInt(<?php echo (int) $SETTINGS['ldap_mode']; ?>) !== 1) {
            return;
        }
        if (tpLdapStatusDebounceTimer !== null) {
            clearTimeout(tpLdapStatusDebounceTimer);
        }
        tpLdapStatusDebounceTimer = setTimeout(function() {
            decorateUsersLdapStatus();
        }, 250);
    }

    function decorateUsersLdapStatus() {
        if (tpLdapStatusRequestInFlight === true) {
            // Let the current request finish; next draw will re-trigger.
            return;
        }

        // Collect visible TeamPass user IDs from the current datatable page
        var userIds = [];
        $('#table-users tbody tr').each(function() {
            var id = $(this).find('.tp-action[data-id]').first().data('id');
            if (id !== undefined && id !== null && id !== '') {
                userIds.push(parseInt(id, 10));
            }
        });

        // Unique
        userIds = userIds.filter(function(v, i, a) { return a.indexOf(v) === i; });

        if (userIds.length === 0) {
            return;
        }

        // Apply cached statuses immediately
        userIds.forEach(function(uid) {
            if (tpLdapStatusCache[uid] !== undefined) {
                applyLdapStatusIcons(uid, tpLdapStatusCache[uid]);
            }
        });

        // Query only missing ones
        var missing = userIds.filter(function(uid) { return tpLdapStatusCache[uid] === undefined; });
        if (missing.length === 0) {
            return;
        }

        tpLdapStatusRequestInFlight = true;

        const data_to_send = {
            'user_ids': missing,
        };

        $.post(
            'sources/users.queries.php',
            {
                type: 'get_ldap_status_for_user_ids',
                data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                tpLdapStatusRequestInFlight = false;
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                if (data.error === true || data.statuses === undefined) {
                    // Silent fail: LDAP may be unreachable, no need to spam toasts on each draw.
                    return;
                }

                Object.keys(data.statuses).forEach(function(k) {
                    var uid = parseInt(k, 10);
                    tpLdapStatusCache[uid] = data.statuses[k];
                    applyLdapStatusIcons(uid, data.statuses[k]);
                });

                // Tooltips
                $('.infotip').tooltip();
            }
        ).fail(function() {
            tpLdapStatusRequestInFlight = false;
        });
    }

    function applyLdapStatusIcons(userId, status) {
        // Remove existing icons to avoid duplicates on redraw
        $('#user-ldap-disabled-' + userId).remove();
        $('#user-ldap-expired-' + userId).remove();
        $('#user-ldap-missing-' + userId).remove();

        var $login = $('#user-login-' + userId);
        if ($login.length === 0) {
            return;
        }

        if (status === null || status === undefined) {
            return;
        }

        // Not found in LDAP/AD
        if (status.ldapAccountMissing !== null && parseInt(status.ldapAccountMissing, 10) === 1) {
            $login.before(
                '<i class="fa-solid fa-user-xmark infotip text-muted mr-2" ' +
                'title="<?php echo addslashes($lang->get('ldap_account_not_found')); ?>" ' +
                'id="user-ldap-missing-' + userId + '"></i>'
            );
            return;
        }

        // Disabled in LDAP/AD
        if (status.ldapAccountDisabled !== null && parseInt(status.ldapAccountDisabled, 10) === 1) {
            $login.before(
                '<i class="fa-solid fa-user-slash infotip text-danger mr-2" ' +
                'title="<?php echo addslashes($lang->get('ldap_account_disabled')); ?>" ' +
                'id="user-ldap-disabled-' + userId + '"></i>'
            );
        }

        // Expired in LDAP/AD
        if (status.ldapAccountExpired !== null && parseInt(status.ldapAccountExpired, 10) === 1) {
            var expiresHint = '';
            if (status.ldapAccountExpiresAt !== undefined && status.ldapAccountExpiresAt !== null) {
                var d = new Date(parseInt(status.ldapAccountExpiresAt, 10) * 1000);
                expiresHint = ' - ' + d.toLocaleDateString();
            }
            $login.before(
                '<i class="fa-solid fa-hourglass-end infotip text-warning mr-2" ' +
                'title="<?php echo addslashes($lang->get('ldap_account_expired')); ?>' + expiresHint + '" ' +
                'id="user-ldap-expired-' + userId + '"></i>'
            );
        }
    }



    // The OAuth2 filters are Bootstrap switches and use the native change event.
    $('input[type="checkbox"]').not('#oauth2-users-filters input').iCheck({
        checkboxClass: 'icheckbox_flat-blue',
        radioClass: 'iradio_flat-blue'
    });
    $('#form-email').change(function() {
        //extract domain from email
        var domain = $(this).val().split('@')[1];
        if (domain === undefined) {
            return false;
        }
        domain = domain.toLowerCase()

        //check if domain exists
        $.post("sources/users.queries.php", {
                type: "check_domain",
                domain: domain
            },
            function(data) {
                data = $.parseJSON(data);
                if (debugJavascript === true) console.log(data);

                $("#new_folder_role_domain").attr("disabled", "disabled");
                if (data.folder === 'not_exists' && data.role === 'not_exists' && domain !== '') {
                    $('#form-create-special-folder').iCheck('enable');
                    $('#form-special-folder').val(domain);
                } else {
                    $('#form-create-special-folder').iCheck('disable');
                    $('#form-special-folder').val('');
                }
            }
        );
    });



    /**
     * 
     */
    // Fires when user click on button SEND
    $(document).on('click', '#warningModalButtonClose', function() {
        // check if uform is the one expected
        if ($('#warningModal-button-user-pwd').length === 0) {
            return false;
        } 
        if (debugJavascript === true) console.log('Closing warning dialog')
        toastr.remove();
        $('#warningModal').modal('hide');

        // Fianlize UI
        // clear form fields
        $(".clear-me").val('');
        $('.select2').val('').change();
        //$('#privilege-user').iCheck('check');
        $('.form-check-input')
            .iCheck('disable')
            .iCheck('uncheck');

        // refresh table content
        oTable.ajax.reload();

        // Show list of users
        //$('#row-form').addClass('hidden');
        //$('#header-menu').removeClass('hidden');
    });


    /**
     * 
     */
    // Fires when user click on button SEND
    $(document).on('click', '#warningModalButtonAction', function() {
        // check if uform is the one expected
        if ($('#warningModal-button-user-pwd').length === 0) {
            return false;
        } 
        //console.log('send email for '+store.get('teampassUser').admin_new_user_temporary_encryption_code)
        //console.log(store.get('teampassUser'))
        //console.log(store.get('teampassApplication'))

        showModalDialogBox(
            '#warningModal',
            '<i class="fa-solid fa-user-shield fa-lg warning mr-2"></i><?php echo $lang->get('caution'); ?>',
            '<?php echo $lang->get('sending_email_message'); ?>',
            '',
            '',
            true,
            false,
            false
        );

        // Prepare data
        if (store.get('teampassApplication').formUserAction === "add_new_user") {
            // Only the template identifier travels: the subject and the body are
            // resolved server-side, in the recipient's language.
            var data = {
                'receipt': $('#form-email').val(),
                'template': 'new_user_credentials',
                'pre_replace' : {
                    '#login#' : store.get('teampassUser').admin_new_user_login,
                    '#password#' : store.get('teampassUser').admin_new_user_password,
                }
            }
        }

        // Launch action
        $.post(
            'sources/main.queries.php', {
                type: 'mail_me',
                type_category: 'action_mail',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                //console.log(data);

                if (data.error !== false) {
                    $('#warningModal').modal('hide');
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
                    // Fianlize UI
                    // clear form fields
                    $(".clear-me").val('');
                    $('.select2').val('').change();
                    //$('#privilege-user').iCheck('check');
                    $('.form-check-input')
                        .iCheck('disable')
                        .iCheck('uncheck');

                    // Show list of users
                    $('#row-form').addClass('hidden');
                    $('#header-menu').removeClass('hidden');

                    // Hide dialogbox
                    $('#warningModal').modal('hide');

                    // Inform user
                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );

                    // change the user status to ready to use
                    data = {
                        'user_id': store.get('teampassUser').admin_new_user_id,
                    }

                    $.post(
                        'sources/main.queries.php', {
                            type: 'user_is_ready',
                            type_category: 'action_user',
                            data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                            key: '<?php echo $session->get('key'); ?>'
                        },
                        function(data) {
                            if (debugJavascript === true) console.log('User has been created');

                            // refresh table content
                            oTable.ajax.reload();

                            // Remove action from store
                            if (debugJavascript === true) console.log('Clear Store variables')
                            store.update(
                                'teampassApplication',
                                function(teampassApplication) {
                                    teampassApplication.formUserAction = '',
                                    teampassApplication.formUserId = '';
                                }
                            );
                            store.update(
                                'teampassUser',
                                function(teampassUser) {
                                    teampassUser.admin_new_user_password = '',
                                    teampassUser.admin_new_user_temporary_encryption_code = '',
                                    teampassUser.admin_new_user_login = '';
                                }
                            );
                        }
                    );
                }
            }
        );
    });


    /**
     * BUILD AND CHECK THE USER LOGIN
     */
    $('.build-login').change(function() {
        // Build login only if it is empty
        if ($("#form-login").val() === '') {
            //return false;
        }
        // Build login
        if ($(this).attr('id') !== 'form-login') {
            $("#form-login").val(
                $("#form-name")
                .val()
                .toLowerCase()
                .replace(/ /g, "") + "." + $("#form-lastname").val().toLowerCase().replace(/ /g, "")
            );
        }

        // Check if login exists
        $.post(
            'sources/users.queries.php', {
                type: 'is_login_available',
                login: $('#form-login').val(),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);
                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // Show result
                    if (data.login_exists === 0) {
                        $('#form-login')
                            .removeClass('is-invalid')
                            .addClass('is-valid');
                        $('#form-login-conform').val(true);
                    } else {
                        $('#form-login')
                            .removeClass('is-valid')
                            .addClass('is-invalid');
                        $('#form-login-conform').val(false);
                    }
                }
            }
        );
    });

    /**
     * 
     */
    // Launch recursive action to encrypt the keys
    function callRecursiveUserDataEncryption(
        userId,
        step,
        start
    ) {
        var dfd = $.Deferred();
        ProcessInProgress = true;
        
        var stepText = '';
        if (debugJavascript === true) console.log('Performing '+step)

        // Prepare progress string
        if (step === 'step0') {
            stepText = '<?php echo $lang->get('inititialization'); ?>';
        } else if (step === 'step10') {
            stepText = '<?php echo $lang->get('items'); ?>';
        } else if (step === 'step20') {
            stepText = '<?php echo $lang->get('logs'); ?>';
        } else if (step === 'step30') {
            stepText = '<?php echo $lang->get('suggestions'); ?>';
        } else if (step === 'step40') {
            stepText = '<?php echo $lang->get('fields'); ?>';
        } else if (step === 'step50') {
            stepText = '<?php echo $lang->get('files'); ?>';
        } else if (step === 'step60') {
            stepText = '<?php echo $lang->get('personal_items'); ?>';
        }

        if (step !== 'finished') {
            if (store.get('teampassUser').related_items_number !== null) {
                $nbItemsToConvert = " / " + store.get('teampassUser').related_items_number;
            } else {
                $nbItemsToConvert = '';
            }
            // Inform user
            $("#warningModalBody").html('<b><?php echo $lang->get('encryption_keys'); ?> - ' +
                stepText + '</b> [' + start + ' - ' + (parseInt(start) + <?php echo NUMBER_ITEMS_IN_BATCH;?>) + ']<span id="warningModalBody_extra">' + $nbItemsToConvert + '</span> ' +
                '... <?php echo $lang->get('please_wait'); ?><i class="fa-solid fa-spinner fa-pulse ml-3 text-primary"></i>');

            var data = {
                action: step,
                start: start,
                length: <?php echo NUMBER_ITEMS_IN_BATCH;?>,
                user_id: userId,
            }
            if (debugJavascript === true) {
                console.info("Envoi des données :")
                console.log(data);
            }

            // Do query
            $.post(
                "sources/main.queries.php", {
                    type: "user_sharekeys_reencryption_next",
                    type_category: 'action_key',
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = prepareExchangedData(data, "decode", "<?php echo $session->get('key'); ?>");
                    if (debugJavascript === true) {
                        console.info("Réception des données :")
                        console.log(data);
                    }
                    
                    if (data.error === true) {
                        // error
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );

                        dfd.reject();
                    } else {
                        // Prepare variables
                        userId = data.userId;
                        step = data.step;
                        start = data.start;

                        // Do recursive call until step = finished
                        callRecursiveUserDataEncryption(
                            userId,
                            step,
                            start
                        ).done(function(response) {
                            dfd.resolve(response);
                        });
                    }
                }
            );
        } else {
            // Ask user
            showModalDialogBox(
                '#warningModal',
                '<i class="fa-solid fa-envelope-open-text fa-lg warning mr-2"></i><?php echo $lang->get('information'); ?>',
                '<i class="fa-solid fa-info-circle mr-2"></i><?php echo $lang->get('send_user_password_by_email'); ?>'+
                '<div class="row">'+
                    (store.get('teampassApplication').formUserAction === "add_new_user" ?
                    '<div class="col-lg-2"><button type="button" class="btn btn-block btn-secondary mr-2" id="warningModal-button-user-pwd"><?php echo $lang->get('show_user_password'); ?></button></div>'+
                    '<div class="col-lg-4 hidden" id="warningModal-user-pwd">'+
                        '<div class="form-group">'+
                            '<label for="warningModal-generated-user-password"><?php echo $lang->get('user_password'); ?></label>'+
                            '<div class="input-group">'+
                                '<input type="text" readonly class="form-control form-item-control" id="warningModal-generated-user-password" value="">'+
                                '<div class="input-group-append">'+
                                    '<button type="button" class="btn btn-secondary clipboard-copy" clipboard-target="warningModal-generated-user-password" title="<?php echo $lang->get('copy_to_clipboard'); ?>">'+
                                        '<i class="fa-solid fa-copy"></i>'+
                                    '</button>'+
                                '</div>'+
                            '</div>'+
                        '</div>'+
                        '<div class="form-group mb-0">'+
                            '<label for="warningModal-generated-user-otc"><?php echo $lang->get('user_temporary_encryption_code'); ?></label>'+
                            '<input type="text" readonly class="form-control form-item-control" id="warningModal-generated-user-otc" value="">'+
                        '</div>'+
                    '</div>'
                    :
                    '<div class="col-lg-2"><button type="button" class="btn btn-block btn-secondary mr-2"  id="warningModal-button-user-pwd"><?php echo $lang->get('show_user_temporary_encryption_code'); ?></button></div>'+
                    '<div class="col-lg-4 hidden" id="warningModal-user-pwd"><input class="form-control form-item-control" value="'+store.get('teampassUser').admin_new_user_temporary_encryption_code+'"></div></div>'
                    )+
                '</div>',
                '<?php echo $lang->get('send_by_email'); ?>',
                '<?php echo $lang->get('close'); ?>',
                true,
                false,
                false
            );
            $('#warningModal-generated-user-password').val(store.get('teampassUser').admin_new_user_password);
            $('#warningModal-generated-user-otc').val(store.get('teampassUser').admin_new_user_temporary_encryption_code);
            $('#warningModal').modal('show');

            $(document).on('click', '#warningModal-button-user-pwd', function() {
                $('#warningModal-user-pwd').removeClass('hidden');
                $('#warningModal-button-user-pwd').prop( "disabled", true );
                setTimeout(
                    () => {
                        $('#warningModal-user-pwd').addClass('hidden');
                        $('#warningModal-button-user-pwd').prop( "disabled", false );
                    },
                    5000
                );
            });

            ProcessInProgress = false;
        }
        return dfd.promise();
    }



    const $userLogsForm = $('#user-logs-filters')
    const $userLogsTable = $('#table-logs')
    const $userLogsResults = $('#user-logs-results')
    const $userLogsError = $('#user-logs-error')
    const $userLogsPeriod = $('#user-logs-period')
    const $userLogsFrom = $('#user-logs-from')
    const $userLogsTo = $('#user-logs-to')
    let userLogsTable = null
    let userLogsId = null
    let userLogsTrigger = null
    let userLogsSearchTimer = null

    function updateUserLogs() {
        clearTimeout(userLogsSearchTimer)
        const custom = $userLogsPeriod.val() === 'custom'
        const from = $userLogsFrom[0].valueAsNumber
        const to = $userLogsTo[0].valueAsNumber
        const valid = !custom || (Number.isFinite(from) && Number.isFinite(to) && from <= to)
        $('#user-logs-custom-range').prop('hidden', !custom)
        $('#user-logs-range-hint').prop('hidden', valid)
        $userLogsResults.prop('hidden', !valid)
        $userLogsError.prop('hidden', true)
        if (valid && userLogsId !== null && userLogsTable !== null) {
            userLogsTable.ajax.reload(null, true)
        }
    }

    $userLogsForm.on('submit', function(event) {
        event.preventDefault()
        updateUserLogs()
    }).on('change', 'select, input[type="date"]', updateUserLogs)
    $('#user-logs-search').on('input', function() {
        clearTimeout(userLogsSearchTimer)
        userLogsSearchTimer = setTimeout(updateUserLogs, 350)
    })
    $('#user-logs-reset').on('click', function() {
        $userLogsForm[0].reset()
        updateUserLogs()
    })

    $userLogsTable.on('xhr.dt', function(event, settings, json, xhr) {
        if (json === null && xhr?.statusText !== 'abort' && userLogsId !== null && !$userLogsResults.prop('hidden')) {
            $userLogsError.prop('hidden', false)
        }
        // Use the inline message instead of DataTables' global AJAX error warning.
        return true
    })

    function openUserLogs(trigger) {
        const $trigger = $(trigger)
        userLogsId = Number($trigger.data('id'))
        userLogsTrigger = $trigger.closest('.group-btn').find('.dropdown-toggle')
        const name = decodeStorageEntities($trigger.attr('data-fullname') || '').trim()
        const login = $('#user-login-' + userLogsId).text().trim()
        $('#user-logs-account').text(name && login ? name + ' (' + login + ')' : name || login)
        $('#user-logs-heading').trigger('focus')
        $userLogsForm[0].reset()

        if (userLogsTable !== null) {
            userLogsTable.order([[0, 'desc']]).page.len(25)
            updateUserLogs()
            return
        }

        const webLabel = htmlEncode($('#user-logs-channel option[value="web"]').text())
        const userLogChannelBadge = channel => channel === 'api'
            ? '<span class="badge badge-info">API</span>'
            : '<span class="badge badge-secondary">' + webLabel + '</span>'
        userLogsTable = $userLogsTable.DataTable({
            dom: '<"d-flex justify-content-end mb-2"l>rt<"d-flex flex-wrap justify-content-between align-items-center"ip>',
            searching: false,
            order: [[0, 'desc']],
            lengthMenu: [10, 25, 50, 100],
            pageLength: 25,
            processing: true,
            serverSide: true,
            autoWidth: false,
            ajax: {
                url: <?php echo json_encode($SETTINGS['cpassman_url'] . '/sources/users.logs.datatable.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                type: 'POST',
                data: function(request) {
                    request.userId = userLogsId
                    request.period = $userLogsPeriod.val()
                    request.activity = $('#user-logs-activity').val()
                    request.channel = $('#user-logs-channel').val()
                    request.search = {value: $('#user-logs-search').val()}
                    if (request.period === 'custom') {
                        request.date_from = $userLogsFrom.val()
                        request.date_to = $userLogsTo.val()
                    }
                }
            },
            language: {
                url: <?php echo json_encode($SETTINGS['cpassman_url'] . '/includes/language/datatables.' . ($session->get('user-language') ?? 'english') . '.txt', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
            },
            columns: [
                {className: 'user-logs-date'},
                {
                    className: 'user-logs-activity',
                    orderable: false,
                    render: function(activity, type, row) {
                        return type === 'display'
                            ? activity + '<div class="d-sm-none mt-1">' + userLogChannelBadge(row[3]) + '</div>'
                            : activity
                    }
                },
                {
                    orderable: false,
                    render: function(label, type, row) {
                        if (type !== 'display') return label
                        if (row[4] === null) return label || '—'
                        const itemId = '<small class="text-muted text-nowrap">#' + Number(row[4]) + '</small>'
                        return label ? label + ' ' + itemId : itemId
                    }
                },
                {
                    className: 'user-logs-channel',
                    orderable: false,
                    render: function(channel, type) {
                        return type === 'display' ? userLogChannelBadge(channel) : channel
                    }
                }
            ]
        })
    }

    /**
     * TOP MENU BUTTONS ACTIONS
     */
    $(document).on('click', '.tp-action', function(event) {
        // Hide if user is not admin
        if (parseInt(store.get('teampassUser').user_admin) === 1 || parseInt(store.get('teampassUser').user_can_manage_all_users) === 1) {
            $('.only-admin').removeClass('hidden');
        } else {
            $('.only-admin').addClass('hidden');
        }

        var action = $(this).data('action');
        var trackedActions = ['edit', 'new', 'logs', 'propagate', 'inactive-users', 'deleted-users', 'refresh', 'ldap-sync', 'oauth2-sync'];
        
        // Show relevant content
        if (trackedActions.includes(action)) {
            $('.user-content').addClass('hidden');    // Hide all        
            $('.user-content[data-content="' + action + '"]').removeClass('hidden');
            $('.user-content[data-content-alternative="' + action + '"]').removeClass('hidden');            
        
            // Show header menu if expected
            if ($('.user-content[data-content="' + action + '"]').hasClass('with-header-menu')) {
                $('#header-menu').removeClass('hidden');
            } else {
                $('#header-menu').addClass('hidden');
            }
        }

        if ($(this).data('action') === 'new') {
            // ADD NEW USER
            $('#group-create-special-folder, .not-for-admin').removeClass('hidden');
            setFormUserAvatar('');

            // HIDE FROM FORM ELEMENTS ONLY FOR ADMIN
            if (parseInt(store.get('teampassUser').user_admin) === 1) {
                $('input[type=radio].only-admin').iCheck('enable');
            } else if (parseInt(store.get('teampassUser').user_can_manage_all_users) === 1) {
                $('input[type=radio].only-admin').iCheck('enable');
                $('#privilege-admin').iCheck('disable');
                $('#privilege-hr').iCheck('disable');
                $('#privilege-manager').iCheck('disable');
            } else {
                $('#privilege-admin').iCheck('disable');
                $('#privilege-hr').iCheck('disable');
                $('#privilege-manager').iCheck('disable');
            }

            // Prepare checks
            $('#privilege-user').iCheck('check');
            $('#form-create-special-folder').iCheck('disable');

            // Personal folder
            if (store.get('teampassSettings') !== undefined && store.get('teampassSettings').enable_pf_feature === '1') {
                $('#form-create-personal-folder')
                    .iCheck('enable')
                    .iCheck('check');
            } else {
                $('#form-create-personal-folder').iCheck('disable');
            }
            
            // MFA enabled
            if (store.get('teampassSettings') !== undefined && (store.get('teampassSettings').duo === '1' || store.get('teampassSettings').google_authentication === '1')) {
                $('#form-create-mfa-enabled')
                    .iCheck('enable')
                    .iCheck('check');
                $('#form-create-mfa-enabled-div').removeClass('hidden');
            } else {
                $('#form-create-mfa-enabled').iCheck('disable');
                $('#form-create-mfa-enabled-div').addClass('hidden');
            }

            // What type of form? Edit or new user
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.formUserAction = 'add_new_user';
                }
            );

        } else if ($(this).data('action') === 'edit') {
            // SHow user
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

            // EDIT EXISTING USER
            $('.form-check-input').iCheck('enable');

            // Personal folder
            if (store.get('teampassSettings') !== undefined && parseInt(store.get('teampassSettings').enable_pf_feature) === 0) {
                $('#form-create-personal-folder').iCheck('disable');
            }

            // HIDE FROM FORM ELEMENTS ONLY FOR ADMIN
            if (store.get('teampassSettings') !== undefined && parseInt(store.get('teampassUser').user_admin) === 1) {
                $('input[type=radio].only-admin').iCheck('enable');
            } else {
                $('input[type=radio].only-admin').iCheck('disable');
            }

            // What type of form? Edit or new user
            var userID = $(this).data('id');
            setFormUserAvatar('');
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.formUserAction = 'store_user_changes',
                        teampassApplication.formUserId = userID; // Store user ID   
                }
            );

            var data = {
                'user_id': userID,
            };

            $.post(
                "sources/users.queries.php", {
                    type: "get_user_info",
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                    if (debugJavascript === true) console.log(data);

                    if (data.error === false) {
                        // Prefil with user data
                        // htmlDecode() parses in an inert DOMParser document, unlike
                        // $('<div>').html(...) which builds a live detached node.
                        $('#form-login').val(htmlDecode(data.login));
                        $('#form-email').val(htmlDecode(data.email));
                        $('#form-name').val(htmlDecode(data.name));
                        $('#form-lastname').val(htmlDecode(data.lastname));
                        $('#form-create-root-folder').iCheck(data.can_create_root_folder === 1 ? 'check' : 'uncheck');
                        $('#form-create-personal-folder').iCheck(data.personal_folder === 1 ? 'check' : 'uncheck');
                        $('#form-create-mfa-enabled').iCheck(data.mfa_enabled === 1 ? 'check' : 'uncheck');
                        setFormUserAvatar(data.avatar_url || '');

                        // Case of user locked
                        if (data.disabled === 1) {
                            $('#group-delete-user').removeClass('hidden');
                            $('#form-delete-user-confirm').iCheck('uncheck');
                        }

                        // Clear selects
                        $('#form-roles, #form-managedby, #form-auth, #form-forbid')
                            .find('option')
                            .remove();

                        var tmp = '';
                        $(data.foldersAllow).each(function(i, value) {
                            tmp += '<option value="' + value.id + '" ' + value.selected + '>' + htmlEncode(value.title) + '</option>';
                        });
                        $('#form-auth').append(tmp);

                        tmp = '';
                        $(data.foldersForbid).each(function(i, value) {
                            tmp += '<option value="' + value.id + '" ' + value.selected + '>' + htmlEncode(value.title) + '</option>';
                        });
                        $('#form-forbid').append(tmp);

                        // A locked option is a role the current user is not entitled to grant
                        // but that the edited user already holds. Select2 renders it as a tag
                        // without a remove button, and jQuery still returns it on :selected so
                        // the role is posted back and preserved.
                        tmp = '';
                        $(data.managedby).each(function(i, value) {
                            tmp += '<option value="' + value.id + '" ' + value.selected +
                                (value.locked === true ? ' disabled' : '') + '>' + htmlEncode(value.title) + '</option>';
                        });
                        $('#form-managedby').append(tmp);

                        tmp = '';
                        $(data.function).each(function(i, value) {
                            tmp += '<option value="' + value.id + '" ' + value.selected +
                                (value.locked === true ? ' disabled' : '') + '>' + htmlEncode(value.title) + '</option>';
                        });
                        $('#form-roles').append(tmp);

                        // Generate select2
                        $('#form-roles, #form-managedby, #form-auth, #form-forbid').select2();

                        // User's current privilege
                        if (data.admin === 1) {
                            $('#privilege-admin').iCheck('check');
                            $('.not-for-admin').addClass('hidden');
                        } else if (data.can_manage_all_users === 1) {
                            $('#privilege-hr').iCheck('check');
                            $('.not-for-admin').removeClass('hidden');
                        } else if (data.gestionnaire === 1) {
                            $('#privilege-manager').iCheck('check');
                            $('.not-for-admin').removeClass('hidden');
                        } else if (data.read_only === 1) {
                            $('#privilege-ro').iCheck('check');
                            $('.not-for-admin').removeClass('hidden');
                        } else {
                            $('#privilege-user').iCheck('check');
                            $('.not-for-admin').removeClass('hidden');
                        }

                        $('input:radio[name=privilege]').on('ifChanged', function() {
                            userDidAChange = true;
                            $(this).data('change-ongoing', true);
                            
                            // show extra fields or not
                            if ($(this).attr('id') === 'privilege-admin') {
                                $('.not-for-admin').addClass('hidden');
                            } else {
                                $('.not-for-admin').removeClass('hidden');
                            }
                        });

                        // Inform user
                        toastr.remove();
                        toastr.success(
                            '<?php echo $lang->get('done'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                    } else {
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                        return false;
                    }
                }
            );
        } else if ($(this).data('action') === 'submit') {
            // Loop on all changed fields
            var arrayQuery = [];
            $('.form-control').each(function(i, obj) {
                if ($(this).data('change-ongoing') === true
                    //|| $('#form-password').val() !== 'do_not_change'
                ) {
                    arrayQuery.push({
                        'field': $(this).prop('id'),
                        'value': $(this).val(),
                    });
                }
            });

            if (arrayQuery.length > 0) {
                // Now save
                // get lists
                var forbidFld = [],
                    authFld = [],
                    groups = [];
                $("#form-roles option:selected").each(function() {
                    groups.push($(this).val())
                });
                $("#form-auth option:selected").each(function() {
                    authFld.push($(this).val())
                });
                $("#form-forbid option:selected").each(function() {
                    forbidFld.push($(this).val())
                });

                // Mandatory?
                var validated = true,
                    validEmailRegex = /^\w+([\.-]?\w+)*@\w+([\.-]?\w+)*(\.\w{2,15})+$/;
                $('.required').each(function(i, obj) {
                    // exclude fields when user is admin
                    if ($(this).hasClass('no-root') === true && $('#privilege-admin').prop('checked') === true) {
                        // do nothing
                    } else if ($(this).val() === '' && $(this).hasClass('select2') === false) {
                        $(this).addClass('is-invalid');
                        validated = false;
                    } else if ($('#' + $(this).attr('id') + ' :selected').length === 0 && $(this).hasClass('select2') === true) {
                        $('#' + $(this).attr('id') + ' + span').addClass('is-invalid');
                        validated = false;
                    } else if ($(this).hasClass('validate-email') === true) {
                        if ($(this).val().match(validEmailRegex)) {
                            $(this).removeClass('is-invalid');
                        } else {
                            $(this).addClass('is-invalid');
                            validated = false;
                        }
                    } else {
                        $(this).removeClass('is-invalid');
                        $('#' + $(this).attr('id') + ' + span').removeClass('is-invalid');
                    }
                });
                if (validated === false) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('fields_with_mandatory_information_are_missing'); ?>',
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return false;
                }

                // SHow user
                toastr.remove();
                toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

                // Get number of items to treat
                data_tmp = {
                    'user_id': <?php echo $session->get('user-id'); ?>,
                }
                $.post(
                    'sources/main.queries.php', {
                        type: 'get_number_of_items_to_treat',
                        type_category: 'action_system',
                        data: prepareExchangedData(JSON.stringify(data_tmp), "encode", "<?php echo $session->get('key'); ?>"),
                        key: "<?php echo $session->get('key'); ?>"
                    },
                    function(data_tmp) {
                        data_tmp = prepareExchangedData(data_tmp, 'decode', '<?php echo $session->get('key'); ?>');

                        store.update(
                            'teampassUser',
                            function(teampassUser) {
                                teampassUser.related_items_number = data_tmp.nbItems;
                            }
                        );
                    }
                );

                // Sanitize text fields
                purifyRes = fieldDomPurifierLoop('#form-user .purify');
                if (purifyRes.purifyStop === true) {
                    // if purify failed, stop
                    return false;
                }

                //prepare data
                var data = {
                    'user_id': store.get('teampassApplication').formUserId,
                    'login': purifyRes.arrFields['login'],
                    'name': purifyRes.arrFields['name'],
                    'lastname': purifyRes.arrFields['lastname'],
                    'email': purifyRes.arrFields['email'],
                    'admin': $('#privilege-admin').prop('checked'),
                    'manager': $('#privilege-manager').prop('checked'),
                    'hr': $('#privilege-hr').prop('checked'),
                    'read_only': $('#privilege-ro').prop('checked'),
                    'personal_folder': $('#form-create-personal-folder').prop('checked'),
                    'new_folder_role_domain': $('#form-create-special-folder').prop('checked'),
                    'domain': $('#form-special-folder').val(),
                    'isAdministratedByRole': $('#form-managedby').val(),
                    'groups': groups,
                    'allowed_flds': authFld,
                    'forbidden_flds': forbidFld,
                    'action_on_user': 'update',
                    'form-create-root-folder': $('#form-create-root-folder').prop('checked'),
                    'form-user-disabled': $('#form-user-disabled').prop('checked'),
                    'mfa_enabled': $('#form-create-mfa-enabled').prop('checked'),
                };
                if (debugJavascript === true) {
                    console.log(data);
                    console.log(store.get('teampassApplication').formUserAction);
                }                
                var formUserId = store.get('teampassApplication').formUserId;
                
                $.post(
                    'sources/users.queries.php', {
                        type: store.get('teampassApplication').formUserAction,
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                        key: "<?php echo $session->get('key'); ?>"
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                        if (debugJavascript === true) console.log(data);

                        if (data.error !== false) {
                            // Show error
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                            return false;
                        } else if (store.get('teampassApplication').formUserAction === 'add_new_user') {
                            // Inform user
                            toastr.remove();
                            toastr.success(
                                '<?php echo $lang->get('new_user_info_by_mail'); ?>',
                                '', {
                                    timeOut: 4000
                                }
                            );

                            if (typeof data.user_password !== 'undefined' && data.user_password !== '') {
                                showModalDialogBox(
                                    '#warningModal',
                                    '<i class="fas fa-user-shield fa-lg warning mr-2"></i><?php echo $lang->get('caution'); ?>',
                                    '<div class="form-group mb-0">'+
                                        '<label for="warningModal-created-user-password"><?php echo $lang->get('user_password'); ?></label>'+
                                        '<div class="input-group">'+
                                            '<input type="text" readonly class="form-control form-item-control" id="warningModal-created-user-password" value="">'+
                                            '<div class="input-group-append">'+
                                                '<button type="button" class="btn btn-secondary clipboard-copy" clipboard-target="warningModal-created-user-password" title="<?php echo $lang->get('copy_to_clipboard'); ?>">'+
                                                    '<i class="fa-solid fa-copy"></i>'+
                                                '</button>'+
                                            '</div>'+
                                        '</div>'+
                                    '</div>',
                                    '',
                                    '<?php echo $lang->get('close'); ?>',
                                    false,
                                    false,
                                    false
                                );
                                $('#warningModal-created-user-password').val(data.user_password);
                            }
                            // ---
                        } else {
                            // Inform user
                            toastr.remove();
                            toastr.success(
                                '<?php echo $lang->get('done'); ?>',
                                '', {
                                    timeOut: 2000
                                }
                            );
                        }

                        // Reload list of users
                        oTable.ajax.reload();

                        // Prepare UI
                        //$('#header-menu, #group-create-special-folder, #group-delete-user').removeClass('hidden');
                        $('#row-form').addClass('hidden');

                        // Clean form
                        $('.clear-me').val('');
                        $('.select2').val('').change();

                        // Hide and show relevant divs
                        $('.user-content').addClass('hidden');
                        $('#users-list, #header-menu').removeClass('hidden');

                        // Prepare checks
                        $('.form-check-input').iCheck('uncheck');

                        // Remove action from store
                        store.update(
                            'teampassApplication',
                            function(teampassApplication) {
                                teampassApplication.formUserAction = '',
                                    teampassApplication.formUserId = '';
                            }
                        );
                    }
                )
            } else {
                // No change performed on form
                toastr.remove();
                toastr.success(
                    '<?php echo $lang->get('no_change_performed'); ?>',
                    '', {
                        timeOut: 1000
                    }
                );
            }
        } else if ($(this).data('action') === 'cancel') {
            $('.clear-me').val('');
            $('.select2').val('').change();

            // Hide and show relevant divs
            $('.user-content').addClass('hidden');
            $('#users-list, #header-menu').removeClass('hidden');
            if (userLogsId !== null) {
                userLogsId = null
                clearTimeout(userLogsSearchTimer)
                userLogsTable.settings()[0].jqXHR?.abort()
                userLogsTable.clear()
                $userLogsTable.find('tbody').empty()
                userLogsTrigger.trigger('focus')
            }
            
            // Prepare checks
            $('.form-check-input').iCheck('uncheck');

            // Remove action from store
            store.update(
                'teampassApplication',
                function(teampassApplication) {
                    teampassApplication.formUserAction = '',
                        teampassApplication.formUserId = '';
                }
            );
        } else if ($(this).data('action') === 'qrcode') {
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

            // This sends a GA Code by email to user.
            // The right to reset someone else's MFA is granted by the session
            // server side, based on user_id only.
            data = {
                'user_id': $(this).data('id'),
                'send_email': 1
            }

            $.post(
                'sources/main.queries.php', {
                    type: 'ga_generate_qr',
                    type_category: 'action_user',
                    data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                    if (debugJavascript === true) console.log(data);

                    if (data.error !== false) {
                        // Show error
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        // Inform user
                        toastr.remove();
                        toastr.success(
                            '<?php echo $lang->get('share_sent_ok'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                    }
                }
            );
            // ---
        } else if ($(this).data('action') === 'new-password') {
            const userId = $(this).data('id');
            // Check if no tasks on-going for this user
            const data_to_send = {
                'user_id': userId,
            }
            $.post(
                "sources/users.queries.php", {
                    type: "get_user_infos",
                    data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                    
                    if (data.error === true) {
                        // error
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        // Continue   
                        if (data.user_infos.ongoing_process_id !== null) {  
                            toastr.remove();
                            toastr.warning(
                                data.message,
                                '<?php echo $lang->get('user_encryption_ongoing'); ?>', {
                                    timeOut: 10000,
                                    progressBar: true
                                }
                            ); 
                        } else {                 
                            // HIde
                            $('.content-header, .content').addClass('hidden');

                            // PRepare info
                            $('#dialog-admin-change-user-password-info')
                                .html('<i class="icon fas fa-info mr-2"></i><?php echo $lang->get('admin_change_user_password_info'); ?>');
                            $("#dialog-admin-change-user-password-progress").html('<?php echo $lang->get('provide_current_psk_and_click_launch'); ?>');
                            $('#dialog-admin-change-user-password-show-password-div').removeClass('hidden');
                            if ($.fn.iCheck && $('#dialog-admin-change-user-password-do-show-password').parent('.icheckbox_flat-blue').length > 0) {
                                $('#dialog-admin-change-user-password-do-show-password').iCheck('uncheck');
                            } else {
                                $('#dialog-admin-change-user-password-do-show-password').prop('checked', false);
                            }

                            // SHow form
                            $('#dialog-admin-change-user-password').removeClass('hidden');

                            $('#admin_change_user_password_target_user').val(userId);
                            $('#admin_change_user_encryption_code_target_user').val('');
                        }
                    }
                }
            );

        } else if ($(this).data('action') === 'reset-antibruteforce') {
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

            const data = {
                'user_id': $(this).data('id'),
            };

            $.post(
                "sources/users.queries.php", {
                    type: "reset_antibruteforce",
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data) {
                    // Inform user
                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );

                    // refresh table content
                    oTable.ajax.reload();
                }
            );
        
        } else if ($(this).data('action') === 'oauth2-identity-reset') {
            // Release the account from its SSO identity: rewriting the unchanged authentication
            // type through save_user_change clears users.oauth2_identity (and logs it)
            const userId = $(this).data('id');
            showModalDialogBox(
                '#warningModal',
                '<i class="fa-solid fa-link-slash fa-lg warning mr-2"></i><?php echo $lang->get('oauth2_identity_reset'); ?>',
                '<?php echo $lang->get('oauth2_identity_reset_confirm'); ?>',
                '<?php echo $lang->get('perform'); ?>',
                '<?php echo $lang->get('cancel'); ?>'
            );
            $(document).off('click', '#warningModalButtonAction');
            $(document).on('click', '#warningModalButtonAction', function(event) {
                event.preventDefault();
                $('#warningModal').modal('hide');
                toastr.remove();
                toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

                const data = {
                    'user_id': userId,
                    'field': 'auth_type',
                    'value': 'oauth2',
                    'context': ''
                };
                $.post(
                    'sources/users.queries.php', {
                        type: 'save_user_change',
                        data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(answer) {
                        answer = prepareExchangedData(answer, 'decode', '<?php echo $session->get('key'); ?>');
                        toastr.remove();
                        if (answer.error !== false) {
                            toastr.error(answer.message, '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            });
                            return;
                        }
                        toastr.success('<?php echo $lang->get('done'); ?>', '', {
                            timeOut: 1000
                        });
                    }
                );
            });

        } else if ($(this).data('action') === 'new-enc-code') {
            // HIde
            $('.content-header, .content').addClass('hidden');

            // PRepare info
            $('#dialog-admin-change-user-password-info')
                .html('<i class="icon fas fa-info mr-2"></i><?php echo $lang->get('admin_change_user_encryption_code_info'); ?>');
            $("#dialog-admin-change-user-password-progress").html('<?php echo $lang->get('provide_current_psk_and_click_launch'); ?>');
            $('#dialog-admin-change-user-password-show-password-div').addClass('hidden');
            if ($.fn.iCheck && $('#dialog-admin-change-user-password-do-show-password').parent('.icheckbox_flat-blue').length > 0) {
                $('#dialog-admin-change-user-password-do-show-password').iCheck('uncheck');
            } else {
                $('#dialog-admin-change-user-password-do-show-password').prop('checked', false);
            }

            // SHow form
            $('#dialog-admin-change-user-password').removeClass('hidden');

            $('#admin_change_user_password_target_user').val('');
            $('#admin_change_user_encryption_code_target_user').val($(this).data('id'));
            // ---

        } else if ($(this).data('action') === 'logs') {
            openUserLogs(this)

        } else if ($(this).data('action') === 'visible-folders') {
            $('#row-folders-title').text($(this).data('fullname'))
            var userID = $(this).data('id')

            // Reset state and open modal
            $('#row-folders-filter-bar').hide()
            $('#row-folders-results').html('')
            $('.folder-type-filter').removeClass('active')
            $('#modal-folders-rights').modal('show')

            // Start progress bar
            var folderLoadProgress = 10
            var folderLoadTimer = null
            $('#row-folders-progress-bar').css('width', folderLoadProgress + '%')
            $('#row-folders-progress').show()
            folderLoadTimer = setInterval(function() {
                // Slow down as we approach 90%
                folderLoadProgress += Math.max(1, Math.floor((90 - folderLoadProgress) / 8))
                if (folderLoadProgress >= 90) {
                    folderLoadProgress = 90
                    clearInterval(folderLoadTimer)
                }
                $('#row-folders-progress-bar').css('width', folderLoadProgress + '%')
            }, 200)

            // Send query
            $.post(
                'sources/users.queries.php', {
                    type: 'user_folders_rights',
                    user_id: userID,
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    // Complete and hide progress bar
                    clearInterval(folderLoadTimer)
                    $('#row-folders-progress-bar').css('width', '100%')
                    setTimeout(function() { $('#row-folders-progress').hide() }, 300)

                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>')
                    if (debugJavascript === true) console.log(data)

                    if (data.error !== false) {
                        toastr.remove()
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        )
                    } else {
                        // Store full data for client-side filtering
                        allFolderData = data.folders

                        // Render table (all types visible by default)
                        renderFolderRightsTable(allFolderData)

                        // Show filter bar
                        $('#row-folders-filter-bar').show()

                        toastr.remove()
                        toastr.success('<?php echo $lang->get('done'); ?>', '', { timeOut: 1000 })
                    }
                }
            );
            //
            // --- END
            //
        } else if ($(this).data('action') === 'webauthn-login') {
            // Sign-in passkeys of this account: list and revoke
            $('#webauthn-login-admin-title').text($(this).data('fullname'))
            $('#webauthn-login-admin-list').data('user-id', $(this).data('id')).html('')
            $('#modal-webauthn-login').modal('show')
            loadUserWebauthnLogin($(this).data('id'))

        } else if ($(this).data('action') === 'leaver-risk') {
            // LEAVER RISK REPORT (F3) — shared credentials this account could read
            var leaverUserId = $(this).data('id')
            $('#leaver-risk-title').text($(this).data('fullname'))
            $('#leaver-risk-results').html('')
            $('#leaver-risk-folders').val([])
            $('#leaver-risk-include-children').prop('checked', false)
            $('#leaver-risk-flag-all').data('user-id', leaverUserId).prop('disabled', true)
            $('#modal-leaver-risk').modal('show')

            loadLeaverRiskReport(leaverUserId)

        } else if ($(this).data('action') === 'disable-user') {
            var userID = $(this).data('id'),
                disabledStatus = $('#user-disable-'+userID).data('disabled') === 1 ? ' checked' : '';
            showModalDialogBox(
                '#warningModal',
                '<i class="fa-solid fa-exclamation-circle fa-lg warning mr-2"></i><?php echo $lang->get('your_attention_please'); ?>',
                '<div class="form-group">'+
                    '<span class="mr-3"><?php echo $lang->get('user_disable_status'); ?></span>'+
                    '<input type="checkbox" class="form-check-input form-control flat-blue" id="user-disabled"' + disabledStatus + '>' +
                '</div>',
                '<?php echo $lang->get('perform'); ?>',
                '<?php echo $lang->get('cancel'); ?>'
            );
            $('input[type="checkbox"].flat-blue').iCheck({
                checkboxClass: 'icheckbox_flat-blue',
            });
            // Disable Perform button by default; enable only when state differs from initial
            const initialDisabledChecked = disabledStatus !== ''
            $('#warningModalButtonAction').prop('disabled', true)
            $('#user-disabled').on('ifChanged', function() {
                $('#warningModalButtonAction').prop('disabled', $(this).prop('checked') === initialDisabledChecked)
            })
            $(document).one('click', '#warningModalButtonAction', function() {

                // Show spinner
                toastr.remove();
                toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');
                $('#warningModal').modal('hide');

                var data = {
                    'user_id': userID,
                    'disabled_status': $('#user-disabled').prop('checked') === true ? 1 : 0,
                };

                // Send query
                $.post(
                    'sources/users.queries.php', {
                        type: 'manage_user_disable_status',
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                        if (debugJavascript === true) console.log(data);

                        if (data.error !== false) {
                            // Show error
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                        } else {
                            // Show icon or not
                            if ($('#user-disabled').prop('checked') === true) {
                                $('#user-login-'+userID).before('<i class="fa-solid fa-user-slash infotip text-danger mr-2" title="<?php echo $lang->get('account_is_locked');?>" id="user-disable-'+userID+'"></i>');
                            } else {
                                $('#user-disable-'+userID).remove();
                            }
                            

                            // Prepare tooltips
                            $('.infotip').tooltip();
                            // Inform user
                            toastr.remove();
                            toastr.success(
                                '<?php echo $lang->get('done'); ?>',
                                '', {
                                    timeOut: 1000
                                }
                            );
                        }
                    }
                );
            });

            /**/
            //
            // --- END
            //
        } else if ($(this).data('action') === 'delete-user') {
            var userID = $(this).data('id');
            showModalDialogBox(
                '#warningModal',
                '<i class="fa-solid fa-exclamation-circle fa-lg warning mr-2"></i><?php echo $lang->get('your_attention_please'); ?>',
                '<div class="form-group">'+
                    '<span class="mr-3"><?php echo $lang->get('by_clicking_this_checkbox_confirm_user_deletion'); ?></span>'+
                    '<input type="checkbox" class="form-check-input form-control flat-blue" id="user-to-delete">' +
                '</div>',
                '<?php echo $lang->get('perform'); ?>',
                '<?php echo $lang->get('cancel'); ?>'
            );
            $('input[type="checkbox"].flat-blue').iCheck({
                checkboxClass: 'icheckbox_flat-blue',
            });
            // Disable Perform button by default; enable only when checkbox is checked
            $('#warningModalButtonAction').prop('disabled', true)
            $('#user-to-delete').on('ifChecked', function() {
                $('#warningModalButtonAction').prop('disabled', false)
            }).on('ifUnchecked', function() {
                $('#warningModalButtonAction').prop('disabled', true)
            })
            $(document).one('click', '#warningModalButtonAction', function() {

                // Show spinner
                toastr.remove();
                toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');
                $('#warningModal').modal('hide');

                var data = {
                    'user_id': userID,
                };

                // Send query
                $.post(
                    'sources/users.queries.php', {
                        type: 'delete_user',
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                        if (debugJavascript === true) console.log(data);

                        if (data.error !== false) {
                            // Show error
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                        } else {
                            // refresh table content
                            oTable.ajax.reload();

                            // Prepare tooltips
                            $('.infotip').tooltip();
                            // Inform user
                            toastr.remove();
                            toastr.success(
                                '<?php echo $lang->get('done'); ?>',
                                '', {
                                    timeOut: 1000
                                }
                            );

                            // Update counter
                            update_deleted_users_button(data.deleted_accounts_count);
                        }
                    }
                );
            });

            /**/
            //
            // --- END
            //
        } else if ($(this).data('action') === 'refresh') {
            // Refresh main users datatable
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

            // Force LDAP status refresh (cache)
            tpLdapStatusCache = {};
            tpLdapStatusRequestInFlight = false;

            oTable.ajax.reload(function() {
                toastr.remove();
                scheduleDecorateUsersLdapStatus();
            }, false);
            //
            // --- END
            //
        } else if ($(this).data('action') === 'propagate') {
            //$('#header-menu, #row-folders').addClass('hidden');
            //$('#row-propagate').removeClass('hidden');

            // Show spinner
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

            // Load list of users
            $.post(
                'sources/users.queries.php', {
                    type: 'get_list_of_users_for_sharing',
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                    if (debugJavascript === true) console.log(data);

                    if (data.error !== false) {
                        // Show error
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        // Build select
                        var html = '';
                        $.each(data.values, function(i, value) {
                            html += '<option value="' + value.id + '" data-groups="' + htmlEncode(value.groups) + '" data-managed-by="' + htmlEncode(value.managedBy) + '" data-folders-allowed="' + htmlEncode(value.foldersAllowed) + '" data-folders-forbidden="' + htmlEncode(value.foldersForbidden) + '" data-groups-id="' + value.groupIds + '" data-managed-by-id="' + value.managedById + '" data-folders-allowed-id="' + value.foldersAllowedIds + '" data-folders-forbidden-id="' + value.foldersForbiddenIds + '" data-admin="' + value.admin + '" data-manager="' + value.manager + '" data-hr="' + value.hr + '" data-read-only="' + value.readOnly + '" data-personal-folder="' + value.personalFolder + '" data-root-folder="' + value.rootFolder + '">' + htmlEncode(value.name) + ' ' + htmlEncode(value.lastname) + ' [' + htmlEncode(value.login) + ']</option>';
                        });

                        $('#propagate-from, #propagate-to')
                            .find('option')
                            .remove()
                            .end()
                            .append(html)
                            .change();

                        // Inform user
                        toastr.remove();
                        toastr.success(
                            '<?php echo $lang->get('done'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                    }
                }
            );
            //
            // --- END
            //
        } else if ($(this).data('action') === 'do-propagate') {
            // Show spinner
            toastr.remove();
            toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');


            // destination users
            var userIds = $('#propagate-to').val();

            if (userIds.length === 0) return false;

            // Prepare data
            var data = {
                source_id: $("#propagate-from option:selected").val(),
                destination_ids: userIds,
                user_functions: $("#propagate-from option:selected").data('groups-id'),
                user_managedby: $("#propagate-from option:selected").data('managed-by-id'),
                user_fldallowed: $("#propagate-from option:selected").data('folders-allowed-id'),
                user_fldforbid: $("#propagate-from option:selected").data('folders-forbidden-id'),
                user_admin: $("#propagate-from option:selected").data('admin'),
                user_manager: $("#propagate-from option:selected").data('manager'),
                user_hr: $("#propagate-from option:selected").data('hr'),
                user_readonly: $("#propagate-from option:selected").data('read-only'),
                user_personalfolder: $("#propagate-from option:selected").data('personal-folder'),
                user_rootfolder: $("#propagate-from option:selected").data('root-folder'),
            };
            if (debugJavascript === true) console.log(data);
            $.post(
                "sources/users.queries.php", {
                    type: "update_users_rights_sharing",
                    data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data) {
                    //decrypt data
                    data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>');

                    if (data.error === true) {
                        // ERROR
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        $('.clear-me').val('');
                        $('.select2').val('').change();
                        //$('.extra-form, #row-folders').addClass('hidden');
                        //$('#header-menu').removeClass('hidden');

                        // Prepare checks
                        $('.form-check-input')
                            .iCheck('disable')
                            .iCheck('uncheck');

                        // Remove action from store
                        store.update(
                            'teampassApplication',
                            function(teampassApplication) {
                                teampassApplication.formUserAction = '',
                                    teampassApplication.formUserId = '';
                            }
                        );

                        // Inform user
                        toastr.remove();
                        toastr.success(
                            '<?php echo $lang->get('done'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                          
                        // Rrefresh list of users in Teampass
                        oTable.ajax.reload();
                    }
                }
            );

            //
            // --- END
            //
        } else if ($(this).data('action') === 'ldap-sync') {
            $('.extra-form, .form').addClass('hidden');
            $('#row-ldap').removeClass('hidden');

            refreshListUsersLDAP();

            //
            // --- END
            //
        } else if ($(this).data('action') === 'oauth2-sync') {
            $('.extra-form, .form').addClass('hidden');
            $('#oauth2-new-role').addClass('hidden');
            $('#oauth2-users-search-wrapper, #oauth2-users-filters, #oauth2-users-table').removeClass('hidden');
            $('#row-oauth2').removeClass('hidden');

            refreshListUsersOAuth2();

            //
            // --- END
            //
        } else if ($(this).data('action') === 'close') {
            $('.extra-form, .form, .user-content').addClass('hidden');
            $('#users-list').removeClass('hidden');

            //
            // --- END
            //
        } else if ($(this).data('action') === 'close-ldap-new-role') {
            $('#ldap-new-role').addClass('hidden');
            $('#ldap-users-search-wrapper').removeClass('hidden')
            $('#ldap-users-table').removeClass('hidden');

            //
            // --- END
            //
        } else if ($(this).data('action') === 'ldap-existing-users') {
            refreshListUsersLDAP();

            //
            // --- END
            //
        } else if ($(this).data('action') === 'ldap-add-role') {
            $('#ldap-users-search-wrapper').addClass('hidden')
            $('#ldap-users-table').addClass('hidden');
            $('#ldap-new-role').removeClass('hidden');

            //
            // --- END
            //
        } else if ($(this).data('action') === 'close-new-role') {
            $('.user-content').addClass('hidden');
            $('#users-list').removeClass('hidden');

            //
            // --- END
            //
        } else if ($(this).data('action') === 'add-new-role') {
            if ($('#ldap-new-role-selection').val() === '') {
                // ERROR
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_field_is_mandatory'); ?>',
                    '<?php echo $lang->get('caution'); ?>', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
            } else {
                // Add new role to Teampass

                // Prepare data
                var data = {
                    'label': purifyUserInput($('#ldap-new-role-selection').val()),
                    'complexity': $('#ldap-new-role-complexity').val(),
                    'allowEdit': 0,
                    'action': 'add_role',
                    'folderId' : -1,
                }

                if (debugJavascript === true) console.log(data);
                
                $.post(
                    'sources/roles.queries.php', {
                        type: 'change_role_definition',
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        //decrypt data
                        data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>');
                        if (debugJavascript === true) console.log(data);

                        if (data.error === true) {
                            // ERROR
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                        } else {
                            $('#ldap-new-role-selection').val('');
                            $('#ldap-users-search-wrapper').removeClass('hidden')
                            $('#ldap-users-table').removeClass('hidden');
                            $('#row-ldap-body').html('');
                            $('#ldap-new-role').addClass('hidden');

                            refreshListUsersLDAP();
                        }
                    }
                );

            }

            /**/
            //
            // --- END
            //
        } else if ($(this).data('action') === 'oauth2-existing-users') {
            refreshListUsersOAuth2();

            //
            // --- END
            //
        } else if ($(this).data('action') === 'oauth2-add-role') {
            $('#oauth2-users-search-wrapper, #oauth2-users-filters').addClass('hidden');
            $('#oauth2-users-table').addClass('hidden');
            $('#oauth2-new-role').removeClass('hidden');

            //
            // --- END
            //
        } else if ($(this).data('action') === 'close-new-role-oauth2') {
            $('#oauth2-users-search-wrapper, #oauth2-users-filters').removeClass('hidden');
            $('#oauth2-users-table').removeClass('hidden');
            $('#oauth2-new-role').addClass('hidden');

            //
            // --- END
            //
        } else if ($(this).data('action') === 'add-new-role-oauth2') {
            if ($('#oauth2-new-role-selection').val() === '') {
                // ERROR
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('error_field_is_mandatory'); ?>',
                    '<?php echo $lang->get('caution'); ?>', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
            } else {
                // Add new role to Teampasstoastr.remove();
                toastr.error(
                    '<?php echo $lang->get('please_wait'); ?>',
                    '',
                    {
                        timeOut: 5000,
                        progressBar: true
                    }
                );

                // Prepare data
                var data = {
                    'label': purifyUserInput($('#oauth2-new-role-selection').val()),
                    'complexity': $('#oauth2-new-role-complexity').val(),
                    'allowEdit': 0,
                    'action': 'add_role',
                    'folderId' : -1,
                }

                if (debugJavascript === true) console.log(data);
                
                $.post(
                    'sources/roles.queries.php', {
                        type: 'change_role_definition',
                        data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        //decrypt data
                        data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>');
                        if (debugJavascript === true) console.log(data);

                        if (data.error === true) {
                            // ERROR
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true
                                }
                            );
                        } else {
                            $('#oauth2-new-role-selection').val('');
                            $('#oauth2-users-search-wrapper, #oauth2-users-filters').removeClass('hidden');
                            $('#oauth2-users-table').removeClass('hidden');
                            $('#row-oauth2-body').html('');
                            $('#oauth2-new-role').addClass('hidden');

                            refreshListUsersOAuth2();
                        }
                    }
                );

            }

            /**/
            //
            // --- END
            //
            const userID = $(this).data('id');

            const data_to_send = {
                'user_id': userID,
            }
//TODO : analyser et supprimer peut etre le OTP code pour une user AD
            $.post(
                "sources/users.queries.php", {
                    type: "get_user_infos",
                    data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                    if (data.error === true) {
                        // error
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        // Continue   
                        if (data.user_infos.ongoing_process_id !== null) {  
                            toastr.remove();
                            toastr.warning(
                                data.message,
                                '<?php echo $lang->get('user_encryption_ongoing'); ?>', {
                                    timeOut: 10000,
                                    progressBar: true
                                }
                            ); 
                        } else {  
                            showModalDialogBox(
                                '#warningModal',
                                '<i class="fa-solid fa-exclamation-circle fa-lg warning mr-2"></i><?php echo $lang->get('your_attention_please'); ?>',
                                '<div class="form-group">'+
                                    '<span class="mr-3"><?php echo $lang->get('generate_new_otp_informations'); ?></span>'+
                                '</div>',
                                '<?php echo $lang->get('perform'); ?>',
                                '<?php echo $lang->get('cancel'); ?>'
                            );
                            
                            $(document).one('click', '#warningModalButtonAction', function() {
                                // prepare user

                                // Show spinner
                                toastr.remove();
                                toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i><span class="close-toastr-progress"></span>');

                                // generate keys
                                generateUserKeys(
                                    {
                                        'user_id': userID,
                                    },
                                    ''
                                );
                            });
                        }
                    }
                }
            );

            /**/
            //
            // --- END
            //
        } else if ($(this).data('action') === 'inactive-users') {
            refreshInactiveUsersMgmtBanner();
            refreshListInactiveUsers($('#inactive-users-filter').val() || 'never');

            /**/
            //
            // --- END
            //
        } else if ($(this).data('action') === 'deleted-users') {
            refreshListDeletedUsers();

            /**/
            //
            // --- END
            //
        }

        event.preventDefault();
        event.stopPropagation();
    });

    // ---------------------------------------------------------------------
    // Shared confirmation modal (inactive / deleted users actions)
    // ---------------------------------------------------------------------
    var tpUsersActionModal = {
        onConfirm: null,
        isOpen: false
    };

    function showUsersActionModal(options) {
        var opts = options || {};
        var $modal = $('#users-action-modal');
        var $title = $('#users-action-modal-title');
        var $body = $('#users-action-modal-body');
        var $confirm = $('#users-action-modal-confirm');

        // Title
        if (opts.title) {
            $title.html(opts.title);
        } else {
            $title.html('<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>');
        }

        // Body
        $body.html(opts.message || '');

        // Confirm button
        $confirm
            .text(opts.confirmText || '<?php echo $lang->get('confirm'); ?>')
            .removeClass('btn-danger btn-secondary btn-warning btn-primary btn-success')
            .addClass(opts.confirmBtnClass || 'btn-danger')
            .prop('disabled', false);

        // Store callback
        tpUsersActionModal.onConfirm = typeof opts.onConfirm === 'function' ? opts.onConfirm : null;
        tpUsersActionModal.isOpen = true;

        $modal.modal('show');
    }

    // Confirm click
    $(document).on('click', '#users-action-modal-confirm', function() {
        if (typeof tpUsersActionModal.onConfirm !== 'function') {
            $('#users-action-modal').modal('hide');
            return;
        }

        // Prevent double click
        $(this).prop('disabled', true);

        var fn = tpUsersActionModal.onConfirm;
        tpUsersActionModal.onConfirm = null;

        $('#users-action-modal').modal('hide');

        // Execute after the modal is hidden (avoids overlay glitches)
        setTimeout(function() {
            fn();
        }, 50);
    });

    // Reset on close
    $('#users-action-modal').on('hidden.bs.modal', function() {
        tpUsersActionModal.onConfirm = null;
        tpUsersActionModal.isOpen = false;
        $('#users-action-modal-confirm')
            .prop('disabled', false)
            .removeClass('btn-danger btn-secondary btn-warning btn-primary btn-success');
        $('#users-action-modal-body').empty();
    });

    // Purge single user
    $(document).on('click', '.btn-purge-user', function() {
        var btn = $(this);
        var userId = btn.data('user-id');

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: '<?php echo addslashes($lang->get("confirm_purge_user")); ?>',
            confirmBtnClass: 'btn-danger',
            onConfirm: function() {
                var originalIcon = btn.find('i').attr('class');
                btn.find('i').attr('class', 'fa-solid fa-circle-notch fa-spin');
                btn.prop('disabled', true);

                const data_to_send = {
                    'user_id': userId,
                }

                $.post(
                    'sources/users.queries.php',
                    {
                        type: 'purge_user',
                        data : prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                        if (data.error) {
                            // Restore button
                            btn.find('i').attr('class', originalIcon);
                            btn.prop('disabled', false);

                            toastr.error(
                                data.message,
                                '', {
                                    timeOut: 5000
                                }
                            );
                        } else {
                            toastr.success(
                                data.message,
                                '', {
                                    timeOut: 2000
                                }
                            );

                            // Remove the line
                            btn.closest('tr').fadeOut(300, function() {
                                $(this).remove();

                                // Check if some lines remain
                                var remainingRows = $('#table-deleted-users tbody tr:visible').length;
                                if (remainingRows === 0) {
                                    $('#table-deleted-users tbody').html(
                                        '<tr><td colspan="6" class="text-center"><?php echo $lang->get("no_deleted_users"); ?></td></tr>'
                                    );
                                }

                                // Adjust counter in button
                                update_deleted_users_button(data.deleted_accounts_count);
                            });
                        }
                    }
                );
            }
        });
    });
    
    // Purge old users in mass
    $('#btn-purge-old-users').on('click', function() {
        var btn = $(this);
        var retention = btn.data('retention');

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: ('<?php echo addslashes($lang->get("confirm_purge_old_users")); ?>').replace('%days%', retention),
            confirmBtnClass: 'btn-danger',
            onConfirm: function() {
                btn.prop('disabled', true);
        
                const data_to_send = {
                    'days_retention': retention,
                }

                // Step 1 : Get list of users to purge
                $.post(
                    'sources/users.queries.php',
                    {
                        type: 'get_purgeable_users',
                        data : prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                        console.log('Users to purge:', data);

                        if (data.error) {
                            toastr.remove();
                            toastr.error(data.message);
                            btn.prop('disabled', false);
                            return;
                        }

                        if (data.user_ids.length === 0) {
                            toastr.remove();
                            toastr.info('<?php echo $lang->get('no_users_to_purge'); ?>');
                            btn.prop('disabled', false);
                            return;
                        }

                        // Step 2 : Process in batches of 2
                        processPurgeBatch(data.user_ids, retention, btn);
                    }
                ).fail(function() {
                    toastr.remove();
                    toastr.error('<?php echo $lang->get('an_error_occurred'); ?>');
                    btn.prop('disabled', false);
                });
            }
        });
    });
    // Purge selected deleted users
    $('#btn-purge-selected-users').on('click', function() {
        var btn = $(this);
        var userIds = getSelectedDeletedUserIds();

        if (userIds.length === 0) {
            toastr.info('<?php echo $lang->get('deleted_users_select_at_least_one'); ?>');
            return;
        }

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: '<?php echo addslashes($lang->get("confirm_purge_selected_users")); ?>' + '<br><small>(' + userIds.length + ')</small>',
            confirmBtnClass: 'btn-danger',
            onConfirm: function() {
                btn.prop('disabled', true);
                processPurgeBatch(userIds, 0, btn);
            }
        });
    });


    function refreshListDeletedUsers()
    {
        var list = $('#deleted-users-list');
                        
        $.post(
            'sources/users.queries.php',
            {
                type: 'list_deleted_users',
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                
                if (data.error) {
                    toastr.error(data.message);
                    return;
                }
                
                var tbody = $('#table-deleted-users tbody');
                tbody.empty();
                
                if (data.result.users.length === 0) {
                    tbody.append('<tr><td colspan="6" class="text-center"><?php echo $lang->get("no_deleted_users"); ?></td></tr>');
                } else {
                    $.each(data.result.users, function(i, user) {
                        var row = '<tr>' +
                            '<td class="text-center align-middle px-1">' +
                                '<input type="checkbox" class="deleted-user-select" value="' + user.id + '">' +
                            '</td>' +
                            '<td class="align-middle pl-1 text-left">' + htmlEncode(user.login) + '</td>' +
                            '<td class="align-middle text-left">' + (user.email || '-') + '</td>' +
                            '<td>' + new Date(user.deleted_at * 1000).toLocaleDateString() + '</td>' +
                            '<td>' + user.days_since_deletion + ' <?php echo $lang->get("days"); ?></td>' +
                            '<td>' +
                                '<button class="btn btn-sm btn-danger btn-purge-user" data-user-id="' + user.id + '">' +
                                    '<i class="fas fa-trash infotip" title="<?php echo $lang->get("purge"); ?>"></i>' +
                                '</button>' +
                                '<button class="btn btn-sm btn-success ml-2 btn-restore-user" data-user-id="' + user.id + '">' +
                                    '<i class="fas fa-undo infotip" title="<?php echo $lang->get("restore"); ?>"></i>' +
                                '</button>' +
                            '</td>' +
                        '</tr>';
                        tbody.append(row);
                    });
                }
                
                $('#deleted-users-check-all').prop('checked', false);
                list.slideDown();

                update_deleted_users_button(data.result.users.length);
            }
        );
    }


    /**
     * Deleted users - selection helpers
     */
    function getSelectedDeletedUserIds() {
        return $('#table-deleted-users .deleted-user-select:checked').map(function() {
            return parseInt($(this).val(), 10);
        }).get();
    }

    // Check all in deleted users table
    $(document).on('change', '#deleted-users-check-all', function() {
        const checked = $(this).is(':checked');
        $('#table-deleted-users .deleted-user-select').prop('checked', checked);
    });

    /**
     * Perform the purge 
     */
    function processPurgeBatch(userIds, retention, btn) {
        var totalUsers = userIds.length;
        var processedCount = 0;
        var successCount = 0;
        var errorCount = 0;
        var errors = [];
        var batchSize = 2; // Only 2 users
        var currentIndex = 0;
        
        // Show progress bar
        var progressToast = toastr.info(
            '<div class="progress" style="margin-top: 10px;">' +
                '<div class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" ' +
                    'style="width: 0%;" id="purge-progress-bar">' +
                    '0/' + totalUsers +
                '</div>' +
            '</div>' +
            '<div style="margin-top: 10px; font-size: 12px;" id="purge-progress-text">' +
                '<?php echo $lang->get('starting_purge'); ?>...' +
            '</div>',
            '<?php echo $lang->get('purging_users'); ?><i class="fa-solid fa-broom fa-beat-fade ml-2"></i>',
            {
                timeOut: 0,
                extendedTimeOut: 0,
                closeButton: false,
                tapToDismiss: false,
                escapeHtml: false
            }
        );
        
        /**
         * Treat next lot
         */
        function processNextBatch() {
            if (currentIndex >= totalUsers) {
                // All users has been treated
                finalizePurge();
                return;
            }
            
            // Get next lot
            var batch = userIds.slice(currentIndex, currentIndex + batchSize);
            currentIndex += batch.length;
            
            // update progressbar
            updateProgress(processedCount, totalUsers);
        
            const data_to_send = {
                'days_retention': retention,
                'user_ids': batch,
            }
            
            // Perform lot
            $.post(
                'sources/users.queries.php',
                {
                    type: 'purge_users_batch',
                    data : prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                    console.log('Batch result:', data);
                    
                    if (data.error) {
                        errorCount += batch.length;
                        errors.push(data.message);
                    } else {
                        successCount += data.purged_count;
                        errorCount += (batch.length - data.purged_count);
                        
                        if (data.errors && data.errors.length > 0) {
                            errors = errors.concat(data.errors);
                        }
                    }
                    
                    processedCount += batch.length;
                    
                    // Perform next lot
                    processNextBatch();
                }
            ).fail(function(xhr, status, error) {
                console.error('Batch processing failed:', error);
                errorCount += batch.length;
                errors.push('Batch error: ' + error);
                processedCount += batch.length;
                
                // Precess anyway next lot
                processNextBatch();
            });
        }
        
        /**
         * Updating the progressbar
         */
        function updateProgress(processed, total) {
            var percentage = Math.round((processed / total) * 100);
            $('#purge-progress-bar')
                .css('width', percentage + '%')
                .text(processed + '/' + total);
            
            $('#purge-progress-text').text(
                '<?php echo $lang->get('purging_in_progress'); ?>: ' + processed + '/' + total
            );
        }
        
        /**
         * Finalize the purge process
         */
        function finalizePurge() {
            toastr.remove();
            
            // SHow sumary
            var message = '<?php echo $lang->get('purge_completed'); ?><br>' +
                        '<?php echo $lang->get('success'); ?>: ' + successCount + '<br>';
            
            if (errorCount > 0) {
                message += '<?php echo $lang->get('errors'); ?>: ' + errorCount + '<br>';
                
                if (errors.length > 0 && errors.length <= 5) {
                    message += '<br><small>' + errors.join('<br>') + '</small>';
                } else if (errors.length > 5) {
                    message += '<br><small>' + errors.slice(0, 5).join('<br>') + 
                            '<br><?php echo $lang->get('and_x_more_errors'); ?>'.replace('%x%', (errors.length - 5)) +
                            '</small>';
                }
                
                toastr.warning(message, '', {
                    //timeOut: 10000,
                    escapeHtml: false
                });
            } else {
                toastr.success(message, '', {
                    //timeOut: 5000,
                    escapeHtml: false
                });
            }
            
            // Enable back the button
            btn.prop('disabled', false);
            
            // Refresh the list of deleted users
            if (successCount > 0) {
                if ($('#deleted-users-list').is(':visible')) {
                    refreshListDeletedUsers();
                }
            }
        }
        
        // Start process
        processNextBatch();
    }

    /**
     * update_deleted_users_button
     *
     * Updates the counter and the blinking status of the 'deleted-users' button.
     * This function should be called after a successful user reactivation.
     *
     * @param int new_count The updated count of deleted users after the action.
     * @return void
     */
    function update_deleted_users_button(new_count) {
        const $button = $('button[data-action="deleted-users"]');
        const $textContainer = $button.find('.fa-user-xmark').next(); // Get the text element after the icon
        
        // 1. Mettre à jour le contenu du bouton (y compris le badge)
        if (new_count > 0) {
            // Update the badge content (or create it if it wasn't there)
            let $badge = $button.find('.badge');
            if ($badge.length === 0) {
                // Re-create the full HTML if the badge needs to be added (rarely happens on decrease)
                const langText = $textContainer.text();
                $textContainer.html(`${langText} <span class="badge badge-danger ml-1">${new_count}</span>`);
            } else {
                // Update existing badge
                $badge.text(new_count);
            }

            // 2. Continue to blink
            $button.addClass('blink_me');

        } else {
            // If count = 0
            // Remove badge if exists
            $button.find('.badge').remove();

            // 3. Stop blicking
            $button.removeClass('blink_me');
        }
    }

    $(document).on('click', '.btn-restore-user', function() {
        var userId = $(this).data('user-id');
        
        const data_to_send = {
            'user_id': userId,
        }
        
        $.post(
            'sources/users.queries.php',
            {
                type: 'restore_user',
                data : prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                
                if (data.error === false) {
                    toastr.success(data.message);
                    // Rafraîchissez la liste des utilisateurs
                    location.reload();
                } else {
                    toastr.error(data.message);
                }
            }
        );
    });

    $(document).on('click', '.btn-close-deleted-users', function() {
        //$('.extra-form, .form, #deleted-users-section').addClass('hidden');
        $('.user-content').addClass('hidden');
        $('#users-list').removeClass('hidden');
        $('html, body').animate({scrollTop: 0}, 'slow');
    });

    // ---------------------------------------------------------------------
    // Inactive users (never connected / inactive since X days)
    // ---------------------------------------------------------------------

    function update_inactive_users_button(neverConnectedCount) {
        const $button = $('button[data-action="inactive-users"]');
        if (parseInt(neverConnectedCount, 10) > 0) {
            $button.addClass('blink_me');
        } else {
            $button.removeClass('blink_me');
        }
    }

    function refreshNeverConnectedBlink() {
        $.post(
            'sources/users.queries.php',
            {
                type: 'count_never_connected_active_users',
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (!data.error) {
                    update_inactive_users_button(data.count);
                }
            }
        );
    }

    function refreshInactiveUsersMgmtBanner() {
        const $b = $('#inactive-users-mgmt-banner');
        if (!$b.length) return;

        $.post(
            'sources/inactive_users_mgmt.queries.php',
            {
                type: 'inactive_users_mgmt_get_status',
                data: prepareExchangedData(JSON.stringify({}), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (!data || data.error || !data.result) {
                    $b.addClass('d-none');
                    return;
                }

                $b.removeClass('d-none alert-info alert-warning alert-danger alert-success')
                    .addClass('alert-' + (data.result.banner_type || 'info'))
                    .html(data.result.banner_html || '');
            }
        );
}

function refreshListInactiveUsers(filterValue) {
        const data_to_send = {
            filter: filterValue || 'never'
        };

        $.post(
            'sources/users.queries.php',
            {
                type: 'list_inactive_users',
                data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                if (data.error) {
                    toastr.error(data.message);
                    return;
                }

                const tbody = $('#table-inactive-users tbody');
                tbody.empty();

                if (!data.result || !data.result.users || data.result.users.length === 0) {
                    tbody.append('<tr><td colspan="6" class="text-center"><?php echo $lang->get("inactive_users_no_results"); ?></td></tr>');
                } else {
                    $.each(data.result.users, function(i, user) {
                        const neverConnected = (parseInt(user.never_connected, 10) === 1)
                            || (user.last_connexion_ts === null)
                            || (parseInt(user.last_connexion_ts, 10) <= 0);

                        const lastActivityTxt = neverConnected
                            ? '<?php echo $lang->get("inactive_users_never_connected"); ?>'
                            : new Date(parseInt(user.last_connexion_ts, 10) * 1000).toLocaleDateString();                        const daysInactive = parseInt(user.days_inactive, 10);
                        const daysInactiveTxt = neverConnected
                            ? '-'
                            : (isNaN(daysInactive) ? '-' : (daysInactive + ' <?php echo $lang->get("days"); ?>'));

                        const warnedAt = parseInt(user.inactivity_warned_at || 0, 10);
                        const actionAt = parseInt(user.inactivity_action_at || 0, 10);
                        const noEmail = parseInt(user.inactivity_no_email || 0, 10) === 1;
                        const nowTs = Math.floor(Date.now() / 1000);

                        let badges = '';
                        if (noEmail) {
                            badges += ' <span class="badge badge-secondary infotip" title="<?php echo addslashes($lang->get("inactive_users_mgmt_tt_no_email")); ?>"><?php echo addslashes($lang->get("inactive_users_mgmt_badge_no_email")); ?></span>';
                        }
                        if (warnedAt > 0) {
                            badges += ' <span class="badge badge-warning infotip" title="<?php echo addslashes($lang->get("inactive_users_mgmt_tt_warned_at")); ?>"><?php echo addslashes($lang->get("inactive_users_mgmt_badge_warned")); ?></span>';
                        }
                        if (actionAt > 0) {
                            const due = actionAt <= nowTs;
                            const badgeLbl = due ? '<?php echo addslashes($lang->get("inactive_users_mgmt_badge_action_due")); ?>'
                                                 : '<?php echo addslashes($lang->get("inactive_users_mgmt_badge_action_scheduled")); ?>';
                            const badgeCls = due ? 'badge-danger' : 'badge-info';
                            badges += ' <span class="badge ' + badgeCls + ' infotip" title="<?php echo addslashes($lang->get("inactive_users_mgmt_tt_action_at")); ?>">' + badgeLbl + '</span>';
                        }

                        const row =
                            '<tr>' +
                                '<td class="text-center align-middle px-1"><input type="checkbox" class="inactive-user-select" value="' + user.id + '"></td>' +
                                '<td class="align-middle pl-1 text-left">' + htmlEncode(user.login) + badges + '</td>' +
                                '<td class="align-middle text-left">' + (user.email || '-') + '</td>' +
                                '<td class="align-middle">' + lastActivityTxt + '</td>' +
                                '<td class="align-middle">' + daysInactiveTxt + '</td>' +
                                '<td>' +
                                    '<button class="btn btn-sm btn-secondary btn-disable-inactive-user" data-user-id="' + user.id + '">' +
                                        '<i class="fa-solid fa-lock infotip" title="<?php echo $lang->get("inactive_users_disable"); ?>"></i>' +
                                    '</button>' +
                                    '<button class="btn btn-sm btn-danger ml-2 btn-delete-inactive-user" data-user-id="' + user.id + '">' +
                                        '<i class="fas fa-trash infotip" title="<?php echo $lang->get("delete"); ?>"></i>' +
                                    '</button>' +
                                '</td>' +
                            '</tr>';

                        tbody.append(row);
                    });
                }

                // checkbox header reset
                $('#inactive-users-check-all').prop('checked', false);

                // refresh tooltips for dynamically inserted badges
                $('.infotip').tooltip();

                // refresh blink state based on server truth (never connected)
                refreshNeverConnectedBlink();
            }
        );
    }

    // Filter change
    $(document).on('change', '#inactive-users-filter', function() {
        refreshListInactiveUsers($(this).val());
    });

    // Check all
    $(document).on('change', '#inactive-users-check-all', function() {
        const checked = $(this).is(':checked');
        $('#table-inactive-users .inactive-user-select').prop('checked', checked);
    });

    // Disable single
    $(document).on('click', '.btn-disable-inactive-user', function() {
        const userId = $(this).data('user-id');

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: '<?php echo addslashes($lang->get("inactive_users_confirm_disable_one")); ?>',
            confirmBtnClass: 'btn-secondary',
            onConfirm: function() {
                const data_to_send = {
                    user_id: userId,
                    disabled_status: 1
                };

                $.post(
                    'sources/users.queries.php',
                    {
                        type: 'manage_user_disable_status',
                        data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                        if (data.error) {
                            toastr.error(data.message);
                            return;
                        }

                        toastr.success('<?php echo $lang->get("done"); ?>');
                        refreshListInactiveUsers($('#inactive-users-filter').val() || 'never');
                    }
                );
            }
        });
    });

    // Delete single (soft delete => will appear in Deleted users)
    $(document).on('click', '.btn-delete-inactive-user', function() {
        const userId = $(this).data('user-id');

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: '<?php echo addslashes($lang->get("inactive_users_confirm_delete_one")); ?>',
            confirmBtnClass: 'btn-danger',
            onConfirm: function() {
                const data_to_send = {
                    user_id: userId
                };

                $.post(
                    'sources/users.queries.php',
                    {
                        type: 'delete_user',
                        data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                        if (data.error) {
                            toastr.error(data.message);
                            return;
                        }

                        toastr.success('<?php echo $lang->get("done"); ?>');
                        refreshListInactiveUsers($('#inactive-users-filter').val() || 'never');
                    }
                );
            }
        });
    });

    function getSelectedInactiveUserIds() {
        return $('#table-inactive-users .inactive-user-select:checked').map(function() {
            return parseInt($(this).val(), 10);
        }).get();
    }

    // Disable batch
    $(document).on('click', '#btn-inactive-users-disable-selected', function() {
        const ids = getSelectedInactiveUserIds();

        if (ids.length === 0) {
            toastr.info('<?php echo $lang->get("inactive_users_select_at_least_one"); ?>');
            return;
        }

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: '<?php echo addslashes($lang->get("inactive_users_confirm_disable_many")); ?>' + '<br><small>(' + ids.length + ')</small>',
            confirmBtnClass: 'btn-secondary',
            onConfirm: function() {
                const data_to_send = { user_ids: ids };

                $.post(
                    'sources/users.queries.php',
                    {
                        type: 'disable_users_batch',
                        data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                        if (data.error) {
                            toastr.error(data.message);
                            return;
                        }

                        toastr.success('<?php echo $lang->get("done"); ?>');
                        refreshListInactiveUsers($('#inactive-users-filter').val() || 'never');
                    }
                );
            }
        });
    });

    // Delete batch
    $(document).on('click', '#btn-inactive-users-delete-selected', function() {
        const ids = getSelectedInactiveUserIds();

        if (ids.length === 0) {
            toastr.info('<?php echo $lang->get("inactive_users_select_at_least_one"); ?>');
            return;
        }

        showUsersActionModal({
            title: '<i class="fa-solid fa-triangle-exclamation mr-2"></i><?php echo $lang->get('confirm'); ?>',
            message: '<?php echo addslashes($lang->get("inactive_users_confirm_delete_many")); ?>' + '<br><small>(' + ids.length + ')</small>',
            confirmBtnClass: 'btn-danger',
            onConfirm: function() {
                const data_to_send = { user_ids: ids };

                $.post(
                    'sources/users.queries.php',
                    {
                        type: 'delete_users_batch',
                        data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                        key: '<?php echo $session->get('key'); ?>'
                    },
                    function(data) {
                        data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');

                        if (data.error) {
                            toastr.error(data.message);
                            return;
                        }

                        toastr.success('<?php echo $lang->get("done"); ?>');
                        refreshListInactiveUsers($('#inactive-users-filter').val() || 'never');
                    }
                );
            }
        });
    });

    // Close inactive users
    $(document).on('click', '.btn-close-inactive-users', function() {
        $('.user-content').addClass('hidden');
        $('#users-list').removeClass('hidden');
        $('html, body').animate({scrollTop: 0}, 'slow');
    });




    /**
     * Permit to show some info while selecting a  User
     */
    $(document).on('change', '#propagate-from', function() {
        var selectedOption = $(this).find('option:selected');
        $('#propagate-user-roles').html($(selectedOption).data('groups'));
        $('#propagate-user-managedby').html($(selectedOption).data('managed-by'));
        $('#propagate-user-allowed').html($(selectedOption).data('folders-allowed'));
        $('#propagate-user-fordidden').html($(selectedOption).data('folders-forbidden'));
    });


    /**
     * TRACK CHANGES IN FORM
     */
    $('#form-user .track-change')
        .on('change', function() {
            if ($(this).val() !== null && $(this).val().length > 0) {
                userDidAChange = true;
                $(this).data('change-ongoing', true);
            } else {
                $(this).data('change-ongoing', false);
            }
        })
        .on('ifChecked', function() {
            userDidAChange = true;
            $(this).data('change-ongoing', true);
        });

    //************************************************************* */



    /**
     * EDIT EACH ROW
     */
    var currentText = '',
        item = '',
        initialColumnWidth = '',
        actionOnGoing = false,
        field = '',
        columnId = '',
        tableDef = {
            'login': {
                'column': 2
            },
            'name': {
                'column': 3
            },
            'lastname': {
                'column': 4
            },
            'isAdministratedByRole': {
                'column': 5
            },
            'fonction_id': {
                'column': 6
            }
        };

    /**
     * EDIT TEXT INPUT
     */
    $(document).on('click', '.edit-text', function() {
        currentText = $(this).text();
        item = $(this);
        field = $(this).data('field');
        columnId = tableDef[field].column;

        $(this)
            .addClass('hidden')
            .after('<input type="text" class="form-control form-item-control remove-me save-me" value="' + currentText + '">');

        // Store current width and change it
        initialColumnWidth = $('#table-users thead th:eq(' + (columnId - 1) + ')').width();
        $('#table-users thead th:eq(' + (columnId - 1) + ')').width('300');
        if (debugJavascript === true) console.log('Width ' + initialColumnWidth)

        // Launch save on focus lost
        $('.save-me')
            .focus()
            .focusout(function() {
                if (actionOnGoing === false) {
                    actionOnGoing = true;
                    saveChange(item, currentText, $(this), field);
                }
            });
    });

    /**
     * EDIT SELECT LIST
     */
    $(document).on('click', '.edit-select', function() {
        currentText = $(this).text();
        item = $(this);
        field = $(this).data('field');
        columnId = tableDef[field].column;
        if (debugJavascript === true) console.log(columnId)

        $(this).addClass('hidden');

        // Show select
        $("#select-managedBy")
            .insertAfter('#' + $(this).attr('id'))
            .after('<i class="fa-solid fa-close text-danger pointer temp-button mr-3" id="select-managedBy-close"></i>');
        $('#select-managedBy option[value="' + $(this).data('value') + '"]').prop('selected', true);

        // Store current width and change it
        initialColumnWidth = $('#table-users thead th:eq(' + (columnId - 1) + ')').width();
        $('#table-users thead th:eq(' + (columnId - 1) + ')').width('300');

        // Launch save on focus lost
        $('.save-me')
            .focus()
            .focusout(function() {
                if (actionOnGoing === false) {
                    actionOnGoing = true;
                    saveChange(item, currentText, $(this), field);
                }
            });

        $('#select-managedBy-close').click(function() {
            $("#select-managedBy").detach().appendTo('#hidden-managedBy');
            $('#table-users thead th:eq(' + (columnId - 1) + ')').width(initialColumnWidth);
            $('.edit-select').removeClass('hidden');
            $('.tmp-loader, .temp-button').remove();
        });
    });


    /**
     * MANAGE USER KEYS PRESSED
     */
    $(document).keyup(function(e) {
        if (e.keyCode === 27) {
            // Escape Key
            $('.remove-me, .tmp-loader').remove();
            $('.edit-text').removeClass('hidden');
        }
        if (e.keyCode === 13 && actionOnGoing === false) {
            // Enter key
            // Only trigger save when an inline editable field is focused (avoid DataTables search input, etc.)
            var focusedElement = $(':focus');

            if (
                focusedElement.length === 1
                && focusedElement.hasClass('save-me') === true
                && item !== ''
                && typeof item.data === 'function'
                && field !== ''
            ) {
                actionOnGoing = true;
                saveChange(item, currentText, focusedElement, field);
            }
        }
    });


    function saveChange(item, currentText, change, field) {
        if (change.val() !== currentText) {
            change
                .after('<i class="fa-solid fa-refresh fa-spin fa-fw tmp-loader"></i>');

            // prepare data
            var data = {
                'user_id': item.data('id'),
                'field': field,
                'value': change.val()
            };
            
            // Save
            $.post(
                'sources/users.queries.php', {
                    type: 'save_user_change',
                    data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data) {
                    if (change.is('input') === true) {
                        change.remove();
                        $('.tmp-loader').remove();
                        item
                            .text(change.val())
                            .removeClass('hidden');
                        $('#table-users thead th:eq(' + (columnId - 1) + ')').width(initialColumnWidth)
                    } else if (change.is('select') === true) {
                        $("#select-managedBy").detach().appendTo('#hidden-managedBy');
                        $('#table-users thead th:eq(' + (columnId - 1) + ')').width(initialColumnWidth)
                        $('.tmp-loader, .temp-button').remove();

                        // Show change
                        if (debugJavascript === true) console.log(change)
                        item
                            .html(change.text())
                            .attr('data-value', change.val())
                            .removeClass('hidden');
                    }
                    actionOnGoing = false;
                },
                'json'
            );
        } else {
            change.remove();
            $('.tmp-loader').remove();
            item
                .text(change.val())
                .removeClass('hidden');
            $('#table-users thead th:eq(' + (columnId - 1) + ')').width(initialColumnWidth)
        }
    }

    /**
     * Refreshing list of users from LDAP
     *
     * @return void
     */
    function refreshListUsersLDAP() {
        // IS LDAP enabled? (#3800)
        if (parseInt(<?php echo $SETTINGS['ldap_mode']; ?>) === 0) {
            console.log("LDAP is enabled, refreshing list of users from LDAP "+parseInt(<?php echo $SETTINGS['ldap_mode']; ?>));
            return false;
        }

        // FIND ALL USERS IN LDAP
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i><span class="close-toastr-progress"></span>');

        $('#row-ldap-body')
            .addClass('overlay')
            .html('');
        $('#ldap-users-search-no-results').addClass('hidden')

        $.post(
            "sources/users.queries.php", {
                type: "get_list_of_users_in_ldap",
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                //decrypt data
                data = decodeQueryReturn(data, '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data)

                if (data.error === true) {
                    // ERROR
                    $('.close-toastr-progress').closest('.toast').remove()
                    $('#row-ldap-body').removeClass('overlay')
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // loop on users list
                    var html = '',
                        groupsNumber = 0,
                        userLogin,
                        group;
                    var entry;

                    $.each(data.entries, function(i, entry) {
                        userLogin = entry[store.get('teampassSettings').ldap_user_attribute] !== undefined ? entry[store.get('teampassSettings').ldap_user_attribute][0] : '';
                        // CHeck if not empty
                        if (userLogin !== '') {
                            const searchText = [
                                userLogin,
                                entry.displayname !== undefined ? entry.displayname[0] : '',
                                entry.givenname !== undefined ? entry.givenname[0] : '',
                                entry.sn !== undefined ? entry.sn[0] : '',
                                entry.mail !== undefined ? entry.mail[0] : '',
                                (entry.ldap_user_groups || []).join(' ')
                            ].join(' ')

                            // LDAP/AD account status indicators
                            var ldapStatusIcons = '';
                            if (entry.ldapAccountDisabled !== undefined && parseInt(entry.ldapAccountDisabled) === 1) {
                                ldapStatusIcons += '<i class="fa-solid fa-user-slash ml-2 infotip text-danger" title="<?php echo addslashes($lang->get('ldap_account_disabled')); ?>"></i>';
                            }
                            if (entry.ldapAccountExpired !== undefined && parseInt(entry.ldapAccountExpired) === 1) {
                                var expiresHint = '';
                                if (entry.ldapAccountExpiresAt !== undefined && entry.ldapAccountExpiresAt !== null) {
                                    var d = new Date(parseInt(entry.ldapAccountExpiresAt) * 1000);
                                    expiresHint = ' - ' + d.toLocaleDateString();
                                }
                                ldapStatusIcons += '<i class="fa-solid fa-hourglass-end ml-2 infotip text-warning" title="<?php echo addslashes($lang->get('ldap_account_expired')); ?>' + expiresHint + '"></i>';
                            }
                            // Directory-supplied values: purifyData() drops tags but keeps quotes,
                            // which alone breaks out of the attributes below. Encode each one.
                            html += '<tr class="ldap-user-row" data-search="' + htmlEncode(searchText) + '">' +
                                '<td>' + htmlEncode(userLogin) +
                                '</td>' +
                                '<td class="text-center text-nowrap" style="min-width: 85px;">' +
                                '<span class="d-inline-flex align-items-center justify-content-center" style="white-space:nowrap;">' +
                                '<i class="fa-solid fa-info-circle ml-3 infotip text-info pointer text-center" data-toggle="tooltip" data-html="true" title="' +
                                '<p class=\'text-left\'><i class=\'fas fa-user mr-1\'></i>' +
                                (entry.displayname !== undefined ? htmlEncode(entry.displayname[0]) : '') + '</p>' +
                                '<p class=\'text-left\'><i class=\'fas fa-envelope mr-1\'></i>' + (entry.mail !== undefined ? htmlEncode(entry.mail[0]) : '') + '</p>' +
                                '"></i>' + ldapStatusIcons + '</span>' +
                                '</td><td>' +
                                (entry.userInTeampass === 0 ? '' :
                                '<i class="fa-solid ' + (entry.userAuthType !== undefined && entry.userAuthType === 'ldap' ? 'fa-toggle-on text-info ' : 'fa-toggle-off ') + 'mr-1 text-center pointer action-change-ldap-synchronization" data-user-id="' + entry.userInTeampass + '" data-user-auth-type="' + entry.userAuthType + '"></i>') +
                                '</td><td>';
                            groupsNumber = 0;
                            // Use ldap_user_groups which contains group names directly
                            // Works with both OpenLDAP and ActiveDirectory
                            $.each(entry.ldap_user_groups || [], function(j, group) {
                                let icon = '';

                                // Check if this group exists in Teampass
                                let teampassGroup = data.teampass_groups.filter(p => p.title === group);

                                if (teampassGroup.length === 0) {
                                    // Role doesn't exit in Teampass
                                    icon = '<i class="far fa-circle-xmark text-danger ml-2 infotip" title="<?php echo $lang->get('role_not_exists_in_teampass'); ?>"></i>';
                                } else if (entry.userInTeampass !== 0) {
                                    // User exists in teampass, check if he has this role
                                    // userTeampassRoles contains all roles in Teampass
                                    let userHasRole = entry.userTeampassRoles && entry.userTeampassRoles.includes(group);

                                    if (userHasRole) {
                                        // User has already this role in Teampass
                                        icon = '<i class="far fa-check-circle text-success ml-2 infotip" title="<?php echo $lang->get('user_has_this_role_in_teampass'); ?>"></i>';
                                    } else {
                                        // Propose to add the user to the role
                                        icon = '<i class="fa-solid fa-user-graduate text-primary ml-2 pointer infotip action-add-role-to-user" title="<?php echo $lang->get('add_user_to_role'); ?>" data-user-id="' + entry.userInTeampass + '" data-role-id="' + teampassGroup[0].id + '"></i>';
                                    }
                                }

                                html += htmlEncode(group) + icon + '<br>';
                                groupsNumber++;
                            });
                            html += '</td><td>';
                            // Action icons
                            html += (entry.userInTeampass === 0 ? '<i class="fa-solid fa-user-plus text-warning ml-2 infotip pointer add-user-icon" title="<?php echo $lang->get('add_user_in_teampass'); ?>" data-user-login="' + htmlEncode(userLogin) + '" data-user-email="' + (entry.mail !== undefined ? htmlEncode(entry.mail[0]) : '') + '" data-user-name="' + (entry.givenname !== undefined ? htmlEncode(entry.givenname[0]) : '') + '" data-user-lastname="' + (entry.sn !== undefined ? htmlEncode(entry.sn[0]) : '') + '" data-user-auth-type="ldap"></i>' : '');

                            html += '</td></tr>';
                        }
                    });

                    $('#row-ldap-body').html(html);

                    filterDirectoryUsersTable('ldap')

                    $('#row-ldap-body').removeClass('overlay');

                    $('.infotip').tooltip('update');

                    // Build list box of new roles that could be created
                    $('#ldap-new-role-selection')
                        .empty()
                        .append('<option value="">--- <?php echo $lang->get('select'); ?> ---</option>');
                    $.each(data.ldap_groups, function(i, group) {
                        tmp = data.teampass_groups.filter(p => p.title === group);
                        if (tmp.length === 0) {
                            // The group name comes from the directory and purifyData() left it
                            // as plain text, quotes included, so encode it for both sinks.
                            $('#ldap-new-role-selection').append(
                                '<option value="' + htmlEncode(group) + '">' + htmlEncode(group) + '</option>'
                            );
                        }
                    });

                    // Rrefresh list of users in Teampass
                    oTable.ajax.reload();

                    // Inform user
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                    $('.close-toastr-progress').closest('.toast').remove();
                }
            }
        ).fail(function() {
            // Server-side failure (HTTP 500, timeout): without this the progress toast stays forever
            $('.close-toastr-progress').closest('.toast').remove()
            $('#row-ldap-body').removeClass('overlay')
            toastr.error(
                '<?php echo $lang->get('server_answer_error'); ?>',
                '<?php echo $lang->get('caution'); ?>', {
                    timeOut: 5000,
                    progressBar: true
                }
            )
        });
    }

    function refreshListUsersOAuth2() {
        if (parseInt(<?php echo $SETTINGS['oauth2_enabled']; ?>) === 0) {
            return false;
        }

        oauth2UsersRequest?.abort();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i><span class="close-toastr-progress"></span>');

        const $groupStatus = $('#oauth2-users-group-status').addClass('hidden').text('');
        $('#oauth2-new-role-selection').empty();
        $('#row-oauth2-body')
            .addClass('overlay')
            .html('');
        filterDirectoryUsersTable('oauth2');

        oauth2UsersRequest = $.post(
            "sources/users.queries.php", {
                type: "get_list_of_users_in_oauth2",
                only_allowed_groups: $('#oauth2-users-allowed-groups').prop('checked') === true ? '1' : '0',
                hide_disabled: $('#oauth2-users-hide-disabled').prop('checked') === true ? '1' : '0',
                hide_guests: $('#oauth2-users-hide-guests').prop('checked') === true ? '1' : '0',
                key: "<?php echo $session->get('key'); ?>"
            },
            function(response) {
                // The directory supplies text. Preserve symbols in names and escape them in
                // each HTML context instead of parsing a name such as "R&D <Ops>" as markup.
                const data = prepareExchangedData(response, 'decode', '<?php echo $session->get('key'); ?>', '', '', false);
                if (data?.error !== false) {
                    toastr.error(
                        htmlEncode(data?.message || <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>),
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    const groupStatus = data.group_status || '';
                    $groupStatus.text(groupStatus).toggleClass('hidden', groupStatus === '');
                    let html = '';
                    $.each(data.ad_users, function(i, user) {
                        const login = decodeStorageEntities(user.login ?? '');
                        if (login !== '') {
                            const displayName = decodeStorageEntities(user.displayName ?? '').trim();
                            const givenName = decodeStorageEntities(user.givenName ?? '');
                            const surname = decodeStorageEntities(user.surname ?? '');
                            const mail = decodeStorageEntities(user.mail ?? '');
                            const principalName = decodeStorageEntities(user.userPrincipalName ?? '');
                            const groupNames = user.groups.map(group => decodeStorageEntities(group.name ?? ''));
                            const searchText = [login, displayName, givenName, surname, mail, principalName, ...groupNames].join(' ');
                            const details = '<p class="text-left"><i class="fas fa-user mr-1"></i> ' + htmlEncode(displayName) + '</p>' +
                                '<p class="text-left"><i class="fas fa-envelope mr-1"></i>' + htmlEncode(mail) + '</p>';
                            const userId = Number(user.userInTeampass);

                            html += '<tr class="oauth2-user-row" data-search="' + htmlEncode(searchText) + '">' +
                                '<td>' + htmlEncode(login) +
                                (displayName !== '' && displayName !== login
                                    ? '<div class="small text-muted text-break">' + htmlEncode(displayName) + '</div>'
                                    : '') +
                                '</td>' +
                                '<td>' +
                                '<i class="fa-solid fa-info-circle ml-3 infotip text-info pointer text-center" data-toggle="tooltip" data-html="true" title="' +
                                htmlEncode(details) + '"></i>' +
                                '</td><td>' +
                                (userId === 0 ? '' :
                                '<i class="fa-solid ' + (user.userAuthType === 'oauth2' ? 'fa-toggle-on text-info ' : 'fa-toggle-off ') + 'mr-1 text-center pointer action-change-oauth2-synchronization" data-user-id="' + userId + '" data-user-auth-type="' + htmlEncode(user.userAuthType) + '" infotip title="<?php echo $lang->get('toggle_user_authentification'); ?>"></i>') +
                                '</td><td>';
                            $.each(user.groups, function(j, group) {
                                let icon = '';

                                if (group.id === null) {
                                    // Le groupe n'existe pas dans Teampass
                                    icon = '<i class="far fa-circle-xmark text-danger ml-2 infotip" title="<?php echo $lang->get('role_not_exists_in_teampass'); ?>"></i>';
                                } else if (userId !== 0) {
                                    if (group.insideGroupInTeampass === 1) {
                                        // L'utilisateur est déjà dans ce groupe dans Teampass
                                        icon = '<i class="far fa-check-circle text-success ml-2 infotip" title="<?php echo $lang->get('user_has_this_role_in_teampass'); ?>"></i>';
                                    } else if (user.userAuthType === 'oauth2') {
                                        // Proposer d'ajouter l'utilisateur au groupe
                                        icon = '<i class="fa-solid fa-user-graduate text-primary ml-2 pointer infotip action-add-role-to-user" title="<?php echo $lang->get('add_user_to_role'); ?>" data-user-id="' + userId + '" data-role-id="' + Number(group.id) + '"></i>';
                                    }
                                }

                                html += htmlEncode(groupNames[j]) + icon + '<br>';
                            });

                            html += '</td><td>';
                            // Action icons
                            html += (userId === 0 ?
                                 (user.mail !== null ? 
                                    '<i class="fa-solid fa-user-plus text-warning ml-2 infotip pointer add-user-icon" title="<?php echo $lang->get('add_user_in_teampass'); ?>" data-user-login="' + htmlEncode(login) + '" data-user-email="' + htmlEncode(mail) + '" data-user-name="' + htmlEncode(givenName) + '" data-user-lastname="' + htmlEncode(surname) + '" data-user-auth-type="oauth2"></i>'
                                    : '<i class="fa-solid fa-user-large-slash text-danger ml-2 infotip" title="<?php echo $lang->get('oauth2_user_has_no_mail'); ?>"></i>'
                                )
                                : ''
                            );

                            html += '</td></tr>';
                        }
                    });
                    
                    $('#row-oauth2-body').html(html);
                    filterDirectoryUsersTable('oauth2');
                    $('.infotip').tooltip('update');

                    // Build list box of new roles that could be created
                    $('#oauth2-new-role-selection')
                        .empty()
                        .append('<option value="">--- <?php echo $lang->get('select'); ?> ---</option>');
                    let htmlGroups = '';
                    const roleLists = purifyData({ adGroups: data.ad_groups, teamPassGroups: data.teampass_groups });
                    $.each(roleLists.adGroups, function(i, group) {
                        if (roleLists.teamPassGroups.some(role => role.title === group) === false) {
                            htmlGroups += '<option value="' + htmlEncode(group) + '">' + htmlEncode(group) + '</option>';
                        }
                    });
                    $('#oauth2-new-role-selection').append(htmlGroups);

                    // Inform user
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
            }
        ).fail(function(xhr, status) {
            if (status !== 'abort') {
                toastr.error(
                    <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                    '<?php echo $lang->get('caution'); ?>'
                );
            }
        }).always(function() {
            $('#row-oauth2-body').removeClass('overlay');
            $('.close-toastr-progress').closest('.toast').remove();
        });
    }

    /**
     * Permits to add a role to a Teampass user
     *
     * @return void
     */
    function addRoleToUser() {
        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

        // prepare data
        var data = {
            'user_id': $('.selected-role').data('user-id'),
            'field': 'fonction_id',
            'value': $('.selected-role').data('role-id'),
            'context': 'add_one_role_to_user'
        };

        $.post(
            'sources/users.queries.php', {
                type: 'save_user_change',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);

                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // CHange icon
                    $('.selected-role')
                        .removeClass('fas fa-user-graduate text-primary pointer action-add-role-to-user')
                        .addClass('far fa-check-circle text-success')
                        .prop('title', '<?php echo $lang->get('user_has_this_role_in_teampass'); ?>');

                    $('.infotip').tooltip();

                    // Inform user
                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
                $('.selected-role').removeClass('selected-role');
            }
        );
    }

    $(document).on('click', '.action-add-role-to-user', function() {
        $(this).addClass('selected-role');

        toastr.warning(
            '&nbsp;<button type="button" class="btn clear btn-toastr" style="width:100%;" onclick="addRoleToUser()"><?php echo $lang->get('please_confirm'); ?></button>',
            '<?php echo $lang->get('info'); ?>', {
                positionClass: 'toast-bottom-right',
                closeButton: true
            }
        );
    });

    // Enable/disable ldap sync on user
    $(document).on('click', '.action-change-ldap-synchronization', function() {
        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

        // prepare data
        var data = {
            'user_id': $(this).data('user-id'),
            'field': 'auth_type',
            'value': $(this).hasClass('fa-toggle-off') === true ? 'ldap' : 'local',
            'context': ''
        },
        selectedIcon = $(this);

        $.post(
            'sources/users.queries.php', {
                type: 'save_user_change',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);

                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // CHange icon format
                    if (selectedIcon.hasClass('fa-toggle-off') === true) {
                        selectedIcon
                            .removeClass('fa-toggle-off')
                            .addClass('fa-toggle-on text-info')
                            .prop('data-user-auth-type', 'ldap');
                    } else {
                        selectedIcon
                            .removeClass('fa-toggle-on text-info')
                            .addClass('fa-toggle-off')
                            .prop('data-user-auth-type', 'local');
                    }

                    $('.infotip').tooltip();

                    // Inform user
                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
            }
        );
    });

    // Enable/disable ldap sync on user
    $(document).on('click', '.action-change-oauth2-synchronization', function() {
        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

        // prepare data
        var data = {
            'user_id': $(this).data('user-id'),
            'field': 'auth_type',
            'value': $(this).hasClass('fa-toggle-off') === true ? 'oauth2' : 'local',
            'context': ''
        },
        selectedIcon = $(this);

        $.post(
            'sources/users.queries.php', {
                type: 'save_user_change',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);

                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // CHange icon format
                    if (selectedIcon.hasClass('fa-toggle-off') === true) {
                        selectedIcon
                            .removeClass('fa-toggle-off')
                            .addClass('fa-toggle-on text-info')
                            .prop('data-user-auth-type', 'oauth2');
                    } else {
                        selectedIcon
                            .removeClass('fa-toggle-on text-info')
                            .addClass('fa-toggle-off')
                            .prop('data-user-auth-type', 'local');
                    }

                    $('.infotip').tooltip();

                    // Inform user
                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                }
            }
        );
    });


    /**
     * Permits to add an AD user in Teampass
     *
     * @return void
     */
    function addUserInTeampass(authType) {
        $('#warningModal').modal('hide');
        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i><span class="close-toastr-progress"></span>');

        // what roles
        var roles = [];
        $("#auth-user-roles option:selected").each(function() {
            roles.push($(this).val())
        });
        
        // Sanitize text fields
        purifyRes = fieldDomPurifierLoop('#form-user .purify');
        if (purifyRes.purifyStop === true) {
            // if purify failed, stop
            return false;
        }
        
        // prepare data
        var data = {
            'login': purifyUserInput($('.selected-user').data('user-login')),
            'name': purifyUserInput($('#auth-user-name').val()),
            'lastname': purifyUserInput($('#auth-user-lastname').val()),
            'email': purifyUserInput($('.selected-user').data('user-email')),
            'roles': roles,
            'authType': authType,
        };
        if (debugJavascript === true) console.log(data)

        $.post(
            'sources/users.queries.php', {
                type: 'add_user_from_ad',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);
                userTemporaryCode = data.user_code;

                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else if (data.post_action === 'oauth2_keys_queued') {
                    $('.close-toastr-progress').closest('.toast').remove();
                    refreshListUsersOAuth2();
                    oTable.ajax.reload();
                    toastr.success(
                        <?php echo json_encode($lang->get('done'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                        '',
                        { timeOut: 1000 }
                    );
                } else {
                    generateUserKeys(data, userTemporaryCode, authType);
                }
            }
        );
    }


    function generateUserKeys(data, userTemporaryCode, authType)
    {
        // manage keys encryption for new user
        // Case where we need to encrypt new keys for the user
        // Process is: 
        // 1/ clear all keys for this user
        // 2/ generate keys for this user with encryption key

        if (ProcessInProgress === false) {
            ProcessInProgress = true;
        } else {
            return false;
        }

        
        // If expected to create new encryption key
        const parameters = {
            'user_id': data.user_id,
        };

        if (debugJavascript === true) {
            console.log(parameters);
            console.info('Prepare TASK for new user encryption keys')
        }

        // Si userTemporaryCode est fourni, on l'utilise directement
        if (userTemporaryCode && userTemporaryCode !== '') {
            // Utiliser le code temporaire fourni
            const data_otc = {
                error: false,
                code: userTemporaryCode,
            };

            // Passer directement à la création des tâches
            createUserTasks(data_otc, data, authType);
        } else {
            // Générer un nouveau code temporaire
            $.post(
                'sources/main.queries.php', {
                    type: 'generate_temporary_encryption_key',
                    type_category: 'action_key',
                    data: prepareExchangedData(JSON.stringify(parameters), "encode", "<?php echo $session->get('key'); ?>"),
                    key: "<?php echo $session->get('key'); ?>"
                },
                function(data_otc) {
                    data_otc = prepareExchangedData(data_otc, 'decode', '<?php echo $session->get('key'); ?>');

                    if (data_otc.error !== false) {
                        // Show error
                        toastr.remove();
                        toastr.error(
                            data_otc.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                        ProcessInProgress = false;
                    } else {
                        // Passer à la création des tâches
                        createUserTasks(data_otc, data, authType);
                    }
                }
            );
        }

        // Fonction pour créer les tâches utilisateur
        function createUserTasks(data_otc, data, authType) {
            // update the process
            // add all tasks
            const data_to_send = {
                user_id: data.user_id,
                user_code: data_otc.code,
            };

            //console.log(data_to_send);
            //return false;

            // Do query
            $.post(
                "sources/users.queries.php", {
                    type: "create_new_user_tasks",
                    data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                    key: '<?php echo $session->get('key'); ?>'
                },
                function(data_tasks) {
                    data_tasks = prepareExchangedData(data_tasks, "decode", "<?php echo $session->get('key'); ?>");
                     console.log(data_tasks)
                     console.log(data_otc)
                    
                    if (data_tasks.error === true) {
                        // error
                        toastr.remove();
                        toastr.error(
                            data_tasks.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        // show message to user

                        // Now close in progress toast
                        $('.close-toastr-progress').closest('.toast').remove();
                        
                        // refresh the list of users in LDAP not added in Teampass
                        if (authType === 'ldap') {
                            refreshListUsersLDAP();
                        } else if (authType === 'oauth2') {
                            refreshListUsersOAuth2();
                        }  

                        // Refresh list of users in Teampass
                        oTable.ajax.reload();

                        toastr.success(
                            '<?php echo $lang->get('done'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );
                    }
                    ProcessInProgress = false;
                }
            );
        }
    }

/*
        $.post(
            'sources/main.queries.php', {
                type: 'generate_temporary_encryption_key',
                type_category: 'action_key',
                data: prepareExchangedData(JSON.stringify(parameters), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data_otc) {
                data_otc = prepareExchangedData(data_otc, 'decode', '<?php echo $session->get('key'); ?>');

                if (data_otc.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data_otc.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    // If expected, show the OPT to the admin
                    if (data_otc.visible_otp === true) {
                        showModalDialogBox(
                            '#warningModal',
                            '<i class="fa-solid fa-user-secret mr-2"></i><<?php echo $lang->get('your_attention_is_required'); ?>',
                            '<?php echo $lang->get('show_encryption_code_to_admin'); ?>' +
                            '<div><input class="form-control form-item-control flex-nowrap ml-2" value="' + data_otc.code + '" readonly></div>',
                            '',
                            '<?php echo $lang->get('close'); ?>'
                        );
                    }

                    // update the process
                    // add all tasks
                    const data_to_send = {
                        user_id: data.user_id,
                        user_code: data_otc.code,
                    }

                    //console.log(data_to_send);
                    //return false;

                    // Do query
                    $.post(
                        "sources/users.queries.php", {
                            type: "create_new_user_tasks",
                            data: prepareExchangedData(JSON.stringify(data_to_send), 'encode', '<?php echo $session->get('key'); ?>'),
                            key: '<?php echo $session->get('key'); ?>'
                        },
                        function(data_tasks) {
                            data_tasks = prepareExchangedData(data_tasks, "decode", "<?php echo $session->get('key'); ?>");
                            
                            if (data_tasks.error === true) {
                                // error
                                toastr.remove();
                                toastr.error(
                                    data_tasks.message,
                                    '<?php echo $lang->get('caution'); ?>', {
                                        timeOut: 5000,
                                        progressBar: true
                                    }
                                );
                            } else {
                                // show message to user
                                // Finalizing
                                //$('#warningModal').modal('hide');

                                // Now close in progress toast
                                $('.close-toastr-progress').closest('.toast').remove();
                                
                                // refresh the list of users in LDAP not added in Teampass
                                if (authType === 'ldap') {
                                    refreshListUsersLDAP();
                                } else if (authType === 'oauth2') {
                                    refreshListUsersOAuth2();
                                }  

                                // Rrefresh list of users in Teampass
                                oTable.ajax.reload();

                                toastr.success(
                                    '<?php echo $lang->get('done'); ?>',
                                    '', {
                                        timeOut: 1000
                                    }
                                );
                            }
                            ProcessInProgress = false;
                        }
                    );
                }
            }
        );
    }*/

    /**
     * Permits to change the auth type of the user
     *
     * @return void
     */
    function changeUserAuthType(auth) {
        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

        // prepare data
        var data = {
            'user_id': $('.selected-user').data('user-id'),
            'auth_type': auth
        };
        if (debugJavascript === true) console.log(data)

        $.post(
            'sources/users.queries.php', {
                type: 'change_user_auth_type',
                data: prepareExchangedData(JSON.stringify(data), "encode", "<?php echo $session->get('key'); ?>"),
                key: "<?php echo $session->get('key'); ?>"
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);

                if (data.error !== false) {
                    // Show error
                    toastr.remove();
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                } else {
                    refreshListUsersLDAP();
                }
            }
        );
    }

    $(document)
        .on('click', '.add-user-icon', function() {
            var thisElement = $(this);
            $(thisElement).addClass('selected-user');

            showModalDialogBox(
                '#warningModal',
                // Reading the attributes back gives the decoded directory value, so it has to be
                // encoded again before it is concatenated into the modal markup.
                '<h3><i class="fa-solid fa-user-plus fa-lg warning mr-2"></i><?php echo $lang->get('new_ldap_user_info'); ?> <span class="badge badge-primary">'+htmlEncode($(this)[0].dataset.userLogin)+'</span></h3>',
                '<div class="form-group">'+
                    '<label for="auth-user-name"><?php echo $lang->get('name'); ?></label>'+
                    '<input readonly type="text" class="form-control required" id="auth-user-name" value="'+ htmlEncode($(this).attr('data-user-name'))+'">'+
                '</div>'+
                '<div class="form-group">'+
                    '<label for="auth-user-lastname"><?php echo $lang->get('lastname'); ?></label>'+
                    '<input readonly type="text" class="form-control required" id="auth-user-lastname" value="'+ htmlEncode($(this).attr('data-user-lastname'))+'">'+
                '</div>'+
                '<div class="form-group">'+
                    '<label for="auth-user-email"><?php echo $lang->get('email'); ?></label>'+
                    '<input readonly type="text" class="form-control required" id="auth-user-email" value="'+ htmlEncode($(this).attr('data-user-email'))+'">'+
                '</div>'+
                '<div class="form-group">'+
                    '<label for="auth-user-roles"><?php echo $lang->get('roles'); ?></label>'+
                    '<select id="auth-user-roles" class="form-control form-item-control select2 required" style="width:100%;" multiple="multiple">'+
                    '<?php echo $optionsRoles ?? ''; ?></select>'+
                '</div>'+
                '<input type="hidden" id="auth-user-type" value="'+ $(this).attr('data-user-auth-type')+'">',
                '<?php echo $lang->get('perform'); ?>',
                '<?php echo $lang->get('cancel'); ?>'
            );
            $(document).off('click', '#warningModalButtonAction');
            $(document).on('click', '#warningModalButtonAction', function(event) {
                event.preventDefault();
                event.stopPropagation();
                const authType = $('#auth-user-type').val();
                const hasName = $('#auth-user-name').val() !== ''
                    || (authType === 'oauth2' && $('#auth-user-lastname').val() !== '');
                if (hasName && $('#auth-user-roles :selected').length > 0) {
                    addUserInTeampass(authType);
                    $(thisElement).removeClass('selected-user');
                }
            });
            $(document).off('click', '#warningModalButtonClose');
            $(document).on('click', '#warningModalButtonClose', function() {
                $(thisElement).removeClass('selected-user');
            });
        })
        .on('click', '.auth-ldap', function() {
            $(this).addClass('selected-user');

            toastr.warning(
                '&nbsp;<button type="button" class="btn clear btn-toastr" style="width:100%;" onclick="changeUserAuthType(\'ldap\')"><?php echo $lang->get('please_confirm'); ?></button>',
                '<?php echo $lang->get('change_authentification_type_to_ldap'); ?>', {
                    positionClass: 'toast-bottom-right',
                    closeButton: true
                }
            );
        })
        .on('click', '.auth-local', function() {
            $(this).addClass('selected-user');

            toastr.warning(
                '&nbsp;<button type="button" class="btn clear btn-toastr" style="width:100%;" onclick="changeUserAuthType(\'local\')"><?php echo $lang->get('please_confirm'); ?></button>',
                '<?php echo $lang->get('change_authentification_type_to_local'); ?>', {
                    positionClass: 'toast-bottom-right',
                    closeButton: true
                }
            );
        });




    /**
     * Render the folder rights table, applying the currently active type filters.
     * @param {Array} folders - Full folder list as returned by user_folders_rights
     */
    function renderFolderRightsTable(folders) {
        // Collect active permission types from filter buttons
        const activeTypes = $('.folder-type-filter.active').map(function() {
            return $(this).data('type')
        }).get()

        // Keep folders whose type is in the active set (unknown types always shown)
        const visible = folders.filter(f => activeTypes.length === 0 || activeTypes.includes(f.type) || f.type === '')

        // Badge color per permission type
        const typeBadgeClass = {
            'W':    'badge-success',
            'ND':   'badge-warning',
            'NE':   'badge-warning',
            'NDNE': 'badge-warning',
            'R':    'badge-info',
        }

        let html = '<table class="table table-bordered table-striped dt-responsive nowrap" style="width:100%">' +
            '<thead><tr>' +
            '<th><?php echo $lang->get('folder'); ?></th>' +
            '<th><?php echo $lang->get('accesses'); ?></th>' +
            '<th><?php echo $lang->get('roles'); ?></th>' +
            '</tr></thead><tbody>'

        visible.forEach(folder => {
            // Indentation
            let ident = ''
            for (let y = 1; y < folder.nlevel; ++y) {
                ident += '<i class="fas fa-long-arrow-alt-right mr-2"></i>'
            }

            // Permission icons
            let label = ''
            if (folder.type === 'W') {
                label = '<i class="fas fa-indent infotip text-success mr-2" title="<?php echo $lang->get('write'); ?>"></i>' +
                        '<i class="fas fa-edit infotip text-success mr-2" title="<?php echo $lang->get('edit'); ?>"></i>' +
                        '<i class="fas fa-eraser infotip text-success" title="<?php echo $lang->get('delete'); ?>"></i>'
            } else if (folder.type === 'ND') {
                label = '<i class="fas fa-indent infotip text-warning mr-2" title="<?php echo $lang->get('write'); ?>"></i>' +
                        '<i class="fas fa-edit infotip text-success mr-2" title="<?php echo $lang->get('edit'); ?>"></i>' +
                        '<i class="fas fa-eraser infotip text-danger" title="<?php echo $lang->get('no_delete'); ?>"></i>'
            } else if (folder.type === 'NE') {
                label = '<i class="fas fa-indent infotip text-warning mr-2" title="<?php echo $lang->get('write'); ?>"></i>' +
                        '<i class="fas fa-edit infotip text-danger mr-2" title="<?php echo $lang->get('no_edit'); ?>"></i>' +
                        '<i class="fas fa-eraser infotip text-success" title="<?php echo $lang->get('delete'); ?>"></i>'
            } else if (folder.type === 'NDNE') {
                label = '<i class="fas fa-indent infotip text-warning mr-2" title="<?php echo $lang->get('write'); ?>"></i>' +
                        '<i class="fas fa-edit infotip text-danger mr-2" title="<?php echo $lang->get('no_edit'); ?>"></i>' +
                        '<i class="fas fa-eraser infotip text-danger" title="<?php echo $lang->get('no_delete'); ?>"></i>'
            } else if (folder.type === '') {
                label = '<i class="fas fa-eye-slash infotip text-danger mr-2" title="<?php echo $lang->get('no_access'); ?>"></i>'
            } else {
                label = '<i class="fas fa-eye infotip text-info mr-2" title="<?php echo $lang->get('read'); ?>"></i>'
            }

            // Role badges: one per contributing role, showing its individual type
            let rolesBadges = ''
            if (folder.special === true) {
                // Direct user assignment, not role-based
                rolesBadges = '<span class="badge badge-primary"><?php echo $lang->get('user_specific_right'); ?></span>'
            } else if (Array.isArray(folder.roles) && folder.roles.length > 0) {
                folder.roles.forEach(role => {
                    const cls = typeBadgeClass[role.type] || 'badge-secondary'
                    rolesBadges += '<span class="badge ' + cls + ' mr-1 infotip" title="' + htmlEncode(role.type) + '">' +
                        htmlEncode(role.title) + '</span>'
                })
            }

            html += '<tr data-folder-type="' + htmlEncode(folder.type) + '">' +
                '<td>' + ident + htmlEncode(folder.title) +
                ' <small class="text-info">[' + folder.id + ']</small></td>' +
                '<td>' + label + '</td>' +
                '<td>' + rolesBadges + '</td>' +
                '</tr>'
        })

        html += '</tbody></table>'
        $('#row-folders-results').html(html)
        $('.infotip').tooltip()
    }

    // Toggle permission type filter and re-render table
    $(document).on('click', '.folder-type-filter', function() {
        $(this).toggleClass('active')
        if (allFolderData.length > 0) {
            renderFolderRightsTable(allFolderData)
        }
    })

    /**
     * Read the folder filter of the leaver risk modal.
     * @returns {Object} {folder_ids: Array<number>, include_children: number}
     */
    function leaverRiskFolderFilter() {
        return {
            folder_ids: ($('#leaver-risk-folders').val() || []).map(Number),
            include_children: $('#leaver-risk-include-children').is(':checked') ? 1 : 0,
        }
    }

    /**
     * Load the sign-in passkeys of a user into the passkeys modal.
     * @param {number} userId - The inspected user id
     */
    function loadUserWebauthnLogin(userId) {
        $.post(
            'sources/users.queries.php', {
                type: 'webauthn_login_admin_list',
                data: prepareExchangedData(JSON.stringify({ user_id: userId }), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>')
                const $list = $('#webauthn-login-admin-list')
                if (data.error !== false) {
                    $list.html($('<div class="text-danger">').text(data.message))
                    return
                }
                if (!data.credentials || data.credentials.length === 0) {
                    $list.html($('<span class="text-muted">').text(<?php echo json_encode($lang->get('webauthn_login_none'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>))
                    return
                }
                const $table = $('<table class="table table-sm table-striped mb-0"><tbody></tbody></table>')
                data.credentials.forEach((credential) => {
                    const $row = $('<tr>')
                    const $label = $('<td>').text(credential.label)
                    if (credential.passwordless === true) {
                        $label.append(' ', $('<span class="badge badge-success">').text(<?php echo json_encode($lang->get('webauthn_login_passwordless_badge'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>))
                    }
                    // Bound to a previous relying party ID: it can no longer sign in
                    if (credential.usable === false) {
                        $label.append(' ', $('<span class="badge badge-warning">')
                            .attr('title', <?php echo json_encode($lang->get('webauthn_login_other_rp_tip'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)
                            .text(<?php echo json_encode($lang->get('webauthn_login_other_rp'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>.replace('%s', credential.rp_id)))
                    }
                    // The passkey manager, when the name given to the passkey does not already say it
                    if (credential.authenticator && credential.authenticator !== credential.label) {
                        $label.append('<br>', $('<span class="text-muted small">').text(credential.authenticator))
                    }
                    const lastUsed = credential.last_used_at ? new Date(credential.last_used_at * 1000).toLocaleString() : <?php echo json_encode($lang->get('webauthn_never_used'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
                    $row.append(
                        $label,
                        $('<td class="text-muted small">').text(<?php echo json_encode($lang->get('webauthn_created'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?> + ': ' + new Date(credential.created_at * 1000).toLocaleString())
                            .append('<br>', document.createTextNode(<?php echo json_encode($lang->get('webauthn_last_used'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?> + ': ' + lastUsed)),
                        $('<td class="text-right text-nowrap">').append(
                            $('<button type="button" class="btn btn-sm btn-outline-danger webauthn-login-admin-delete">')
                                .attr('data-id', parseInt(credential.id, 10))
                                .html('<i class="fa-solid fa-trash mr-1"></i>' + $('<span>').text(<?php echo json_encode($lang->get('webauthn_login_delete'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>).html())
                        )
                    )
                    $table.find('tbody').append($row)
                })
                $list.empty().append($table)
            }
        )
    }

    // Two clicks: the first turns the button into a confirmation, the second revokes
    $(document).on('click', '.webauthn-login-admin-delete', function() {
        const $button = $(this)
        if ($button.data('armed') !== true) {
            $button.data('armed', true)
                .removeClass('btn-outline-danger').addClass('btn-danger')
                .text(<?php echo json_encode($lang->get('webauthn_login_admin_delete_confirm'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)
            return
        }
        const userId = $('#webauthn-login-admin-list').data('user-id')
        $button.prop('disabled', true)
        $.post(
            'sources/users.queries.php', {
                type: 'webauthn_login_admin_delete',
                data: prepareExchangedData(JSON.stringify({ user_id: userId, id: parseInt($button.attr('data-id'), 10) }), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>')
                toastr.remove()
                if (data.error !== false) {
                    toastr.error(data.message, '', { timeOut: 5000, progressBar: true })
                } else {
                    toastr.success('<?php echo $lang->get('done'); ?>', '', { timeOut: 1500 })
                }
                loadUserWebauthnLogin(userId)
            }
        )
    })

    /**
     * Load (or reload) the leaver risk report with the current folder filter.
     * @param {number} leaverUserId - The inspected user id
     */
    function loadLeaverRiskReport(leaverUserId) {
        const filter = leaverRiskFolderFilter()

        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

        $.post(
            'sources/users.queries.php', {
                type: 'get_leaver_risk_report',
                user_id: leaverUserId,
                folder_ids: filter.folder_ids,
                include_children: filter.include_children,
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);

                toastr.remove();
                if (data.error !== false) {
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return;
                }

                renderLeaverRiskTable(data.items);
                $('#leaver-risk-flag-all').prop('disabled', data.items.length === 0);
                toastr.success('<?php echo $lang->get('done'); ?>', '', { timeOut: 1000 });
            }
        );
    }

    // LEAVER RISK — re-generate the report with the selected folder filter
    $(document).on('click', '#leaver-risk-apply-filter', function() {
        const leaverUserId = $('#leaver-risk-flag-all').data('user-id')
        if (leaverUserId) {
            loadLeaverRiskReport(parseInt(leaverUserId))
        }
    })

    /**
     * Render the leaver risk report table (F3).
     * @param {Array} items - Shared items as returned by get_leaver_risk_report
     */
    function renderLeaverRiskTable(items) {
        if (!Array.isArray(items) || items.length === 0) {
            $('#leaver-risk-results').html('<div class="alert alert-success mb-0"><i class="fa-solid fa-check mr-2"></i><?php echo $lang->get('leaver_risk_no_items'); ?></div>')
            return
        }

        const statusBadge = {
            'not_flagged': '<span class="badge badge-secondary"><?php echo $lang->get('leaver_risk_status_not_flagged'); ?></span>',
            'pending':     '<span class="badge badge-warning"><?php echo $lang->get('leaver_risk_status_pending'); ?></span>',
            'resolved':    '<span class="badge badge-success"><?php echo $lang->get('leaver_risk_status_resolved'); ?></span>',
            'dismissed':   '<span class="badge badge-light"><?php echo $lang->get('leaver_risk_status_dismissed'); ?></span>',
        }

        let html = '<table class="table table-bordered table-striped" style="width:100%">' +
            '<thead><tr>' +
            '<th><?php echo $lang->get('label'); ?></th>' +
            '<th><?php echo $lang->get('folder'); ?></th>' +
            '<th><?php echo $lang->get('leaver_risk_other_users'); ?></th>' +
            '<th><?php echo $lang->get('leaver_risk_last_pw_change'); ?></th>' +
            '<th><?php echo $lang->get('status'); ?></th>' +
            '</tr></thead><tbody>'

        items.forEach(item => {
            const lastChange = item.last_pw_change > 0 ?
                new Date(item.last_pw_change * 1000).toLocaleDateString() :
                '-'
            html += '<tr>' +
                '<td>' + htmlEncode(item.label) + '</td>' +
                '<td>' + htmlEncode(item.folder_title) + '</td>' +
                '<td class="text-center">' + parseInt(item.other_users) + '</td>' +
                '<td>' + lastChange + '</td>' +
                '<td>' + (statusBadge[item.display_status] || '') + '</td>' +
                '</tr>'
        })

        html += '</tbody></table>'
        $('#leaver-risk-results').html(html)
    }

    // LEAVER RISK — flag every listed credential for rotation (F3)
    $(document).on('click', '#leaver-risk-flag-all', function() {
        const leaverUserId = $(this).data('user-id')
        if (!leaverUserId) {
            return
        }

        toastr.remove();
        toastr.info('<?php echo $lang->get('in_progress'); ?> ... <i class="fa-solid fa-circle-notch fa-spin fa-2x"></i>');

        const filter = leaverRiskFolderFilter()
        const data = {
            'user_id': parseInt(leaverUserId),
            'flag_all': 1,
            'folder_ids': filter.folder_ids,
            'include_children': filter.include_children,
        }

        $.post(
            'sources/users.queries.php', {
                type: 'flag_leaver_items_for_rotation',
                data: prepareExchangedData(JSON.stringify(data), 'encode', '<?php echo $session->get('key'); ?>'),
                key: '<?php echo $session->get('key'); ?>'
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', '<?php echo $session->get('key'); ?>');
                if (debugJavascript === true) console.log(data);

                toastr.remove();
                if (data.error !== false) {
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    return;
                }

                toastr.success(
                    '<?php echo $lang->get('leaver_risk_flagged'); ?> (' + data.flagged_count + ')',
                    '', { timeOut: 2000 }
                );

                // Refresh the report so the new pending badges show up
                loadLeaverRiskReport(parseInt(leaverUserId))
            }
        );
    })

    //]]>
</script>
