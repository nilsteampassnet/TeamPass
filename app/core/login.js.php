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
 * @file      login.js.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * @var TeampassClasses\Language\Language $lang
 * @var TeampassClasses\ConfigManager\ConfigManager $configManager
 * @var Symfony\Component\HttpFoundation\Session\Session $session
 * @var Symfony\Component\HttpFoundation\Request $request
 * @var array $SETTINGS
 */

?>
<script type="text/javascript">
    var debugJavascript = false;
    var mfaStepPending = false;
    var cachedMfaData = null;
    // Passkey second factor: the options the server sent and the submission to replay with
    // the assertion, kept until the ceremony succeeds so a click can start it again.
    var webauthnMfaPending = null;
    // Passwordless sign-in: the challenge is fetched ahead of the click, so that the click itself
    // starts the ceremony - a gesture some browsers require. One the browser refused to use is
    // kept here too, for the next click to sign.
    var passwordlessLoginPending = null;
    // The request for that challenge while it is on its way: one at a time, since the server only
    // keeps the last challenge it handed out.
    var passwordlessChallengeRequest = null;
    var passwordlessChallengeAskedAt = 0;
    // Turned off once the server refuses to hand out a challenge: nothing to fetch ahead.
    var passwordlessPrefetchEnabled = true;
    // An older challenge is replaced, not signed: the server forgets it 300 seconds after handing
    // it out (TP_WEBAUTHN_LOGIN_CEREMONY_TTL), and the browser gives the user up to 120 seconds
    // to answer (TP_WEBAUTHN_LOGIN_TIMEOUT_MS).
    const passwordlessChallengeMaxAge = 150000;
    var loginInProgress = false;
    var loginNavigationPending = false;
    var loginReadOnlyFields = null;
    var loginDisabledControls = null;

    // Encryption key shared with the server for this page. It is not read-only:
    // it is renewed in place when the server-side session has been garbage
    // collected while the login page stayed open (see recoverFromStaleSessionKey).
    var tpSessionKey = '<?php echo strval($session->get('key')); ?>';

    // Guard against an endless refresh loop: a single silent recovery is
    // attempted, any further failure falls back to the refresh dialog.
    var sessionKeyRecoveryDone = false;

    // Last moment the page was known to be in sync with the server-side session.
    var lastSessionKeyCheck = Date.now();
    var sessionKeyCheckInProgress = false;
    var sessionKeyCheckRequest = null;
    // Bound session housekeeping without limiting the LDAP/MFA authentication request.
    const sessionKeyRequestTimeout = 10000;

    /**
     * Freeze the submitted form while preserving controls already locked by the page.
     * Read-only text fields remain focusable when the response opens the MFA step.
     *
     * @returns {void}
     */
    function beginLoginAttempt() {
        if (loginInProgress === true) {
            return;
        }
        loginInProgress = true;
        loginReadOnlyFields = $('#login, #pw, #session_duration, #ga_code, #yubico_key, #yubico_user_id, #yubico_user_key')
            .filter(':not([readonly])').prop('readOnly', true);
        loginDisabledControls = $('.login-box button:enabled, .login-box input[type="radio"]:enabled')
            .prop('disabled', true);
        $('.login-box').attr('aria-busy', 'true');
    }

    /**
     * Release the form after the entire attempt, including a possible session-key retry.
     * Keep it locked while navigating away or waiting for the refresh dialog.
     *
     * @returns {void}
     */
    function finishLoginAttempt() {
        if (loginNavigationPending === true) {
            return;
        }
        if (loginReadOnlyFields !== null) {
            loginReadOnlyFields.prop('readOnly', false);
            loginReadOnlyFields = null;
        }
        if (loginDisabledControls !== null) {
            loginDisabledControls.prop('disabled', false);
            loginDisabledControls = null;
        }
        $('.login-box').attr('aria-busy', 'false');
        loginInProgress = false;
    }

    /**
     * Make network and client-side processing failures actionable without logging credentials.
     *
     * @returns {void}
     */
    function showLoginRequestError() {
        $('.login-box').show();
        toastr.remove();
        toastr.error(
            <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            <?php echo json_encode($lang->get('caution'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                timeOut: 5000,
                progressBar: true,
                positionClass: 'toast-bottom-right'
            }
        );
    }

    function hideForgotLocalPasswordLink() {
        $('#forgot-local-password-container').addClass('hidden');
        $('#forgot-local-password-link').prop('disabled', false);
    }

    /**
     * Detects the marker sent by identify.php when the exchanged data could not
     * be decoded because the session encryption key no longer exists server-side.
     *
     * @param {*} answer Raw answer received from the server
     *
     * @returns {boolean}
     */
    function isStaleSessionKeyAnswer(answer) {
        return typeof answer === 'string' && answer.indexOf('ERROR SESSION EXPIRED') !== -1;
    }

    /**
     * Saves what can safely be restored after a page refresh. The password is
     * deliberately never persisted: writing it to the local storage of a
     * password manager would be a security regression.
     *
     * @returns {void}
     */
    function storeLoginFormState() {
        store.update(
            'teampassUser', {},
            function(teampassUser) {
                teampassUser.login = $('#login').val();
                teampassUser.mfaSelector = $('#select2fa-otp').is(':checked');
                teampassUser.mfaCode = $('#ga_code').val();
                teampassUser.sessionDurationSelected = $('#session_duration').val();
                teampassUser.page_reload = 1;
            }
        );
    }

    /**
     * Asks the server for a fresh encryption key, then replays the pending
     * action. Used when the login page has been open longer than the
     * server-side session: the page repairs itself instead of showing an
     * alarming "session expired" message to a user who is not logged in yet.
     *
     * @param {function} onSuccess Action to replay once the key is renewed
     *
     * @returns {object|undefined} Promise covering renewal and the replayed action.
     */
    function recoverFromStaleSessionKey(onSuccess) {
        if (sessionKeyRecoveryDone === true) {
            showSessionRefreshDialog();
            return;
        }
        sessionKeyRecoveryDone = true;

        return $.ajax({
            url: 'sources/identify.php',
            type: 'POST',
            timeout: sessionKeyRequestTimeout,
            data: {
                type: 'refresh_session_key'
            }
        }).then(
            function(answer) {
                const parsed = safeParseJSONMaybe(answer);

                if (parsed.ok !== true || parsed.value === null ||
                    typeof parsed.value.key !== 'string' ||
                    parsed.value.key === ''
                ) {
                    showSessionRefreshDialog();
                    return;
                }

                tpSessionKey = parsed.value.key;
                lastSessionKeyCheck = Date.now();
                return onSuccess();
            },
            function() {
                showSessionRefreshDialog();
            }
        );
    }

    /**
     * Last resort when the page could not be repaired silently: explain why a
     * refresh is required and reload after a short countdown, restoring the
     * login so that only the password has to be typed again.
     *
     * @returns {void}
     */
    function showSessionRefreshDialog() {
        beginLoginAttempt();
        loginNavigationPending = true;
        let countdown = 5;

        storeLoginFormState();

        toastr.remove();
        showModalDialogBox(
            '#warningModal',
            '<i class="fas fa-sync-alt fa-lg text-primary mr-2"></i><?php echo addslashes($lang->get('login_page_refresh_needed')); ?>',
            '<p><?php echo addslashes($lang->get('login_page_refresh_needed_explanation')); ?></p>' +
            '<p class="text-muted mb-0">' +
            '<?php echo addslashes($lang->get('login_page_refresh_countdown')); ?>'.replace(
                '#seconds#',
                '<span id="login-refresh-countdown">' + countdown + '</span>'
            ) +
            '</p>',
            '<i class="fas fa-sync-alt mr-1"></i><?php echo addslashes($lang->get('login_page_refresh_now')); ?>',
            '',
            false,
            false,
            false
        );

        const refreshTimer = setInterval(function() {
            countdown--;
            $('#login-refresh-countdown').text(countdown);
            if (countdown <= 0) {
                clearInterval(refreshTimer);
                document.location.reload();
            }
        }, 1000);

        // beginLoginAttempt() disables every button of .login-box: should the
        // modal ever end up inside it again (unbalanced markup did exactly
        // that), "Refresh now" must stay clickable.
        $('#warningModalButtonAction').prop('disabled', false).off('click').on('click', function() {
            clearInterval(refreshTimer);
            document.location.reload();
        });
    }

    /**
     * Checks the page is still in sync with the server-side session when the tab
     * comes back to the foreground - typically after the computer woke up from
     * sleep. When the session has been garbage collected in the meantime, the
     * page repairs itself before the user submits anything.
     *
     * @returns {void}
     */
    function checkSessionKeyFreshness() {
        // Throttled: a focus event is fired on every click back into the window.
        if (loginInProgress === true || loginNavigationPending === true ||
            sessionKeyCheckInProgress === true || (Date.now() - lastSessionKeyCheck) < 300000) {
            return;
        }
        sessionKeyCheckInProgress = true;

        sessionKeyCheckRequest = $.ajax({
            url: 'sources/identify.php',
            type: 'POST',
            timeout: sessionKeyRequestTimeout,
            data: {
                type: 'is_session_key_valid',
                key: tpSessionKey
            }
        }).then(
            function(answer) {
                lastSessionKeyCheck = Date.now();

                const parsed = safeParseJSONMaybe(answer);
                if (parsed.ok !== true || parsed.value.valid === true) {
                    return;
                }

                // Nothing typed yet: a plain refresh is the cleanest recovery.
                if ($('#pw').val() === '') {
                    storeLoginFormState();
                    loginNavigationPending = true;
                    document.location.reload();
                    return;
                }

                // Credentials are being typed: renew the key without touching
                // the form, so nothing the user typed is lost.
                sessionKeyRecoveryDone = false;
                return recoverFromStaleSessionKey(function() {});
            }
        ).then(function() {
            sessionKeyCheckInProgress = false;
        }, function() {
            sessionKeyCheckInProgress = false;
        });
    }

    function resetMfaStep() {
        mfaStepPending = false;
        cachedMfaData = null;
        webauthnMfaPending = null;
        $('#2fa_user_selection').val('');
        $('#2fa_methods_selector').addClass('hidden');
        $('.div-2fa-method').addClass('hidden');
        $('.2fa_selector_select').prop('checked', false);
        $('#ga_code').val('').removeClass('ui-state-error');
        $('#yubico_key, #yubico_user_id, #yubico_user_key').val('').removeClass('ui-state-error');
    }

    function showForgotLocalPasswordLink(login) {
        if (typeof login === 'undefined' || String(login).trim() === '') {
            hideForgotLocalPasswordLink();
            return;
        }

        $('#forgot-local-password-container').removeClass('hidden');
    }

    // On page load
    $(function() {
        // Do we have to upgrade first
        <?php
        $upgradePending = upgradeRequired();
        if ($upgradePending === true) {
            ?>
            toastr.error(
                '<?php echo $lang->get('upgrade_requested_more'); ?>',
                '<h2></i><?php echo $lang->get('upgrade_requested'); ?></h2>',
                {
                    positionClass: "toast-bottom-full-width",
                    preventDuplicates: true,
                    tapToDismiss: false
                }
            );

            $('#but_identify_user, #but_login_with_oauth2, #but_login_with_passkey').prop('disabled', true);
            <?php
        }
        ?>

        // Set focus on login input
        $('#login').focus();
        $('#login, #pw').on('input', function() {
            hideForgotLocalPasswordLink();
            resetMfaStep();
        });

        // Page has beed reloaded due to session key inconsistency
        if (store.get('teampassUser') !== null && typeof store.get('teampassUser') !== 'undefined' && store.get('teampassUser').page_reload === 1) {
            // Set previous values
            $("#login").val(store.get('teampassUser').login);
            $("#select2fa-otp").prop('checked', store.get('teampassUser').mfaSelector);
            $("#ga_code").val(store.get('teampassUser').mfaCode);
            if (typeof store.get('teampassUser').sessionDurationSelected !== 'undefined' &&
                store.get('teampassUser').sessionDurationSelected !== null
            ) {
                $('#session_duration').val(store.get('teampassUser').sessionDurationSelected);
            }

            // The password is never persisted: point the user straight at it.
            if ($('#login').val() !== '') {
                $('#pw').focus();
                toastr.info(
                    '<?php echo addslashes($lang->get('login_page_refreshed_retype_password')); ?>',
                    '', {
                        timeOut: 6000,
                        progressBar: true,
                        positionClass: "toast-bottom-right"
                    }
                );
            }

            // Update session
            store.update(
                'teampassUser', {},
                function(teampassUser) {
                    teampassUser.page_reload = 0;
                }
            );
        }

        // Repair the page when the tab comes back to the foreground after the
        // server-side session has been garbage collected (computer sleep, long
        // idle time...), so the user never submits credentials with a dead key.
        $(document).on('visibilitychange', function() {
            if (document.visibilityState === 'visible') {
                checkSessionKeyFreshness();
            }
        });
        $(window).on('focus', checkSessionKeyFreshness);

        // Back navigation from an identity provider can restore this locked page
        // from the browser cache. Reload to obtain the current server session.
        $(window).on('pageshow', function(event) {
            if (event.originalEvent.persisted === true && loginNavigationPending === true) {
                document.location.reload();
            }
        });

        // Manage case of oauth2 login
        var userOauth2Info = <?php echo empty($userOauth2InfoJson) ? 'null' : $userOauth2InfoJson; ?>;
        var autoLogin = parseInt(<?php echo $SETTINGS['oauth2_auto_login'] ?? 0; ?>);
        var loginForm = parseInt(<?php echo str_contains($session->get('user-initial_url') ?? '', 'loginForm') ? 1 : 0; ?>);
        var upgradePending = <?php echo $upgradePending === true ? 'true' : 'false'; ?>;
        var httpRequestLogin = <?php echo ($loginHttpRequest ?? false) === true ? 'true' : 'false'; ?>;
        // Case of oauth2 login
        if (userOauth2Info !== null && userOauth2Info['oauth2TokenUsed'] === false) {
            // disable token
            userOauth2Info['oauth2TokenUsed'] = true;
            // get the Teampass login from userPrincipalName
            userOauth2Info['login'] = userOauth2Info['userPrincipalName'].split("@")[0];

            // ID exists only with azure. Use the sub with generic oauth provider.
            const user_id = userOauth2Info['id'] ?? userOauth2Info['sub'];

            $("#login").val(userOauth2Info['login']);
            $("#pw").val(hashUserId(user_id));
            
            // store userOauth2Info   
            store.set(
                'userOauth2Info', userOauth2Info
            );
            
            if (debugJavascript === true) {
                console.log("We have an oauth2 login");
            }

            // Hide login form to avoid confusion.
            $('.login-box').hide();

            // launch identification process inside Teampass.
            launchIdentify(false, "", "", false);
        } else {
            // clear userOauth2Info
            store.set(
                'userOauth2Info', ''
            );

            if (httpRequestLogin === true) {
                // Credentials of the web server: not right after a logout, nor on the return from Duo
                if (loginForm === 0 && upgradePending === false && $('#duo_code').val() === '') {
                    launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>');
                }
            // Auto login with OAuth2 provider, unless the server would refuse the sign-in anyway
            } else if (autoLogin === 1 && loginForm === 0 && upgradePending === false) {
                launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>', false, true);
            }
        }

        // Prepare iCheck format for checkboxes
        $('input[type="checkbox"].flat-blue').iCheck({
            checkboxClass: 'icheckbox_flat-blue'
        });

        // Manage DUO SEC login
        if ($("#2fa_user_selection").val() === "duo" && $("#duo_code").val() !== "" && $("#duo_state").val() !== "") {
            if (debugJavascript === true) {
                console.log('After identify_duo_user_check');
                console.log('{ Duo code: ' + $("#duo_code").val() + ', Duo state: ' + $("#duo_state").val() + '}');
            }
            
            toastr.success(
                '<?php echo $lang->get('loading_main_page'); ?><i class="fas fa-circle-notch fa-spin ml-3"></i>',
                '<h5><?php echo $lang->get('please_wait'); ?></h5>',
                {
                    positionClass: "toast-top-center",
                    preventDuplicates: true
                }
            );
            
            // Launch identification process inside Teampass.
            if (debugJavascript === true) {
                console.log('User starts auth through Duo');
            }
            
            launchIdentify(true, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>');
        }

        // Click on log in button
        $('#but_identify_user').click(function() {
            if (loginInProgress === true || loginNavigationPending === true) {
                return;
            }
            if (debugJavascript === true) {
                console.log('User starts auth through button but_identify_user click');
            }
            // Clear userOauth2Info
            store.set('userOauth2Info', '');
            launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>');
        });

        // Passkey second factor. Without a pending challenge the button asks the server for
        // one; with it, the click starts the ceremony itself, as a gesture Safari requires.
        $('#webauthn-2fa-button').click(function() {
            if (loginInProgress === true || loginNavigationPending === true) {
                return;
            }
            if (webauthnMfaPending === null) {
                launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>');
                return;
            }
            beginLoginAttempt();
            $.when(runWebauthnSecondFactor(false)).then(finishLoginAttempt, function() {
                finishLoginAttempt();
                showLoginRequestError();
            });
        });

        // Passwordless sign-in with a passkey. Browsers only run passkeys in a secure context
        // (HTTPS or localhost): elsewhere the button could only fail.
        if (window.isSecureContext !== true) {
            $('#but_login_with_passkey').addClass('hidden');
        }
        $('#but_login_with_passkey').click(function() {
            if (debugJavascript === true) {
                console.log('User starts a passwordless sign-in with a passkey');
            }
            launchPasswordlessLogin();
        });
        // Fetch the challenge ahead of that click, and keep one ready while the page is looked at
        if ($('#but_login_with_passkey').length > 0 && window.isSecureContext === true) {
            prefetchPasswordlessChallenge();
            setInterval(prefetchPasswordlessChallenge, 30000);
            $(document).on('visibilitychange', prefetchPasswordlessChallenge);
        }

        // Click on log in button with Azure Entra
        if($("#but_login_with_oauth2").length > 0) {
            $('#but_login_with_oauth2').click(function() {
                if (loginInProgress === true || loginNavigationPending === true) {
                    return;
                }
                if (debugJavascript === true) {
                    console.log('User starts auth through button but_login_with_oauth2 click');
                }
                launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>', false, true);
            });
        }
        
        // Relaunch authentication
        // The stored OAuth2 context may be absent (never set, or already consumed by
        // launchIdentify above), so it must never be dereferenced blindly.
        const storedOauth2Info = store.get('userOauth2Info');
        if (($("#pw").val() !== "" || $("#login").val() !== "")
            && storedOauth2Info !== null && typeof storedOauth2Info === 'object'
            && storedOauth2Info.oauth2LoginOngoing === false
        ) {
            $(this).delay(500).queue(function() {
                if($("#but_identify_user").length > 0) {
                    document.getElementById('but_identify_user').click();
                }
                $(this).dequeue();
            });
        }
        
        // Show tooltips
        $('.infotip').tooltip();
    });
    
    // Ensure session is ready in case of disconnection
    const teampassSettings = store.get('teampassSettings');
    if (teampassSettings === null || typeof teampassSettings === 'undefined' || Object.keys(teampassSettings).length === 0) {
        store.set(
            'teampassSettings', {},
            function(teampassSettings) {}
        );
        $.when(
            // Load teampass settings
            (function() {
                return loadSettings();
            })()
        ).then(function() {
            // MFA display is deferred to after user-specific check
        });

    } else {
        // MFA display is deferred to after user-specific check
    }



    $('.submit-button').keypress(function(event) {
        if (event.keyCode === 10 || event.keyCode === 13) {
            event.preventDefault();
            launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>', '');
        }
    });

    $('#yubico_key').change(function(event) {
        launchIdentify(false, '<?php echo isset($nextUrl) === true ? $nextUrl : ''; ?>', '');
        event.preventDefault();
    });


    $(document).on('click', '#register-yubiko-key', function() {
        $('#yubiko-new-key').removeClass('hidden');
    });


    $("#new-user-password")
        .simplePassMeter({
            "requirements": {},
            "container": "#new-user-password-strength",
            "defaultText": "<?php echo $lang->get('index_pw_level_txt'); ?>",
            "ratings": [{
                    "minScore": 0,
                    "className": "meterFail",
                    "text": "<?php echo $lang->get('complex_level0'); ?>"
                },
                {
                    "minScore": 25,
                    "className": "meterWarn",
                    "text": "<?php echo $lang->get('complex_level1'); ?>"
                },
                {
                    "minScore": 50,
                    "className": "meterWarn",
                    "text": "<?php echo $lang->get('complex_level2'); ?>"
                },
                {
                    "minScore": 60,
                    "className": "meterGood",
                    "text": "<?php echo $lang->get('complex_level3'); ?>"
                },
                {
                    "minScore": 70,
                    "className": "meterGood",
                    "text": "<?php echo $lang->get('complex_level4'); ?>"
                },
                {
                    "minScore": 80,
                    "className": "meterExcel",
                    "text": "<?php echo $lang->get('complex_level5'); ?>"
                },
                {
                    "minScore": 90,
                    "className": "meterExcel",
                    "text": "<?php echo $lang->get('complex_level6'); ?>"
                }
            ]
        })
        .bind({
            "score.simplePassMeter": function(jQEvent, score) {
                $("#new-user-password-complexity-level").val(score);
            }
        }).change({
            "score.simplePassMeter": function(jQEvent, score) {
                $("#new-user-password-complexity-level").val(score);
            }
        });


    /**
     * Undocumented function
     *
     * @return void
     */
    $('#but_confirm_new_password').click(function() {
        if ($('#new-user-password').val() !== '' &&
            $('#new-user-password').val() === $('#new-user-password-confirm').val()
        ) {
            // Check if current pwd expected
            if ($('#current-user-password').val() === '' &&
                $('#current-user-password-div').hasClass('hidden') === false &&
                $('#confirm-no-current-password').is(':checked') === false
            ) {
                // Alert
                toastr.remove();
                toastr.error(
                    '<?php echo $lang->get('current_password_mandatory'); ?>',
                    '<?php echo $lang->get('caution'); ?>', {
                        timeOut: 5000,
                        progressBar: true
                    }
                );
                return false;
            }

            // Prepare data
            // IMPORTANT: Do NOT sanitize passwords (fix 3.1.5.10)
            var data = {
                "new_pw": $("#new-user-password").val(),
                "current_pw": $("#current-user-password").val(),
                "complexity": $('#new-user-password-complexity-level').val(),
                "change_request": 'reset_user_password_expected',
                "user_id": store.get('teampassUser').user_id,
            };

            // Send query
            $.post(
                'sources/main.queries.php', {
                    type: 'change_pw',
                    type_category: 'action_password',
                    key: store.get('teampassUser').sessionKey,
                    data: prepareExchangedData(JSON.stringify(data), 'encode', store.get('teampassUser').sessionKey)
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', store.get('teampassUser').sessionKey);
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
                            '<?php echo $lang->get('password_changed'); ?>',
                            '', {
                                timeOut: 1000
                            }
                        );

                        // Check if user has a old DEFUSE PSK
                        if (store.get('teampassUser').user_has_psk === true) {
                            $('#card-user-treat-psk').removeClass('hidden');
                            $('.confirm-password-card-body').addClass('hidden');
                        } else {
                            // Reload the current page
                            location.reload(true);
                        }
                    }
                }
            );
        } else {
            // Alert
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('confirmation_seems_wrong'); ?>',
                '<?php echo $lang->get('caution'); ?>', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        }
    });


    $(document).on('click', '#but_confirm_defuse_psk', function() {
        console.log("START RE-ENCRYPTING PERSONAL ITEMS --> " + $('#user-old-defuse-psk').val());

        if ($('#user-old-defuse-psk').val() !== '') {
            toastr.remove();
            toastr.info(
                '<?php echo $lang->get('in_progress'); ?><i class="fas fa-circle-notch fa-spin fa-2x ml-3"></i>'
            );

            // Prepare data
            var data = {
                "psk": $("#user-old-defuse-psk").val(),
            };

            //
            $.post(
                "sources/main.queries.php", {
                    type: "convert_items_with_personal_saltkey_start",
                    data: prepareExchangedData(JSON.stringify(data), "encode", store.get('teampassUser').sessionKey),
                    key: store.get('teampassUser').sessionKey
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', store.get('teampassUser').sessionKey);
                    if (debugJavascript === true) console.log(data);

                    // Is there an error?
                    if (data.error === true) {
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    } else {
                        if (data.items_list.length > 0 || data.files_list.length > 0) {
                            encryptPersonalItems(data.items_list, data.files_list, data.psk);
                        } else {
                            // Finished
                            toastr.remove();
                            toastr.success(
                                '<?php echo $lang->get('alert_page_will_reload'); ?>',
                                '', {
                                    timeOut: 10000
                                }
                            );
                            location.reload();
                        }

                        /**
                         *
                         */
                        function encryptPersonalItems(items, files, psk) {
                            if (debugJavascript === true) {
                                console.log('----\n' + psk);
                                console.log(items);
                            }
                            if (items.length > 0 || files.length > 0) {
                                // Manage files & items
                                // Prepare data
                                var data = {
                                    "psk": psk,
                                    'files': files,
                                    'items': items,
                                };

                                // Launch query
                                $.post(
                                    "sources/main.queries.php", {
                                        type: "convert_items_with_personal_saltkey_progress",
                                        data: prepareExchangedData(JSON.stringify(data), "encode", store.get('teampassUser').sessionKey),
                                        key: tpSessionKey
                                    },
                                    function(data) {
                                        data = prepareExchangedData(data, store.get('teampassUser').sessionKey);

                                        // Is there an error?
                                        if (data.error === true) {
                                            toastr.remove();
                                            toastr.error(
                                                data.message,
                                                '<?php echo $lang->get('caution'); ?>', {
                                                    timeOut: 5000,
                                                    progressBar: true
                                                }
                                            );
                                        } else {
                                            // Loop on items / files
                                            encryptPersonalItems(data.items_list, data.files_list);
                                        }
                                    }
                                );
                            } else {
                                // Finisehd
                                toastr.remove();
                                toastr.success(
                                    '<?php echo $lang->get('alert_page_will_reload'); ?>',
                                    '', {
                                        timeOut: 10000
                                    }
                                );
                                location.reload();
                            }
                        }
                    }
                }
            );
        } else {
            // Alert
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('empty_psk'); ?>',
                '<?php echo $lang->get('caution'); ?>', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        }
    });

    // Local password recovery
    $(document).on('click', '#forgot-local-password-link', function(event) {
        event.preventDefault();

        const login = $('#login').val().trim();
        if (login === '') {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('error_bad_credentials'); ?>',
                '<?php echo $lang->get('caution'); ?>', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            return false;
        }

        $('#forgot-local-password-link').prop('disabled', true);
        toastr.remove();
        toastr.info(
            '<?php echo $lang->get('in_progress'); ?><i class="fas fa-circle-notch fa-spin fa-2x ml-3"></i>',
            '', {
                positionClass: "toast-top-center"
            }
        );

        $.post(
            'sources/identify.php',
            {
                type: 'request_forgot_local_password',
                data: prepareExchangedData(
                    JSON.stringify({
                        login: login
                    }),
                    'encode',
                    tpSessionKey
                )
            },
            function(receivedData) {
                let data = {};

                try {
                    data = prepareExchangedData(
                        receivedData,
                        'decode',
                        tpSessionKey
                    );
                } catch (e) {
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('server_answer_error'); ?>',
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                    $('#forgot-local-password-link').prop('disabled', false);
                    return false;
                }

                toastr.remove();
                if (data.error === true) {
                    toastr.error(
                        data.message,
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 7000,
                            progressBar: true
                        }
                    );
                    $('#forgot-local-password-link').prop('disabled', false);
                    return false;
                }

                $('#pw').val('');
                hideForgotLocalPasswordLink();
                toastr.success(
                    data.message,
                    '', {
                        timeOut: 8000,
                        progressBar: true
                    }
                );
            }
        ).fail(function() {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('server_answer_error'); ?>',
                '<?php echo $lang->get('caution'); ?>', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
            $('#forgot-local-password-link').prop('disabled', false);
        });
        return false;
    });

    $(document).on('click', '#but_confirm_forgot_defuse_psk', function() {
        // Is the user sure?
        showModalDialogBox(
            '#warningModal',
            '<?php echo $lang->get('your_attention_is_required'); ?>',
            '<?php echo $lang->get('i_cannot_remember_info'); ?>',
            '<?php echo $lang->get('confirm'); ?>',
            '<?php echo $lang->get('cancel'); ?>'
        );

        // Actions on modal buttons
        $(document).on('click', '#warningModalButtonAction', function() {
            // Disable buttons && field
            $('.btn-block, #user-old-defuse-psk').attr("disabled", "disabled");

            // Now launch query
            $.post(
                "sources/main.queries.php", {
                    type: "user_forgot_his_personal_saltkey",
                    key: store.get('teampassUser').sessionKey
                },
                function(data) {
                    data = prepareExchangedData(data, store.get('teampassUser').sessionKey);

                    // Is there an error?
                    if (data.error === true) {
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
                            '<?php echo $lang->get('alert_page_will_reload'); ?>',
                            '', {
                                timeOut: 10000
                            }
                        );

                        location.reload();
                    }
                }
            );
        });
        $(document).on('click', '#warningModalButtonClose', function() {
            toastr.remove();
            toastr.error(
                '<?php echo $lang->get('cancel'); ?>',
                '<?php echo $lang->get('caution'); ?>', {
                    timeOut: 5000,
                    progressBar: true
                }
            );
        });
    });

    /**
     * Start one primary-factor or MFA submission, including any pending key renewal.
     *
     * @param {boolean} isDuo Whether this is the Duo callback.
     * @param {string} redirect Requested destination after authentication.
     * @param {string} psk Personal salt key, when supplied.
     * @param {boolean} oauth2 Whether to navigate to the OAuth2 provider.
     * @returns {object|boolean} Completion promise, or false when no request is needed.
     */
    function launchIdentify(isDuo, redirect, psk, oauth2 = false) {
        if (loginInProgress === true || loginNavigationPending === true) {
            return false;
        }
        if (redirect == undefined) {
            redirect = ""; //Check if redirection
        }

        // manage OAUTH2 login
        // in this case we need to redirect in order to load oauth2 login page
        if (oauth2 === true) {
            beginLoginAttempt();
            loginNavigationPending = true;
            document.location.href="includes/core/login.oauth2.php";
            return false;
        }

        // Check credentials are set
        if (($("#pw").val() === "" || $("#login").val() === "") && isDuo !== true) {
            // Show warning
            if ($("#pw").val() === "") $("#pw").addClass("ui-state-error");
            if ($("#login").val() === "") $("#login").addClass("ui-state-error");

            // Clear 2fa code
            if ($("#yubico_key").length > 0) {
                $("#yubico_key").val("");
            }
            if ($("#ga_code").length > 0) {
                $("#ga_code").val("");
            }
            return false;
        }

        // Yubico check only relevant when MFA step is already showing
        if (mfaStepPending === true) {
            var user2FaMethod = $("input[name=2fa_selector_select]:checked").data('mfa');
            if (user2FaMethod === "yubico" && $("#yubico_key").val() === "") {
                $("#yubico_key").addClass("ui-state-error");
                return false;
            }
        }

        beginLoginAttempt();
        if (isDuo !== true) {
            toastr.remove();
            toastr.info(
                '<?php echo $lang->get('in_progress'); ?><i class="fas fa-circle-notch fa-spin fa-2x ml-3"></i>',
                '', {
                    positionClass: "toast-top-center"
                }
            );
        }

        // A focus-triggered key renewal may already be running. Wait for it before
        // encrypting credentials; its late response must not race this submission.
        return $.when(sessionKeyCheckRequest).then(function() {
            if (loginNavigationPending === true) {
                return;
            }

            // The server requests MFA only after validating the primary factor.
            mfaStepPending = false;
            return buildMfaDataAndIdentify(isDuo, redirect, psk, cachedMfaData);
        }).then(finishLoginAttempt, function() {
            finishLoginAttempt();
            showLoginRequestError();
        });
    }

    /**
     * Builds MFA data payload and calls identifyUser
     *
     * @param {boolean} isDuo
     * @param {string} redirect
     * @param {string} psk
     * @param {object|null} availableMfaMethods - MFA methods returned after primary auth
     * @returns {object|boolean} Authentication promise, or false for missing MFA input.
     */
    function buildMfaDataAndIdentify(isDuo, redirect, psk, availableMfaMethods) {
        // Keep the OAuth2 context before clearing the store: it is cleared here but
        // still needed at the end of this function to build the identify payload.
        const oauth2Info = store.get('userOauth2Info') || {};

        // Clear localstorage
        store.remove('teampassApplication');
        store.remove('teampassSettings');
        store.remove('teampassUser');
        store.remove('teampassItem');
        store.remove('userOauth2Info');

        var randomstring = CreateRandomString(10);
        var d = new Date();
        var TimezoneOffset = d.getTimezoneOffset() * 60;
        var client_info = '';

        if (debugJavascript === true) {
            console.log('KEY : ' + tpSessionKey)
        }

        let mfaData = {},
            mfaMethod = '';

        // Determine selected MFA method.
        // Prefer the hidden input #2fa_user_selection (reliably set by showMFAMethodForUser),
        // then fall back to the checked radio button, then to the first enabled method.
        if (availableMfaMethods !== null && availableMfaMethods.mfa_required === true) {
            const hiddenSelection = $('#2fa_user_selection').val();
            if (hiddenSelection && hiddenSelection !== '') {
                mfaMethod = hiddenSelection;
            } else if ($(".2fa_selector_select:checked").length > 0) {
                mfaMethod = $(".2fa_selector_select:checked").data('mfa') || '';
            } else {
                if (availableMfaMethods.google === true) {
                    mfaMethod = 'google';
                } else if (availableMfaMethods.duo === true) {
                    mfaMethod = 'duo';
                } else if (availableMfaMethods.yubico === true) {
                    mfaMethod = 'yubico';
                } else if (availableMfaMethods.webauthn === true) {
                    mfaMethod = 'webauthn';
                }
            }
        }

        // Google 2FA
        if (mfaMethod === 'google' && availableMfaMethods !== null && availableMfaMethods.google === true) {
            mfaData['GACode'] = $('#ga_code').val();
        }

        // Yubico
        if (mfaMethod === 'yubico' && availableMfaMethods !== null && availableMfaMethods.yubico === true) {
            if ($('#yubico_key').val() !== undefined && $('#yubico_key').val() !== '') {
                mfaData['yubico_key'] = $('#yubico_key').val();
                mfaData['yubico_user_id'] = $('#yubico_user_id').val();
                mfaData['yubico_user_key'] = $('#yubico_user_key').val();
            } else {
                $('#yubico_key').focus();
                toastr.remove();
                toastr.info(
                    '<?php echo $lang->get('press_your_yubico_key'); ?>',
                    '<?php echo $lang->get('caution'); ?>', {
                        timeOut: 5000,
                        progressBar: true,
                        positionClass: "toast-top-center"
                    }
                );
                return false;
            }
        }

        // Other values
        mfaData['login'] = ($('#login').val());
        // No password field when the web server provides the credentials
        mfaData['pw'] = ($('#pw').val() ?? '');
        mfaData['duree_session'] = ($('#session_duration').val());
        mfaData['screenHeight'] = $('body').innerHeight();
        mfaData['randomstring'] = randomstring;
        mfaData['TimezoneOffset'] = TimezoneOffset;
        mfaData['client'] = client_info;
        mfaData['user_2fa_selection'] = mfaMethod;

        if (isDuo === true && $("#duo_code").val() !== "" && $("#duo_state").val() !== "") {
            mfaData['duo_code'] = sanitizeString($("#duo_code").val());
            mfaData['duo_state'] = sanitizeString($("#duo_state").val());
            mfaData['user_2fa_selection'] = 'duo';
        } else if (mfaMethod === 'duo' && isDuo !== true) {
            mfaData['duo_status'] = 'start_duo_auth';
        }

        if (debugJavascript === true) {
            console.log('Data submitted to identifyUser:');
            console.log({...mfaData, ...oauth2Info});
        }

        return identifyUser(redirect, psk, mfaData, randomstring, oauth2Info);
    }

    /**
     * Submit the captured credentials and return the complete session-key retry chain.
     *
     * @param {string} redirect Requested destination after authentication.
     * @param {string} psk Personal salt key, when supplied.
     * @param {object} data Credentials and MFA data for this attempt.
     * @param {string} randomstring Nonce expected in the successful response.
     * @param {object} oauth2Info OAuth2 callback context, when present.
     * @returns {object} Authentication response promise.
     */
    function identifyUser(redirect, psk, data, randomstring, oauth2Info) {
        // Base64 encode sensitive data
        const sharedData = {
            ...data,
            pw: btoa(unescape(encodeURIComponent(data.pw))),
            ...oauth2Info
        };

        // Captured here because the answer handler shadows `data` with its own
        // decoded payload, making the arguments unreachable from inside it.
        const replayIdentify = function() {
            return identifyUser(redirect, psk, data, randomstring, oauth2Info);
        };
        // The passkey second factor answers the challenge with the same submission
        const replayWithWebauthnAssertion = function(assertion) {
            return identifyUser(redirect, psk, Object.assign({}, data, { webauthn_assertion: assertion }), randomstring, oauth2Info);
        };

        //send query
        return $.post(
            "sources/identify.php", {
                type: "identify_user",
                login: sharedData.login,
                data: prepareExchangedData(
                    JSON.stringify(sharedData),
                    'encode',
                    tpSessionKey
                ),
                xhrFields: {
                    withCredentials: true
                },
            }
        ).then(
            function(receivedData) {
                // The page has been open longer than the server-side session:
                // its encryption key is gone and the credentials could not be
                // decoded. Renew the key and replay the submission silently,
                // rather than showing a "session expired" warning to a user who
                // is precisely trying to open a session.
                if (isStaleSessionKeyAnswer(receivedData) === true) {
                    return recoverFromStaleSessionKey(replayIdentify);
                }

                // The answer is exploitable: allow a future recovery again.
                sessionKeyRecoveryDone = false;

                try {
                    var data = prepareExchangedData(
                        receivedData,
                        "decode",
                        tpSessionKey
                    );
                } catch (e) {
                    // The session key baked into the page may be stale (the
                    // server-side session was regenerated since the page was
                    // rendered). Reload once to resync the key and restore the
                    // form before surfacing a generic error.
                    if (sessionStorage.getItem('teampassKeyResyncDone') !== '1') {
                        sessionStorage.setItem('teampassKeyResyncDone', '1');
                        store.update(
                            'teampassUser', {},
                            function(teampassUser) {
                                teampassUser.login = $('#login').val();
                                teampassUser.mfaSelector = $('#select2fa-otp').is(':checked');
                                teampassUser.mfaCode = $('#ga_code').val();
                                teampassUser.page_reload = 1;
                            }
                        );
                        loginNavigationPending = true;
                        document.location.reload(true);
                        return false;
                    }
                    toastr.remove();
                    toastr.error(
                        '<?php echo $lang->get('server_answer_error'); ?>',
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 5000,
                            progressBar: true,
                            positionClass: "toast-bottom-right"
                        }
                    );
                    return false;
                }

                // Decode succeeded: clear any pending key-resync guard so a
                // future genuine key drift can recover again.
                sessionStorage.removeItem('teampassKeyResyncDone');

                if (debugJavascript === true) {
                    console.info('Identification answer:')
                    console.log('SESSION KEY is: ' + data.session_key);
                    console.log(data);
                }
                
                // Maintenance mode is enabled?
                if (data.error === 'maintenance_mode_enabled') {
                    toastr.remove();
                    toastr.warning(
                        '<?php echo $lang->get('index_maintenance_mode_admin'); ?>',
                        '<?php echo $lang->get('caution'); ?>', {
                            timeOut: 0,
                            positionClass: "toast-bottom-right"
                        }
                    );
                    return false;
                }

                // Server detected that MFA is required after validating the primary factor.
                if (data.value === '2fa_not_set' || data.error === '2fa_not_set') {
                    toastr.remove();
                    mfaStepPending = true;

                    // The OAuth2 auto-continue path hides the login box before submitting the
                    // primary factor. MFA is asked for after that factor is validated, so the
                    // box must be restored here or the user is left on a blank page.
                    $('.login-box').show();

                    // The server always returns the available MFA methods with
                    // the 2fa_not_set response, so use them directly and fall
                    // back to the cached set only if they are missing.
                    if (typeof data.mfa_methods !== 'undefined') {
                        cachedMfaData = data.mfa_methods;
                    }
                    let continueWithoutInput = false;
                    if (cachedMfaData !== null) {
                        continueWithoutInput = showMFAMethodForUser(cachedMfaData);
                    }
                    if (data.mfa_enrollment_started === true) {
                        const mfaEnrollmentMessage = (
                            typeof data.email_result !== 'undefined' &&
                            data.email_result !== ''
                        ) ? data.email_result : data.mfa_enrollment_message;
                        toastr.success(
                            mfaEnrollmentMessage,
                            '<?php echo $lang->get('success'); ?>',
                            {
                                timeOut: 5000,
                                progressBar: true,
                                positionClass: "toast-bottom-right"
                            }
                        );
                    }

                    // Duo asks for nothing on this page (issue #5401): continue this
                    // attempt instead of waiting for a second click on an unchanged form.
                    // Returning the request keeps the form locked until Duo answers. A
                    // submission that already started Duo is never chained again.
                    if (continueWithoutInput === true && sharedData.duo_status !== 'start_duo_auth') {
                        toastr.info(
                            '<?php echo $lang->get('in_progress'); ?><i class="fas fa-circle-notch fa-spin fa-2x ml-3"></i>',
                            '', {
                                positionClass: "toast-top-center"
                            }
                        );
                        return buildMfaDataAndIdentify(false, redirect, psk, cachedMfaData);
                    }
                    return false;
                }

                if (data.error === true) {
                    if (typeof data.extra !== 'undefined') {
                        if (data.extra === 'ad_user_created') {
                            toastr.remove();
                            toastr.info(
                                '<?php echo $lang->get('ad_user_created_automatically'); ?>',
                                '<?php echo $lang->get('your_attention_please'); ?>', {
                                    timeOut: 0,
                                    positionClass: "toast-top-center"
                                }
                            );
                            return false;
                        } else if (data.extra === 'oauth2_user_not_found') {
                            if (data.primary_auth_failed === true) {
                                resetMfaStep();
                            }
                            toastr.remove();
                            toastr.error(
                                data.message,
                                '<?php echo $lang->get('caution'); ?>', {
                                    timeOut: 5000,
                                    progressBar: true,
                                    positionClass: "toast-bottom-right"
                                }
                            );
                            $('.login-box').show();
                            return false;
                        } else if (data.extra === 'oauth2_user_created') {
                            toastr.remove();
                            toastr.info(
                                '<?php echo $lang->get('your_attention_please'); ?>',
                                '<?php echo $lang->get('oauth2_user_created_automatically'); ?>', {
                                    timeOut: 0,
                                    positionClass: "toast-top-center"
                                }
                            );
                            return false;
                        }
                    }  else if (data.error === true || data.error !== '') {
                        if (data.primary_auth_failed === true) {
                            resetMfaStep();
                        }
                        // Restore the form hidden by the OAuth2 auto-continue path, so the
                        // failure is actionable instead of leaving an empty page behind.
                        $('.login-box').show();
                        toastr.remove();
                        toastr.error(
                            data.message,
                            '<?php echo $lang->get('caution'); ?>',
                            {
                                timeOut: 10000,
                                progressBar: true,
                                positionClass: "toast-bottom-right"
                            }
                        );
                        if(data.ga_bad_code === true)
                        {
                            $("#ga_code").addClass("ui-state-error");
                        }
                        if (data.forgot_password_available === true) {
                            showForgotLocalPasswordLink($('#login').val());
                        } else {
                            hideForgotLocalPasswordLink();
                        }
                    } else {
                        toastr.remove();
                        toastr.error(
                            '<?php echo $lang->get('error_bad_credentials'); ?>',
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true,
                                positionClass: "toast-bottom-right"
                            }
                        );
                    }
                } else if (data.error === false && data.mfaStatus === 'ga_temporary_code_correct') {
                    $('#div-2fa-google-qr')
                        .removeClass('hidden')
                        .html('<div class="col-12 alert alert-info">' +
                            '<div class="d-flex justify-content-center" id="div-2fa-google-qr-canvas"></div>' +
                            '<p class="text-center mt-2"><i class="fas fa-mobile-alt fa-lg mr-1"></i>' +
                            '<?php echo $lang->get('mfa_flash'); ?></p></div>');
                    // Render the QR code locally from the otpauth:// URI (no external service)
                    renderTotpQrCode('div-2fa-google-qr-canvas', data.qr_text);
                    $('#ga_code')
                        .val('')
                        .focus();

                    toastr.remove();
                    toastr.success(
                        '<?php echo $lang->get('done'); ?>',
                        '', {
                            timeOut: 1000
                        }
                    );
                } else if (data.error === false && typeof data.webauthn_options === 'object' && data.webauthn_options !== null) {
                    // Passkey as a second factor: the server sent its challenge
                    webauthnMfaPending = {
                        options: data.webauthn_options,
                        replay: replayWithWebauthnAssertion
                    };
                    $('#div-2fa-webauthn').removeClass('hidden');
                    return runWebauthnSecondFactor(true);
                } else if(data.error === false && data.duo_url_ready === true) {
                    loginNavigationPending = true;
                    toastr.remove();
                    toastr.info(
                        '<?php echo $lang->get('duo_redirect_uri'); ?><i class="fas fa-circle-notch fa-spin fa-2x ml-3"></i>',
                        '', {
                            timeOut: 5000,
                            progressBar: true,
                            positionClass: "toast-top-center"
                        }
                    );
                    setTimeout(
                        function() {
                            window.location.href = data.duo_redirect_url;
                        },
                        500
                    );
                } else if (data.value === randomstring) {
                    completeSignIn(data);
                }

                // Clear Yubico
                if ($("#yubico_key").length > 0) {
                    $("#yubico_key, #yubico_user_id, #yubico_user_key").val("");
                }
            }
        );
    }

    /**
     * Store the new session and leave the login page, after a password or a passkey sign-in.
     *
     * @param {object} data Successful answer of identify.php.
     * @returns {void}
     */
    function completeSignIn(data) {
        // Update session
        store.update(
            'teampassUser', {},
            function(teampassUser) {
                teampassUser.sessionDuration = 3600;
                teampassUser.sessionStartTimestamp = Date.now();
                teampassUser.sessionKey = data.session_key;
                teampassUser.user_id = data.user_id;
                teampassUser.user_has_psk = data.has_psk;
                teampassUser.special = data.special;
                teampassUser.auth_type = '';
                teampassUser.location_stored = 0;
                teampassUser.mfaSelector = false;
                teampassUser.mfaCode = '';
                teampassUser.page_reload = 0;
                teampassUser.split_view_mode = data.split_view_mode;
                teampassUser.show_subfolders = data.show_subfolders;
                teampassUser.validite_pw = data.validite_pw === true ? 1 : 0;
                teampassUser.num_days_before_exp = data.num_days_before_exp;
            }
        );

        //redirection for admin is specific
        loginNavigationPending = true;
        if (parseInt(data.user_admin) === 1) {
            window.location.href = './index.php?page=admin';
        } else if (data.initial_url !== '' && data.initial_url !== null) {
            window.location.href = data.initial_url;
        } else {
            window.location.href = './index.php?page=items';
        }
    }

    /**
     * Sign in with a passkey alone. The server picks nothing: the browser offers the passkeys
     * saved for this site, and the account is the one the chosen passkey belongs to.
     *
     * @returns {object|boolean} Sign-in promise, or false when nothing was started.
     */
    function launchPasswordlessLogin() {
        if (loginInProgress === true || loginNavigationPending === true) {
            return false;
        }
        if (typeof window.tpWebauthnLogin === 'undefined' || window.tpWebauthnLogin.supported() !== true) {
            toastr.remove();
            toastr.error(
                <?php echo json_encode($lang->get('webauthn_login_browser_unsupported'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                <?php echo json_encode($lang->get('caution'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                    timeOut: 10000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                }
            );
            return false;
        }

        beginLoginAttempt();
        // A challenge already at hand is signed straight from this click; otherwise ask for one first
        const pending = takePasswordlessChallenge();
        const started = pending !== null
            ? runPasswordlessCeremony(pending)
            : signNewPasswordlessChallenge();

        return $.when(started).then(function() {
            finishLoginAttempt();
            // The attempt used its challenge up: have the next one ready
            prefetchPasswordlessChallenge(true);
        }, function() {
            finishLoginAttempt();
            showLoginRequestError();
        });
    }

    /**
     * Read a server answer without any dialog: what runs in the background fails silently.
     *
     * @param {*} answer Raw answer of identify.php.
     * @returns {object|null} Decoded answer, null when it cannot be read.
     */
    function decodeAnswerSilently(answer) {
        try {
            if (typeof answer === 'string') {
                const plain = parseInt($('#encryptClientServerStatus').val()) === 1
                    ? (new Encryption()).decrypt(answer, tpSessionKey)
                    : answer;
                if (safeParseJSONMaybe(plain).ok !== true) {
                    return null;
                }
            }
            const data = prepareExchangedData(answer, 'decode', tpSessionKey);
            return data !== null && typeof data === 'object' ? data : null;
        } catch (error) {
            return null;
        }
    }

    /**
     * Tell whether the passwordless challenge at hand can still be signed.
     *
     * @returns {boolean}
     */
    function passwordlessChallengeIsFresh() {
        return passwordlessLoginPending !== null &&
            (Date.now() - passwordlessLoginPending.fetchedAt) < passwordlessChallengeMaxAge;
    }

    /**
     * Take the passwordless challenge at hand: each one is signed once.
     *
     * @returns {object|null} The challenge, null when there is none or it is too old.
     */
    function takePasswordlessChallenge() {
        const pending = passwordlessChallengeIsFresh() === true ? passwordlessLoginPending : null;
        passwordlessLoginPending = null;
        return pending;
    }

    /**
     * Ask the server for a passwordless challenge and keep it at hand. A request already on its
     * way is shared: the server only remembers the last challenge it handed out.
     *
     * @returns {object} Promise of the decoded answer, null when it cannot be read.
     */
    function requestPasswordlessChallenge() {
        if (passwordlessChallengeRequest !== null) {
            return passwordlessChallengeRequest;
        }
        passwordlessChallengeAskedAt = Date.now();
        const request = $.when(sessionKeyCheckRequest).then(function() {
            return $.post('sources/identify.php', { type: 'webauthn_login_options' });
        }).then(function(answer) {
            const start = decodeAnswerSilently(answer);
            if (start !== null && start.error !== false) {
                passwordlessPrefetchEnabled = false;
            }
            passwordlessLoginPending = start !== null && start.error === false ? {
                options: start.options,
                prfInput: start.prf_input,
                randomstring: CreateRandomString(10),
                fetchedAt: Date.now(),
                ahead: true
            } : null;
            return start;
        });
        const release = function() {
            if (passwordlessChallengeRequest === request) {
                passwordlessChallengeRequest = null;
            }
        };
        passwordlessChallengeRequest = request;
        request.then(release, release);
        return request;
    }

    /**
     * Have a passwordless challenge ready before the passkey button is clicked. Silent: without
     * it, the click asks for one itself.
     *
     * @param {boolean} force Fetch even though one was asked for a moment ago.
     * @returns {void}
     */
    function prefetchPasswordlessChallenge(force) {
        if (passwordlessPrefetchEnabled !== true || loginInProgress === true || loginNavigationPending === true ||
            document.visibilityState === 'hidden' || passwordlessChallengeIsFresh() === true ||
            typeof window.tpWebauthnLogin === 'undefined' || window.tpWebauthnLogin.supported() !== true
        ) {
            return;
        }
        if (force !== true && (Date.now() - passwordlessChallengeAskedAt) < passwordlessChallengeMaxAge) {
            return;
        }
        const ignore = function() {};
        requestPasswordlessChallenge().then(ignore, ignore);
    }

    /**
     * Ask for a passwordless challenge and sign it at once, when none was at hand.
     *
     * @returns {object} Promise settled once the server answered or the ceremony failed.
     */
    function signNewPasswordlessChallenge() {
        return requestPasswordlessChallenge().then(function(start) {
            const pending = takePasswordlessChallenge();
            if (pending === null) {
                toastr.remove();
                toastr.error(
                    start !== null && start.message
                        ? start.message
                        : <?php echo json_encode($lang->get('server_answer_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                    <?php echo json_encode($lang->get('caution'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                        timeOut: 10000,
                        progressBar: true,
                        positionClass: 'toast-bottom-right'
                    }
                );
                return false;
            }
            // Asked for this very attempt: the server still holds it if the session key is renewed
            pending.ahead = false;
            return runPasswordlessCeremony(pending);
        });
    }

    /**
     * Sign the passwordless challenge, then send the assertion and the PRF output that opens the
     * passkey's copy of the private key.
     *
     * @param {object} pending Challenge options, PRF input and the nonce of this attempt.
     * @returns {object} Promise settled once the server answered or the ceremony failed.
     */
    function runPasswordlessCeremony(pending) {
        toastr.remove();
        toastr.info(<?php echo json_encode($lang->get('webauthn_login_2fa_touch'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, '', {
            positionClass: 'toast-top-center'
        });
        return window.tpWebauthnLogin.assert(pending.options, pending.prfInput).then(function(result) {
            // Encoded at each call, so that a replay after a key renewal uses the new key
            const sendAssertion = function() {
                return $.post('sources/identify.php', {
                    type: 'webauthn_login_verify',
                    data: prepareExchangedData(JSON.stringify({
                        credential: result.credential,
                        prf_output: result.prf_output,
                        randomstring: pending.randomstring,
                        duree_session: $('#session_duration').val(),
                        screenHeight: $('body').innerHeight(),
                        TimezoneOffset: new Date().getTimezoneOffset() * 60,
                        client: ''
                    }), 'encode', tpSessionKey)
                }).then(handleAnswer);
            };
            const handleAnswer = function(answer) {
                // The page outlived the server-side session: renew the key and send the same
                // assertion again. The server answered before taking the challenge, still pending.
                if (isStaleSessionKeyAnswer(answer) === true) {
                    if (pending.ahead === true) {
                        // Fetched ahead of the click, the challenge went with the session that held it
                        return recoverFromStaleSessionKey(signNewPasswordlessChallenge);
                    }
                    return recoverFromStaleSessionKey(sendAssertion);
                }

                // The answer is exploitable: allow a future recovery again.
                sessionKeyRecoveryDone = false;

                const data = prepareExchangedData(answer, 'decode', tpSessionKey);
                if (data.value === pending.randomstring) {
                    completeSignIn(data);
                    return true;
                }
                // Same notice as the password sign-in: this refusal carries no message
                if (data.error === 'maintenance_mode_enabled') {
                    toastr.remove();
                    toastr.warning(
                        <?php echo json_encode($lang->get('index_maintenance_mode_admin'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                        <?php echo json_encode($lang->get('caution'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                            timeOut: 0,
                            positionClass: 'toast-bottom-right'
                        }
                    );
                    return false;
                }
                // Deleted from TeamPass, still on the device: let its passkey manager drop it
                if (data.unknown_credential === true && typeof window.tpWebauthnLogin.signalUnknown === 'function') {
                    window.tpWebauthnLogin.signalUnknown(pending.options.rpId, result.credential.rawId);
                }
                toastr.remove();
                toastr.error(data.message, <?php echo json_encode($lang->get('caution'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                    timeOut: 10000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                });
                return false;
            };
            return sendAssertion();
        }, function(error) {
            // Keep the challenge: some browsers only run a ceremony started by a click
            pending.ahead = true;
            passwordlessLoginPending = pending;
            const kind = window.tpWebauthnLogin.errorKind(error);
            const messages = {
                cancelled: <?php echo json_encode($lang->get('webauthn_login_2fa_retry_passwordless'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                security: <?php echo json_encode($lang->get('webauthn_login_security_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                failed: <?php echo json_encode($lang->get('webauthn_login_verification_failed'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
            };
            toastr.remove();
            toastr[kind === 'cancelled' ? 'info' : 'error'](messages[kind] || messages.failed, '', {
                timeOut: 10000,
                progressBar: true,
                positionClass: 'toast-bottom-right'
            });
            return false;
        });
    }

    /**
     * Sign the challenge of the passkey second factor, then replay the submission with the
     * assertion. When the browser refuses a ceremony that no click started (Safari does), the
     * options are kept and the passkey button starts it again.
     *
     * @param {boolean} automatic Whether the ceremony follows a server answer rather than a click.
     * @returns {object|boolean} Authentication promise, or false when nothing was submitted.
     */
    function runWebauthnSecondFactor(automatic) {
        const pending = webauthnMfaPending;
        if (pending === null) {
            return false;
        }
        if (typeof window.tpWebauthnLogin === 'undefined' || window.tpWebauthnLogin.supported() !== true) {
            toastr.remove();
            toastr.error(
                <?php echo json_encode($lang->get('webauthn_login_browser_unsupported'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                <?php echo json_encode($lang->get('caution'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                    timeOut: 10000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                }
            );
            return false;
        }

        toastr.remove();
        toastr.info(
            <?php echo json_encode($lang->get('webauthn_login_2fa_touch'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            '', {
                positionClass: 'toast-top-center'
            }
        );
        return window.tpWebauthnLogin.assert(pending.options, '').then(function(result) {
            webauthnMfaPending = null;
            return pending.replay(result.credential);
        }, function(error) {
            const kind = window.tpWebauthnLogin.errorKind(error);
            const messages = {
                cancelled: automatic === true
                    ? <?php echo json_encode($lang->get('webauthn_login_2fa_retry'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
                    : <?php echo json_encode($lang->get('webauthn_login_cancelled'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                security: <?php echo json_encode($lang->get('webauthn_login_security_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                failed: <?php echo json_encode($lang->get('webauthn_login_verification_failed'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
            };
            toastr.remove();
            toastr[kind === 'cancelled' ? 'info' : 'error'](
                messages[kind] || messages.failed,
                '', {
                    timeOut: 10000,
                    progressBar: true,
                    positionClass: 'toast-bottom-right'
                }
            );
            $('#webauthn-2fa-button').focus();
            return false;
        });
    }

    /**
     * Render a TOTP otpauth:// URI as a QR code, entirely client-side (offline).
     * Falls back to showing the raw URI as text if the QRCode library is missing.
     */
    function renderTotpQrCode(elementId, qrText) {
        var container = document.getElementById(elementId);
        if (container === null || typeof qrText === "undefined" || qrText === "") {
            return;
        }
        container.innerHTML = "";
        if (typeof QRCode === "undefined") {
            container.textContent = qrText;
            return;
        }
        new QRCode(container, {
            text: qrText,
            width: 200,
            height: 200,
            correctLevel: QRCode.CorrectLevel.M
        });
    }

    function getGASynchronization() {
        if ($("#login").val() != "" && $("#pw").val() != "") {
            $("#ajax_loader_connexion").show();
            $("#connection_error").hide();
            $("#div_ga_url").hide();

            data = {
                'login': $("#login").val(),
                'pw': $("#pw").val(),
                'send_mail': 1,
                'token': CreateRandomString(100)
            }
            $.post(
                'sources/main.queries.php', {
                    type: 'ga_generate_qr',
                    type_category: 'action_user',
                    data: prepareExchangedData(JSON.stringify(data), "encode", tpSessionKey),
                    key: tpSessionKey
                },
                function(data) {
                    data = prepareExchangedData(data, 'decode', tpSessionKey);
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
                        toastr.error(
                            '<?php echo $lang->get('share_sent_ok'); ?>',
                            '<?php echo $lang->get('caution'); ?>', {
                                timeOut: 5000,
                                progressBar: true
                            }
                        );
                    }
                }
            );
        } else {
            $("#connection_error").html("<?php echo $lang->get('ga_enter_credentials'); ?>").show();
        }
    }

    function send_user_new_temporary_ga_code() {
        // Check login and password
        if ($("#login").val() === "" || $("#pw").val() === "") {
            $("#connection_error").html("<?php echo $lang->get('ga_enter_credentials'); ?>").show();
            return false;
        }
        
        toastr.remove();
        toastr.info(
            '<?php echo $lang->get('in_progress'); ?><i class="fas fa-circle-notch fa-spin fa-2x ml-3"></i>'
        );

        data = {
            'login': $("#login").val(),
            // Encoded as for the sign-in: a password must not go through any text filter
            'pwd': btoa(unescape(encodeURIComponent($("#pw").val() ?? ''))),
            'pwd_is_b64': 1,
            'send_email': 1,
            'token': CreateRandomString(100)
        }
        $.post(
            'sources/main.queries.php', {
                type: 'ga_generate_qr',
                type_category: 'action_user',
                data: prepareExchangedData(JSON.stringify(data), "encode", tpSessionKey),
                key: tpSessionKey
            },
            function(data) {
                data = prepareExchangedData(data, 'decode', tpSessionKey);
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
                        data.email_result,
                        '<?php echo $lang->get('success'); ?>', {
                            timeOut: 5000,
                            progressBar: true
                        }
                    );
                }
            }
        );
    }

    /**
     * Legacy function kept for compatibility - MFA display is now deferred
     * to after user-specific check via showMFAMethodForUser()
     *
     * @return void
     */
    function showMFAMethod() {
        // MFA selector is hidden by default and shown only after verifying
        // that the specific user belongs to a role that requires MFA.
        // See showMFAMethodForUser() called from launchIdentify().
    }

    /**
     * Shows the appropriate MFA method UI based on user-specific data
     * returned after the primary authentication factor succeeds.
     *
     * @param {object} data - decoded MFA method response
     * @return {boolean} true when the only method needs no input on this page (Duo)
     */
    function showMFAMethodForUser(data) {
        var twoFaMethods = (data.google === true ? 1 : 0) +
            (data.agses === true ? 1 : 0) +
            (data.duo === true ? 1 : 0) +
            (data.yubico === true ? 1 : 0) +
            (data.webauthn === true ? 1 : 0);

        if (twoFaMethods > 1) {
            // Multiple methods - show selector
            $('#2fa_methods_selector').removeClass('hidden');

            // Show methods
            $("#2fa_selector").removeClass("hidden");

            // Unselect any method
            $(".2fa_selector_select").prop('checked', false);

            // Prepare buttons
            $('.2fa-methods').radiosforbuttons({
                margin: 20,
                vertical: false,
                group: false,
                autowidth: true
            });

            // The page renders every method the instance enables, but a passkey is only
            // offered to an account that has one: hide what this account cannot use.
            var methodRadios = $('.2fa_selector_select');
            for (var methodIndex = 0; methodIndex < methodRadios.length; methodIndex++) {
                var methodButton = $('.radiosforbuttons-2fa_selector_select').eq(methodIndex);
                if (data[methodRadios.eq(methodIndex).data('mfa')] === true) {
                    methodButton.removeClass('hidden');
                } else {
                    methodButton.addClass('hidden');
                }
            }

            // Handle click
            $('.radiosforbuttons-2fa_selector_select')
                .off('click')
                .click(function() {
                    if (loginInProgress === true || loginNavigationPending === true) {
                        return;
                    }
                    $('.div-2fa-method').addClass('hidden');

                    // Read data-mfa from the corresponding radio input (by index) to get the
                    // exact method key ('duo', 'google', 'yubico') instead of the button label text.
                    var idx = $('.radiosforbuttons-2fa_selector_select').index(this);
                    var twofaMethod = $('.2fa_selector_select').eq(idx).data('mfa') || $(this).text().toLowerCase();
                    if (debugJavascript === true) console.log(twofaMethod)

                    // Save user choice
                    $('#2fa_user_selection').val(twofaMethod);

                    // Show 2fa method div
                    $('#div-2fa-' + twofaMethod).removeClass('hidden');

                    // Make focus
                    if (twofaMethod === 'google') {
                        $('#ga_code').focus();
                    } else if (twofaMethod === 'yubico') {
                        $('#yubico_key').focus();
                    } else if (twofaMethod === 'webauthn') {
                        $('#webauthn-2fa-button').focus();
                    }
                });
        } else if (twoFaMethods === 1) {
            // Single method - show it directly and pre-set the hidden selection input
            $('#2fa_methods_selector').addClass('hidden');

            if (data.google === true) {
                $('#2fa_user_selection').val('google');
                $('#div-2fa-google').removeClass('hidden');
                $('#ga_code').focus();
            } else if (data.yubico === true) {
                $('#2fa_user_selection').val('yubico');
                $('#div-2fa-yubico').removeClass('hidden');
                $('#yubico_key').focus();
            } else if (data.duo === true) {
                $('#2fa_user_selection').val('duo');
                $('#div-2fa-duo').removeClass('hidden');
                return true;
            } else if (data.webauthn === true) {
                $('#2fa_user_selection').val('webauthn');
                $('#div-2fa-webauthn').removeClass('hidden');
                $('#webauthn-2fa-button').focus();
            }
        }
        return false;
    }
</script>
