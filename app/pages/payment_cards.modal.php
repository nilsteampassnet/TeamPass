<?php

declare(strict_types=1);

/**
 * This file is part of TeamPass, a collaborative passwords manager.
 * Copyright 2009-2026 TeamPass.net
 * SPDX-License-Identifier: GPL-3.0-only
 */

use TeampassClasses\Language\Language;

/** Render the personal payment card dialog for an eligible account. */
function renderPaymentCardsModal(Language $lang, int $rootId, int $userId, string $sessionKey): void
{
    $cardText = static fn (string $key): string => htmlspecialchars($lang->get($key), ENT_QUOTES, 'UTF-8');
    $cardMessages = ['title', 'new', 'empty', 'view', 'details', 'delete_title', 'unlock', 'lock', 'locked', 'bank_unknown', 'bank_unavailable', 'loading', 'unavailable', 'passkeys_disabled', 'passkey_required',
        'passkey_failed', 'wrong_key', 'key_not_saved', 'invalid', 'stale', 'limit', 'read_only', 'server', 'browser',
        'expired_edit', 'expired_saving', 'expired_unsaved', 'saved_locked', 'copy_number', 'number_copied', 'number_copied_clearing', 'copy_failed'];
    $cardStrings = [
        'open' => $lang->get('open'),
        'copy' => $lang->get('copy'),
        'delete' => $lang->get('delete'),
    ];
    foreach ($cardMessages as $message) {
        $cardStrings[$message] = $lang->get('payment_cards_' . $message);
    }
?>
<div class="modal fade" id="payment-cards-modal" tabindex="-1" role="dialog" aria-hidden="true" aria-labelledby="payment-cards-title"
    data-root="<?php echo $rootId; ?>"
    data-user="<?php echo $userId; ?>"
    data-bank-catalog="./assets/data/payment-card-banks.json?v=<?php echo (int) filemtime(__DIR__ . '/../../public/assets/data/payment-card-banks.json'); ?>"
    data-key="<?php echo htmlspecialchars($sessionKey, ENT_QUOTES, 'UTF-8'); ?>"
    data-messages="<?php echo htmlspecialchars(json_encode($cardStrings, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8'); ?>">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header bg-primary" data-card-header>
                <h5 class="modal-title">
                    <i class="fa-regular fa-credit-card mr-2" data-card-header-icon aria-hidden="true"></i><span id="payment-cards-title" data-card-title><?php echo $cardText('payment_cards_title'); ?></span>
                </h5>
                <button type="button" class="close text-white" data-card-dismiss data-dismiss="modal" aria-label="<?php echo $cardText('close'); ?>">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div data-card-status role="status" aria-live="polite" hidden></div>
                <div data-card-list-panel>
                    <div class="text-right">
                        <button type="button" class="btn btn-sm btn-default mb-2" data-card-vault hidden>
                            <i class="fa-solid fa-lock-open fa-fw mr-1" data-card-vault-icon aria-hidden="true"></i><span data-card-vault-label><?php echo $cardText('payment_cards_unlock'); ?></span>
                        </button>
                    </div>
                    <ul data-card-list class="list-group"></ul>
                </div>
                <form id="payment-card-form" data-card-form autocomplete="off" hidden>
                    <div class="form-group">
                        <label for="payment-card-label"><?php echo $cardText('label'); ?></label>
                        <input id="payment-card-label" data-card-field="label" class="form-control" maxlength="100" required>
                        <small class="form-text text-muted"><?php echo $cardText('payment_cards_label_help'); ?></small>
                    </div>
                    <div class="form-group">
                        <label for="payment-card-holder"><?php echo $cardText('payment_cards_holder'); ?></label>
                        <input id="payment-card-holder" data-card-field="holder" class="form-control" maxlength="100" required>
                    </div>
                    <div class="row">
                        <div class="form-group col-sm-8">
                            <label for="payment-card-number"><?php echo $cardText('payment_cards_number'); ?></label>
                            <div class="input-group">
                                <input id="payment-card-number" data-card-field="number" class="form-control" inputmode="numeric" placeholder="0000 0000 0000 0000" aria-describedby="payment-card-number-warning" required>
                                <span class="input-group-append" data-card-network hidden>
                                    <span class="input-group-text">
                                        <i data-card-network-icon class="mr-1" aria-hidden="true"></i>
                                        <span data-card-network-name class="small"></span>
                                    </span>
                                </span>
                            </div>
                            <small id="payment-card-number-warning" data-card-number-warning class="form-text text-muted" role="status" hidden>
                                <i class="fa-solid fa-triangle-exclamation mr-1" aria-hidden="true"></i><?php echo $cardText('payment_cards_luhn_warning'); ?>
                            </small>
                        </div>
                        <div class="form-group col-sm-4">
                            <label for="payment-card-expiry"><?php echo $cardText('payment_cards_expiry'); ?></label>
                            <input id="payment-card-expiry" data-card-field="expires" class="form-control" inputmode="numeric" placeholder="<?php echo $cardText('payment_cards_expiry_format'); ?>" required>
                        </div>
                    </div>
                    <div data-card-bank-row class="form-group">
                        <label for="payment-card-bank"><?php echo $cardText('payment_cards_bank'); ?></label>
                        <div class="d-flex align-items-center">
                            <div class="flex-grow-1" style="min-width: 0;">
                                <select id="payment-card-bank" data-card-bank class="form-control" aria-describedby="payment-card-bank-status" disabled>
                                    <option value=""><?php echo $cardText('payment_cards_bank_none'); ?></option>
                                </select>
                            </div>
                            <img data-card-bank-logo class="bg-white rounded p-1 ml-2" style="max-width: 6rem; max-height: 2rem;" alt="" hidden>
                            <i data-card-bank-icon class="fa-solid fa-building-columns text-muted ml-2" aria-hidden="true" hidden></i>
                        </div>
                        <small id="payment-card-bank-status" data-card-bank-status class="form-text text-muted" role="status" hidden></small>
                    </div>
                    <div data-card-setup class="callout callout-info" hidden>
                        <label for="payment-card-new-key"><?php echo $cardText('payment_cards_new_key'); ?></label>
                        <input id="payment-card-new-key" data-card-issued class="form-control text-monospace" spellcheck="false"
                            aria-describedby="payment-card-new-key-help" readonly>
                        <small id="payment-card-new-key-help" class="form-text text-muted"><?php echo $cardText('payment_cards_new_key_help'); ?></small>
                        <div class="form-check mt-2">
                            <input type="checkbox" class="form-check-input" id="payment-card-key-saved" data-card-key-saved required disabled>
                            <label class="form-check-label" for="payment-card-key-saved"><?php echo $cardText('payment_cards_key_saved'); ?></label>
                        </div>
                    </div>
                    <div data-card-key-row class="form-group">
                        <label for="payment-card-key"><?php echo $cardText('payment_cards_key'); ?></label>
                        <input id="payment-card-key" data-card-key class="form-control" type="password" maxlength="64" spellcheck="false"
                            aria-describedby="payment-card-existing-key-help">
                        <small id="payment-card-existing-key-help" class="form-text text-muted"><?php echo $cardText('payment_cards_existing_key_help'); ?></small>
                    </div>
                </form>
                <div data-card-delete-panel hidden>
                    <div class="alert alert-warning mb-0">
                        <h5><i class="fa-solid fa-triangle-exclamation mr-2" aria-hidden="true"></i><?php echo $cardText('warning'); ?></h5>
                        <p class="mb-1"><?php echo $cardText('payment_cards_delete_confirm'); ?></p>
                        <p class="mb-0 font-weight-bold text-break" data-card-delete-label></p>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" data-card-new class="btn btn-primary" hidden>
                    <i class="fa-solid fa-plus mr-1" aria-hidden="true"></i><?php echo $cardText('payment_cards_new'); ?>
                </button>
                <button type="submit" form="payment-card-form" data-card-save class="btn btn-primary" hidden><?php echo $cardText('save'); ?></button>
                <button type="button" data-card-delete-confirm class="btn btn-warning" hidden><?php echo $cardText('delete'); ?></button>
                <button type="button" data-card-back class="btn btn-default" hidden><?php echo $cardText('cancel'); ?></button>
                <button type="button" data-card-close class="btn btn-default" data-dismiss="modal"><?php echo $cardText('close'); ?></button>
            </div>
        </div>
    </div>
</div>
<?php
}
